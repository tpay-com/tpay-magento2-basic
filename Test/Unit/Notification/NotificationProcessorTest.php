<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Notification;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use Tpay\Magento2\Api\Notification\Strategy\NotificationProcessorFactoryInterface;
use Tpay\Magento2\Api\Notification\Strategy\NotificationProcessorInterface;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Model\CacheProvider;
use Tpay\Magento2\Provider\JwsRootCaProvider;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Test\Unit\Notification\Fixtures\JwsTestKit;
use Tpay\Magento2\Test\Unit\Notification\Fixtures\TestableNotificationProcessor;
use Tpay\OpenApi\Http\CurlClient;
use Tpay\OpenApi\Http\Transport;
use Tpay\OpenApi\Model\Objects\NotificationBody\BasicPayment;
use Tpay\OpenApi\Model\Objects\NotificationBody\BlikAliasRegister;
use Tpay\OpenApi\Utilities\CacheCertificateProvider;
use Tpay\OriginApi\Utilities\Util;

class NotificationProcessorTest extends TestCase
{
    private const SHOP_A_CARD_CODE = 'shop-A-card-verification-code';
    private const SHOP_B_CARD_CODE = 'shop-B-card-verification-code';
    private const SHOP_A_SECURITY_CODE = 'shop-A-security-code';
    private const SHOP_B_SECURITY_CODE = 'shop-B-security-code';
    private const SHOP_A_MERCHANT_ID = 1010;
    private const SHOP_B_MERCHANT_ID = 2020;

    /** @var array */
    private $postBackup;

    /** @var array */
    private $serverBackup;

    /** @var array<string, mixed> */
    private $config;

    /** @var array<int, mixed> */
    private $processed;

    private $storeConfig = [];

    /** @var array<string, int> store of each existing order (increment id => store id) */
    private $orderStores = [];

    /** @var int store of the notification URL (domain / ___store) */
    private $requestStoreId = 1;

    /** @var array<int, null|int> store ids passed to the configuration */
    private $configStoreIds = [];

    /** @var null|string value of tpay/jws_root_ca_file in app/etc/env.php */
    private $rootCaFile;

    /** @var array<string, mixed> entries of the Magento cache used by the SDK certificate provider */
    private $cache;

    /** @var string[] */
    private $temporaryFiles = [];

    protected function setUp(): void
    {
        $this->postBackup = $_POST;
        $this->serverBackup = $_SERVER;
        $_POST = [];
        $_SERVER['HTTP_X_JWS_SIGNATURE'] = JwsTestKit::sign('card notification');
        $this->processed = [];
        $this->storeConfig = [];
        $this->orderStores = [];
        $this->requestStoreId = 1;
        $this->configStoreIds = [];
        $this->rootCaFile = null;
        $this->cache = [];
        $this->config = [
            'cardEnabled' => true,
            'verificationCode' => self::SHOP_A_CARD_CODE,
            'hashType' => 'sha1',
            'securityCode' => self::SHOP_A_SECURITY_CODE,
            'merchantId' => self::SHOP_A_MERCHANT_ID,
            'sandbox' => false,
        ];

        if (class_exists(Util::class) && property_exists(Util::class, 'loggingEnabled')) {
            Util::$loggingEnabled = false;
        }
    }

    protected function tearDown(): void
    {
        $_POST = $this->postBackup;
        $_SERVER = $this->serverBackup;
        array_map('unlink', $this->temporaryFiles);
        $this->temporaryFiles = [];
    }

    public function testCardNotificationSignedWithAnotherShopCodeIsRejected(): void
    {
        $_POST = $this->cardPayload(self::SHOP_B_CARD_CODE);
        $processor = $this->processor();

        $this->assertRejected($processor, 'Card sign checksum is invalid');
        $this->assertCount(1, $processor->originWebhooks);
        $this->assertSame([], $this->processed);
    }

    public function testValidCardNotificationIsAcceptedAndUsesVerificationCodeAndHashType(): void
    {
        $this->config['hashType'] = 'sha256';
        $_POST = $this->cardPayload(self::SHOP_A_CARD_CODE, 'sha256');
        $processor = $this->processor();

        $processor->process();

        $this->assertSame([[self::SHOP_A_CARD_CODE, true, 'sha256']], $processor->originWebhooks);
        $this->assertCount(1, $this->processed);
        $this->assertIsArray($this->processed[0]);
        $this->assertSame('MDAwMDAwMDQy', $this->processed[0]['order_id']);
    }

