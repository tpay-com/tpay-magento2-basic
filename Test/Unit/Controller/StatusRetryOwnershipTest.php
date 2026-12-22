<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Controller;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\HTTP\PhpEnvironment\Response;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Magento\Framework\Translate\InlineInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Controller\Tpay\Retry;
use Tpay\Magento2\Controller\Tpay\Status;
use Tpay\Magento2\Model\ApiFacade\Transaction\TransactionApiFacade;
use Tpay\Magento2\Model\TpayPayment;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Validator\OrderOwnership;
use Tpay\Magento2\Validator\OrderPaymentState;

require_once __DIR__.'/../Fixtures/GeneratedFactories.php';

class StatusRetryOwnershipTest extends TestCase
{
    private const ORDER_ENTITY_ID = 15;
    private const INCREMENT_ID = '000000015';
    private const TRANSACTION_ID = 'ta_abc123xyz';

    /** @var array<string, mixed> */
    private $params = [];

    /** @var CheckoutSession|MockObject */
    private $checkoutSession;

    /** @var CustomerSession|MockObject */
    private $customerSession;

    /** @var MockObject|TransactionApiFacade */
    private $transactionApi;

    /** @var MockObject|OrderRepositoryInterface */
    private $orderRepository;

    /** @var null|string */
    private $sessionLastRealOrderId;

    /** @var array<string, mixed> */
    private $sessionWrites = [];

    /** @var MockObject|TpayService */
    private $tpayService;

    /** @var string */
    private $orderState = Order::STATE_PENDING_PAYMENT;

    /** @var float */
    private $orderTotalPaid = 0.0;

    /** @var int */
    private $locks = 0;

    /** @var null|array{0: string, 1: float} state and total paid of the order re-read under the lock */
    private $freshOrderState;

    protected function setUp(): void
    {
        $this->params = ['order_id' => (string) self::ORDER_ENTITY_ID, 'transaction_id' => self::TRANSACTION_ID];
        $this->sessionLastRealOrderId = null;
        $this->sessionWrites = [];

        $this->checkoutSession = $this->getMockBuilder(CheckoutSession::class)
            ->disableOriginalConstructor()
            ->addMethods(['getLastRealOrderId', 'setLastRealOrderId', 'setLastSuccessQuoteId', 'setLastQuoteId', 'setLastOrderId'])
            ->getMock();
        $this->checkoutSession->method('getLastRealOrderId')->willReturnCallback(function () {
            return $this->sessionLastRealOrderId;
        });
        foreach (['setLastRealOrderId', 'setLastSuccessQuoteId', 'setLastQuoteId', 'setLastOrderId'] as $setter) {
            $this->checkoutSession->method($setter)->willReturnCallback(function ($value) use ($setter) {
                $this->sessionWrites[$setter] = $value;

                return $this->checkoutSession;
            });
        }

        $this->customerSession = $this->createMock(CustomerSession::class);
        $this->transactionApi = $this->createMock(TransactionApiFacade::class);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->orderState = Order::STATE_PENDING_PAYMENT;
        $this->orderTotalPaid = 0.0;
        $this->tpayService = $this->createMock(TpayService::class);
        $this->locks = 0;
        $this->freshOrderState = null;
        $this->tpayService->method('withOrderLock')->willReturnCallback(function (string $orderId, callable $callback) {
            $this->assertSame(self::INCREMENT_ID, $orderId);
            $this->locks++;
            $fresh = $this->orderRepository->get(self::ORDER_ENTITY_ID);
            if (null !== $this->freshOrderState) {
                [$this->orderState, $this->orderTotalPaid] = $this->freshOrderState;
            }

            return $callback($fresh);
        });
    }

    public function testRetryOfOrderPaidBeforeTheLockDoesNotCreateTransaction(): void
    {
        $this->givenOrder(true, null, self::TRANSACTION_ID);
        $this->sessionLastRealOrderId = self::INCREMENT_ID;
        $this->freshOrderState = [Order::STATE_PROCESSING, 100.0];
        $this->expectNoRetrySideEffects();
        $this->tpayService->expects($this->never())->method('savePaymentAdditionalInformation');

        $this->assertSame(['status' => 'success'], $this->render($this->retry()->execute()));
        $this->assertSame(1, $this->locks);
    }

