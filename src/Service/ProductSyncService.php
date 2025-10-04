<?php declare(strict_types=1);

namespace NewsletterSendinblue\Service;

use Monolog\Logger;
use NewsletterSendinblue\NewsletterSendinblue;
use Psr\Http\Message\ResponseInterface;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaType\MediaType;
use Shopware\Core\Content\Product\Aggregate\ProductMedia\ProductMediaEntity;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Throwable;

class ProductSyncService extends BaseSyncService
{
    const PRODUCT_CREATED = 'product_created';
    const PRODUCT_UPDATED = 'product_updated';
    const PRODUCT_DELETED = 'product_deleted';
    const URL_HTTPS       = 'https://';
    const URL_HTTP        = 'http://';

    /** @var EntityRepository */
    private $productRepository;

    /**
     * @param EntityRepository $productRepository
     */
    public function __construct(
        EntityRepository $productRepository
    )
    {
        $this->productRepository = $productRepository;
    }

    public function getChildrenIds(string $parentId, Context $context): array
    {
        try {
            $criteria = new Criteria();
            $criteria->addFilter(new EqualsFilter('parentId', $parentId));

            return $this->productRepository->searchIds($criteria, $context)->getIds();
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
                $action = self::PRODUCT_CREATED;
                break;
            case self::DELETE:
                $action = self::PRODUCT_DELETED;
                break;
            default:
                $action = self::PRODUCT_UPDATED;
        }

        return $this->apiClient->productSync(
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
                && $this->deleteEntities[$id] instanceof ProductEntity
            ) {
                return $this->deleteEntities[$id];
            }

            $criteria = new Criteria([$id]);
            $criteria->addAssociations([
                'categories',
                'visibilities.salesChannel.domains',
                'cover',
                'seoUrls',
                'children.categories',
                'children.visibilities.salesChannel.domains',
                'children.cover',
                'children.seoUrls'
            ]);

            return $this->productRepository->search($criteria, $context)->first();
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
        if (!$entity instanceof ProductEntity) {
            return [];
        }

        $parentEntity = null;
        if (!empty($entity->getParentId()) && $context instanceof Context) {
            $parentEntity = $this->getEntity($entity->getParentId(), $context);
            if (!$parentEntity instanceof ProductEntity) {
                return [];
            }

            if (!$delete) {
                if (empty($entity->getCustomFields()[NewsletterSendinblue::USER_CONNECTION_ID_CUSTOM_FIELD])
                    && empty($entity->getTranslated()['customFields'][NewsletterSendinblue::USER_CONNECTION_ID_CUSTOM_FIELD])
                    && empty($parentEntity->getCustomFields()[NewsletterSendinblue::USER_CONNECTION_ID_CUSTOM_FIELD])
                    && empty($parentEntity->getTranslated()['customFields'][NewsletterSendinblue::USER_CONNECTION_ID_CUSTOM_FIELD])
                ) {
                    return [];
                }

                if (is_null($entity->getActive()) && !$parentEntity->getActive()) {
                    return [];
                }
            }

            if ($delete
                && empty($entity->getCustomFields()[NewsletterSendinblue::USER_CONNECTION_ID_CUSTOM_FIELD])
                && empty($entity->getTranslated()['customFields'][NewsletterSendinblue::USER_CONNECTION_ID_CUSTOM_FIELD])
            ) {
                return [];
            }
        }

        $price = ($entity->getPrice() && $entity->getPrice()->first())
            ? $entity->getPrice()->first()->getGross()
            : '';
        $name = $entity->getName();
        $imageUrl = $this->getProductImageUrl($entity);
        $categories = $this->getProductCategories($entity);
        if ($parentEntity) {
            if (empty($price)) {
                $price = ($parentEntity->getPrice() && $parentEntity->getPrice()->first())
                    ? $parentEntity->getPrice()->first()->getGross()
                    : '';
            }
            if (empty($name)) {
                $name = $parentEntity->getName();
            }
            if (empty($imageUrl)) {
                $imageUrl = $this->getProductImageUrl($parentEntity);
            }
            if (empty($categories)) {
                $categories = $this->getProductCategories($parentEntity);
            }
        }

        $createdAt = $entity->getCreatedAt() ? $entity->getCreatedAt()->format('Y-m-d\TH:i:sO') : '';
        $updatedAt = $entity->getUpdatedAt() ? $entity->getUpdatedAt()->format('Y-m-d\TH:i:sO') : $createdAt;

        return [
            'id' => $entity->getId(),
            'parent_id' => strval($entity->getParentId()),
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
            'name' => $name,
            'image_url' => $imageUrl,
            'url' => $this->getEntityUrl($entity, 'detail', $parentEntity),
            'price' => strval($price),
            'sku' => $entity->getProductNumber(),
            'categories' => $categories,
        ];
    }

