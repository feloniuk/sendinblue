<?php

namespace NewsletterSendinblue\Service\Customer;

use Monolog\Logger;
use NewsletterSendinblue\Service\ApiClientService;
use NewsletterSendinblue\Service\ConfigService;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Framework\Context as ContextAlias;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InconsistentCriteriaIdsException;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;

class CustomerProducer
{
    const FULL_SYNC_CUSTOMER_REGISTERED = 'brevo_fullSyncCustomerRegistered';
    /**
     * @var ApiClientService
     */
    private $apiClient;

    /**
     * @var EntityRepository
     */
    private $entityRepository;

    /**
     * @var CustomerPayloadCollector
     */
    private $payloadCollector;

    /**
     * @var ConfigService
     */
    private $configService;

    /**
     * @var Logger
     */
    private $logger;

    /**
     * CustomerProducer constructor.
     *
     * @param ApiClientService $apiClient
     * @param EntityRepository $entityRepository
     * @param CustomerPayloadCollector $payloadCollector
     * @param ConfigService $configService
     * @param Logger $logger
     */
    public function __construct(
        ApiClientService $apiClient,
        EntityRepository $entityRepository,
        CustomerPayloadCollector $payloadCollector,
        ConfigService $configService,
        Logger $logger
    ) {
        $this->apiClient = $apiClient;
        $this->entityRepository = $entityRepository;
        $this->payloadCollector = $payloadCollector;
        $this->configService = $configService;
        $this->logger = $logger;
    }

    /**
     * @param CustomerEntity $customerEntity
     * @param ContextAlias $context
     * @param string|null $salesChannelId
     * @return void
     */
    public function confirmContact(CustomerEntity $customerEntity, ContextAlias $context, ?string $salesChannelId = null): void
    {
        try {
            $customer = $this->getCustomerEntity(['id' => $customerEntity->getId()], $context);
            $contactData = $this->payloadCollector->collectCustomerUpdateData(
                $context,
                $customer
            );

            // it means, simple customer is registered with "full-sync enabled" from Brevo side
            if (!empty($customer->getCustomFields()[CustomerProducer::FULL_SYNC_CUSTOMER_REGISTERED])) {
                $contactData['newsletter'] = true;

                if (!$this->configService->getSubscriptionMailing()) {
                    $this->entityRepository->update([[
                        'id' => $customer->getId(),
                        'customFields' => [
                            CustomerProducer::FULL_SYNC_CUSTOMER_REGISTERED => null
                        ]
                    ]], $context);
                }
            }

            if ($customer && empty($salesChannelId)) {
                $salesChannelId = $customer->getSalesChannelId();
            }
            $this->apiClient->setSalesChannelId($salesChannelId);
            $this->apiClient->createContact(
                $contactData,
                $context
            );
        } catch(\Exception $e) {
            $this->logger->addRecord(Logger::ERROR, $e->getMessage());
        }
    }

    /**
     * @param string $customerId
     * @param ContextAlias $context
     * @param string|null $salesChannelId
     * @return void
     */
    public function updateContact(string $customerId, ContextAlias $context, ?string $salesChannelId = null): void
    {
        try {
            $customer = $this->getCustomerEntity(['id' => $customerId], $context);
            if (!$customer instanceof CustomerEntity) {
                return;
            }
            if (empty($salesChannelId)) {
                $salesChannelId = $customer->getSalesChannelId();
            }

            $updateContactData = $this->payloadCollector->collectCustomerUpdateData($context, $customer);

            // it means, a customer is updated with "full-sync enabled" and it is not registered as a subscriber
            if ($this->configService->isFullCustomerSyncEnabled()) {
                if (!array_key_exists('newsletter', $updateContactData)) {
                    $updateContactData['newsletter'] = true;
                }
            }

            $this->apiClient->setSalesChannelId($salesChannelId);
            $this->apiClient->updateContact(
                $updateContactData,
                $context
            );
        } catch (\Exception $e) {
            $this->logger->addRecord(Logger::ERROR, $e->getMessage());
        }
    }

    /**
     * @param array $customerParams
     * @param ContextAlias $context
     * @return CustomerEntity|null
     */
    private function getCustomerEntity(array $customerParams, ContextAlias $context): ?CustomerEntity
    {
        $criteria = new Criteria();

        foreach ($customerParams as $field => $value) {
            $criteria->addFilter(new EqualsFilter($field, $value));
        }

        $criteria->addAssociations([
            'salesChannel',
            'salutation',
            'language',
            'salesChannel.customerGroup',
        ]);

        return $this->entityRepository->search(
            $criteria,
            $context
        )->first();
    }
}