    public function testBlikAttemptIsCountedUnderTheLockBeforeTheCodeIsSent(): void
    {
        $this->givenOrder(true, null, self::TRANSACTION_ID, ['payment_attempts_count' => 2]);
        $this->sessionLastRealOrderId = self::INCREMENT_ID;
        $this->params['blikCode'] = '123456';
        $calls = [];
        $this->transactionApi->method('getStatus')->willReturn(['status' => 'pending']);
        $this->tpayService->expects($this->once())->method('savePaymentAdditionalInformation')
            ->with(self::INCREMENT_ID, ['payment_attempts_count' => 3])
            ->willReturnCallback(function () use (&$calls) {
                $calls[] = 'count';

                return true;
            });
        $this->transactionApi->expects($this->once())->method('blik')->with(self::TRANSACTION_ID, '123456', null)
            ->willReturnCallback(function () use (&$calls) {
                $calls[] = 'blik';

                return ['result' => 'success'];
            });

        $this->assertSame(['status' => 'wait', 'disableBlik' => false], $this->render($this->retry()->execute()));
        $this->assertSame(['count', 'blik'], $calls);
        $this->assertSame(1, $this->locks);
    }

    public function testBlikCodeIsNotSentWhenTheAttemptCannotBeCounted(): void
    {
        $this->givenOrder(true, null, self::TRANSACTION_ID);
        $this->sessionLastRealOrderId = self::INCREMENT_ID;
        $this->params['blikCode'] = '123456';
        $this->transactionApi->method('getStatus')->willReturn(['status' => 'pending']);
        $this->tpayService->method('savePaymentAdditionalInformation')->willReturn(false);
        $this->transactionApi->expects($this->never())->method('blik');

        $this->assertSame(['status' => 'error'], $this->render($this->retry()->execute()));
    }

    public function testBlikCodeSentAsArrayDoesNotBreakTheRequest(): void
    {
        $this->givenOrder(true, null, self::TRANSACTION_ID);
        $this->sessionLastRealOrderId = self::INCREMENT_ID;
        $this->params['blikCode'] = ['123456'];
        $this->transactionApi->method('getStatus')->willReturn(['status' => 'pending']);
        $this->transactionApi->expects($this->never())->method('blik');
        $this->transactionApi->method('originApiFieldCorrect')->willReturnArgument(0);
        $this->transactionApi->method('createTransaction')->willReturn([
            'transactionId' => 'ta_new', 'title' => 'TR-NEW', 'transactionPaymentUrl' => 'https://secure.tpay.com/?title=TR-NEW',
        ]);
        $this->tpayService->method('savePaymentAdditionalInformation')->willReturn(true);

        $this->assertSame(['redirect' => 'https://secure.tpay.com/?title=TR-NEW'], $this->render($this->retry()->execute()));
    }

    public function testRetryFromForeignGuestSessionIsRejectedWithoutSideEffects(): void
    {
        $this->givenOrder(true, null, self::TRANSACTION_ID);
        $this->sessionLastRealOrderId = '000000999';
        $this->expectNoRetrySideEffects();

        $this->assertRejected($this->retry()->execute());
        $this->assertSame([], $this->sessionWrites);
    }

    public function testRetryByAnotherLoggedInCustomerIsRejected(): void
    {
        $this->givenOrder(false, 7, self::TRANSACTION_ID);
        $this->customerSession->method('isLoggedIn')->willReturn(true);
        $this->customerSession->method('getCustomerId')->willReturn(8);
        $this->expectNoRetrySideEffects();

        $this->assertRejected($this->retry()->execute());
        $this->assertSame([], $this->sessionWrites);
    }

    public function testRetryOfGuestOrderIsNotAuthorizedByCustomerIdAlone(): void
    {
        $this->givenOrder(true, null, self::TRANSACTION_ID);
        $this->customerSession->method('isLoggedIn')->willReturn(true);
        $this->customerSession->method('getCustomerId')->willReturn(null);
        $this->expectNoRetrySideEffects();

        $this->assertRejected($this->retry()->execute());
    }

    public function testRetryWithoutTransactionIdIsRejectedCleanly(): void
    {
        $this->givenOrder(true, null, null);
        $this->sessionLastRealOrderId = self::INCREMENT_ID;
        unset($this->params['transaction_id']);
        $this->expectNoRetrySideEffects();

        $this->assertRejected($this->retry()->execute());
    }

