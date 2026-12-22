<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Controller;

use ErrorException;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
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
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Controller\Tpay\CardPayment;
use Tpay\Magento2\Controller\Tpay\Create;
use Tpay\Magento2\Controller\Tpay\Redirect;
use Tpay\Magento2\Helper\OrderResolver;
use Tpay\Magento2\Model\ApiFacade\CardTransaction\CardApiFacade;
use Tpay\Magento2\Model\ApiFacade\Transaction\TransactionApiFacade;
use Tpay\Magento2\Model\TpayPayment;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Provider\ConfigurationProvider;
use Tpay\Magento2\Service\RedirectHandler;
use Tpay\Magento2\Service\TpayAliasServiceInterface;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Test\Unit\Fixtures\OrderLockTrait;
use Tpay\Magento2\Validator\AdditionalPaymentInfoValidator;
use Tpay\Magento2\Validator\OrderPaymentState;
use Tpay\Magento2\Validator\PaymentRedirectToken;
use UnexpectedValueException;

require_once __DIR__.'/../Fixtures/GeneratedFactories.php';

class PaymentStartGuardTest extends TestCase
{
    use OrderLockTrait;

    private const INCREMENT_ID = '000000100';

    /** @var MockObject|TpayService */
    private $tpayService;

    /** @var MockObject|RedirectHandler */
    private $redirect;

    /** @var string[] */
    private $redirects = [];

    /** @var MockObject|Session */
    private $checkoutSession;

    /** @var MockObject|TransactionApiFacade */
    private $transactionApi;

    /** @var null|MockObject|Order order re-read under the lock, when it differs from the one loaded before */
    private $freshOrder;

    protected function setUp(): void
    {
        $this->redirects = [];
        $this->freshOrder = null;
        $this->tpayService = $this->createMock(TpayService::class);
        $this->tpayService->method('withOrderLock')->willReturnCallback(function (string $orderId, callable $callback) {
            $this->redirects[] = 'lock';

            return $callback($this->freshOrder ?: $this->tpayService->getOrderById($orderId));
        });
        $this->transactionApi = $this->createMock(TransactionApiFacade::class);
        $this->checkoutSession = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getLastRealOrder'])
            ->addMethods(['getLastRealOrderId', 'unsQuoteId'])
            ->getMock();
        $this->checkoutSession->method('getLastRealOrderId')->willReturn(self::INCREMENT_ID);

        $this->redirect = $this->createMock(RedirectHandler::class);
        foreach (['redirectCreate', 'redirectCardPayment', 'redirectCheckoutCart', 'redirectError', 'redirectSuccess', 'redirectCheckoutSuccess'] as $method) {
            $this->redirect->method($method)->willReturnCallback(function () use ($method) {
                $this->redirects[] = $method;

                return $this->createMock(ResultInterface::class);
            });
        }
        $this->redirect->method('redirectTransaction')->willReturnCallback(function ($url) {
            $this->redirects[] = 'redirectTransaction:'.$url;

            return $this->createMock(ResultInterface::class);
        });
    }

    /** @dataProvider notStartableOrders */
    public function testRedirectDoesNotResetNotStartableOrder(string $state, float $totalPaid, bool $canInvoice, string $method): void
    {
        $order = $this->order($state, $totalPaid, $canInvoice, ['transaction_id' => 'ta_PAID1'], $method);
        $this->checkoutSession->method('getLastRealOrder')->willReturn($order);
        $this->tpayService->expects($this->never())->method('setOrderStatePendingPayment');

        $this->redirectController()->execute();

        $this->assertNotContains('redirectCreate', $this->redirects);
        $this->assertNotContains('redirectCardPayment', $this->redirects);
    }

    public function testRedirectOfPaidOrderGoesToSuccessPage(): void
    {
        $this->checkoutSession->method('getLastRealOrder')->willReturn($this->order(Order::STATE_PROCESSING, 100.0, false));

        $this->redirectController()->execute();

        $this->assertSame(['redirectSuccess'], $this->redirects);
    }

