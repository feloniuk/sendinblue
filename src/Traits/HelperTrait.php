<?php

namespace NewsletterSendinblue\Traits;

use Monolog\Logger;
use NewsletterSendinblue\Service\ConfigService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\SystemConfig\SystemConfigEntity;
use Throwable;

trait HelperTrait
{

    /**
     * @param Context $context
     * @param string|null $userConnectionId
     * @return string|null
     */
    protected function getSalesChannelIdByConnectionId(Context $context, ?string $userConnectionId = null): ?string
    {
        if (empty($userConnectionId)) {
            return null;
        }
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('configurationKey', ConfigService::CONFIG_PREFIX . ConfigService::CONFIG_USER_CONNECTION_ID));
        $criteria->addFilter(new ContainsFilter('configurationValue', $userConnectionId));
        $systemConfigEntity = $this->systemConfigRepository->search($criteria, $context)->last();
        if (empty($systemConfigEntity)) {
            return null;
        }
        return $systemConfigEntity->getSalesChannelId();
    }

    /**
     * @param string $autoSyncConfig
     * @param Context $context
     * @return string|null
     */
    protected function getAutoSyncConnectionId(string $autoSyncConfig, Context $context): ?string
    {
        try {
            $autoSyncChannelIds = $this->getAutoSyncChannelIds($autoSyncConfig, $context);
            if (empty($autoSyncChannelIds)) {
                return null;
            }

            $criteria = new Criteria();
            $criteria->addFilter(new EqualsFilter(
                    'configurationKey',
                    ConfigService::CONFIG_PREFIX . ConfigService::CONFIG_USER_CONNECTION_ID)
            );
            $configsBasedConnectionId = $this->systemConfigRepository->search($criteria, $context);

            /** @var SystemConfigEntity $item */
            foreach ($configsBasedConnectionId as $item) {
                if (in_array($item->getSalesChannelId(), $autoSyncChannelIds)) {
                    return $item->getConfigurationValue();
                }
            }

        } catch (Throwable $e) {
            $this->logger->addRecord(Logger::ERROR, $e->getMessage());
        }

        return null;
    }

    /**
     * @param EntityWriteResult $writeResult
     * @return bool
     */
    protected function checkChangeSet(EntityWriteResult $writeResult): bool
    {
        if ((empty($writeResult->getChangeSet())
                || empty($writeResult->getChangeSet()->getAfter(null)))
            && $writeResult->getOperation() === EntityWriteResult::OPERATION_UPDATE
        ) {
            return false;
        }

        return true;
    }

    /**
     * @param string $autoSyncConfig
     * @param Context $context
     * @return array
     */
    private function getAutoSyncChannelIds(string $autoSyncConfig, Context $context): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter(
            'configurationKey',
            ConfigService::CONFIG_PREFIX . $autoSyncConfig
        ));
        $configsBasedAutoSync = $this->systemConfigRepository->search($criteria, $context);

        $autoSyncChannelIds = [];
        /** @var SystemConfigEntity $item */
        foreach ($configsBasedAutoSync as $item) {
            if ($item->getConfigurationValue()) {
                $autoSyncChannelIds[] = $item->getSalesChannelId();
            }
        }

        return $autoSyncChannelIds;
    }
}
