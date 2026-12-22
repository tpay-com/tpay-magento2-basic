<?php

namespace Tpay\Magento2\Controller\Tpay;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\HttpRequestInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Throwable;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Model\ApiFacade\CardTransaction\CardApiFacade;
use Tpay\Magento2\Service\RedirectHandler;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Validator\OrderPaymentState;

class CardPayment implements ActionInterface, HttpPostActionInterface
{
    public const ATTEMPT_FLAG = 'card_payment_attempted';

    /** @var TpayService */
    protected $tpayService;

    /** @var Session */
    protected $checkoutSession;

    /** @var CardApiFacade */
    private $cardApiFacade;

    /** @var RedirectHandler */
    private $redirectFactory;

    /** @var RequestInterface */
    private $request;

    /** @var FormKeyValidator */
    private $formKeyValidator;

    /** @var OrderPaymentState */
    private $orderPaymentState;

    public function __construct(
        TpayService $tpayService,
        Session $checkoutSession,
        CardApiFacade $cardApiFacade,
        RedirectHandler $redirectFactory,
        OrderPaymentState $orderPaymentState,
        RequestInterface $request,
        FormKeyValidator $formKeyValidator
    ) {
        $this->orderPaymentState = $orderPaymentState;
        $this->tpayService = $tpayService;
        $this->checkoutSession = $checkoutSession;
        $this->cardApiFacade = $cardApiFacade;
        $this->redirectFactory = $redirectFactory;
        $this->request = $request;
        $this->formKeyValidator = $formKeyValidator;
    }

    public function execute()
    {
        /** @var int $orderId */
        $orderId = $this->checkoutSession->getLastRealOrderId();

        if ($orderId) {
            if (!$this->isPostWithFormKey()) {
                return $this->redirectFactory->redirectError();
            }

            $order = $this->tpayService->getOrderById($orderId);

            if (!$this->orderPaymentState->canStartPayment($order)) {
                return $this->orderPaymentState->isPaid($order)
                    ? $this->redirectFactory->redirectSuccess()
                    : $this->redirectFactory->redirectError();
            }

            $payment = $order->getPayment();
            $paymentData = null !== $payment ? $payment->getData() : [];
            $additionalPaymentInformation = is_array($paymentData['additional_information'] ?? null)
                ? $paymentData['additional_information']
                : [];

            if (empty($additionalPaymentInformation[TpayInterface::TERMS_ACCEPT])) {
                return $this->redirectFactory->redirectError();
            }

            if (
                !empty($additionalPaymentInformation[self::ATTEMPT_FLAG])
                || !$this->tpayService->savePaymentAdditionalInformation((string) $orderId, [self::ATTEMPT_FLAG => true], self::ATTEMPT_FLAG)
            ) {
                $transactionUrl = (string) ($payment->getAdditionalInformation('transaction_url') ?? '');

                return '' !== $transactionUrl
                    ? $this->redirectFactory->redirectTransaction($transactionUrl)
                    : $this->redirectFactory->redirectError();
            }

            try {
                $redirectUrl = $this->cardApiFacade->makeCardTransaction((string) $orderId);
            } catch (Throwable $e) {
                $this->addFailureComment((string) $orderId, $e);

                return $this->redirectFactory->redirectError();
            }

            return $this->redirectFactory->redirectTransaction($redirectUrl);
        }

        $this->checkoutSession->unsQuoteId();

        return $this->redirectFactory->redirectError();
    }

    private function addFailureComment(string $orderId, Throwable $e): void
    {
        try {
            $this->tpayService->addCommentToHistory($orderId, 'Card payment failed with an error: '.$e->getMessage());
        } catch (Throwable $commentException) {
        }
    }

    private function isPostWithFormKey(): bool
    {
        if (!$this->request instanceof HttpRequestInterface || !$this->request->isPost()) {
            return false;
        }

        return $this->formKeyValidator->validate($this->request);
    }
}