    public function testRedirectOfFreshOrderStartsPayment(): void
    {
        $this->checkoutSession->method('getLastRealOrder')->willReturn($this->order(Order::STATE_NEW, 0.0, true));
        $this->tpayService->expects($this->once())->method('setOrderStatePendingPayment')->with(self::INCREMENT_ID, true);

        $this->redirectController()->execute();

        $this->assertSame(['redirectCreate'], $this->redirects);
    }

    public function testRepeatedRedirectDoesNotResetOrderAgain(): void
    {
        $order = $this->order(Order::STATE_PENDING_PAYMENT, 0.0, true, ['transaction_id' => 'ta_FIRST']);
        $this->checkoutSession->method('getLastRealOrder')->willReturn($order);
        $this->tpayService->expects($this->never())->method('setOrderStatePendingPayment');

        $this->redirectController()->execute();

        $this->assertSame(['redirectCreate'], $this->redirects);
    }

    /** @dataProvider notStartableOrders */
    public function testCreateDoesNotCreateTransactionForNotStartableOrder(string $state, float $totalPaid, bool $canInvoice, string $method): void
    {
        $order = $this->order($state, $totalPaid, $canInvoice, ['transaction_id' => 'ta_PAID1'], $method);
        $this->tpayService->method('getOrderById')->willReturn($order);
        $this->tpayService->method('getPayment')->willReturn($order->getPayment());
        $this->expectNoNewTransaction();

        $this->createController()->execute();
    }

    public function testCreateDoesNotOverwritePaidTransactionId(): void
    {
        $order = $this->order(Order::STATE_PROCESSING, 100.0, false, ['transaction_id' => 'ta_PAID1', 'transaction_url' => 'https://secure.tpay.com/?title=PAID1']);
        $this->tpayService->method('getOrderById')->willReturn($order);
        $this->tpayService->method('getPayment')->willReturn($order->getPayment());
        $this->expectNoNewTransaction();

        $this->createController()->execute();

        $this->assertSame('ta_PAID1', $order->getPayment()->getData()['additional_information']['transaction_id']);
        $this->assertSame(['redirectSuccess'], $this->redirects);
    }

    public function testRepeatedCreateReusesExistingTransaction(): void
    {
        $order = $this->order(Order::STATE_PENDING_PAYMENT, 0.0, true, ['transaction_id' => 'ta_FIRST', 'transaction_url' => 'https://secure.tpay.com/?title=FIRST']);
        $this->tpayService->method('getOrderById')->willReturn($order);
        $this->tpayService->method('getPayment')->willReturn($order->getPayment());
        $this->expectNoNewTransaction();

        $this->createController()->execute();

        $this->assertSame(['lock', 'redirectTransaction:https://secure.tpay.com/?title=FIRST'], $this->redirects);
    }

    public function testCreateOfFreshOrderCreatesTransaction(): void
    {
        $order = $this->order(Order::STATE_PENDING_PAYMENT, 0.0, true);
        $this->tpayService->method('getOrderById')->willReturn($order);
        $this->tpayService->method('getPayment')->willReturn($order->getPayment());
        $this->transactionApi->method('originApiFieldCorrect')->willReturnArgument(0);
        $this->transactionApi->method('translateGroupToChannel')->willReturnArgument(0);
        $this->transactionApi->expects($this->once())->method('create')->willReturn([
            'title' => 'TR-NEW',
            'transactionId' => 'ta_NEW',
            'transactionPaymentUrl' => 'https://secure.tpay.com/?title=TR-NEW',
        ]);
        $this->tpayService->expects($this->never())->method('saveOrderPayment');
        $this->tpayService->expects($this->once())->method('savePaymentAdditionalInformation')
            ->with(self::INCREMENT_ID, ['transaction_url' => 'https://secure.tpay.com/?title=TR-NEW', 'transaction_id' => 'ta_NEW'], 'transaction_id')
            ->willReturn(true);

        $this->createController()->execute();

        $this->assertSame(['lock', 'redirectTransaction:https://secure.tpay.com/?title=TR-NEW'], $this->redirects);
    }