    public function testMissingHashTypeFallsBackToSha1(): void
    {
        $this->config['hashType'] = null;
        $_POST = $this->cardPayload(self::SHOP_A_CARD_CODE, 'sha1');
        $processor = $this->processor();

        $processor->process();

        $this->assertSame('sha1', $processor->originWebhooks[0][2]);
        $this->assertCount(1, $this->processed);
    }

    public function testCardFieldDoesNotSelectCardPathWhenCardApiIsDisabled(): void
    {
        $this->config['cardEnabled'] = false;
        $_POST = $this->cardPayload(self::SHOP_A_CARD_CODE);
        $processor = $this->processor($this->openApiRequestFromPost());

        $this->assertRejected($processor);
        $this->assertSame([], $processor->originWebhooks);
        $this->assertSame([], $this->processed);
    }

    public function testCardFieldDoesNotSelectCardPathWhenVerificationCodeIsEmpty(): void
    {
        $this->config['verificationCode'] = '  ';
        $_POST = $this->cardPayload(self::SHOP_A_CARD_CODE);
        $processor = $this->processor($this->openApiRequestFromPost());

        $this->assertRejected($processor);
        $this->assertSame([], $processor->originWebhooks);
        $this->assertSame([], $this->processed);
    }

    public function testCardFieldDoesNotDisableMd5CheckOfTransferNotification(): void
    {
        $_POST = $this->basicPayload(self::SHOP_B_SECURITY_CODE, self::SHOP_A_MERCHANT_ID) + ['card' => '****1111'];
        $processor = $this->processor($this->openApiRequestFromPost());

        $this->assertRejected($processor, 'MD5 checksum is invalid');
        $this->assertSame([], $processor->originWebhooks);
        $this->assertSame([], $this->processed);
    }

    public function testValidTransferNotificationWithCardFieldIsHandledByOpenApiPath(): void
    {
        $_POST = $this->basicPayload(self::SHOP_A_SECURITY_CODE, self::SHOP_A_MERCHANT_ID) + ['card' => '****1111'];
        $processor = $this->processor($this->openApiRequestFromPost());

        $processor->process();

        $this->assertSame([], $processor->originWebhooks);
        $this->assertCount(1, $this->processed);
        $this->assertInstanceOf(BasicPayment::class, $this->processed[0]);
    }

    public function testTransferNotificationForAnotherMerchantIdIsRejected(): void
    {
        $_POST = $this->basicPayload(self::SHOP_A_SECURITY_CODE, self::SHOP_B_MERCHANT_ID);
        $processor = $this->processor($this->openApiRequestFromPost());

        $this->assertRejected($processor, 'merchant id');
        $this->assertSame([], $this->processed);
    }

    public function testTransferNotificationWithoutConfiguredMerchantIdIsStillBoundByMd5(): void
    {
        $this->config['merchantId'] = 0;
        $_POST = $this->basicPayload(self::SHOP_A_SECURITY_CODE, self::SHOP_B_MERCHANT_ID);
        $processor = $this->processor($this->openApiRequestFromPost());

        $processor->process();

        $this->assertCount(1, $this->processed);
    }

    public function testBlikAliasNotificationOfThisMerchantIsAccepted(): void
    {
        $processor = $this->processor($this->blikRequest(self::SHOP_A_MERCHANT_ID));

        $processor->process();

        $this->assertCount(1, $this->processed);
        $this->assertInstanceOf(BlikAliasRegister::class, $this->processed[0]);
        $this->assertSame(self::SHOP_A_MERCHANT_ID, $this->processed[0]->id->getValue());
    }

    public function testBlikAliasNotificationOfAnotherMerchantIsRejected(): void
    {
        $processor = $this->processor($this->blikRequest(self::SHOP_B_MERCHANT_ID));

        $this->assertRejected($processor, 'merchant id');
        $this->assertSame([], $this->processed);
    }

    public function testBlikAliasNotificationIsRejectedWhenMerchantIdIsNotConfigured(): void
    {
        $this->config['merchantId'] = 0;
        $processor = $this->processor($this->blikRequest(self::SHOP_A_MERCHANT_ID));

        $this->assertRejected($processor, 'Merchant id must be configured');
        $this->assertSame([], $this->processed);
    }

