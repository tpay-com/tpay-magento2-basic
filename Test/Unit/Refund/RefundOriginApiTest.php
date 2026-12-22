<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Refund;

use Magento\Payment\Model\InfoInterface;
use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Model\ApiFacade\Refund\RefundOriginApi;

class RefundOriginApiTest extends TestCase
{
    /** @dataProvider amounts */
    public function testRefundAmountHasNoThousandsSeparator(float $amount, string $expected): void
    {
        $config = $this->createMock(TpayConfigInterface::class);
        $config->method('getApiKey')->willReturn('api-key-1234567890');
        $config->method('getApiPassword')->willReturn('api-password-123');
        $config->method('getMerchantId')->willReturn(1010);
        $config->method('getSecurityCode')->willReturn('security-code');

        $api = $this->getMockBuilder(RefundOriginApi::class)
            ->setConstructorArgs([$config])
            ->onlyMethods(['refundAny'])
            ->getMock();
        $api->expects($this->once())->method('refundAny')->with($this->identicalTo($expected))->willReturn(['result' => 1]);

        $payment = $this->getMockForAbstractClass(InfoInterface::class, [], '', false, false, true, ['getParentTransactionId']);
        $payment->method('getParentTransactionId')->willReturn('TR-1234-ABCD');

        $this->assertSame(['result' => 'success', 'status' => 'correct'], $api->makeRefund($payment, $amount));
    }

    /** @return array<string, array{0: float, 1: string}> */
    public function amounts(): array
    {
        return [
            'below 1000' => [999.99, '999.99'],
            'thousands' => [1234.5, '1234.50'],
            'millions' => [1234567.891, '1234567.89'],
        ];
    }
}
