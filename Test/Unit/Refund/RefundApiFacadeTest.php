<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Refund;

require_once __DIR__.'/../Fixtures/GeneratedFactories.php';

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Model\ApiFacade\OpenApi;
use Tpay\Magento2\Model\ApiFacade\OpenApiFactory;
use Tpay\Magento2\Model\ApiFacade\Refund\RefundApiFacade;
use Tpay\Magento2\Model\ApiFacade\Refund\RefundCardOriginApi;
use Tpay\Magento2\Model\ApiFacade\Refund\RefundCardOriginApiFactory;
use Tpay\Magento2\Model\ApiFacade\Refund\RefundOriginApi;
use Tpay\Magento2\Model\ApiFacade\Refund\RefundOriginApiFactory;
use Tpay\Magento2\Model\TpayPayment;

class RefundApiFacadeTest extends TestCase
{
    private const OPEN_API = 'OpenAPI';
    private const ORIGIN_API = 'Origin API';
    private const ORIGIN_CARD_API = 'Origin card API';

    /** @dataProvider providePayments */
    public function testRefundGoesToTheApiOfThePayment(string $parentTransactionId, ?string $openApiTransactionId, string $expectedApi): void
    {
        $calls = [];
        $facade = $this->createFacade($calls);

        $result = $facade->makeRefund($this->createPayment($parentTransactionId, $openApiTransactionId), 60.0);

        $this->assertSame([$expectedApi], $calls);
        $this->assertSame(['api' => $expectedApi], $result);
    }

    public static function providePayments(): iterable
    {
        yield 'OpenAPI payment registered under the title' => ['TR-4UDF-N039MX', '01MACAC0B8YGZ73MYZ6QYZV51J', self::OPEN_API];
        yield 'OpenAPI saved card payment registered under the transaction id' => ['01MACF9VQPFWSKVK3B10XGPCPA', '01MACF9VQPFWSKVK3B10XGPCPA', self::OPEN_API];
        yield 'Origin API payment' => ['TR-4UDF-N039MX', null, self::ORIGIN_API];
        yield 'Origin API payment, empty transaction id' => ['TR-4UDF-N039MX', '', self::ORIGIN_API];
        yield 'Origin card sale' => ['a1b2c3d4e5f6a7b8c9d0', null, self::ORIGIN_CARD_API];
        yield 'Origin card sale of an order with another OpenAPI transaction' => ['a1b2c3d4e5f6a7b8c9d0', '01MACF9VQPFWSKVK3B10XGPCPA', self::ORIGIN_CARD_API];
    }

    private function createFacade(array &$calls): RefundApiFacade
    {
        $openApi = $this->createMock(OpenApi::class);
        $openApi->method('makeRefund')->willReturnCallback(function () use (&$calls) {
            $calls[] = self::OPEN_API;

            return ['api' => self::OPEN_API];
        });
        $openApiFactory = $this->createMock(OpenApiFactory::class);
        $openApiFactory->method('create')->with(['storeId' => 2])->willReturn($openApi);

        $originApi = $this->createMock(RefundOriginApi::class);
        $originApi->method('makeRefund')->willReturnCallback(function () use (&$calls) {
            $calls[] = self::ORIGIN_API;

            return ['api' => self::ORIGIN_API];
        });
        $originApiFactory = $this->createMock(RefundOriginApiFactory::class);
        $originApiFactory->method('create')->with(['storeId' => 2])->willReturn($originApi);

        $cardApi = $this->createMock(RefundCardOriginApi::class);
        $cardApi->method('makeCardRefund')->willReturnCallback(function ($payment, $amount, $currency) use (&$calls) {
            $this->assertSame('985', $currency);
            $calls[] = self::ORIGIN_CARD_API;

            return ['api' => self::ORIGIN_CARD_API];
        });
        $cardApiFactory = $this->createMock(RefundCardOriginApiFactory::class);
        $cardApiFactory->method('create')->with(['storeId' => 2])->willReturn($cardApi);

        return new RefundApiFacade($cardApiFactory, $originApiFactory, $openApiFactory);
    }

    private function createPayment(string $parentTransactionId, ?string $openApiTransactionId): Payment
    {
        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn(2);
        $order->method('getBaseCurrencyCode')->willReturn('PLN');

        $method = $this->createMock(TpayPayment::class);
        $method->method('getISOCurrencyCode')->with('PLN')->willReturn('985');

        $payment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getOrder', 'getParentTransactionId', 'getAdditionalInformation', 'getMethodInstance'])
            ->getMock();
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getParentTransactionId')->willReturn($parentTransactionId);
        $payment->method('getAdditionalInformation')->with('transaction_id')->willReturn($openApiTransactionId);
        $payment->method('getMethodInstance')->willReturn($method);

        return $payment;
    }
}
