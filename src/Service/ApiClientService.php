<?php

namespace NewsletterSendinblue\Service;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Monolog\Logger;
use Shopware\Core\Framework\Context;
use Psr\Http\Message\ResponseInterface;

class ApiClientService
{
    public  const SIB_BASE_URL = 'https://plugin.brevo.com';

    private const USER_AGENT = 'sendinblue_plugins/shopware6';

    private const SIB_INTEGRATIONS_PLUGIN_UPDATE_URI = '/integrations/api/events/%s/plugin_updated';

    private const SIB_TRACK_EVENT_URI = 'https://in-automate.brevo.com/api/v2/trackEvent';

    private const SIB_INTEGRATIONS_CONTACT_CREATED_URI = '/integrations/api/events/%s/contact_created';

    private const SIB_INTEGRATIONS_CONTACT_UPDATED_URI = '/integrations/api/events/%s/contact_updated';

    private const SIB_INTEGRATIONS_CONTACT_DELETED_URI = '/integrations/api/events/%s/contact_deleted';

    private const SIB_INTEGRATIONS_ORDER_CREATED_URI = '/integrations/api/events/%s/order_created';

    private const SIB_INTEGRATIONS_DISABLE_SMTP_URI = '/integrations/api/events/%s/disable_smtp';

    private const SIB_INTEGRATIONS_PRODUCT_SYNC_URI = '/integrations/api/events/%s/products_sync?action=%s';

    private const SIB_INTEGRATIONS_CATEGORY_SYNC_URI = '/integrations/api/events/%s/collection_sync?action=%s';

    private const SIB_INTEGRATIONS_ORDER_SYNC_URI = '/integrations/api/events/%s/order_tracking?action=%s';

    /**
     * @var ClientInterface
     */
    private $httpClient;

    /**
     * @var ConfigService
     */
    private $configService;

    /**
     * @var Logger
     */
    private $logger;

    /**
     * @var VersionProvider
     */
    private $versionProvider;

    /**
     * ApiClientService constructor.
     *
     * @param ConfigService $configService
     * @param Logger $logger
     */
    public function __construct(ConfigService $configService, Logger $logger, VersionProvider $versionProvider)
    {
        $this->configService = $configService;
        $this->logger = $logger;
        $this->versionProvider = $versionProvider;
    }

    /**
     * @return Logger
     */
    public function getLogger(): Logger
    {
        return $this->logger;
    }

    /**
     * @param string|null $salesChannelId
     */
    public function setSalesChannelId(?string $salesChannelId = null)
    {
        $this->configService->setSalesChannelId($salesChannelId);
    }

    /**
     * @return ClientInterface
     */
    private function getHttpClient(): ClientInterface
    {
        if ($this->httpClient == null) {
            $this->httpClient = new Client();
        }

        return $this->httpClient;
    }

    /**
     * @param array $data
     * @param string $userConnectionId
     * @param Context $context
     * @return void
     */
    public function pluginUpdated(array $data, string $userConnectionId, Context $context): void
    {
        $url = rtrim($this->configService->getSendinblueBaseUrl(), '/');
        $url .= sprintf(self::SIB_INTEGRATIONS_PLUGIN_UPDATE_URI, $userConnectionId);
        $this->sendRequest('POST', $url, $context, $data);
    }

    /**
     * @param array $contact
     * @param Context $context
     */
    public function createContact(array $contact, Context $context): void
    {
        $this->sendRequest(
            'POST',
            $this->getConnectionUri(self::SIB_INTEGRATIONS_CONTACT_CREATED_URI),
            $context,
            $contact
        );
    }

    /**
     * @param array $contact
     * @param Context $context
     */
    public function updateContact(array $contact, Context $context): void
    {
        $this->sendRequest(
            'POST',
            $this->getConnectionUri(self::SIB_INTEGRATIONS_CONTACT_UPDATED_URI),
            $context,
            $contact
        );
    }

    /**
     * @param array $contact
     * @param Context $context
     */
    public function deleteContact(array $contact, Context $context): void
    {
        $this->sendRequest(
            'POST',
            $this->getConnectionUri(self::SIB_INTEGRATIONS_CONTACT_DELETED_URI),
            $context,
            $contact
        );
    }

