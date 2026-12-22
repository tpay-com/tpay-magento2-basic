<?php

namespace Tpay\Magento2\Notification;

use Exception;
use Magento\Framework\App\RequestInterface;
use Magento\Store\Model\StoreManagerInterface;
use RuntimeException;
use Tpay\Magento2\Api\Notification\Strategy\NotificationProcessorFactoryInterface;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Model\CacheProvider;
use Tpay\Magento2\Provider\JwsRootCaProvider;
use Tpay\Magento2\Service\TpayService;
use Tpay\OpenApi\Http\CurlClient;
use Tpay\OpenApi\Http\Transport;
use Tpay\OpenApi\Utilities\Cache;
use Tpay\OpenApi\Utilities\CacheCertificateProvider;
use Tpay\OpenApi\Utilities\CertificateProvider;
use Tpay\OpenApi\Utilities\RequestParser;
use Tpay\OpenApi\Webhook\JWSVerifiedPaymentNotification as OpenApiWebhook;
use Tpay\OriginApi\Webhook\JWSVerifiedPaymentNotification as OriginApiWebhook;

class NotificationProcessor
{
    private const DEFAULT_CARD_HASH_ALGORITHM = 'sha1';

    /** @var NotificationProcessorFactoryInterface */
    protected $factory;

    /** @var TpayService */
    protected $tpayService;

    /** @var RequestInterface */
    private $request;

    /** @var TpayConfigInterface */
    private $config;

    /** @var StoreManagerInterface */
    private $storeManager;

    /** @var CacheProvider */
    private $cacheProvider;

    /** @var JwsRootCaProvider */
    private $jwsRootCaProvider;

    public function __construct(
        RequestInterface $request,
        NotificationProcessorFactoryInterface $factory,
        TpayService $tpayService,
        TpayConfigInterface $config,
        StoreManagerInterface $storeManager,
        CacheProvider $cacheProvider,
        JwsRootCaProvider $jwsRootCaProvider
    ) {
        $this->request = $request;
        $this->factory = $factory;
        $this->tpayService = $tpayService;
        $this->config = $config;
        $this->storeManager = $storeManager;
        $this->cacheProvider = $cacheProvider;
        $this->jwsRootCaProvider = $jwsRootCaProvider;
    }

    public function process()
    {
        $storeId = $this->resolveStoreId();

        if ($this->isOriginCardNotification($storeId)) {
            $notification = $this->getVerifiedOriginCardNotification($storeId);
        } else {
            $notification = $this->createOpenApiWebhook($storeId)->getNotification();
        }

        $this->assertOrderOfStore($notification, $storeId);

        $strategy = $this->factory->create($notification);

        $strategy->process($notification);
    }

    protected function createOriginApiWebhook(string $verificationCode, bool $productionMode, string $hashAlgorithm): OriginApiWebhook
    {
        return new OriginApiJwsWebhook($verificationCode, $productionMode, $hashAlgorithm, $this->getCertificateProvider());
    }

    protected function getCertificateProvider(): CertificateProvider
    {
        return new CacheCertificateProvider(
            new Cache(null, $this->cacheProvider),
            $this->jwsRootCaProvider->getRootCa(),
            new Transport(new CurlClient())
        );
    }

    protected function getRequestParser(): RequestParser
    {
        return new RequestParser();
    }

    private function isOriginCardNotification(int $storeId): bool
    {
        if (!$this->hasOriginCardFields()) {
            return false;
        }

        return $this->isOriginCardApiConfigured($storeId);
    }

    private function hasOriginCardFields(): bool
    {
        return null !== $this->request->getPost('card') && null === $this->request->getPost('tr_id');
    }

    private function resolveStoreId(): int
    {
        $requestStoreId = (int) $this->storeManager->getStore()->getId();
        $card = $this->hasOriginCardFields();
        $encodedOrderId = $this->request->getPost($card ? 'order_id' : 'tr_crc');
        $orderStoreId = $this->getOrderStoreId(is_string($encodedOrderId) ? $encodedOrderId : null, $card);

        return $orderStoreId ?? $requestStoreId;
    }

    private function assertOrderOfStore($notification, int $storeId): void
    {
        $card = is_array($notification);

        if ($card) {
            $encodedOrderId = $notification['order_id'] ?? null;
        } else {
            $crc = is_object($notification) && isset($notification->tr_crc) ? $notification->tr_crc : null;
            $encodedOrderId = is_object($crc) && method_exists($crc, 'getValue') ? $crc->getValue() : null;
        }

        $orderStoreId = $this->getOrderStoreId(is_string($encodedOrderId) ? $encodedOrderId : null, $card);

        if (null !== $orderStoreId && $orderStoreId !== $storeId) {
            throw new RuntimeException('Notification does not belong to the store of the order');
        }
    }

    private function getOrderStoreId(?string $encodedOrderId, bool $strict): ?int
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- order_id / tr_crc are Base64 per the Tpay protocol
        $incrementId = null === $encodedOrderId || '' === $encodedOrderId ? false : base64_decode($encodedOrderId, $strict);

        if (false === $incrementId || '' === $incrementId) {
            return null;
        }

        try {
            $storeId = $this->tpayService->getOrderById($incrementId)->getStoreId();
        } catch (Exception $e) {
            return null;
        }

        return null === $storeId ? null : (int) $storeId;
    }

    private function isOriginCardApiConfigured(int $storeId): bool
    {
        if (!$this->config->isCardEnabled($storeId)) {
            return false;
        }

        $verificationCode = $this->config->getVerificationCode($storeId);

        return null !== $verificationCode && '' !== trim($verificationCode);
    }

    private function getVerifiedOriginCardNotification(int $storeId): array
    {
        $verificationCode = (string) $this->config->getVerificationCode($storeId);
        $hashAlgorithm = $this->config->getHashType($storeId) ?: self::DEFAULT_CARD_HASH_ALGORITHM;

        $webhook = $this->createOriginApiWebhook($verificationCode, !$this->config->useSandboxMode($storeId), $hashAlgorithm);
        $notification = $webhook->getCardNotification();

        if (!is_array($notification)) {
            throw new RuntimeException('Invalid card notification');
        }

        return $notification;
    }

    private function createOpenApiWebhook(int $storeId): OpenApiWebhook
    {
        $merchantId = $this->config->getMerchantId($storeId);

        return new OpenApiWebhook(
            $this->getCertificateProvider(),
            (string) $this->config->getSecurityCode($storeId),
            !$this->config->useSandboxMode($storeId),
            $this->getRequestParser(),
            $merchantId ?: null
        );
    }
}
