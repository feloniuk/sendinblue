<?php

namespace NewsletterSendinblue\Controller\Api;

use NewsletterSendinblue\Service\ConfigService;
use NewsletterSendinblue\Service\VersionProvider;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\System\SystemConfig\SystemConfigEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;

#[Route(defaults: ['_routeScope' => ['api']])]
class PluginController extends AbstractController
{
    /**
     * @var VersionProvider
     */
    private $versionProvider;

    /**
     * @var EntityRepository
     */
    private $systemConfigRepository;

    public function __construct(
        VersionProvider  $versionProvider,
        EntityRepository $systemConfigRepository
    )
    {
        $this->versionProvider = $versionProvider;
        $this->systemConfigRepository = $systemConfigRepository;
    }

    #[Route(
        path: '/api/v{version}/sendinblue/test',
        name: 'api.v.action.sendinblue.testConnection',
        methods: ['GET']
    )]
    #[Route(
        path: '/api/sendinblue/test',
        name: 'api.action.sendinblue.testConnection',
        methods: ['GET']
    )]
    public function testConnectionAction(Context $context): JsonResponse
    {
        return new JsonResponse([
            "success" => true,
            "plugin_version" => $this->versionProvider->getPluginVersion($context),
            "shop_version" => $this->versionProvider->getShopwareVersion()
        ]);
    }

    #[Route(
        path: '/api/v{version}/sendinblue/info',
        name: 'api.v.action.sendinblue.getPluginInfo',
        methods: ['GET']
    )]
    #[Route(
        path: '/api/sendinblue/info',
        name: 'api.action.sendinblue.getPluginInfo',
        methods: ['GET']
    )]
    public function getPluginInfoAction(Context $context): JsonResponse
    {
        $response = [];
        try {
            $response['success'] = true;
            $response['version'] = $this->versionProvider->getPluginVersion($context);
            $response['shop_version'] = $this->versionProvider->getShopwareVersion();
        } catch (\Exception $exception) {
            $response['success'] = false;
            $response['version'] = $exception->getMessage();
        }

        return new JsonResponse($response);
    }

    #[Route(
        path: '/api/v{version}/sendinblue/plugin/settings',
        name: 'api.v.action.sendinblue.getPluginSettings',
        methods: ['GET']
    )]
    #[Route(
        path: '/api/sendinblue/plugin/settings',
        name: 'api.action.sendinblue.getPluginSettings',
        methods: ['GET']
    )]
    public function getPluginSettingsAction(Request $request, Context $context): JsonResponse
    {
        $response = [];
        try {
            $userConnectionId = $request->get('userConnectionId');
            if (empty($userConnectionId)) {
                return new JsonResponse([
                    "success" => false,
                    "error" => 'No userConnectionId!'
                ]);
            }

            $salesChannelId = $this->getSalesChannelId($context, $userConnectionId);

            $criteria = new Criteria();
            $criteria->addFilter(new PrefixFilter(
                'configurationKey', ConfigService::CONFIG_PREFIX)
            );
            $criteria->addFilter(new EqualsFilter('salesChannelId', $salesChannelId));
            $settings = $this->systemConfigRepository->search($criteria, $context);
            $data = [];
            /** @var SystemConfigEntity $setting */
            foreach ($settings as $setting) {
                $key = preg_replace(
                    '/^' . ConfigService::CONFIG_PREFIX . '/',
                    '',
                    $setting->getConfigurationKey()
                );
                $data[$key] = $setting->getConfigurationValue();
            }

            $response['success'] = true;
            $response['settings'] = $data;
        } catch (\Exception $exception) {
            $response['success'] = false;
            $response['error'] = $exception->getMessage();
        }

        return new JsonResponse($response);
    }

    /**
     * @param Context $context
     * @param string $userConnectionId
     * @return string|null
     * @throws \Exception
     */
    private function getSalesChannelId(Context $context, string $userConnectionId): ?string
    {
        $criteria = new Criteria();
        $criteria->addFilter(
            new MultiFilter(MultiFilter::CONNECTION_AND,
                [
                    new EqualsFilter('configurationKey', ConfigService::CONFIG_PREFIX . ConfigService::CONFIG_USER_CONNECTION_ID),
                    new EqualsFilter('configurationValue', $userConnectionId)
                ]
            )
        );
        $systemConfigEntity = $this->systemConfigRepository->search($criteria, $context)->last();
        if (empty($systemConfigEntity)) {
            throw new \Exception('UserConnectionId is incorrect.');
        }

        return $systemConfigEntity->getSalesChannelId();
    }
}