    /**
     * @param array $data
     * @param Context $context
     * @return void
     */
    public function disableSmtp(array $data, Context $context): void
    {
        $this->sendRequest(
            'POST',
            $this->getConnectionUri(self::SIB_INTEGRATIONS_DISABLE_SMTP_URI),
            $context,
            $data
        );
    }

    /**
     * @param array $contact
     * @param Context $context
     * @return void
     */
    public function createOrder(array $contact, Context $context): void
    {
        $this->sendRequest(
            'POST',
            $this->getConnectionUri(self::SIB_INTEGRATIONS_ORDER_CREATED_URI),
            $context,
            $contact
        );
    }

    /**
     * @param string $eventName
     * @param array $eventData
     * @param Context $context
     */
    public function trackEvent(string $eventName, array $eventData, Context $context): void
    {
        $this->sendRequest(
            'POST',
            self::SIB_TRACK_EVENT_URI,
            $context,
            $eventData + ['event' => $eventName],
            ['ma-key' => $this->configService->getMAKey(),
            'api-key' => $this->configService->getMAKey()]
        );
    }

    /**
     * @param array $data
     * @param string $userConnectionId
     * @param string $action
     * @param Context $context
     * @return ResponseInterface|null
     */
    public function productSync(array $data, string $userConnectionId, string $action, Context $context): ?ResponseInterface
    {
        return $this->sendRequest(
            'POST',
            $this->getSyncUri(self::SIB_INTEGRATIONS_PRODUCT_SYNC_URI, $userConnectionId, $action),
            $context,
            $data
        );
    }

    /**
     * @param array $data
     * @param string $userConnectionId
     * @param string $action
     * @param Context $context
     * @return ResponseInterface|null
     */
    public function categorySync(array $data, string $userConnectionId, string $action, Context $context): ?ResponseInterface
    {
        return $this->sendRequest(
            'POST',
            $this->getSyncUri(self::SIB_INTEGRATIONS_CATEGORY_SYNC_URI, $userConnectionId, $action),
            $context,
            $data
        );
    }

    /**
     * @param array $data
     * @param string $userConnectionId
     * @param string $action
     * @param Context $context
     * @return ResponseInterface|null
     */
    public function orderSync(array $data, string $userConnectionId, string $action, Context $context): ?ResponseInterface
    {
        return $this->sendRequest(
            'POST',
            $this->getSyncUri(self::SIB_INTEGRATIONS_ORDER_SYNC_URI, $userConnectionId, $action),
            $context,
            $data
        );
    }

    /**
     * @param string $method
     * @param string $url
     * @param Context $context
     * @param array $data
     * @param array $headers
     * @return ResponseInterface|null
     */
    private function sendRequest(string $method, string $url, Context $context, array $data = [], array $headers = []): ?ResponseInterface
    {
        $headers['User-Agent'] = self::USER_AGENT;
        $headers['x-sib-shop-version'] = $this->versionProvider->getFormattedShopwareVersion();
        $headers['x-sib-plugin-version'] = $this->versionProvider->getPluginVersion($context);

        try {
            return $this->getHttpClient()->request(
                $method,
                $url,
                [
                    RequestOptions::HEADERS => $headers,
                    RequestOptions::JSON => $data
                ]
            );
        } catch (GuzzleException $e) {
            $this->logger->addRecord(Logger::ERROR, $e->getMessage());
        }

        return null;
    }

    /**
     * @param string $path
     *
     * @return string
     */
    private function getConnectionUri(string $path): string
    {
        return $this->configService->getSendinblueBaseUrl() . sprintf($path, $this->configService->getUserConnectionId());
    }

    /**
     * @param string $path
     * @param string $userConnectionId
     * @param string $action
     * @return string
     */
    private function getSyncUri(string $path, string $userConnectionId, string $action): string
    {
        $baseUrl = $this->configService->getSendinblueBaseUrl();
        return $baseUrl . sprintf($path, $userConnectionId, $action);
    }
}
