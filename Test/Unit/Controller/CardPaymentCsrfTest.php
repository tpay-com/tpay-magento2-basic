<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Controller;

use Magento\Backend\Model\View\Result\RedirectFactory;
use Magento\Checkout\Model\Session;
use Magento\Csp\Helper\CspNonceProvider;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\Escaper;
use Magento\Framework\HTTP\PhpEnvironment\Response;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\ZendEscaper;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Tpay\Magento2\Controller\Tpay\CardPayment;
use Tpay\Magento2\Controller\Tpay\Redirect;
use Tpay\Magento2\Model\ApiFacade\CardTransaction\CardApiFacade;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Service\RedirectHandler;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Validator\AdditionalPaymentInfoValidator;
use Tpay\Magento2\Validator\OrderPaymentState;
use Tpay\Magento2\Validator\PaymentRedirectToken;

require_once __DIR__.'/../Fixtures/GeneratedFactories.php';

class CardPaymentCsrfTest extends TestCase
{
    private const INCREMENT_ID = '000000100';

    /** @var MockObject|TpayService */
    private $tpayService;

    /** @var MockObject|Session */
    private $checkoutSession;

    /** @var array<string, mixed> */
    private $sessionData = [];

    /** @var MockObject|RedirectHandler */
    private $redirect;

    /** @var string[] */
    private $redirects = [];

    /** @var array<string, mixed> */
    private $additional = [];

    protected function setUp(): void
    {
        $this->redirects = [];
        $this->sessionData = [];
        $this->additional = ['accept_tos' => true, 'card_id' => '5'];

        $this->checkoutSession = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getLastRealOrder'])
            ->addMethods(['getLastRealOrderId', 'unsQuoteId', 'getTpayRedirectTokens', 'setTpayRedirectTokens'])
            ->getMock();
        $this->checkoutSession->method('getLastRealOrderId')->willReturn(self::INCREMENT_ID);
        $this->checkoutSession->method('getTpayRedirectTokens')->willReturnCallback(function () {
            return $this->sessionData['tokens'] ?? null;
        });
        $this->checkoutSession->method('setTpayRedirectTokens')->willReturnCallback(function ($tokens) {
            $this->sessionData['tokens'] = $tokens;

            return $this->checkoutSession;
        });

        $order = $this->order();
        $this->checkoutSession->method('getLastRealOrder')->willReturn($order);
        $this->tpayService = $this->createMock(TpayService::class);
        $this->tpayService->method('getOrderById')->willReturn($order);
        $this->tpayService->method('savePaymentAdditionalInformation')->willReturnCallback(function ($orderId, array $values, $onlyIfEmptyKey = null) {
            if (null !== $onlyIfEmptyKey && !empty($this->additional[$onlyIfEmptyKey])) {
                return false;
            }
            $this->additional = $values + $this->additional;

            return true;
        });

        $this->redirect = $this->createMock(RedirectHandler::class);
        foreach (['redirectCreate', 'redirectCardPayment', 'redirectCheckoutCart', 'redirectError', 'redirectSuccess'] as $method) {
            $this->redirect->method($method)->willReturnCallback(function () use ($method) {
                $this->redirects[] = $method;

                return $this->createMock(ResultInterface::class);
            });
        }
        $this->redirect->method('redirectTransaction')->willReturnCallback(function ($url) {
            $this->redirects[] = 'redirectTransaction:'.$url;

            return $this->createMock(ResultInterface::class);
        });
        $this->redirect->method('postToCardPayment')->willReturnCallback(function ($autoSubmit) {
            $this->redirects[] = 'postToCardPayment:'.($autoSubmit ? 'auto' : 'click');

            return $this->createMock(ResultInterface::class);
        });
    }

    public function testCardPaymentIsPostOnly(): void
    {
        $this->assertContains(HttpPostActionInterface::class, class_implements(CardPayment::class));
    }

    public function testGetRequestDoesNotChargeTheCard(): void
    {
        $cardApi = $this->createMock(CardApiFacade::class);
        $cardApi->expects($this->never())->method('makeCardTransaction');

        $this->controller($cardApi, false, true)->execute();

        $this->assertSame(['redirectError'], $this->redirects);
    }

    public function testPostWithoutValidFormKeyDoesNotChargeTheCard(): void
    {
        $cardApi = $this->createMock(CardApiFacade::class);
        $cardApi->expects($this->never())->method('makeCardTransaction');

        $this->controller($cardApi, true, false)->execute();

        $this->assertSame(['redirectError'], $this->redirects);
    }

    public function testRepeatedPostStartsOnlyOneCardTransaction(): void
    {
        $cardApi = $this->createMock(CardApiFacade::class);
        $cardApi->expects($this->once())->method('makeCardTransaction')->with(self::INCREMENT_ID)->willReturnCallback(function () {
            $this->additional['transaction_url'] = 'https://secure.tpay.com/3ds?first';

            return 'https://secure.tpay.com/3ds?first';
        });

        $controller = $this->controller($cardApi, true, true);
        $controller->execute();
        $controller->execute();
        $controller->execute();

        $this->assertSame(array_fill(0, 3, 'redirectTransaction:https://secure.tpay.com/3ds?first'), $this->redirects);
    }

