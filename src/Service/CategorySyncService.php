<?php declare(strict_types=1);

namespace NewsletterSendinblue\Service;

use Monolog\Logger;
use NewsletterSendinblue\NewsletterSendinblue;
use Psr\Http\Message\ResponseInterface;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Throwable;

class CategorySyncService extends BaseSyncService
{
    const CATEGORY_CREATED = 'collection_created';
    const CATEGORY_UPDATED = 'collection_updated';
    const CATEGORY_DELETED = 'collection_deleted';

    /** @var EntityRepository */
    private $categoryRepository;

    /**
     * @param EntityRepository $categoryRepository
     */
    public function __construct(
        EntityRepository $categoryRepository
    )
    {
        $this->categoryRepository = $categoryRepository;
    }

    /**
     * @param string $parentId
     * @param Context $context
     * @return array
     */
    public function getChildrenIds(string $parentId, Context $context): array
    {
        try {
            $criteria = new Criteria();
            $criteria->addFilter(new ContainsFilter('path', '|' . $parentId . '|'));

            return $this->categoryRepository->searchIds($criteria, $context)->getIds();
        } catch (Throwable $e) {
            $this->logger->addRecord(Logger::ERROR, $e->getMessage());
        }

        return [];
    }

    /**
     * @param array $data
     * @param string $userConnectionId
     * @param string $action
     * @param Context $context
     * @return ResponseInterface|null
     */
    protected function entitySync(array $data, string $userConnectionId, string $action, Context $context): ?ResponseInterface
    {
        switch ($action) {
            case self::CREATE:
                $action = self::CATEGORY_CREATED;
                break;
            case self::DELETE:
                $action = self::CATEGORY_DELETED;
                break;
            default:
                $action = self::CATEGORY_UPDATED;
        }

        return $this->apiClient->categorySync(
            $data,
            $userConnectionId,
            $action,
            $context
        );
    }

    /**
     * @param string $id
     * @param Context $context
     * @return Entity|null
     */
    public function getEntity(string $id, Context $context): ?Entity
    {
        try {
            if (isset($this->deleteEntities[$id])
                && $this->deleteEntities[$id] instanceof CategoryEntity
            ) {
                return $this->deleteEntities[$id];
            }

            $criteria = new Criteria([$id]);
            $criteria->addAssociations(['seoUrls']);

            return $this->categoryRepository->search($criteria, $context)->first();
        } catch (Throwable $e) {
            $this->logger->addRecord(Logger::ERROR, $e->getMessage());
        }

        return null;
    }

    /**
     * @param Entity $entity
     * @param Context|null $context
     * @param bool $delete
     * @return array
     */
    protected function getGeneratedData(Entity $entity, Context $context = null, bool $delete = false): array
    {
        if (!$entity instanceof CategoryEntity) {
            return [];
        }

        return [
            'id' => $entity->getId(),
            'name' => $entity->getName(),
            'url' => $this->getEntityUrl($entity, 'navigation'),
        ];
    }

    /**
     * @param Entity $entity
     * @param string $connectionId
     * @param Context $context
     * @return void
     */
    protected function updateCustomField(Entity $entity, string $connectionId, Context $context): void
    {
        $this->categoryRepository->upsert([
            [
                'id' => $entity->getId(),
                'customFields' => [
                    NewsletterSendinblue::USER_CONNECTION_ID_CUSTOM_FIELD => $connectionId
                ]
            ]
        ], $context);
    }

    /**
     * @param Entity|null $entity
     * @return bool
     */
    protected function isEntityValid(?Entity $entity): bool
    {
        if (!$entity instanceof CategoryEntity) {
            return false;
        }

        if (!$entity->getActive()) {
            return false;
        }

        return true;
    }
}