    public function testRetryWithWrongTransactionIdIsRejected(): void
    {
        $this->givenOrder(true, null, self::TRANSACTION_ID);
        $this->sessionLastRealOrderId = self::INCREMENT_ID;
        $this->params['transaction_id'] = 'ta_other';
        $this->expectNoRetrySideEffects();

        $this->assertRejected($this->retry()->execute());
    }

    public function testRetryOfUnknownOrderIsRejected(): void
    {
        $this->orderRepository->method('get')->willThrowException(new NoSuchEntityException());
        $this->params['order_id'] = '404';
        $this->expectNoRetrySideEffects();

        $this->assertRejected($this->retry()->execute());
    }

    public function testRetryInOwnCheckoutSessionCreatesNewTransaction(): void
    {
        $this->givenOrder(true, null, self::TRANSACTION_ID);
        $this->sessionLastRealOrderId = self::INCREMENT_ID;
        $this->transactionApi->method('getStatus')->willReturn(['status' => 'pending', 'payments' => ['attempts' => []]]);
        $this->transactionApi->expects($this->once())->method('cancel')->with(self::TRANSACTION_ID);
        $this->transactionApi->method('originApiFieldCorrect')->willReturnArgument(0);
        $this->transactionApi->expects($this->once())->method('createTransaction')->willReturn([
            'transactionId' => 'ta_new',
            'title' => 'TR-NEW',
            'transactionPaymentUrl' => 'https://secure.tpay.com/?title=TR-NEW',
        ]);
        $this->tpayService->expects($this->once())->method('savePaymentAdditionalInformation')
            ->with(self::INCREMENT_ID, ['transaction_id' => 'ta_new', 'old_transaction_id' => self::TRANSACTION_ID])
            ->willReturn(true);

        $body = $this->render($this->retry()->execute());

        $this->assertSame(['redirect' => 'https://secure.tpay.com/?title=TR-NEW'], $body);
        $this->assertSame(self::INCREMENT_ID, $this->sessionWrites['setLastRealOrderId']);
        $this->assertSame(self::ORDER_ENTITY_ID, $this->sessionWrites['setLastOrderId']);
    }

    public function testRetryOfPaidOrderDoesNotCreateTransaction(): void
    {
        $this->orderState = Order::STATE_PROCESSING;
        $this->orderTotalPaid = 100.0;
        $this->givenOrder(true, null, self::TRANSACTION_ID);
        $this->sessionLastRealOrderId = self::INCREMENT_ID;
        $this->expectNoRetrySideEffects();
        $this->tpayService->expects($this->never())->method('savePaymentAdditionalInformation');

        $this->assertSame(['status' => 'success'], $this->render($this->retry()->execute()));
        $this->assertSame([], $this->sessionWrites);
    }

    public function testRetryDoesNotStoreNewTransactionWhenOrderWasPaidMeanwhile(): void
    {
        $this->givenOrder(true, null, self::TRANSACTION_ID);
        $this->sessionLastRealOrderId = self::INCREMENT_ID;
        $this->transactionApi->method('getStatus')->willReturn(['status' => 'pending']);
        $this->transactionApi->method('originApiFieldCorrect')->willReturnArgument(0);
        $this->transactionApi->method('createTransaction')->willReturn([
            'transactionId' => 'ta_new', 'title' => 'TR-NEW', 'transactionPaymentUrl' => 'https://secure.tpay.com/?title=TR-NEW',
        ]);
        $this->tpayService->expects($this->once())->method('savePaymentAdditionalInformation')
            ->with(self::INCREMENT_ID, ['transaction_id' => 'ta_new', 'old_transaction_id' => self::TRANSACTION_ID])
            ->willReturn(false);
        $this->tpayService->expects($this->never())->method('saveOrderPayment');
        $this->tpayService->expects($this->never())->method('addCommentToHistory');

        $this->assertSame(['status' => 'success'], $this->render($this->retry()->execute()));
        $this->assertSame([], $this->sessionWrites);
    }

    public function testRetryByLoggedInOwnerIsAllowed(): void
    {
        $this->givenOrder(false, 7, self::TRANSACTION_ID);
        $this->customerSession->method('isLoggedIn')->willReturn(true);
        $this->customerSession->method('getCustomerId')->willReturn('7');
        $this->transactionApi->expects($this->once())->method('getStatus')->willReturn(['status' => 'correct']);

        $this->assertSame(['status' => 'success'], $this->render($this->retry()->execute()));
    }

