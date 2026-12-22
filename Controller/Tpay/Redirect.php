<?php

declare(strict_types=1);

namespace Tpay\Magento2\Controller\Tpay;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultInterface;
use Tpay\Magento2\Service\RedirectHandler;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Validator\AdditionalPaymentInfoValidator;
use Tpay\Magento2\Validator\OrderPaymentState;
use Tpay\Magento2\Validator\PaymentRedirectToken;

class Redirect implements ActionInterface
{
    /** @var Session */
    protected $checkoutSession;

    /** @var TpayService */
    protected $tpayService;

    /** @var RedirectHandler */
    protected $redirectFactory;

    /** @var RequestInterface */
    protected $request;

    /** @var AdditionalPaymentInfoValidator */
    protected $additionalPaymentInfoValidator;

    /** @var OrderPaymentState */
    private $orderPaymentState;

    /** @var PaymentRedirectToken */
    private $paymentRedirectToken;

    public function __construct(
        TpayService $tpayService,
        Session $checkoutSession,
        RedirectHandler $redirectFactory,
        RequestInterface $request,
        AdditionalPaymentInfoValidator $additionalPaymentInfoValidator,
        OrderPaymentState $orderPaymentState,
        PaymentRedirectToken $paymentRedirectToken
    ) {
        $this->orderPaymentState = $orderPaymentState;
        $this->paymentRedirectToken = $paymentRedirectToken;
        $this->tpayService = $tpayService;
        $this->checkoutSession = $checkoutSession;
        $this->redirectFactory = $redirectFactory;
        $this->request = $request;
        $this->additionalPaymentInfoValidator = $additionalPaymentInfoValidator;
    }

    public function execute(): ResultInterface
    {
        $uid = $this->request->getParam('uid');
        $orderId = $this->checkoutSession->getLastRealOrderId();

        if (!$orderId || !$uid) {
            return $this->redirectFactory->redirectCheckoutCart();
        }

        $order = $this->checkoutSession->getLastRealOrder();

        if (!$this->orderPaymentState->canStartPayment($order)) {
            return $this->orderPaymentState->isPaid($order)
                ? $this->redirectFactory->redirectSuccess()
                : $this->redirectFactory->redirectError();
        }

        $payment = $order->getPayment();
        $paymentData = null !== $payment ? $payment->getData() : [];
        $additionalPaymentInfo = is_array($paymentData['additional_information'] ?? null)
            ? $paymentData['additional_information']
            : [];

        if ($this->additionalPaymentInfoValidator->validateCardData($additionalPaymentInfo)) {
            return $this->redirectFactory->postToCardPayment($this->paymentRedirectToken->isValid($this->checkoutSession, $uid));
        }

        if ($this->additionalPaymentInfoValidator->validatePresenceOfGroupOrChannel($additionalPaymentInfo) && $this->additionalPaymentInfoValidator->validateBlikIfPresent($additionalPaymentInfo)) {
            return $this->redirectFactory->redirectCheckoutCart();
        }

        if (!$this->orderPaymentState->hasTransaction($order)) {
            $this->tpayService->setOrderStatePendingPayment($orderId, true);
        }

        return $this->redirectFactory->redirectCreate();
    }
}
