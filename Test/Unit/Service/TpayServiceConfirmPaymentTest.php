<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Service;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Service\InvoiceService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tpay\Magento2\Helper\OrderResolver;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Test\Unit\Fixtures\OrderLockTrait;
use Tpay\Magento2\Validator\OrderPaymentState;

require_once __DIR__.'/../Fixtures/GeneratedFactories.php';

class TpayServiceConfirmPaymentTest extends TestCase
{
    use OrderLockTrait;

    /** @var string[] */
    private $calls = [];

    /** @var MockObject|OrderRepositoryInterface */
    private $orderRepository;

    /** @var bool */
    private $lockAcquired = true;

    /** @var bool */
    private $orderExists = true;

    /** @var bool */
    private $freshCanInvoice = true;

    /** @var null|LoggerInterface|MockObject */
    private $logger;

    /** @var null|MockObject|Payment payment of the order re-read under the lock */
    private $freshPayment;

    protected function setUp(): void
    {
        $this->calls = [];
        $this->logger = null;
        $this->freshPayment = null;

        $this->lockAcquired = true;
        $this->orderExists = true;

        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
    }

    public function testConcurrentlyInvoicedOrderIsNotInvoicedAgain(): void
    {
        [$staleOrder, $stalePayment] = $this->order(true);
        $this->freshCanInvoice = false;

        $stalePayment->expects($this->never())->method('registerCaptureNotification');
        $this->orderRepository->expects($this->never())->method('save');

        $this->service()->confirmPayment($staleOrder, 100.0, 'TR-1', []);

        $this->assertSame(['lock', 'load', 'unlock'], $this->calls);
    }

    public function testInvoiceableOrderIsCapturedUnderOrderLockOnTheFreshOrder(): void
    {
        [$staleOrder, $stalePayment] = $this->order(true);
        $stalePayment->expects($this->never())->method('registerCaptureNotification');
        $freshPayment = $this->createMock(Payment::class);
        $this->freshPayment = $freshPayment;

        $freshPayment->expects($this->once())->method('setTransactionId')->with('TR-1');
        $freshPayment->expects($this->once())->method('registerCaptureNotification')->with(100.0)->willReturnCallback(function () use ($freshPayment) {
            $this->calls[] = 'capture';

            return $freshPayment;
        });
        $this->orderRepository->expects($this->once())->method('save')->willReturnCallback(function ($order) use ($staleOrder) {
            $this->assertNotSame($staleOrder, $order, 'the stale copy must not be saved');
            $this->assertSame($this->freshPayment, $order->getPayment());
            $this->calls[] = 'save';

            return $order;
        });

        $this->service()->confirmPayment($staleOrder, 100.0, 'TR-1', []);

        $this->assertSame(['lock', 'load', 'capture', 'save', 'unlock'], $this->calls);
    }

    public function testFailureReleasesTheLockAndIsRethrown(): void
    {
        [$order] = $this->order(true);
        $this->orderRepository->method('save')->willThrowException(new RuntimeException('db error'));

        try {
            $this->service()->confirmPayment($order, 100.0, 'TR-1', []);
            $this->fail('Exception expected');
        } catch (RuntimeException $e) {
            $this->assertSame('db error', $e->getMessage());
        }

        $this->assertSame(['lock', 'load', 'unlock'], $this->calls);
    }

    public function testOrderLockedByAnotherProcessIsNotCaptured(): void
    {
        [$order, $payment] = $this->order(true);
        $this->lockAcquired = false;
        $payment->expects($this->never())->method('registerCaptureNotification');
        $this->orderRepository->expects($this->never())->method('save');

        try {
            $this->service()->confirmPayment($order, 100.0, 'TR-1', []);
            $this->fail('LocalizedException expected');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('being processed', $e->getMessage());
        }

        $this->assertSame(['lock'], $this->calls);
    }

    public function testDeletedOrderIsNotCaptured(): void
    {
        [$order, $payment] = $this->order(true);
        $this->orderExists = false;
        $payment->expects($this->never())->method('registerCaptureNotification');
        $this->orderRepository->expects($this->never())->method('save');

        $this->service()->confirmPayment($order, 100.0, 'TR-1', []);

        $this->assertSame(['lock', 'load', 'unlock'], $this->calls);
    }

    public function testAlreadyInvoicedOrderDoesNotTakeTheLock(): void
    {
        [$order, $payment] = $this->order(false);
        $payment->expects($this->never())->method('registerCaptureNotification');

        $this->service()->confirmPayment($order, 100.0, 'TR-1', []);

        $this->assertSame([], $this->calls);
    }

    public function testPaymentForOrderPaidWithAnotherTransactionIsLogged(): void
    {
        [$order, $payment] = $this->order(false);
        $payment->method('getLastTransId')->willReturn('TR-1');
        $order->method('getIncrementId')->willReturn('000000100');
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->once())->method('warning')->with(
            $this->stringContains('cannot be invoiced'),
            ['order' => '000000100', 'transaction' => 'TR-2', 'amount' => 100.0]
        );

        $this->service()->confirmPayment($order, 100.0, 'TR-2', []);
    }

    public function testRepeatedNotificationOfThePayingTransactionIsNotLogged(): void
    {
        [$order, $payment] = $this->order(false);
        $payment->method('getLastTransId')->willReturn('TR-1');
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects($this->never())->method('warning');

        $this->service()->confirmPayment($order, 100.0, 'TR-1', []);
    }

    /** @return array{0: MockObject&Order, 1: MockObject&Payment} */
    private function order(bool $canInvoice): array
    {
        $payment = $this->createMock(Payment::class);
        $order = $this->createMock(Order::class);
        $order->method('canInvoice')->willReturn($canInvoice);
        $order->method('getEntityId')->willReturn(100);
        $order->method('getPayment')->willReturn($payment);

        return [$order, $payment];
    }

    private function service(): TpayService
    {
        $fresh = $this->createMock(Order::class);
        $fresh->method('getEntityId')->willReturn(100);
        $fresh->method('canInvoice')->willReturnCallback(function () {
            return $this->freshCanInvoice;
        });
        $fresh->method('getPayment')->willReturn($this->freshPayment ?: $this->createMock(Payment::class));

        $this->stubFreshOrder($this->orderRepository, $this->orderExists ? $fresh : null, $this->calls);

        return new TpayService(
            $this->orderRepository,
            $this->createMock(OrderPaymentRepositoryInterface::class),
            $this->createMock(InvoiceService::class),
            $this->createMock(OrderResolver::class),
            new OrderPaymentState(new PaymentMethod()),
            $this->orderLock($this->calls, $this->lockAcquired),
            $this->orderSearchCriteriaBuilder(),
            $this->createMock(OrderStatusHistoryRepositoryInterface::class),
            $this->logger ?: $this->createMock(LoggerInterface::class)
        );
    }
}
