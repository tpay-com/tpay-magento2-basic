<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Notification\Strategy;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Notification\Strategy\DefaultNotificationProcessor;
use Tpay\Magento2\Notification\Validator\Amount;
use Tpay\Magento2\Notification\Validator\PaidAmountVerifier;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Service\TpayTokensService;
use Tpay\OpenApi\Model\Objects\NotificationBody\BasicPayment;

class DefaultNotificationProcessorTest extends TestCase
{
    /** @var MockObject|TpayService */
    private $tpayService;

    /** @var array<int, array> */
    private $confirmed;

    protected function setUp(): void
    {
        $this->confirmed = [];
        $this->tpayService = $this->createMock(TpayService::class);
        $this->tpayService->method('confirmPayment')->willReturnCallback(function ($order, $amount, $transactionId) {
            $this->confirmed[] = [$amount, $transactionId];
        });
    }

    public function testCorrectPaymentIsConfirmedWithPaidAmount(): void
    {
        $this->process($this->order('1000.0000'), $this->notification('1000.00', '1000.00', 'none'));

        $this->assertSame([[1000.0, 'TR-1234-89012345678901234567890']], $this->confirmed);
    }

    public function testPaidStatusIsConfirmed(): void
    {
        $this->process($this->order('99.9900'), $this->notification('99.99', '99.99', 'none', 'PAID'));

        $this->assertCount(1, $this->confirmed);
    }

    public function testPaidAmountOneGroszLessIsRejected(): void
    {
        $this->assertRejectedWithoutOrderChange($this->order('1000.0000'), $this->notification('1000.00', '999.99', 'none'), 'Paid amount mismatch');
    }

    public function testPaidAmountOneGroszMoreIsRejected(): void
    {
        $this->assertRejectedWithoutOrderChange($this->order('1000.0000'), $this->notification('1000.00', '1000.01', 'none'), 'Paid amount mismatch');
    }

    public function testSurchargeIsRejected(): void
    {
        $this->assertRejectedWithoutOrderChange($this->order('8000.0000'), $this->notification('8000.00', '5.00', 'surcharge'), 'Paid amount mismatch');
    }

    public function testSurchargeFlagWithFullAmountIsRejected(): void
    {
        $this->assertRejectedWithoutOrderChange($this->order('1000.0000'), $this->notification('1000.00', '1000.00', 'surcharge'), 'Paid amount mismatch');
    }

    public function testOverpayIsRejected(): void
    {
        $this->assertRejectedWithoutOrderChange($this->order('1000.0000'), $this->notification('1000.00', '1200.00', 'overpay'), 'Paid amount mismatch');
    }

    public function testOverpayFlagWithExactAmountIsRejected(): void
    {
        $this->assertRejectedWithoutOrderChange($this->order('1000.0000'), $this->notification('1000.00', '1000.00', 'overpay'), 'Paid amount mismatch');
    }

    public function testMissingCurrencyIsTreatedAsPlnForPlnOrder(): void
    {
        $this->process($this->order('1000.0000'), $this->notification('1000.00', '1000.00', 'none', 'TRUE', null));

        $this->assertSame([[1000.0, 'TR-1234-89012345678901234567890']], $this->confirmed);
    }

    /** @dataProvider emptyCurrencyProvider */
    public function testEmptyCurrencyIsTreatedAsPlnForPlnOrder(string $currency): void
    {
        $this->process($this->order('1000.0000'), $this->notification('1000.00', '1000.00', 'none', 'TRUE', $currency));

        $this->assertCount(1, $this->confirmed);
    }

    public function testMissingCurrencyIsRejectedForNonPlnOrder(): void
    {
        $this->assertRejectedWithoutOrderChange(
            $this->order('1000.0000', null, TpayInterface::CODE, 'EUR'),
            $this->notification('1000.00', '1000.00', 'none', 'TRUE', null),
            'Order currency mismatch'
        );
    }

    /** @dataProvider emptyCurrencyProvider */
    public function testEmptyCurrencyIsRejectedForNonPlnOrder(string $currency): void
    {
        $this->assertRejectedWithoutOrderChange(
            $this->order('1000.0000', null, TpayInterface::CODE, 'EUR'),
            $this->notification('1000.00', '1000.00', 'none', 'TRUE', $currency),
            'Order currency mismatch'
        );
    }

    public static function emptyCurrencyProvider(): array
    {
        return [
            'empty string' => [''],
            'whitespace' => [' '],
        ];
    }

    public function testMatchingNonPlnCurrencyIsAccepted(): void
    {
        $this->process($this->order('1000.0000', null, TpayInterface::CODE, 'EUR'), $this->notification('1000.00', '1000.00', 'none', 'TRUE', 'EUR'));

        $this->assertCount(1, $this->confirmed);
    }

    public function testPlnNotificationForNonPlnOrderIsRejected(): void
    {
        $this->assertRejectedWithoutOrderChange(
            $this->order('1000.0000', null, TpayInterface::CODE, 'EUR'),
            $this->notification('1000.00', '1000.00', 'none', 'TRUE', 'PLN'),
            'Order currency mismatch'
        );
    }

