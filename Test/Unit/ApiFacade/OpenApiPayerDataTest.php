<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\ApiFacade;

require_once __DIR__.'/../Fixtures/GeneratedFactories.php';

use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Helper\IpValidator;
use Tpay\Magento2\Model\ApiFacade\OpenApi;
use Tpay\Magento2\Model\CacheProvider;
use Tpay\OpenApi\Api\TpayApi;
use Tpay\OpenApi\Api\TpayApiFactory;
use Tpay\OpenApi\Api\Transactions\TransactionsApi;

class OpenApiPayerDataTest extends TestCase
{
    /** @dataProvider userAgentProvider */
    public function testUserAgentIsSentOnlyWhenNotEmpty($userAgent, ?string $expected): void
    {
        $payer = $this->sentPayer(['userAgent' => $userAgent]);

        if (null === $expected) {
            $this->assertArrayNotHasKey('userAgent', $payer);
        } else {
            $this->assertSame($expected, $payer['userAgent']);
        }
    }

    public function userAgentProvider(): array
    {
        return [
            'browser' => ['Mozilla/5.0', 'Mozilla/5.0'],
            'no header (empty string)' => ['', null],
            'no header (null)' => [null, null],
            'too long' => [str_repeat('a', 400), str_repeat('a', 255)],
        ];
    }

    private function sentPayer(array $orderData): array
    {
        $sent = null;
        $transactions = $this->createMock(TransactionsApi::class);
        $transactions->expects($this->once())->method('createTransaction')->willReturnCallback(function (array $fields) use (&$sent) {
            $sent = $fields;

            return ['result' => 'success'];
        });
        $tpayApi = $this->createMock(TpayApi::class);
        $tpayApi->method('transactions')->willReturn($transactions);
        $factory = $this->createMock(TpayApiFactory::class);
        $factory->method('create')->willReturn($tpayApi);
        $cache = $this->createMock(CacheProvider::class);
        $cache->method('get')->willReturn('cached-token');

        $openApi = new OpenApi(
            $this->createMock(TpayConfigInterface::class),
            $cache,
            $this->createMock(StoreManagerInterface::class),
            $factory,
            $this->createMock(IpValidator::class),
            1
        );

        $openApi->create(array_merge([
            'email' => 'jan@example.com', 'name' => 'Jan Kowalski', 'phone' => '123456789', 'address' => 'Długa 1',
            'zip' => '00-001', 'city' => 'Warszawa', 'country' => 'PL', 'ip' => '8.8.8.8', 'userAgent' => 'Mozilla/5.0',
            'amount' => '100.00', 'description' => 'Zamówienie 1', 'crc' => 'MQ==', 'language' => 'pl',
            'return_url' => 'https://shop.example.com/s', 'return_error_url' => 'https://shop.example.com/e',
            'result_url' => 'https://shop.example.com/n',
        ], $orderData));

        return $sent['payer'];
    }
}
