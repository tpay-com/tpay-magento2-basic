<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Notification\Strategy;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Notification\Strategy\CardNotificationProcessor;
use Tpay\Magento2\Notification\Validator\Amount;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Service\TpayTokensService;

class CardNotificationProcessorTest extends TestCase
{
    /** @var MockObject|TpayService */
    private $tpayService;

    /** @var array */
    private $confirmed;

    /** @var array */
    private $comments;

    protected function setUp(): void
    {
        $this->confirmed = [];
        $this->comments = [];
        $this->tpayService = $this->createMock(TpayService::class);
        $this->tpayService->method('confirmPayment')->willReturnCallback(function ($order, $amount, $transactionId) {
            $this->confirmed[] = [$amount, $transactionId];
        });
        $this->tpayService->method('addCommentToHistory')->willReturnCallback(function ($orderId, $comment) {
            $this->comments[] = (string) $comment;
        });
        $payment = $this->createMock(Payment::class);
        $payment->method('getData')->willReturn(['additional_information' => ['card_vendor' => 'visa']]);
        $this->tpayService->method('getPayment')->willReturn($payment);
    }

    public function testCorrectSaleIsConfirmed(): void
    {
        $this->process($this->order(), $this->notification());

        $this->assertSame([[250.0, 'sale-auth-1']], $this->confirmed);
    }

    public function testCardsMethodCodeIsAccepted(): void
    {
        $this->process($this->order('250.0000', 'PLN', 'Tpay_Magento2_Cards'), $this->notification());

        $this->assertCount(1, $this->confirmed);
    }

    public function testTestModeNotificationIsNotConfirmed(): void
    {
        $this->process($this->order(), $this->notification(['test_mode' => 1]));

        $this->assertSame([], $this->confirmed);
        $this->assertCount(1, $this->comments);
    }

    public function testRefundNotificationNeverConfirmsPayment(): void
    {
        $this->process($this->order(), $this->notification(['type' => 'refund']));

        $this->assertSame([], $this->confirmed);
    }

    public function testDeclinedSaleIsNotConfirmed(): void
    {
        $this->process($this->order(), $this->notification(['status' => 'declined']));

        $this->assertSame([], $this->confirmed);
    }

    public function testCurrencyMismatchIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Order currency mismatch');

        $this->process($this->order(), $this->notification(['currency' => 348]));
    }

    public function testMissingCurrencyIsRejected(): void
    {
        $notification = $this->notification();
        unset($notification['currency']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Order currency mismatch');

        $this->process($this->order(), $notification);
    }

    public function testAmountMismatchIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Order amount mismatch');

        $this->process($this->order(), $this->notification(['amount' => 249.99]));
    }

    public function testOrderPaidWithOfflineMethodIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Order was not placed with Tpay card payment method');

        $this->process($this->order('250.0000', 'PLN', 'checkmo'), $this->notification());
    }

    public function testInvalidOrderIdIsRejected(): void
    {
        $this->expectException(RuntimeException::class);

        $this->process($this->order(), $this->notification(['order_id' => '%%%']));
    }

    private function process(Order $order, array $notification): void
    {
        $this->tpayService->method('getOrderById')->willReturn($order);

        $config = $this->createMock(TpayConfigInterface::class);
        $config->method('getCardSaveEnabled')->willReturn(false);

        $processor = new CardNotificationProcessor(
            $config,
            $this->tpayService,
            $this->createMock(TpayTokensService::class),
            $this->createMock(TpayInterface::class),
            $this->createMock(LoggerInterface::class),
            new PaymentMethod(),
            new Amount()
        );

        $processor->process($notification);
    }

    /** @return MockObject|Order */
    private function order(string $baseGrandTotal = '250.0000', string $baseCurrency = 'PLN', string $method = TpayInterface::CODE)
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($method);

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getBaseGrandTotal')->willReturn($baseGrandTotal);
        $order->method('getBaseCurrencyCode')->willReturn($baseCurrency);
        $order->method('getIncrementId')->willReturn('000000042');

        return $order;
    }

    private function notification(array $override = []): array
    {
        return $override + [
            'type' => 'sale',
            'status' => 'correct',
            'order_id' => base64_encode('000000042'),
            'sale_auth' => 'sale-auth-1',
            'card' => '****1111',
            'amount' => 250.0,
            'currency' => 985,
            'date' => '2026-12-07 12:00:00',
            'sign' => str_repeat('a', 40),
        ];
    }
}