    /**
     * @param Entity $entity
     * @param Entity|null $parentEntity
     * @return string|null
     */
    protected function getEntityBaseUrl(Entity $entity, Entity $parentEntity = null): ?string
    {
        /** @var ProductVisibilityCollection $entityVisibilities */
        $entityVisibilities = $entity->getVisibilities();
        if (!$entityVisibilities instanceof ProductVisibilityCollection
            || $entityVisibilities->count() === 0
        ) {
            if ($parentEntity instanceof Entity) {
                $parentVisibilities = $parentEntity->getVisibilities();
                if ($parentVisibilities instanceof ProductVisibilityCollection
                    && $parentVisibilities->count() > 0
                ) {
                    $entityVisibilities = $parentVisibilities;
                }
            } else {
                return parent::getEntityBaseUrl($entity);
            }
        }

        $productUrl = '';
        foreach ($entityVisibilities as $visibility) {
            if (!$visibility->getSalesChannel() instanceof SalesChannelEntity
                || !$visibility->getSalesChannel()->getDomains() instanceof SalesChannelDomainCollection
                || $visibility->getSalesChannel()->getDomains()->count() === 0
            ) {
                continue;
            }

            $productUrl = $this->getDomainUrl($visibility->getSalesChannel()->getDomains());

            if (!empty($productUrl)) {
                break;
            }
        }

        if (empty($productUrl)) {
            return parent::getEntityBaseUrl($entity);
        }

        return $productUrl;
    }

    /**
     * @param Entity $entity
     * @param string $connectionId
     * @param Context $context
     * @return void
     */
    protected function updateCustomField(Entity $entity, string $connectionId, Context $context): void
    {
        $this->productRepository->upsert([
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
        if (!$entity instanceof ProductEntity) {
            return false;
        }

        // need to check it like this because variants will have null or false
        if ($entity->getActive() === false) {
            return false;
        }

        if (empty($entity->getParentId())) {
            if (!$entity->getVisibilities() instanceof ProductVisibilityCollection
                || $entity->getVisibilities()->count() === 0
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param ProductEntity $product
     * @return string
     */
    private function getProductImageUrl(ProductEntity $product): string
    {
        $imageUrl = '';
        if ($product->getCover() instanceof ProductMediaEntity
            && $product->getCover()->getMedia() instanceof MediaEntity
            && $product->getCover()->getMedia()->getMediaType() instanceof MediaType
            && $product->getCover()->getMedia()->getMediaType()->getName() === 'IMAGE'
        ) {
            $imageUrl = str_replace(' ', '%20', $product->getCover()->getMedia()->getUrl());
        }

        return $imageUrl;
    }

    /**
     * @param ProductEntity $product
     * @return array
     */
    private function getProductCategories(ProductEntity $product): array
    {
        $categories = [];
        if ($product->getCategories() instanceof CategoryCollection) {
            $categories = $product->getCategories()->fmap(
                fn(CategoryEntity $category) => $category->getId()
            );
            $categories = array_values($categories);
        }

        return $categories;
    }

    /**
     * @param SalesChannelDomainCollection $domains
     * @return string
     */
    private function getDomainUrl(SalesChannelDomainCollection $domains): string
    {
        $productUrl = '';

        foreach ($domains as $domain) {
            if (preg_match('#^'. self::URL_HTTPS .'#i', $domain->getUrl()) === 1) {
                $productUrl = $domain->getUrl();
                break;
            }
        }

        if (empty($productUrl)) {
            foreach ($domains as $domain) {
                if (preg_match('#^' . self::URL_HTTP . '#i', $domain->getUrl()) === 1) {
                    $productUrl = $domain->getUrl();
                    break;
                }
            }
        }

        return $productUrl;
    }
}
