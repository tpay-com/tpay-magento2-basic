<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Notification\Validator;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Notification\Validator\Amount;
use Tpay\Magento2\Notification\Validator\BlikAlias;
use Tpay\Magento2\Notification\Validator\PaidAmountVerifier;
use Tpay\Magento2\Notification\Validator\PaymentMethod;

class ValidatorsTest extends TestCase
{
    /** @dataProvider amounts */
    public function testAmountToMinorUnits($amount, int $expected): void
    {
        $this->assertSame($expected, (new Amount())->toMinorUnits($amount));
    }

    public function amounts(): array
    {
        return [
            ['1000.0000', 100000],
            ['999.99', 99999],
            [999.99, 99999],
            [0.1 + 0.2, 30],
            ['0.3000', 30],
            [10, 1000],
            ['10', 1000],
            ['10.', 1000],
            ['1.005', 101],
            ['1.0049', 100],
            [' 8000.00 ', 800000],
            ['-5.50', -550],
            [123456789012.34, 12345678901234],
        ];
    }

    /** @dataProvider invalidAmounts */
    public function testInvalidAmountIsRejected($amount): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Amount())->toMinorUnits($amount);
    }

    public function invalidAmounts(): array
    {
        return [[null], [''], ['abc'], ['1e3'], ['1,00'], [INF], [NAN], [[]], [true], ['1234567890123456.00']];
    }

    /** @dataProvider paidAmountCases */
    public function testPaidAmountVerifier($trError, $trPaid, $due, string $expected): void
    {
        $this->assertSame($expected, (new PaidAmountVerifier(new Amount()))->verify($trError, $trPaid, $due));
    }

    public function paidAmountCases(): array
    {
        return [
            'correct' => ['none', 1000.0, '1000.0000', PaidAmountVerifier::RESULT_PAID],
            'underpaid by 1 grosz' => ['none', 999.99, '1000.0000', PaidAmountVerifier::RESULT_AMOUNT_MISMATCH],
            'overpaid by 1 grosz' => ['none', 1000.01, '1000.0000', PaidAmountVerifier::RESULT_AMOUNT_MISMATCH],
            'overpay flag with exact amount' => ['overpay', 1000.0, '1000.0000', PaidAmountVerifier::RESULT_OVERPAY],
            'surcharge' => ['surcharge', 5.0, '8000.0000', PaidAmountVerifier::RESULT_SURCHARGE],
            'surcharge with full amount' => ['surcharge', 8000.0, '8000.0000', PaidAmountVerifier::RESULT_SURCHARGE],
            'overpay' => ['overpay', 9000.0, '8000.0000', PaidAmountVerifier::RESULT_OVERPAY],
            'unknown error' => ['other', 8000.0, '8000.0000', PaidAmountVerifier::RESULT_UNKNOWN_ERROR],
            'missing error' => [null, 8000.0, '8000.0000', PaidAmountVerifier::RESULT_UNKNOWN_ERROR],
            'missing paid' => ['none', null, '8000.0000', PaidAmountVerifier::RESULT_INVALID_AMOUNT],
            'zero order' => ['none', 0.0, '0.0000', PaidAmountVerifier::RESULT_AMOUNT_MISMATCH],
            'float noise' => ['none', 0.1 + 0.2, '0.3000', PaidAmountVerifier::RESULT_PAID],
        ];
    }

    public function testPaymentMethod(): void
    {
        $this->assertTrue((new PaymentMethod())->isTpay('Tpay_Magento2'));
        $this->assertTrue((new PaymentMethod())->isTpay('Tpay_Magento2_Cards'));
        $this->assertTrue((new PaymentMethod())->isTpay('generic-150'));
        $this->assertFalse((new PaymentMethod())->isTpay('generic-'));
        $this->assertFalse((new PaymentMethod())->isTpay('checkmo'));
        $this->assertFalse((new PaymentMethod())->isTpay(null));
        $this->assertTrue((new PaymentMethod())->isTpayCard('Tpay_Magento2'));
        $this->assertTrue((new PaymentMethod())->isTpayCard('Tpay_Magento2_Cards'));
        $this->assertFalse((new PaymentMethod())->isTpayCard('generic-150'));
        $this->assertFalse((new PaymentMethod())->isTpayCard('checkmo'));
    }

    public function testBlikAliasCustomerId(): void
    {
        $this->assertSame(42, (new BlikAlias())->getCustomerId('AbCdEf1234-42'));
        $this->expectException(InvalidArgumentException::class);
        (new BlikAlias())->getCustomerId('AbCdEf1234-42-1');
    }
}
