<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Service;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Order\Status\History;
use Magento\Sales\Model\Service\InvoiceService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Tpay\Magento2\Helper\OrderResolver;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Test\Unit\Fixtures\OrderLockTrait;
use Tpay\Magento2\Validator\OrderPaymentState;

require_once __DIR__.'/../Fixtures/GeneratedFactories.php';

class TpayServiceStaleOrderTest extends TestCase
{
    use OrderLockTrait;

    private const INCREMENT_ID = '000000100';

    /** @var string[] */
    private $calls = [];

    /** @var MockObject|OrderRepositoryInterface */
    private $orderRepository;

    /** @var MockObject|OrderPaymentRepositoryInterface */
    private $paymentRepository;

    /** @var MockObject|OrderStatusHistoryRepositoryInterface */
    private $historyRepository;

    protected function setUp(): void
    {
        $this->calls = [];
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->orderRepository->method('save')->willReturnCallback(function ($order) {
            $this->calls[] = 'saveOrder';

            return $order;
        });
        $this->paymentRepository = $this->createMock(OrderPaymentRepositoryInterface::class);
        $this->paymentRepository->method('save')->willReturnCallback(function ($payment) {
            $this->calls[] = 'savePayment';

            return $payment;
        });
        $this->historyRepository = $this->createMock(OrderStatusHistoryRepositoryInterface::class);
    }

    public function testPendingPaymentResetIsRefusedWhenOrderWasPaidMeanwhile(): void
    {
        $stale = $this->order(Order::STATE_NEW, 0.0);
        $stale->expects($this->never())->method('setTotalPaid');
        $fresh = $this->order(Order::STATE_PROCESSING, 100.0);

        try {
            $this->service($stale, $fresh)->setOrderStatePendingPayment(self::INCREMENT_ID, false);
            $this->fail('LocalizedException expected');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString(self::INCREMENT_ID, $e->getMessage());
        }

        $this->assertSame(['lock', 'load', 'unlock'], $this->calls);
    }

    public function testPendingPaymentResetIsWrittenOnTheFreshOrderInsideTheLock(): void
    {
        $stale = $this->order(Order::STATE_NEW, 0.0);
        $stale->expects($this->never())->method('setTotalPaid');
        $fresh = $this->order(Order::STATE_NEW, 0.0);
        foreach (['setBaseTotalPaid', 'setState', 'addStatusToHistory'] as $method) {
            $fresh->method($method)->willReturnSelf();
        }
        $fresh->expects($this->once())->method('setTotalPaid')->with(0.00)->willReturnSelf();
        $fresh->method('getGrandTotal')->willReturn(23.5);
        $fresh->expects($this->once())->method('setTotalDue')->with(23.5)->willReturnSelf();
        $fresh->expects($this->once())->method('setBaseTotalDue')->with(100.0)->willReturnSelf();
        $this->orderRepository->expects($this->once())->method('save')->with($this->identicalTo($fresh))->willReturnArgument(0);

        $result = $this->service($stale, $fresh)->setOrderStatePendingPayment(self::INCREMENT_ID, false);

        $this->assertSame($fresh, $result);
        $this->assertSame(['lock', 'load', 'saveOrder', 'unlock'], $this->calls);
    }

    public function testNestedLockOfTheSameOrderIsReentrant(): void
    {
        $order = $this->order(Order::STATE_PENDING_PAYMENT, 0.0);
        $service = $this->service($order, $order);

        $saved = $service->withOrderLock(self::INCREMENT_ID, function (?Order $fresh) use ($service): bool {
            $this->assertNotNull($fresh);

            return $service->savePaymentAdditionalInformation(self::INCREMENT_ID, ['transaction_id' => 'ta_NEW']);
        });

        $this->assertTrue($saved);
        $this->assertSame(['lock', 'load', 'load', 'savePayment', 'unlock'], $this->calls);
    }

    public function testCommentDoesNotSaveTheWholeOrder(): void
    {
        $order = $this->order(Order::STATE_PENDING_PAYMENT, 0.0);
        $history = $this->createMock(History::class);
        $order->expects($this->once())->method('addCommentToStatusHistory')->with('Transaction title TR-1')->willReturn($history);
        $history->expects($this->once())->method('setParentId')->with(100)->willReturnSelf();
        $this->historyRepository->expects($this->once())->method('save')->with($history);
        $this->orderRepository->expects($this->never())->method('save');

        $this->service($order, $order)->addCommentToHistory(self::INCREMENT_ID, 'Transaction title TR-1');
    }

