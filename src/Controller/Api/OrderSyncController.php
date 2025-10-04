<?php declare(strict_types=1);

namespace NewsletterSendinblue\Controller\Api;

use Exception;
use Monolog\Logger;
use NewsletterSendinblue\Service\OrderSyncService;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;

#[Route(defaults: ['_routeScope' => ['api']])]
class OrderSyncController extends AbstractController
{
    private const DEFAULT_LIMIT = 25;

    /** @var EntityRepository */
    private $orderRepository;

    /** @var OrderSyncService */
    private $orderSyncService;

    /** @var Logger */
    private $logger;

    public function __construct(
        EntityRepository $orderRepository,
        OrderSyncService $orderSyncService,
        Logger           $logger
    )
    {
        $this->orderRepository = $orderRepository;
        $this->orderSyncService = $orderSyncService;
        $this->logger = $logger;
    }


    #[Route(
        path: '/api/v{version}/sendinblue/orders/sync/count',
        name: 'api.v.action.sendinblue.getOrders.sync.count',
        methods: ['GET']
    )]
    #[Route(
        path: '/api/sendinblue/orders/sync/count',
        name: 'api.action.sendinblue.getOrders.sync.count',
        methods: ['GET']
    )]
    public function getOrdersCount(Request $request, Context $context): JsonResponse
    {
        $response = [];

        try {

            $criteria = new Criteria();
            $criteria = $this->generalCriteria($criteria);

            $response['success'] = true;
            $response['count'] = $this->orderRepository->searchIds($criteria, $context)->getTotal();

        } catch (Exception $e) {
            $this->logger->addRecord(Logger::ERROR, $e->getMessage());
            $response['success'] = false;
            $response['error'] = $e->getMessage();
        }

        return new JsonResponse($response);
    }


    #[Route(
        path: '/api/v{version}/sendinblue/orders/sync',
        name: 'api.v.action.sendinblue.getOrders.sync',
        methods: ['GET']
    )]
    #[Route(
        path: '/api/sendinblue/orders/sync',
        name: 'api.action.sendinblue.getOrders.sync',
        methods: ['GET']
    )]
    public function getOrdersAction(Request $request, Context $context): JsonResponse
    {
        $response = [];
        $offset = $request->get('offset', false);
        $limit = $request->get('limit', self::DEFAULT_LIMIT);

        try {

            $criteria = new Criteria();
            $criteria = $this->generalCriteria($criteria);

            if ($offset) {
                if (!is_int($offset)) {
                    $offset = (int)$offset;
                }
                $criteria->setOffset($offset);
            }

            if (!is_int($limit)) {
                $limit = (int)$limit;
            }
            $criteria->setLimit($limit);

            $orders = $this->orderRepository->search($criteria, $context);

            $data = [];
            /** @var OrderEntity $order */
            foreach ($orders as $order) {
                $billingAddress = $order->getBillingAddress();
                if (!$billingAddress instanceof OrderAddressEntity
                    || !$billingAddress->getCountry() instanceof CountryEntity
                    || !$order->getStateMachineState() instanceof StateMachineStateEntity
                    || !$order->getOrderCustomer() instanceof OrderCustomerEntity
                    || !$order->getTransactions()->first() instanceof OrderTransactionEntity
                    || !$order->getTransactions()->first()->getStateMachineState() instanceof StateMachineStateEntity
                ) {
                    continue;
                }

                $paymentStatus = $order->getTransactions()->first()->getStateMachineState()->getTechnicalName();
                if ($paymentStatus === OrderTransactionStates::STATE_CHARGEBACK) {
                    $paymentStatus = OrderTransactionStates::STATE_OPEN;
                }

                $data[] = $this->orderSyncService->getGeneratedData($order, $billingAddress, $paymentStatus);
            }

            $response['success'] = true;
            $response['orders'] = $data;

        } catch (Exception $e) {
            $this->logger->addRecord(Logger::ERROR, $e->getMessage());
            $response['success'] = false;
            $response['error'] = $e->getMessage();
        }

        return new JsonResponse($response);
    }

    /**
     * @param Criteria $criteria
     * @return Criteria
     */
    private function generalCriteria(Criteria $criteria): Criteria
    {
        $criteria->addAssociations([
            'stateMachineState',
            'transactions.stateMachineState',
            'transactions.paymentMethod',
            'lineItems.product',
            'billingAddress.country',
            'billingAddress.countryState'
        ]);

        return $criteria;
    }
}
