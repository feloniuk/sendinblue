<?php declare(strict_types=1);

namespace NewsletterSendinblue\Service;

use Monolog\Logger;
use NewsletterSendinblue\NewsletterSendinblue;
use Psr\Http\Message\ResponseInterface;
use Shopware\Core\Content\Seo\SeoUrl\SeoUrlEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Throwable;

abstract class BaseSyncService
{
    const CREATE = 'create';
    const UPDATE = 'update';
    const DELETE = 'delete';

    /** @var ApiClientService */
    protected $apiClient;

    /** @var Logger */
    protected $logger;

    /** @var array */
    protected $deleteEntities = [];

    /**
     * @param ApiClientService $apiClient
     * @return void
     */
    public function setApiClient(ApiClientService $apiClient): void
    {
        $this->apiClient = $apiClient;
    }

    public function setLogger(Logger $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * @param array $deleteEntities
     * @return void
     */
    public function setDeleteEntities(array $deleteEntities): void
    {
        $this->deleteEntities = $deleteEntities;
    }

    /**
     * @param string $id
     * @param string $connectionId
     * @param Context $context
     * @return void
     */
    public function sync(string $id, string $connectionId, Context $context): void
    {
        try {
            $entity = $this->getEntity($id, $context);
            if ($this->isEntityValid($entity)) {
                $data = $this->getGeneratedData($entity, $context);

                if (!empty($data)) {
                    if ($this->isCustomFieldEmpty($entity)) {
                        $response = $this->entitySync($data, $connectionId, self::CREATE, $context);
                        if ($response && $response->getStatusCode() === 200) {
                            $this->updateCustomField($entity, $connectionId, $context);
                        }
                    } else {
                        $this->entitySync($data, $connectionId, self::UPDATE, $context);
                    }
                }
            }
        } catch (Throwable $e) {
            $this->logger->addRecord(Logger::ERROR, $e->getMessage());
        }
    }

    /**
     * @param Entity $entity
     * @param string $connectionId
     * @param Context $context
     * @param bool $customFieldToEmpty
     * @return void
     */
    public function syncDelete(Entity $entity, string $connectionId, Context $context, bool $customFieldToEmpty = false): void
    {
        try {
            $data = $this->getGeneratedData($entity, $context, true);

            if (!empty($data)) {
                if (!$this->isCustomFieldEmpty($entity)) {
                    $response = $this->entitySync($data, $connectionId, self::DELETE, $context);
                    /* $customFieldToEmpty - means that the product was synced (as delete action)
                       because all the sales channels were removed.
                       Now we need to remove the custom field */
                    if ($customFieldToEmpty && $response && $response->getStatusCode() === 200) {
                        $this->updateCustomField($entity, '', $context);
                    }
                }
            }
        } catch (Throwable $e) {
            $this->logger->addRecord(Logger::ERROR, $e->getMessage());
        }
    }

    /**
     * @param string $parentId
     * @param Context $context
     * @return array
     */
    public function getChildrenIds(string $parentId, Context $context): array
    {
        return [];
    }

    /**
     * @param Entity $entity
     * @param string $type
     * @param Entity|null $parentEntity
     * @return string
     */
    public function getEntityUrl(Entity $entity, string $type, Entity $parentEntity = null): string
    {
        $entityUrl = '';
        $baseUrl = $this->getEntityBaseUrl($entity, $parentEntity);
        if (!empty($baseUrl)) {
            $baseUrl = rtrim($baseUrl, '/');
            $entityUrl =  $baseUrl . '/' . $type . '/' . $entity->getId();
            if (method_exists($entity, 'getSeoUrls')
                && !empty($entity->getSeoUrls())
                && $entity->getSeoUrls()->first() instanceof SeoUrlEntity
                && !empty($entity->getSeoUrls()->first()->getSeoPathInfo())
            ) {
                $entityUrl = $baseUrl . '/' . $entity->getSeoUrls()->first()->getSeoPathInfo();
            }
        }

        return $entityUrl;
    }

    /**
     * @param Entity $entity
     * @return bool
     */
    public function isCustomFieldEmpty(Entity $entity): bool
    {
        if (method_exists($entity, 'getCustomFields')
            && empty($entity->getCustomFields()[NewsletterSendinblue::USER_CONNECTION_ID_CUSTOM_FIELD])
            && empty($entity->getTranslated()['customFields'][NewsletterSendinblue::USER_CONNECTION_ID_CUSTOM_FIELD])
        ) {
            return true;
        }

        return false;
    }

    /**
     * @param Entity $entity
     * @param Entity|null $parentEntity
     * @return string|null
     */
    protected function getEntityBaseUrl(Entity $entity, Entity $parentEntity = null): ?string
    {
        return $_SERVER['APP_URL'] ?? $_ENV['APP_URL'] ?? null;
    }

    /**
     * @param string $id
     * @param Context $context
     * @return Entity|null
     */
    abstract public function getEntity(string $id, Context $context): ?Entity;

    /**
     * @param Entity|null $entity
     * @return bool
     */
    abstract protected function isEntityValid(?Entity $entity): bool;

    /**
     * @param Entity $entity
     * @param Context|null $context
     * @param bool $delete
     * @return array
     */
    abstract protected function getGeneratedData(Entity $entity, Context $context = null, bool $delete = false): array;

    /**
     * @param Entity $entity
     * @param string $connectionId
     * @param Context $context
     * @return void
     */
    abstract protected function updateCustomField(Entity $entity, string $connectionId, Context $context): void;

    /**
     * @param array $data
     * @param string $userConnectionId
     * @param string $action
     * @param Context $context
     * @return ResponseInterface|null
     */
    abstract protected function entitySync(array $data, string $userConnectionId, string $action, Context $context): ?ResponseInterface;
}