    public function testNewTransactionIdIsNotStoredForOrderPaidMeanwhile(): void
    {
        $stale = $this->order(Order::STATE_PENDING_PAYMENT, 0.0, ['transaction_id' => 'ta_PAID']);
        $fresh = $this->order(Order::STATE_PROCESSING, 100.0, ['transaction_id' => 'ta_PAID']);

        $this->assertFalse($this->service($stale, $fresh)->savePaymentAdditionalInformation(self::INCREMENT_ID, ['transaction_id' => 'ta_NEW']));

        $this->assertSame('ta_PAID', $fresh->getPayment()->getAdditionalInformation('transaction_id'));
        $this->assertSame('ta_PAID', $stale->getPayment()->getAdditionalInformation('transaction_id'));
        $this->assertNotContains('savePayment', $this->calls);
        $this->assertNotContains('saveOrder', $this->calls);
    }

    public function testValuesAreStoredOnFreshPaymentAndMirroredToRequestCopy(): void
    {
        $stale = $this->order(Order::STATE_PENDING_PAYMENT, 0.0, ['transaction_id' => 'ta_OLD']);
        $fresh = $this->order(Order::STATE_PENDING_PAYMENT, 0.0, ['transaction_id' => 'ta_OLD', 'captured_meanwhile' => 'x']);

        $this->assertTrue($this->service($stale, $fresh)->savePaymentAdditionalInformation(self::INCREMENT_ID, ['transaction_id' => 'ta_NEW']));

        $this->assertSame(['lock', 'load', 'savePayment', 'unlock'], $this->calls);
        $this->assertSame(['transaction_id' => 'ta_NEW', 'captured_meanwhile' => 'x'], $fresh->getPayment()->getAdditionalInformation());
        $this->assertSame('ta_NEW', $stale->getPayment()->getAdditionalInformation('transaction_id'));
    }

    public function testOnlyIfEmptyKeyMakesTheMarkerAtomic(): void
    {
        $stale = $this->order(Order::STATE_PENDING_PAYMENT, 0.0);
        $fresh = $this->order(Order::STATE_PENDING_PAYMENT, 0.0, ['card_payment_attempted' => true]);

        $this->assertFalse($this->service($stale, $fresh)->savePaymentAdditionalInformation(self::INCREMENT_ID, ['card_payment_attempted' => true], 'card_payment_attempted'));
        $this->assertNotContains('savePayment', $this->calls);
    }

    public function testNothingIsStoredForMissingOrder(): void
    {
        $stale = $this->order(Order::STATE_PENDING_PAYMENT, 0.0);

        $this->assertFalse($this->service($stale, null)->savePaymentAdditionalInformation(self::INCREMENT_ID, ['transaction_id' => 'ta_NEW']));
        $this->assertSame(['lock', 'load', 'unlock'], $this->calls);
    }

    /** @return MockObject&Order */
    private function order(string $state, float $totalPaid, array $additional = []): Order
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn('Tpay_Magento2');
        $payment->method('getAdditionalInformation')->willReturnCallback(function ($key = null) use (&$additional) {
            return null === $key ? $additional : ($additional[$key] ?? null);
        });
        $payment->method('setAdditionalInformation')->willReturnCallback(function ($key, $value = null) use (&$additional, $payment) {
            $additional[$key] = $value;

            return $payment;
        });

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getState')->willReturn($state);
        $order->method('getTotalPaid')->willReturn($totalPaid);
        $order->method('getBaseTotalPaid')->willReturn($totalPaid);
        $order->method('canInvoice')->willReturn(0.0 === $totalPaid);
        $order->method('getEntityId')->willReturn(100);
        $order->method('getIncrementId')->willReturn(self::INCREMENT_ID);
        $order->method('getBaseGrandTotal')->willReturn(100.0);

        return $order;
    }

    private function service(Order $requestCopy, ?Order $fresh): TpayService
    {
        $resolver = $this->createMock(OrderResolver::class);
        $resolver->method('getOrderByIncrementId')->willReturn($requestCopy);

        $this->stubFreshOrder($this->orderRepository, $fresh, $this->calls);

        return new TpayService(
            $this->orderRepository,
            $this->paymentRepository,
            $this->createMock(InvoiceService::class),
            $resolver,
            new OrderPaymentState(new PaymentMethod()),
            $this->orderLock($this->calls),
            $this->orderSearchCriteriaBuilder(),
            $this->historyRepository,
            $this->createMock(LoggerInterface::class)
        );
    }
}