    public function testCreateApiErrorRedirectsToErrorPageInsteadOfHttp500(): void
    {
        $order = $this->order(Order::STATE_PENDING_PAYMENT, 0.0, true);
        $this->tpayService->method('getOrderById')->willReturn($order);
        $this->transactionApi->method('originApiFieldCorrect')->willReturnArgument(0);
        $this->transactionApi->method('translateGroupToChannel')->willReturnArgument(0);
        $this->transactionApi->method('create')->willThrowException(new ErrorException('Undefined array key "language"'));
        $this->tpayService->expects($this->never())->method('savePaymentAdditionalInformation');
        $this->tpayService->expects($this->once())->method('addCommentToHistory')
            ->with(self::INCREMENT_ID, $this->stringContains('Tpay transaction could not be created: Undefined array key'));

        $this->createController()->execute();

        $this->assertSame(['lock', 'redirectError'], $this->redirects);
    }

    public function testCreateDoesNotStoreTransactionWhenOrderWasPaidDuringApiCall(): void
    {
        $order = $this->order(Order::STATE_PENDING_PAYMENT, 0.0, true);
        $this->tpayService->method('getOrderById')->willReturn($order);
        $this->transactionApi->method('originApiFieldCorrect')->willReturnArgument(0);
        $this->transactionApi->method('translateGroupToChannel')->willReturnArgument(0);
        $this->transactionApi->method('create')->willReturn([
            'title' => 'TR-NEW', 'transactionId' => 'ta_NEW', 'transactionPaymentUrl' => 'https://secure.tpay.com/?title=TR-NEW',
        ]);
        $this->tpayService->method('savePaymentAdditionalInformation')->willReturn(false);
        $this->tpayService->expects($this->never())->method('saveOrderPayment');
        $this->tpayService->expects($this->never())->method('addCommentToHistory');

        $this->createController()->execute();

        $this->assertSame(['lock', 'redirectSuccess'], $this->redirects);
    }

    public function testCreateChecksTheOrderReadUnderTheLock(): void
    {
        $this->freshOrder = $this->order(Order::STATE_PROCESSING, 100.0, false, ['transaction_id' => 'ta_PAID1']);
        $this->tpayService->method('getOrderById')->willReturn($this->order(Order::STATE_PENDING_PAYMENT, 0.0, true));
        $this->expectNoNewTransaction();

        $this->createController()->execute();

        $this->assertSame(['lock', 'redirectSuccess'], $this->redirects);
    }

    public function testCreateReusesTransactionCreatedByParallelRequest(): void
    {
        $this->freshOrder = $this->order(Order::STATE_PENDING_PAYMENT, 0.0, true, ['transaction_id' => 'ta_OTHER', 'transaction_url' => 'https://secure.tpay.com/?title=OTHER']);
        $this->tpayService->method('getOrderById')->willReturn($this->order(Order::STATE_PENDING_PAYMENT, 0.0, true));
        $this->expectNoNewTransaction();

        $this->createController()->execute();

        $this->assertSame(['lock', 'redirectTransaction:https://secure.tpay.com/?title=OTHER'], $this->redirects);
    }

    /** @dataProvider notStartableOrders */
    public function testCardPaymentDoesNotStartForNotStartableOrder(string $state, float $totalPaid, bool $canInvoice, string $method): void
    {
        $order = $this->order($state, $totalPaid, $canInvoice, ['transaction_id' => 'ta_PAID1'], $method);
        $this->tpayService->method('getOrderById')->willReturn($order);
        $this->tpayService->method('getPayment')->willReturn($order->getPayment());
        $cardApi = $this->createMock(CardApiFacade::class);
        $cardApi->expects($this->never())->method('makeCardTransaction');

        $this->cardPaymentController($cardApi)->execute();
    }