    /** @dataProvider untrustedX5uUrls */
    public function testNotificationWithUntrustedX5uIsRejectedBeforeCertificateDownload(string $x5u): void
    {
        JwsTestKit::$requestedCertificates = [];
        $processor = $this->processor($this->blikRequest(self::SHOP_A_MERCHANT_ID, $x5u));

        $this->assertRejected($processor);
        $this->assertSame([], JwsTestKit::$requestedCertificates, 'certificate must not be fetched from '.$x5u);
        $this->assertSame([], $this->processed);
    }

    /** @return array<string, array{0: string}> */
    public function untrustedX5uUrls(): array
    {
        return [
            'look-alike subdomain' => ['https://secure.tpay.com.attacker.example/x509/notifications-jws.pem'],
            'userinfo' => ['https://secure.tpay.com@attacker.example/cert.pem'],
            'port' => ['https://secure.tpay.com:8443/x509/notifications-jws.pem'],
            'plain http' => ['http://secure.tpay.com/x509/notifications-jws.pem'],
            'no path separator' => ['https://secure.tpay.comattacker.example/cert.pem'],
        ];
    }

    /** @dataProvider untrustedX5uUrls */
    public function testCardNotificationWithUntrustedX5uIsRejected(string $x5u): void
    {
        $_POST = $this->cardPayload(self::SHOP_A_CARD_CODE);
        $_SERVER['HTTP_X_JWS_SIGNATURE'] = JwsTestKit::sign('card notification', $x5u);
        $processor = $this->processor();

        $this->assertRejected($processor, 'Wrong x5u url');
        $this->assertSame([], $this->processed);
    }

    public function testNotificationWithOfficialX5uIsStillVerified(): void
    {
        JwsTestKit::$requestedCertificates = [];
        $processor = $this->processor($this->blikRequest(self::SHOP_A_MERCHANT_ID));

        $processor->process();

        $this->assertSame([JwsTestKit::TPAY_X5U], JwsTestKit::$requestedCertificates);
        $this->assertCount(1, $this->processed);
    }

    public function testSigningCertificateOfCustomRootCaIsAcceptedWhenRootCaIsSetInEnvPhp(): void
    {
        $this->rootCaFile = $this->temporaryFile(JwsTestKit::rootCa());
        $processor = $this->processorWithModuleCertificateProvider();

        $processor->process();

        $this->assertCount(1, $this->processed);
        $this->assertInstanceOf(BlikAliasRegister::class, $this->processed[0]);
    }

    public function testSigningCertificateOfCustomRootCaIsRejectedByDefault(): void
    {
        $this->downloadedTpayCa(JwsTestKit::unrelatedRootCa());
        $processor = $this->processorWithModuleCertificateProvider();

        $this->assertRejected($processor, 'Signing certificate is not signed by Tpay CA certificate');
        $this->assertSame([], $this->processed);
    }

    public function testSigningCertificateOfDownloadedTpayCaIsAcceptedByDefault(): void
    {
        $this->downloadedTpayCa(JwsTestKit::rootCa());
        $processor = $this->processorWithModuleCertificateProvider();

        $processor->process();

        $this->assertCount(1, $this->processed);
        $this->assertInstanceOf(BlikAliasRegister::class, $this->processed[0]);
    }

    public function testSigningCertificateNotIssuedByRootCaFromEnvPhpIsRejected(): void
    {
        $this->downloadedTpayCa(JwsTestKit::rootCa());
        $this->rootCaFile = $this->temporaryFile(JwsTestKit::unrelatedRootCa());
        $processor = $this->processorWithModuleCertificateProvider();

        $this->assertRejected($processor, 'Signing certificate is not signed by Tpay CA certificate');
        $this->assertSame([], $this->processed);
    }

    public function testUnusableRootCaFileFromEnvPhpRejectsNotificationInsteadOfFallingBackToDownloadedTpayCa(): void
    {
        $this->downloadedTpayCa(JwsTestKit::rootCa());
        $this->rootCaFile = sys_get_temp_dir().'/tpay-missing-root-ca-'.bin2hex(random_bytes(8)).'.pem';
        $processor = $this->processorWithModuleCertificateProvider();

        $this->assertRejected($processor, 'tpay/jws_root_ca_file');
        $this->assertSame([], $this->processed);
    }

