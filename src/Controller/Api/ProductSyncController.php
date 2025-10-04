<?php declare(strict_types=1);

namespace NewsletterSendinblue\Controller\Api;

use Exception;
use Monolog\Logger;
use NewsletterSendinblue\Service\BaseSyncService;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaType\MediaType;
use Shopware\Core\Content\Product\Aggregate\ProductMedia\ProductMediaEntity;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;

#[Route(defaults: ['_routeScope' => ['api']])]
class ProductSyncController extends AbstractController
{
    private const DEFAULT_LIMIT = 25;

    /** @var EntityRepository */
    private $productRepository;

    /** @var BaseSyncService */
    private $productSyncService;

    /** @var Logger */
    private $logger;

    public function __construct(
        EntityRepository $productRepository,
        BaseSyncService  $productSyncService,
        Logger           $logger
    )
    {
        $this->productRepository = $productRepository;
        $this->productSyncService = $productSyncService;
        $this->logger = $logger;
    }


    #[Route(
        path: '/api/v{version}/sendinblue/products/sync/count',
        name: 'api.v.action.sendinblue.getProducts.sync.count',
        methods: ['GET']
    )]
    #[Route(
        path: '/api/sendinblue/products/sync/count',
        name: 'api.action.sendinblue.getProducts.sync.count',
        methods: ['GET']
    )]
    public function getProductsCount(Request $request, Context $context): JsonResponse
    {
        $response = [];

        try {

            $products = $this->getProducts($context);
            $inactiveParents = $this->getInactiveParents($context);
            $inactiveVariants = [];
            if (!empty($inactiveParents)) {
                $inactiveVariants = $this->getInactiveVariants($inactiveParents, $context);
            }
            $filteredProductIds = empty($inactiveVariants) ? $products : array_diff($products, $inactiveVariants);

            $response['success'] = true;
            $response['count'] = count($filteredProductIds);

        } catch (Exception $e) {
            $this->logger->addRecord(Logger::ERROR, $e->getMessage());
            $response['success'] = false;
            $response['error'] = $e->getMessage();
        }



        return new JsonResponse($response);
    }


    #[Route(
        path: '/api/v{version}/sendinblue/products/sync',
        name: 'api.v.action.sendinblue.getProducts.sync',
        methods: ['GET']
    )]
    #[Route(
        path: '/api/sendinblue/products/sync',
        name: 'api.action.sendinblue.getProducts.sync',
        methods: ['GET']
    )]
    public function getProductsAction(Request $request, Context $context): JsonResponse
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

            $products = $this->productRepository->search($criteria, $context);
            $parentProducts = $this->getParentProducts($products->getElements(), $context);

            $data = [];
            /** @var ProductEntity $product */
            foreach ($products as $product) {
                $parentProduct = $parentProducts[$product->getParentId()] ?? null;
                $createdAt = $product->getCreatedAt() ? $product->getCreatedAt()->format('Y-m-d\TH:i:sO') : '';
                $updatedAt = $product->getUpdatedAt() ? $product->getUpdatedAt()->format('Y-m-d\TH:i:sO') : $createdAt;

                if ($this->emptyVisibilities($product, $parentProduct)) {
                    continue;
                }

                $data[] = [
                    'id' => $product->getId(),
                    'parent_id' => strval($product->getParentId()),
                    'name' => $this->getProductName($product, $parentProduct),
                    'url' => $this->productSyncService->getEntityUrl($product, 'detail', $parentProduct),
                    'image_url' => $this->getProductCoverUrl($product, $parentProduct),
                    'price' => $this->getProductPrice($product, $parentProduct),
                    'sku' => $product->getProductNumber(),
                    'categories' => $this->getAssignedCategories($product, $parentProduct),
                    'created_at' => $createdAt,
                    'updated_at' => $updatedAt,
                ];
            }

            $response['success'] = true;
            $response['data'] = $data;

        } catch (Exception $e) {
            $this->logger->addRecord(Logger::ERROR, $e->getMessage());
            $response['success'] = false;
            $response['error'] = $e->getMessage();
        }

        return new JsonResponse($response);
    }

    /**
     * @param array $products
     * @param Context $context
     * @return array
     */
    private function getParentProducts(array $products, Context $context): array
    {
        $parentIds = [];
        foreach ($products as $product) {
            if (!empty($product->getParentId())) {
                $parentIds[] = $product->getParentId();
            }
        }

        if (empty($parentIds)) {
            return [];
        }

        $criteria = new Criteria(array_unique($parentIds));
        $criteria = $this->generalCriteria($criteria);

        return $this->productRepository->search($criteria, $context)->getElements();
    }

    /**
     * @param ProductEntity $product
     * @param ProductEntity|null $parentProduct
     * @return string
     */
    private function getProductCoverUrl(ProductEntity $product, ?ProductEntity $parentProduct): string
    {
        if ($product->getCover() instanceof ProductMediaEntity
            && $product->getCover()->getMedia() instanceof MediaEntity
            && $product->getCover()->getMedia()->getMediaType() instanceof MediaType
            && $product->getCover()->getMedia()->getMediaType()->getName() === 'IMAGE'
        ) {
            return str_replace(' ', '%20', $product->getCover()->getMedia()->getUrl());
        }

        if ($parentProduct instanceof ProductEntity
            && $parentProduct->getCover() instanceof ProductMediaEntity
            && $parentProduct->getCover()->getMedia() instanceof MediaEntity
            && $parentProduct->getCover()->getMedia()->getMediaType() instanceof MediaType
            && $parentProduct->getCover()->getMedia()->getMediaType()->getName() === 'IMAGE'
        ) {
            return str_replace(' ', '%20', $parentProduct->getCover()->getMedia()->getUrl());
        }

        return '';
    }

    /**
     * @param ProductEntity $product
     * @param ProductEntity|null $parentProduct
     * @return array
     */
    private function getAssignedCategories(ProductEntity $product, ?ProductEntity $parentProduct): array
    {
        if ($product->getCategories() instanceof CategoryCollection
            && $product->getCategories()->count() > 0
        ) {
            $categories = $product->getCategories()->fmap(
                fn(CategoryEntity $category) => $category->getId()
            );
            return array_values($categories);
        }

        if ($parentProduct instanceof ProductEntity
            && $parentProduct->getCategories() instanceof CategoryCollection
        ) {
            $categories = $parentProduct->getCategories()->fmap(
                fn(CategoryEntity $category) => $category->getId()
            );
            return array_values($categories);
        }

        return [];
    }

    /**
     * @param ProductEntity $product
     * @param ProductEntity|null $parentProduct
     * @return string
     */
    private function getProductName(ProductEntity $product, ?ProductEntity $parentProduct): string
    {
        if (!empty($product->getName())) {
            return strval($product->getName());
        }

        if ($parentProduct instanceof ProductEntity) {
            return strval($parentProduct->getName());
        }

        return '';
    }

    /**
     * @param ProductEntity $product
     * @param ProductEntity|null $parentProduct
     * @return string
     */
    private function getProductPrice(ProductEntity $product, ?ProductEntity $parentProduct): string
    {
        if ($product->getPrice() && $product->getPrice()->first()) {
            return strval($product->getPrice()->first()->getGross());
        }

        if ($parentProduct instanceof ProductEntity
            && $parentProduct->getPrice()
            && $parentProduct->getPrice()->first()
        ) {
            return strval($parentProduct->getPrice()->first()->getGross());
        }

        return '';
    }

    /**
     * @param ProductEntity $product
     * @param ProductEntity|null $parentProduct
     * @return bool
     */
    private function emptyVisibilities(ProductEntity $product, ?ProductEntity $parentProduct = null): bool
    {
        if (empty($product->getParentId())
            && $product->getVisibilities()->count() === 0
        ) {
            return true;
        }

        if (!empty($product->getParentId())
            && $product->getVisibilities()->count() === 0
        ) {
            if (!$parentProduct || $parentProduct->getVisibilities()->count() === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param Criteria $criteria
     * @return Criteria
     */
    private function generalCriteria(Criteria $criteria): Criteria
    {
        $criteria->addAssociations([
            'categories',
            'cover',
            'seoUrls',
            'visibilities.salesChannel.domains',
            'children.categories',
            'children.cover',
            'children.seoUrls',
            'children.visibilities.salesChannel.domains'
        ]);

        $criteria = $this->visibilityFilter($criteria);

        $criteria->addFilter(
            new MultiFilter(
                MultiFilter::CONNECTION_OR,
                [
                    new EqualsFilter('active', 1),
                    new MultiFilter(
                        MultiFilter::CONNECTION_AND,
                        [
                            new EqualsFilter('active', null),
                            new EqualsFilter('parent.active', 1)
                        ]
                    )
                ]
            )
        );

        return $criteria;
    }

    /**
     * @param Context $context
     * @return array
     */
    private function getProducts(Context $context): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
            new EqualsFilter('active', 1),
            new EqualsFilter('active', null)
        ]));

        $criteria = $this->visibilityFilter($criteria);

        return $this->productRepository->searchIds($criteria, $context)->getIds();
    }

    /**
     * @param Context $context
     * @return array
     */
    private function getInactiveParents(Context $context): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('active', 0));
        $criteria->addFilter(new EqualsFilter('parentId', null));
        $criteria->addFilter(new RangeFilter('childCount', [RangeFilter::GT => 0]));

        return $this->productRepository->searchIds($criteria, $context)->getIds();
    }

    /**
     * @param array $inactiveParents
     * @param Context $context
     * @return array
     */
    private function getInactiveVariants(array $inactiveParents, Context $context): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('active', null));
        $criteria->addFilter(new EqualsAnyFilter('parentId', $inactiveParents));

        return $this->productRepository->searchIds($criteria, $context)->getIds();
    }

    /**
     * @param Criteria $criteria
     * @return Criteria
     */
    private function visibilityFilter(Criteria $criteria): Criteria
    {
        $criteria->addFilter(
            new MultiFilter(
                MultiFilter::CONNECTION_OR,
                [
                    new RangeFilter(
                        'visibilities.visibility',
                        [RangeFilter::GTE => ProductVisibilityDefinition::VISIBILITY_ALL]
                    ),
                    new RangeFilter(
                        'parent.visibilities.visibility',
                        [RangeFilter::GTE => ProductVisibilityDefinition::VISIBILITY_ALL]
                    )
                ]
            )
        );

        return $criteria;
    }
}