    public function testCardPaymentOfFreshOrderStarts(): void
    {
        $order = $this->order(Order::STATE_NEW, 0.0, true, ['card_data' => 'encrypted']);
        $this->tpayService->method('getOrderById')->willReturn($order);
        $this->tpayService->method('getPayment')->willReturn($order->getPayment());
        $cardApi = $this->createMock(CardApiFacade::class);
        $cardApi->expects($this->once())->method('makeCardTransaction')->with(self::INCREMENT_ID)->willReturn('magento2basic/tpay/success');
        $this->tpayService->method('savePaymentAdditionalInformation')->willReturn(true);

        $this->cardPaymentController($cardApi)->execute();
    }

    public function testCardPaymentErrorRedirectsToErrorPageInsteadOfHttp500(): void
    {
        $order = $this->order(Order::STATE_NEW, 0.0, true, ['card_data' => 'encrypted']);
        $this->tpayService->method('getOrderById')->willReturn($order);
        $this->tpayService->method('savePaymentAdditionalInformation')->willReturn(true);
        $this->tpayService->expects($this->once())->method('addCommentToHistory')
            ->with(self::INCREMENT_ID, $this->stringContains('Card payment failed with an error: Card payment - invalid checksum'));
        $cardApi = $this->createMock(CardApiFacade::class);
        $cardApi->method('makeCardTransaction')->willThrowException(new UnexpectedValueException('Card payment - invalid checksum'));

        $this->cardPaymentController($cardApi)->execute();

        $this->assertSame(['redirectError'], $this->redirects);
    }

    /** @dataProvider notStartableOrders */
    public function testServiceRefusesToResetNotStartableOrder(string $state, float $totalPaid, bool $canInvoice, string $method): void
    {
        $order = $this->order($state, $totalPaid, $canInvoice, ['transaction_id' => 'ta_PAID1'], $method);
        $order->expects($this->never())->method('setTotalPaid');
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->expects($this->never())->method('save');

        $this->expectException(LocalizedException::class);

        $this->service($order, $repository)->setOrderStatePendingPayment(self::INCREMENT_ID, true);
    }

    /** @return array<string, array{0: string, 1: float, 2: bool, 3: string}> */
    public function notStartableOrders(): array
    {
        return [
            'paid and invoiced (processing)' => [Order::STATE_PROCESSING, 100.0, false, 'Tpay_Magento2'],
            'paid, still pending state' => [Order::STATE_PENDING_PAYMENT, 100.0, true, 'Tpay_Magento2'],
            'invoiced (canInvoice=false)' => [Order::STATE_PENDING_PAYMENT, 0.0, false, 'Tpay_Magento2'],
            'cancelled' => [Order::STATE_CANCELED, 0.0, false, 'Tpay_Magento2'],
            'other payment method' => [Order::STATE_NEW, 0.0, true, 'checkmo'],
        ];
    }

    public function testServiceResetsFreshOrderToPendingPayment(): void
    {
        $order = $this->order(Order::STATE_NEW, 0.0, true);
        $fresh = $this->order(Order::STATE_NEW, 0.0, true);
        $fresh->method('setTotalDue')->willReturnSelf();
        $fresh->method('setBaseTotalDue')->willReturnSelf();
        $fresh->method('setBaseTotalPaid')->willReturnSelf();
        $fresh->method('setState')->willReturnSelf();
        $fresh->method('addStatusToHistory')->willReturnSelf();
        $fresh->expects($this->once())->method('setTotalPaid')->with(0.00)->willReturnSelf();
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->expects($this->once())->method('save')->with($fresh);

        $this->service($order, $repository, $fresh)->setOrderStatePendingPayment(self::INCREMENT_ID, true);
    }