    public function testModuleCertificateProviderUsesHttpClientBuiltIntoSdk(): void
    {
        $processor = $this->processorWithModuleCertificateProvider();
        $provider = (function () {
            return $this->getCertificateProvider();
        })->call($processor);

        $this->assertInstanceOf(CacheCertificateProvider::class, $provider);
        $transport = (function () {
            return $this->transport;
        })->call($provider);
        $this->assertInstanceOf(Transport::class, $transport);
        $this->assertInstanceOf(CurlClient::class, $transport->getClient());
    }

    public function testCardNotificationWithShiftedTestModeIsRejected(): void
    {
        $original = $this->cardPayload(self::SHOP_A_CARD_CODE);
        $original['test_mode'] = '1';
        $original['sign'] = hash(
            'sha1',
            'sale1'.$original['sale_auth'].$original['order_id'].$original['card'].$original['currency'].$original['amount'].$original['date'].$original['status'].self::SHOP_A_CARD_CODE
        );
        $shifted = $original;
        unset($shifted['test_mode']);
        $shifted['sale_auth'] = '1'.substr($original['sale_auth'], 0, 39);
        $shifted['order_id'] = substr($original['sale_auth'], 39).$original['order_id'];
        $_POST = $shifted;
        $processor = $this->processor();

        $this->assertRejected($processor);
        $this->assertSame([], $this->processed);
    }

    public function testCardNotificationOfOrderOfAnotherStoreIsVerifiedWithSecretsOfThatStore(): void
    {
        $this->config['verificationCode'] = '';
        $this->storeConfig[2] = ['verificationCode' => self::SHOP_B_CARD_CODE];
        $this->orderStores['000000042'] = 2;
        $_POST = $this->cardPayload(self::SHOP_B_CARD_CODE);
        $processor = $this->processor();

        $processor->process();

        $this->assertSame([[self::SHOP_B_CARD_CODE, true, 'sha1']], $processor->originWebhooks);
        $this->assertCount(1, $this->processed);
        $this->assertContains(2, $this->configStoreIds);
        $this->assertNotContains(1, $this->configStoreIds, 'secrets of the request store must not be used');
    }

    public function testCardNotificationSignedByAnotherStoreCannotPayOrderOfThisStore(): void
    {
        $this->requestStoreId = 2;
        $this->storeConfig[2] = ['verificationCode' => self::SHOP_B_CARD_CODE];
        $this->orderStores['000000042'] = 1;
        $_POST = $this->cardPayload(self::SHOP_B_CARD_CODE);
        $processor = $this->processor();

        $this->assertRejected($processor, 'Card sign checksum is invalid');
        $this->assertSame([[self::SHOP_A_CARD_CODE, true, 'sha1']], $processor->originWebhooks);
        $this->assertSame([], $this->processed);
    }

    public function testTransferNotificationSignedByAnotherStoreCannotPayOrderOfThisStore(): void
    {
        $this->requestStoreId = 2;
        $this->storeConfig[2] = ['securityCode' => self::SHOP_B_SECURITY_CODE, 'merchantId' => self::SHOP_B_MERCHANT_ID];
        $this->orderStores['000000042'] = 1;
        $_POST = $this->basicPayload(self::SHOP_B_SECURITY_CODE, self::SHOP_B_MERCHANT_ID);
        $processor = $this->processor($this->openApiRequestFromPost());

        $this->assertRejected($processor);
        $this->assertSame([], $this->processed);
    }

    public function testTransferNotificationWithLooselyEncodedCrcCannotPayOrderOfAnotherStore(): void
    {
        $this->requestStoreId = 2;
        $this->storeConfig[2] = ['securityCode' => self::SHOP_B_SECURITY_CODE, 'merchantId' => self::SHOP_B_MERCHANT_ID];
        $this->orderStores['000000042'] = 1;
        $_POST = $this->basicPayload(self::SHOP_B_SECURITY_CODE, self::SHOP_B_MERCHANT_ID, base64_encode('000000042').'!');
        $processor = $this->processor($this->openApiRequestFromPost());

        $this->assertRejected($processor, 'MD5 checksum is invalid');
        $this->assertSame([], $this->processed);
    }

