<?php declare(strict_types=1);

namespace NewsletterSendinblue\Controller\Api;

use Exception;
use Monolog\Logger;
use NewsletterSendinblue\Service\BaseSyncService;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;

#[Route(defaults: ['_routeScope' => ['api']])]
class CategorySyncController extends AbstractController
{
    private const DEFAULT_LIMIT = 25;

    /** @var EntityRepository */
    private $categoryRepository;

    /** @var BaseSyncService */
    private $categorySyncService;

    /** @var Logger */
    private $logger;

    public function __construct(
        EntityRepository $categoryRepository,
        BaseSyncService  $categorySyncService,
        Logger           $logger
    )
    {
        $this->categoryRepository = $categoryRepository;
        $this->categorySyncService = $categorySyncService;
        $this->logger = $logger;
    }


    #[Route(
        path: '/api/v{version}/sendinblue/categories/sync/count',
        name: 'api.v.action.sendinblue.getCategories.sync.count',
        methods: ['GET']
    )]
    #[Route(
        path: '/api/sendinblue/categories/sync/count',
        name: 'api.action.sendinblue.getCategories.sync.count',
        methods: ['GET']
    )]
    public function getCategoriesCount(Request $request, Context $context): JsonResponse
    {
        $response = [];

        try {

            $criteria = new Criteria();
            $criteria->addFilter(new EqualsFilter('active', 1));

            $response['success'] = true;
            $response['count'] = $this->categoryRepository->searchIds($criteria, $context)->getTotal();

        } catch (Exception $e) {
            $this->logger->addRecord(Logger::ERROR, $e->getMessage());
            $response['success'] = false;
            $response['error'] = $e->getMessage();
        }

        return new JsonResponse($response);
    }


    #[Route(
        path: '/api/v{version}/sendinblue/categories/sync',
        name: 'api.v.action.sendinblue.getCategories.sync',
        methods: ['GET']
    )]
    #[Route(
        path: '/api/sendinblue/categories/sync',
        name: 'api.action.sendinblue.getCategories.sync',
        methods: ['GET']
    )]
    public function getCategoriesAction(Request $request, Context $context): JsonResponse
    {
        $response = [];
        $offset = $request->get('offset', false);
        $limit = $request->get('limit', self::DEFAULT_LIMIT);

        try {

            $criteria = new Criteria();
            $criteria->addAssociations(['seoUrls']);
            $criteria->addFilter(new EqualsFilter('active', 1));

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

            $categories = $this->categoryRepository->search($criteria, $context);

            $data = [];
            /** @var CategoryEntity $category */
            foreach ($categories as $category) {
                $createdAt = $category->getCreatedAt() ? $category->getCreatedAt()->format('Y-m-d\TH:i:sO') : '';
                $updatedAt = $category->getUpdatedAt() ? $category->getUpdatedAt()->format('Y-m-d\TH:i:sO') : $createdAt;
                $data[] = [
                    'id' => $category->getId(),
                    'name' => $category->getName(),
                    'slug' => strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $category->getName()))),
                    'url' => $this->categorySyncService->getEntityUrl($category, 'navigation'),
                    'parentId' => strval($category->getParentId()),
                    'description' => strval($category->getDescription()),
                    'createdAt' => $createdAt,
                    'updatedAt' => $updatedAt,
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
}