    private function expectNoNewTransaction(): void
    {
        $this->transactionApi->expects($this->never())->method('create');
        $this->transactionApi->expects($this->never())->method('createWithInstantRedirection');
        $this->tpayService->expects($this->never())->method('saveOrderPayment');
        $this->tpayService->expects($this->never())->method('savePaymentAdditionalInformation');
        $this->tpayService->expects($this->never())->method('addCommentToHistory');
    }

    private function cardPaymentController(CardApiFacade $cardApi): CardPayment
    {
        $request = $this->createMock(Http::class);
        $request->method('isPost')->willReturn(true);
        $formKeyValidator = $this->createMock(FormKeyValidator::class);
        $formKeyValidator->method('validate')->willReturn(true);

        return new CardPayment($this->tpayService, $this->checkoutSession, $cardApi, $this->redirect, new OrderPaymentState(new PaymentMethod()), $request, $formKeyValidator);
    }

    /** @return MockObject&Order */
    private function order(string $state, float $totalPaid, bool $canInvoice, array $additional = [], string $method = 'Tpay_Magento2'): Order
    {
        $additional += ['accept_tos' => true, 'group' => 150, 'blik_code' => ''];
        $paymentData = ['additional_information' => $additional];

        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getData')->willReturnCallback(function () use (&$paymentData) {
            return $paymentData;
        });
        $payment->method('setData')->willReturnCallback(function ($data) use (&$paymentData, $payment) {
            $paymentData = $data;

            return $payment;
        });
        $payment->method('getAdditionalInformation')->willReturnCallback(function ($key = null) use (&$paymentData) {
            return null === $key ? $paymentData['additional_information'] : ($paymentData['additional_information'][$key] ?? null);
        });

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getState')->willReturn($state);
        $order->method('getTotalPaid')->willReturn($totalPaid);
        $order->method('getBaseTotalPaid')->willReturn($totalPaid);
        $order->method('canInvoice')->willReturn($canInvoice);
        $order->method('getIncrementId')->willReturn(self::INCREMENT_ID);
        $order->method('getBaseGrandTotal')->willReturn(100.0);
        $order->method('getEntityId')->willReturn(100);

        return $order;
    }

    private function redirectController(): Redirect
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->with('uid')->willReturn('1');

        return new Redirect(
            $this->tpayService,
            $this->checkoutSession,
            $this->redirect,
            $request,
            new AdditionalPaymentInfoValidator(),
            new OrderPaymentState(new PaymentMethod()),
            new PaymentRedirectToken()
        );
    }

    private function createController(): Create
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturn('1');

        $tpay = $this->createMock(TpayPayment::class);
        $tpay->method('getTpayFormData')->willReturn(['amount' => 100.0]);

        return new Create(
            $tpay,
            $this->createMock(TpayConfigInterface::class),
            $this->tpayService,
            $this->checkoutSession,
            $this->transactionApi,
            $this->redirect,
            new AdditionalPaymentInfoValidator(),
            $this->createMock(\Magento\Customer\Model\Session::class),
            $this->createMock(TpayAliasServiceInterface::class),
            new OrderPaymentState(new PaymentMethod()),
            $this->createMock(ConfigurationProvider::class)
        );
    }

    /** @param MockObject&OrderRepositoryInterface $repository */
    private function service(Order $order, OrderRepositoryInterface $repository, ?Order $freshOrder = null): TpayService
    {
        $resolver = $this->createMock(OrderResolver::class);
        $resolver->method('getOrderByIncrementId')->willReturn($order);

        $calls = [];
        $this->stubFreshOrder($repository, $freshOrder ?: $order, $calls);

        return new TpayService(
            $repository,
            $this->createMock(OrderPaymentRepositoryInterface::class),
            $this->createMock(InvoiceService::class),
            $resolver,
            new OrderPaymentState(new PaymentMethod()),
            $this->orderLock($calls),
            $this->orderSearchCriteriaBuilder(),
            $this->createMock(OrderStatusHistoryRepositoryInterface::class),
            $this->createMock(LoggerInterface::class)
        );
    }
}