    public function testVerifiedNotificationOfOrderOfAnotherStoreIsRejected(): void
    {
        $this->requestStoreId = 2;
        $this->storeConfig[2] = ['securityCode' => self::SHOP_B_SECURITY_CODE, 'merchantId' => self::SHOP_B_MERCHANT_ID];
        $this->orderStores['000000042'] = 1;
        $_POST = $this->basicPayload(self::SHOP_B_SECURITY_CODE, self::SHOP_B_MERCHANT_ID);
        $parser = $this->openApiRequestFromPost();
        $_POST['tr_crc'] = base64_encode('000000999');
        $processor = $this->processor($parser);

        $this->assertRejected($processor, 'store of the order');
        $this->assertSame([], $this->processed);
    }

    public function testTransferNotificationIsVerifiedWithSecretsOfTheOrderStore(): void
    {
        $this->storeConfig[2] = ['securityCode' => self::SHOP_B_SECURITY_CODE, 'merchantId' => self::SHOP_B_MERCHANT_ID];
        $this->orderStores['000000042'] = 2;
        $_POST = $this->basicPayload(self::SHOP_B_SECURITY_CODE, self::SHOP_B_MERCHANT_ID);
        $processor = $this->processor($this->openApiRequestFromPost());

        $processor->process();

        $this->assertCount(1, $this->processed);
        $this->assertInstanceOf(BasicPayment::class, $this->processed[0]);
    }

    public function testNotificationOfUnknownOrderUsesTheRequestStore(): void
    {
        $this->storeConfig[2] = ['verificationCode' => self::SHOP_B_CARD_CODE];
        $_POST = $this->cardPayload(self::SHOP_A_CARD_CODE);
        $processor = $this->processor();

        $processor->process();

        $this->assertSame([[self::SHOP_A_CARD_CODE, true, 'sha1']], $processor->originWebhooks);
    }

    private function configValue(string $key, $storeId)
    {
        $this->configStoreIds[] = $storeId;

        return $this->storeConfig[$storeId][$key] ?? $this->config[$key];
    }

    private function assertRejected(TestableNotificationProcessor $processor, ?string $messagePart = null): void
    {
        try {
            $processor->process();
        } catch (Throwable $e) {
            if (null !== $messagePart) {
                $this->assertStringContainsString($messagePart, $e->getMessage());
            }

            return;
        }

        $this->fail('Notification has been accepted');
    }

    private function processor($requestParser = null): TestableNotificationProcessor
    {
        /** @var Http|MockObject $request */
        $request = $this->createMock(Http::class);
        $request->method('getPost')->willReturnCallback(function ($key = null) {
            if (null === $key) {
                return $_POST;
            }

            return $_POST[$key] ?? null;
        });

        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturnCallback(function () {
            return $this->requestStoreId;
        });
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $config = $this->createMock(TpayConfigInterface::class);
        $config->method('isCardEnabled')->willReturnCallback(function ($storeId = null) {
            return $this->configValue('cardEnabled', $storeId);
        });
        $config->method('getVerificationCode')->willReturnCallback(function ($storeId = null) {
            return $this->configValue('verificationCode', $storeId);
        });
        $config->method('getHashType')->willReturnCallback(function ($storeId = null) {
            return $this->configValue('hashType', $storeId);
        });
        $config->method('getSecurityCode')->willReturnCallback(function ($storeId = null) {
            return $this->configValue('securityCode', $storeId);
        });
        $config->method('getMerchantId')->willReturnCallback(function ($storeId = null) {
            return $this->configValue('merchantId', $storeId);
        });
        $config->method('useSandboxMode')->willReturnCallback(function ($storeId = null) {
            return $this->configValue('sandbox', $storeId);
        });
        $config->method('getApiPassword')->willThrowException(new RuntimeException('API password must not be used for notifications'));

        $strategy = $this->createMock(NotificationProcessorInterface::class);
        $strategy->method('process')->willReturnCallback(function ($notification) {
            $this->processed[] = $notification;
        });
        $factory = $this->createMock(NotificationProcessorFactoryInterface::class);
        $factory->method('create')->willReturn($strategy);

        $cache = $this->createMock(CacheProvider::class);
        $cache->method('get')->willReturnCallback(function ($key) {
            return $this->cache[$key] ?? null;
        });
        $cache->method('set')->willReturnCallback(function ($key, $value) {
            $this->cache[$key] = $value;

            return true;
        });
        $cache->method('delete')->willReturnCallback(function ($key) {
            unset($this->cache[$key]);

            return true;
        });

        $deploymentConfig = $this->createMock(DeploymentConfig::class);
        $deploymentConfig->method('get')->willReturnCallback(function ($key = null) {
            return JwsRootCaProvider::DEPLOYMENT_CONFIG_PATH === $key ? $this->rootCaFile : null;
        });

        $tpayService = $this->createMock(TpayService::class);
        $tpayService->method('getOrderById')->willReturnCallback(function (string $incrementId) {
            if (!isset($this->orderStores[$incrementId])) {
                throw new NoSuchEntityException(__('No such order'));
            }
            $order = $this->createMock(OrderInterface::class);
            $order->method('getStoreId')->willReturn($this->orderStores[$incrementId]);

            return $order;
        });

        $processor = new TestableNotificationProcessor(
            $request,
            $factory,
            $tpayService,
            $config,
            $storeManager,
            $cache,
            new JwsRootCaProvider($deploymentConfig, new File())
        );
        $processor->requestParser = $requestParser;

        return $processor;
    }