    public function testParallelRequestLosingTheMarkerDoesNotChargeTheCard(): void
    {
        $this->tpayService = $this->createMock(TpayService::class);
        $this->tpayService->method('getOrderById')->willReturn($this->order());
        $this->tpayService->method('savePaymentAdditionalInformation')->willReturn(false);
        $cardApi = $this->createMock(CardApiFacade::class);
        $cardApi->expects($this->never())->method('makeCardTransaction');

        $this->controller($cardApi, true, true)->execute();

        $this->assertSame(['redirectError'], $this->redirects);
    }

    public function testRedirectWithTokenOfThisSessionAutoSubmitsPostForm(): void
    {
        $token = (new PaymentRedirectToken())->issue($this->checkoutSession);

        $this->redirectController($token)->execute();

        $this->assertSame(['postToCardPayment:auto'], $this->redirects);
    }

    /** @dataProvider foreignTokens */
    public function testRedirectWithForeignTokenNeedsCustomerClick(string $token): void
    {
        (new PaymentRedirectToken())->issue($this->checkoutSession);

        $this->redirectController($token)->execute();

        $this->assertSame(['postToCardPayment:click'], $this->redirects);
    }

    /** @return array<string, array{0: string}> */
    public function foreignTokens(): array
    {
        return [
            'old time-based uid' => ['1765800000693f0e2a5c8a1.23456789'],
            'random token of another session' => [bin2hex(random_bytes(16))],
            'any value' => ['1'],
        ];
    }

    public function testPostFormContainsFormKeyAndScriptOnlyForAutoSubmit(): void
    {
        $auto = $this->renderPostForm(true);
        $click = $this->renderPostForm(false);

        foreach ([$auto, $click] as $html) {
            $this->assertStringContainsString('method="post" action="https://shop.example/magento2basic/tpay/CardPayment/"', $html);
            $this->assertStringContainsString('name="form_key" value="FORMKEY123"', $html);
            $this->assertStringContainsString('<button type="submit">', $html);
        }
        $this->assertStringContainsString('<script nonce="NONCE1">', $auto);
        $this->assertStringNotContainsString('<script', $click);
    }

    private function renderPostForm(bool $autoSubmit): string
    {
        $url = $this->createMock(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(function ($path) {
            return 'https://shop.example/'.$path.'/';
        });
        $formKey = $this->createMock(FormKey::class);
        $formKey->method('getFormKey')->willReturn('FORMKEY123');
        $nonce = $this->createMock(CspNonceProvider::class);
        $nonce->method('generateNonce')->willReturn('NONCE1');
        $rawFactory = $this->createMock(RawFactory::class);
        $rawFactory->method('create')->willReturnCallback(function () {
            return new Raw();
        });

        $escaper = new Escaper();
        $translateInline = new ReflectionProperty(Escaper::class, 'translateInline');
        $translateInline->setAccessible(true);
        $translateInline->setValue($escaper, $this->createMock(InlineInterface::class));
        $zendEscaper = new ReflectionProperty(Escaper::class, 'escaper');
        $zendEscaper->setAccessible(true);
        $zendEscaper->setValue($escaper, new ZendEscaper());

        $handler = new RedirectHandler($this->createMock(RedirectFactory::class), $url, $rawFactory, $formKey, $escaper, $nonce);
        $response = new Response();
        $handler->postToCardPayment($autoSubmit)->renderResult($response);

        $this->assertSame('text/html; charset=UTF-8', $response->getHeader('Content-Type')->getFieldValue());

        return html_entity_decode((string) $response->getBody(), ENT_QUOTES | ENT_HTML5);
    }

    private function controller(CardApiFacade $cardApi, bool $isPost, bool $formKeyValid): CardPayment
    {
        $request = $this->createMock(Http::class);
        $request->method('isPost')->willReturn($isPost);
        $validator = $this->createMock(FormKeyValidator::class);
        $validator->method('validate')->willReturn($formKeyValid);

        return new CardPayment($this->tpayService, $this->checkoutSession, $cardApi, $this->redirect, new OrderPaymentState(new PaymentMethod()), $request, $validator);
    }

    private function redirectController(string $uid): Redirect
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->with('uid')->willReturn($uid);

        return new Redirect($this->tpayService, $this->checkoutSession, $this->redirect, $request, new AdditionalPaymentInfoValidator(), new OrderPaymentState(new PaymentMethod()), new PaymentRedirectToken());
    }

    /** @return MockObject&Order */
    private function order(): Order
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn('Tpay_Magento2');
        $payment->method('getData')->willReturnCallback(function () {
            return ['additional_information' => $this->additional];
        });
        $payment->method('getAdditionalInformation')->willReturnCallback(function ($key = null) {
            return null === $key ? $this->additional : ($this->additional[$key] ?? null);
        });

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getState')->willReturn(Order::STATE_PENDING_PAYMENT);
        $order->method('getTotalPaid')->willReturn(0.0);
        $order->method('getBaseTotalPaid')->willReturn(0.0);
        $order->method('canInvoice')->willReturn(true);
        $order->method('getIncrementId')->willReturn(self::INCREMENT_ID);
        $order->method('getEntityId')->willReturn(100);

        return $order;
    }
}
