<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\ApiFacade;

require_once __DIR__.'/../Fixtures/GeneratedFactories.php';

use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Helper\IpValidator;
use Tpay\Magento2\Model\ApiFacade\CardTransaction\CardOpen;
use Tpay\Magento2\Model\ApiFacade\OpenApi;
use Tpay\Magento2\Model\CacheProvider;
use Tpay\Magento2\Service\CardDataStore;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Service\TpayTokensService;
use Tpay\OpenApi\Api\TpayApi;
use Tpay\OpenApi\Api\TpayApiFactory;
use Tpay\OpenApi\Http\CurlClient;
use Tpay\OpenApi\Http\Transport;

class SdkHttpClientTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private $factoryArguments = [];

    public function testOpenApiFacadeCreatesTpayApiWithSdkBuiltInHttpClient(): void
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        new OpenApi($this->config(), $this->createMock(CacheProvider::class), $storeManager, $this->factory(), $this->createMock(IpValidator::class));

        $this->assertSdkBuiltInHttpClient();
    }

    public function testCardOpenCreatesTpayApiWithSdkBuiltInHttpClient(): void
    {
        new CardOpen(
            $this->createMock(TpayInterface::class),
            $this->config(),
            $this->createMock(TpayTokensService::class),
            $this->createMock(TpayService::class),
            $this->factory(),
            $this->createMock(CardDataStore::class),
            new NullLogger()
        );

        $this->assertSdkBuiltInHttpClient();
    }

    private function assertSdkBuiltInHttpClient(): void
    {
        $this->assertCount(1, $this->factoryArguments);
        $arguments = $this->factoryArguments[0];
        $this->assertSame('client-id', $arguments['clientId']);
        $this->assertSame('client-secret', $arguments['clientSecret']);
        $this->assertTrue($arguments['productionMode']);
        $this->assertSame('magento-info', $arguments['clientName']);
        $this->assertArrayHasKey('transport', $arguments);
        $this->assertInstanceOf(Transport::class, $arguments['transport']);
        $this->assertInstanceOf(CurlClient::class, $arguments['transport']->getClient());
        $this->assertSame([], array_diff(array_keys($arguments), $this->tpayApiConstructorParameters()));
    }

    /** @return string[] */
    private function tpayApiConstructorParameters(): array
    {
        $names = [];
        foreach ((new ReflectionMethod(TpayApi::class, '__construct'))->getParameters() as $parameter) {
            $names[] = $parameter->getName();
        }

        return $names;
    }

    private function config(): TpayConfigInterface
    {
        $config = $this->createMock(TpayConfigInterface::class);
        $config->method('getOpenApiClientId')->willReturn('client-id');
        $config->method('getOpenApiPassword')->willReturn('client-secret');
        $config->method('useSandboxMode')->willReturn(false);
        $config->method('buildMagentoInfo')->willReturn('magento-info');

        return $config;
    }

    private function factory(): TpayApiFactory
    {
        $factory = $this->createMock(TpayApiFactory::class);
        $factory->method('create')->willReturnCallback(function (array $arguments) {
            $this->factoryArguments[] = $arguments;

            return $this->createMock(TpayApi::class);
        });

        return $factory;
    }
}