    public function testMissingCurrencyIsRejectedWhenOrderCurrencyIsUnknown(): void
    {
        $this->assertRejectedWithoutOrderChange(
            $this->order('1000.0000', null, TpayInterface::CODE, null),
            $this->notification('1000.00', '1000.00', 'none', 'TRUE', null),
            'Order currency mismatch'
        );
    }

    public function testDifferentCurrencyIsRejected(): void
    {
        $this->assertRejectedWithoutOrderChange($this->order('1000.0000'), $this->notification('1000.00', '1000.00', 'none', 'TRUE', 'EUR'), 'Order currency mismatch');
    }

    public function testCurrencyComparisonIsCaseInsensitive(): void
    {
        $this->process($this->order('1000.0000'), $this->notification('1000.00', '1000.00', 'none', 'TRUE', 'pln'));

        $this->assertCount(1, $this->confirmed);
    }

    public function testAmountsAreComparedExactlyNotAsFloats(): void
    {
        $this->process($this->order('0.3000'), $this->notification('0.30', 0.1 + 0.2, 'none'));

        $this->assertSame([[0.3, 'TR-1234-89012345678901234567890']], $this->confirmed);
    }

    public function testOrderAmountIsComparedInBaseCurrency(): void
    {
        $this->process($this->order('500.0000', '117.6500'), $this->notification('500.00', '500.00', 'none'));

        $this->assertCount(1, $this->confirmed);
    }

    public function testDeclaredAmountMismatchIsRejected(): void
    {
        $this->assertRejectedWithoutOrderChange($this->order('1000.0000'), $this->notification('999.99', '999.99', 'none'), 'Order amount mismatch');
    }

    public function testNotificationForNonTpayOrderIsRejected(): void
    {
        $this->assertRejectedWithoutOrderChange(
            $this->order('1000.0000', null, 'checkmo'),
            $this->notification('1000.00', '1000.00', 'none'),
            'Order was not placed with Tpay payment method'
        );
    }

    public function testTestModeNotificationIsNotConfirmed(): void
    {
        $notification = $this->notification('1000.00', '1000.00', 'none');
        $notification->test_mode->setValue(1);

        $this->process($this->order('1000.0000'), $notification);

        $this->assertSame([], $this->confirmed);
    }

    public function testChargebackIsHandedOverForFullRefund(): void
    {
        $this->tpayService->expects($this->once())
            ->method('handleChargeback')
            ->with('000000042', 'TR-1234-89012345678901234567890');

        $this->process($this->order('1000.0000'), $this->notification('1000.00', '1000.00', 'none', 'CHARGEBACK'));

        $this->assertSame([], $this->confirmed);
    }

    private function assertRejectedWithoutOrderChange(Order $order, BasicPayment $notification, string $message): void
    {
        foreach (['setState', 'setStatus', 'hold', 'addCommentToStatusHistory', 'addStatusToHistory', 'save'] as $method) {
            $order->expects($this->never())->method($method);
        }
        $this->tpayService->expects($this->never())->method('addCommentToHistory');

        try {
            $this->process($order, $notification);
            $this->fail('Notification has been accepted');
        } catch (RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());
        }

        $this->assertSame([], $this->confirmed);
    }

    private function process(Order $order, BasicPayment $notification): void
    {
        $this->tpayService->method('getOrderById')->willReturn($order);

        $tpay = $this->createMock(TpayInterface::class);
        $tpay->method('isCustomerGuest')->willReturn(true);

        $processor = new DefaultNotificationProcessor(
            $this->tpayService,
            $this->createMock(TpayTokensService::class),
            $tpay,
            $this->createMock(LoggerInterface::class),
            new PaymentMethod(),
            new PaidAmountVerifier(new Amount()),
            new Amount()
        );

        $processor->process($notification);
    }

    /** @return MockObject|Order */
    private function order(string $baseGrandTotal, ?string $grandTotal = null, string $method = TpayInterface::CODE, ?string $baseCurrency = 'PLN')
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($method);

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getBaseGrandTotal')->willReturn($baseGrandTotal);
        $order->method('getGrandTotal')->willReturn($grandTotal ?? $baseGrandTotal);
        $order->method('getBaseCurrencyCode')->willReturn($baseCurrency);
        $order->method('getIncrementId')->willReturn('000000042');
        $order->method('getState')->willReturn(Order::STATE_PENDING_PAYMENT);

        return $order;
    }

    private function notification($trAmount, $trPaid, string $trError, string $trStatus = 'TRUE', ?string $currency = 'PLN'): BasicPayment
    {
        $notification = new BasicPayment();
        $notification->id->setValue(1010);
        $notification->tr_id->setValue('TR-1234-89012345678901234567890');
        $notification->tr_crc->setValue(base64_encode('000000042'));
        $notification->tr_amount->setValue((float) $trAmount);
        $notification->tr_paid->setValue((float) $trPaid);
        $notification->tr_status->setValue($trStatus);
        $notification->tr_error->setValue($trError);
        if (null !== $currency) {
            $notification->tr_currency->setValue($currency);
        }
        $notification->test_mode->setValue(0);

        return $notification;
    }
}