    public function testStatusFromForeignSessionIsRejected(): void
    {
        $this->givenOrder(true, null, self::TRANSACTION_ID);
        $this->sessionLastRealOrderId = null;
        $this->transactionApi->expects($this->never())->method('getStatus');

        $this->assertRejected($this->status()->execute());
    }

    public function testStatusWithoutTransactionIdIsRejectedCleanly(): void
    {
        $this->givenOrder(true, null, null);
        $this->sessionLastRealOrderId = self::INCREMENT_ID;
        $this->params['transaction_id'] = '';
        $this->transactionApi->expects($this->never())->method('getStatus');

        $this->assertRejected($this->status()->execute());
    }

    public function testStatusInOwnCheckoutSessionIsReturned(): void
    {
        $this->givenOrder(true, null, self::TRANSACTION_ID);
        $this->sessionLastRealOrderId = self::INCREMENT_ID;
        $this->transactionApi->expects($this->once())->method('getStatus')->with(self::TRANSACTION_ID)->willReturn(['status' => 'paid']);

        $this->assertSame(['status' => 'success'], $this->render($this->status()->execute()));
    }

    private function expectNoRetrySideEffects(): void
    {
        $this->transactionApi->expects($this->never())->method('getStatus');
        $this->transactionApi->expects($this->never())->method('cancel');
        $this->transactionApi->expects($this->never())->method('blik');
        $this->transactionApi->expects($this->never())->method('createTransaction');
    }

    private function assertRejected(ResultInterface $result): void
    {
        $response = new Response();
        $result->renderResult($response);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['error' => true], json_decode((string) $response->getBody(), true));
    }

    private function render(ResultInterface $result): array
    {
        $response = new Response();
        $result->renderResult($response);
        $this->assertSame(200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true);
    }

    private function givenOrder(bool $guest, ?int $customerId, ?string $transactionId, array $additional = []): void
    {
        $additional += null === $transactionId ? [] : ['transaction_id' => $transactionId];
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn('Tpay_Magento2');
        $payment->method('getAdditionalInformation')->willReturnCallback(function ($key = null) use ($additional) {
            return null === $key ? $additional : ($additional[$key] ?? null);
        });

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getIncrementId')->willReturn(self::INCREMENT_ID);
        $order->method('getEntityId')->willReturn(self::ORDER_ENTITY_ID);
        $order->method('getCustomerIsGuest')->willReturn($guest ? 1 : 0);
        $order->method('getCustomerId')->willReturn($customerId);
        $order->method('getQuoteId')->willReturn(33);
        $order->method('getState')->willReturnCallback(function () {
            return $this->orderState;
        });
        $order->method('getTotalPaid')->willReturnCallback(function () {
            return $this->orderTotalPaid;
        });
        $order->method('getBaseTotalPaid')->willReturnCallback(function () {
            return $this->orderTotalPaid;
        });
        $order->method('canInvoice')->willReturnCallback(function () {
            return 0.0 === $this->orderTotalPaid;
        });

        $this->orderRepository->method('get')->with(self::ORDER_ENTITY_ID)->willReturn($order);
    }

    private function request(): Http
    {
        $request = $this->createMock(Http::class);
        $request->method('getParam')->willReturnCallback(function ($key, $default = null) {
            return $this->params[$key] ?? $default;
        });

        return $request;
    }

    private function jsonFactory(): JsonFactory
    {
        $factory = $this->createMock(JsonFactory::class);
        $factory->method('create')->willReturnCallback(function () {
            return new Json($this->createMock(InlineInterface::class), new JsonSerializer());
        });

        return $factory;
    }

    private function retry(): Retry
    {
        $tpay = $this->createMock(TpayPayment::class);
        $tpay->method('getTpayFormData')->willReturn(['amount' => 100.0]);

        return new Retry(
            $this->jsonFactory(),
            $this->orderRepository,
            $this->transactionApi,
            $this->request(),
            $tpay,
            $this->tpayService,
            $this->checkoutSession,
            new OrderOwnership(),
            new OrderPaymentState(new PaymentMethod()),
            $this->customerSession
        );
    }

    private function status(): Status
    {
        return new Status(
            $this->jsonFactory(),
            $this->orderRepository,
            $this->transactionApi,
            $this->request(),
            new OrderOwnership(),
            $this->checkoutSession,
            $this->customerSession
        );
    }
}