    private function processorWithModuleCertificateProvider(): TestableNotificationProcessor
    {
        // phpcs:ignore Magento2.Security.InsecureFunction -- mirrors the SDK cache key format
        $this->cache['cert_'.md5(JwsTestKit::TPAY_X5U)] = JwsTestKit::certificate();
        $processor = $this->processor($this->blikRequest(self::SHOP_A_MERCHANT_ID));
        $processor->useModuleCertificateProvider = true;

        return $processor;
    }

    private function downloadedTpayCa(string $pem): void
    {
        // phpcs:ignore Magento2.Security.InsecureFunction -- mirrors the SDK cache key format
        $this->cache['trusted_'.md5(CacheCertificateProvider::PRODUCTION_ROOT_CA_URL)] = $pem;
    }

    private function temporaryFile(string $content): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'tpay-root-ca-');
        file_put_contents($file, $content);
        $this->temporaryFiles[] = $file;

        return $file;
    }

    private function cardPayload(string $verificationCode, string $hashAlgorithm = 'sha1'): array
    {
        $data = [
            'type' => 'sale',
            'status' => 'correct',
            'order_id' => base64_encode('000000042'),
            'sale_auth' => 't59c2810d59285e3e0ee9d1f1eda1c2f4c554e24',
            'card' => '****1111',
            'amount' => '250.00',
            'currency' => '985',
            'date' => '2026-12-07 12:00:00',
        ];

        $data['sign'] = hash(
            $hashAlgorithm,
            $data['type'].''.$data['sale_auth'].$data['order_id'].''.$data['card'].$data['currency'].$data['amount'].$data['date'].$data['status'].''.$verificationCode
        );

        return $data;
    }

    private function basicPayload(string $securityCode, int $merchantId, ?string $crc = null): array
    {
        $data = [
            'id' => (string) $merchantId,
            'tr_id' => 'TR-1234-89012345678901234567890',
            'tr_date' => '2026-12-10 09:27:59',
            'tr_crc' => $crc ?? base64_encode('000000042'),
            'tr_amount' => '250.00',
            'tr_paid' => '250.00',
            'tr_desc' => 'Order 000000042',
            'tr_status' => 'TRUE',
            'tr_error' => 'none',
            'tr_email' => 'test@example.com',
            'test_mode' => '0',
        ];
        // phpcs:ignore Magento2.Security.InsecureFunction -- md5sum is defined by the Tpay notification protocol
        $data['md5sum'] = md5($data['id'].$data['tr_id'].$data['tr_amount'].$data['tr_crc'].$securityCode);

        return $data;
    }

    private function openApiRequestFromPost()
    {
        return JwsTestKit::requestParser('application/x-www-form-urlencoded', $_POST, http_build_query($_POST));
    }

    private function blikRequest(int $merchantId, string $x5u = JwsTestKit::TPAY_X5U)
    {
        $payload = (string) json_encode([
            'id' => (string) $merchantId,
            'event' => 'ALIAS_REGISTER',
            'msg_value' => ['value' => 'AbCdEf1234-42', 'type' => 'UID', 'expirationDate' => '2030-12-10 09:27:59'],
        ]);

        return JwsTestKit::requestParser('application/json', json_decode($payload, true), $payload, $x5u);
    }
}
