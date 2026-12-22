<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\ApiFacade;

require_once __DIR__.'/../Fixtures/GeneratedFactories.php';

use Magento\Framework\Validator\Exception;
use Magento\Payment\Model\InfoInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Helper\IpValidator;
use Tpay\Magento2\Model\ApiFacade\OpenApi;
use Tpay\Magento2\Model\CacheProvider;
use Tpay\OpenApi\Api\TpayApi;
use Tpay\OpenApi\Api\TpayApiFactory;
use Tpay\OpenApi\Api\Transactions\TransactionsApi;

class OpenApiRefundTest extends TestCase
{
    public function testSuccessfulRefundReturnsResponse(): void
    {
        $response = ['result' => 'success', 'transactionId' => 'ta_refund'];

        $this->assertSame($response, $this->openApi($response)->makeRefund($this->payment(), 10.5));
    }

    public function testFailedRefundThrowsWithApiErrorMessages(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Payment refunding error. - first; second');

        $this->openApi([
            'result' => 'failed',
            'errors' => [['errorMessage' => 'first'], ['errorCode' => 'no_message'], ['errorMessage' => 'second']],
        ])->makeRefund($this->payment(), 10.5);
    }

    public function testResponseWithoutResultIsAFailedRefund(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Payment refunding error. - refund rejected');

        $this->openApi(['errors' => [['errorMessage' => 'refund rejected']]])->makeRefund($this->payment(), 10.5);
    }

    public function testEmptyResponseIsAFailedRefund(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Payment refunding error. - ');

        $this->openApi([])->makeRefund($this->payment(), 10.5);
    }

    private function openApi(array $refundResponse): OpenApi
    {
        $transactions = $this->createMock(TransactionsApi::class);
        $transactions->expects($this->once())
            ->method('createRefundByTransactionId')
            ->with(['amount' => 10.5], 'ta_paid')
            ->willReturn($refundResponse);

        $tpayApi = $this->createMock(TpayApi::class);
        $tpayApi->method('transactions')->willReturn($transactions);

        $factory = $this->createMock(TpayApiFactory::class);
        $factory->method('create')->willReturn($tpayApi);

        $cache = $this->createMock(CacheProvider::class);
        $cache->method('get')->willReturn('cached-token');

        return new OpenApi(
            $this->createMock(TpayConfigInterface::class),
            $cache,
            $this->createMock(StoreManagerInterface::class),
            $factory,
            $this->createMock(IpValidator::class),
            1
        );
    }

    private function payment(): InfoInterface
    {
        $payment = $this->createMock(InfoInterface::class);
        $payment->method('getAdditionalInformation')->with('transaction_id')->willReturn('ta_paid');

        return $payment;
    }
}
