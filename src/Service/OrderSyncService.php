<?php declare(strict_types=1);

namespace NewsletterSendinblue\Service;

use Monolog\Logger;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\Country\Aggregate\CountryState\CountryStateEntity;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Throwable;

class OrderSyncService
{
    const ACTION_PREFIX = 'order_';

    const PAYMENT_SYNC_STATUSES = [
        OrderTransactionStates::STATE_OPEN,
        OrderTransactionStates::STATE_IN_PROGRESS,
        OrderTransactionStates::STATE_PAID,
        OrderTransactionStates::STATE_CANCELLED,
        OrderTransactionStates::STATE_REFUNDED,
        OrderTransactionStates::STATE_PARTIALLY_PAID,
        OrderTransactionStates::STATE_PARTIALLY_REFUNDED,
        OrderTransactionStates::STATE_CHARGEBACK,
        OrderTransactionStates::STATE_FAILED,
    ];

    /** @var ApiClientService */
    private $apiClientService;

    /** @var EntityRepository */
    private $orderRepository;

    /** @var EntityRepository */
    private $orderAddressRepository;

    /** @var Logger */
    private $logger;

    /**
     * @param ApiClientService $apiClientService
     * @param EntityRepository $orderRepository
     * @param EntityRepository $orderAddressRepository
     * @param Logger $logger
     */
    public function __construct(
        ApiClientService $apiClientService,
        EntityRepository $orderRepository,
        EntityRepository $orderAddressRepository,
        Logger           $logger
    )
    {
        $this->apiClientService = $apiClientService;
        $this->orderRepository = $orderRepository;
        $this->orderAddressRepository = $orderAddressRepository;
        $this->logger = $logger;
    }

    /**
     * @param string $orderId
     * @param Context $context
     * @return OrderEntity|null
     */
    public function getOrder(string $orderId, Context $context): ?OrderEntity
    {
        try {
            $criteria = new Criteria([$orderId]);
            $criteria->addAssociation('stateMachineState');
            $criteria->addAssociation('transactions.stateMachineState');
            $criteria->addAssociation('transactions.paymentMethod');
            $criteria->addAssociation('lineItems.product');

            return $this->orderRepository->search($criteria, $context)->first();
        } catch (Throwable $e) {
            $this->logger->addRecord(Logger::ERROR, $e->getMessage(), [
                'OrderSyncService (orderId)' => $orderId,
            ]);
        }

        return null;
    }

    /**
     * @param OrderEntity $order
     * @param string $connectionId
     * @param string $toState
     * @param Context $context
     * @return void
     */
    public function sync(OrderEntity $order, string $connectionId, string $toState, Context $context): void
    {
        try {
            $billingAddress = $this->getBillingAddress($order->getBillingAddressId(), $context);
            if (!$billingAddress instanceof OrderAddressEntity
                || !$billingAddress->getCountry() instanceof CountryEntity
                || !$order->getStateMachineState() instanceof StateMachineStateEntity
                || !$order->getOrderCustomer() instanceof OrderCustomerEntity
                || !$order->getTransactions()->first() instanceof OrderTransactionEntity
            ) {
                return;
            }

            $data = $this->getGeneratedData($order, $billingAddress, $toState);
            $action = $this->prepareAction($toState);

            $this->apiClientService->orderSync($data, $connectionId, $action, $context);

        } catch (Throwable $e) {
            $this->logger->addRecord(Logger::ERROR, $e->getMessage(), [
                'OrderSyncService' => $toState,
                'order' => $order->getOrderNumber(),
                'userConnectionId' => $connectionId
            ]);
        }
    }

    /**
     * @param OrderEntity $order
     * @param OrderAddressEntity $billingAddress
     * @param string|null $toState
     * @return array
     */
    public function getGeneratedData(OrderEntity $order, OrderAddressEntity $billingAddress, string $toState = null): array
    {
        $createdAt = $order->getCreatedAt() ? $order->getCreatedAt()->format('Y-m-d\TH:i:sO') : '';
        $updatedAt = $order->getUpdatedAt() ? $order->getUpdatedAt()->format('Y-m-d\TH:i:sO') : $createdAt;
        $data = [
            'id' => $order->getId(),
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
            'total_price' => strval($order->getAmountTotal()),
            'status' => $toState ? $toState : $order->getTransactions()->first()->getStateMachineState()->getTechnicalName(),
            'ip_address' => $order->getOrderCustomer()->getRemoteAddress(),
            'first_name' => $order->getOrderCustomer()->getFirstName(),
            'last_name' => $order->getOrderCustomer()->getLastName(),
            'email' => $order->getOrderCustomer()->getEmail(),
            'coupons' => $this->getCoupons($order),
            'billing_address' => [
                'address' => $billingAddress->getStreet(),
                'city' => $billingAddress->getCity(),
                'country' => $billingAddress->getCountry()->getName(),
                'country_code' => $billingAddress->getCountry()->getIso(),
                'payment_method' => $order->getTransactions()->first()->getPaymentMethod()->getName(),
                'phone' => strval($billingAddress->getPhoneNumber()),
                'post_code' => $billingAddress->getZipcode(),
                'region' => $billingAddress->getCountryState() instanceof CountryStateEntity
                    ? $billingAddress->getCountryState()->getName() : ''
            ],
            'products' => $this->getProducts($order),
        ];

        return $data;
    }

    /**
     * @param string $billingAddressId
     * @param Context $context
     * @return OrderAddressEntity|null
     */
    private function getBillingAddress(string $billingAddressId, Context $context): ?OrderAddressEntity
    {
        $criteria = new Criteria([$billingAddressId]);
        $criteria->addAssociations(['country', 'countryState']);

        return $this->orderAddressRepository->search($criteria, $context)->first();
    }

    /**
     * @param OrderEntity $order
     * @return array
     */
    private function getCoupons(OrderEntity $order): array
    {
        $coupons = [];
        foreach ($order->getLineItems() as $lineItem) {
            if ($lineItem->getType() === LineItem::PROMOTION_LINE_ITEM_TYPE) {
                $coupons[] = $lineItem->getPayload()['code'];
            }
        }

        return $coupons;
    }

    /**
     * @param OrderEntity $order
     * @return array
     */
    private function getProducts(OrderEntity $order): array
    {
        $products = [];
        foreach ($order->getLineItems() as $lineItem) {
            if ($lineItem->getType() === LineItem::PRODUCT_LINE_ITEM_TYPE) {
                $products[] = [
                    'product_id' => $lineItem->getPayload()['parentId'] ?? $lineItem->getProductId(),
                    'variant_id' => $lineItem->getProductId(),
                    'variant_title' => $lineItem->getLabel(),
                    'quantity' => $lineItem->getQuantity(),
                    'price' => $lineItem->getUnitPrice(),
                ];
            }
        }

        return $products;
    }

    /**
     * @param string $toState
     * @return string
     */
    private function prepareAction(string $toState): string
    {
        if ($toState === OrderTransactionStates::STATE_REFUNDED) {
            return self::ACTION_PREFIX . 'refund';
        }

        return self::ACTION_PREFIX . $toState;
    }
}
