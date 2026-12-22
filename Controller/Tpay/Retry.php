<?php

declare(strict_types=1);

namespace Tpay\Magento2\Controller\Tpay;

use Magento\Checkout\Model\Session;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Tpay\Magento2\Model\ApiFacade\Transaction\TransactionApiFacade;
use Tpay\Magento2\Model\TpayPayment;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Validator\OrderOwnership;
use Tpay\Magento2\Validator\OrderPaymentState;
use Tpay\OpenApi\Utilities\TpayException;

class Retry implements ActionInterface, HttpPostActionInterface
{
    /** @var JsonFactory */
    private $resultJsonFactory;

    /** @var OrderRepositoryInterface */
    private $orderRepository;

    /** @var TransactionApiFacade */
    private $transactionApi;

    /** @var Http */
    private $request;

    /** @var TpayPayment */
    private $tpay;

    /** @var TpayService */
    private $service;

    /** @var Session */
    private $checkoutSession;

    /** @var CustomerSession */
    private $customerSession;

    /** @var OrderOwnership */
    private $orderOwnership;

    /** @var OrderPaymentState */
    private $orderPaymentState;

    public function __construct(
        JsonFactory $resultJsonFactory,
        OrderRepositoryInterface $orderRepository,
        TransactionApiFacade $transactionApi,
        Http $request,
        TpayPayment $tpay,
        TpayService $service,
        Session $checkoutSession,
        OrderOwnership $orderOwnership,
        OrderPaymentState $orderPaymentState,
        CustomerSession $customerSession
    ) {
        $this->orderOwnership = $orderOwnership;
        $this->orderPaymentState = $orderPaymentState;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->orderRepository = $orderRepository;
        $this->transactionApi = $transactionApi;
        $this->request = $request;
        $this->tpay = $tpay;
        $this->service = $service;
        $this->checkoutSession = $checkoutSession;
        $this->customerSession = $customerSession;
    }

    public function execute(): ResultInterface
    {
        $transactionId = $this->request->getParam('transaction_id');
        /** @var Json $response */
        $response = $this->resultJsonFactory->create();

        $order = $this->loadOrder($this->request->getParam('order_id'));
        if (
            null === $order
            || !$this->orderOwnership->isOwnedByCurrentVisitor($order, $this->checkoutSession, $this->customerSession)
            || !$this->orderOwnership->isCurrentTransaction($order, $transactionId)
        ) {
            return $response->setHttpResponseCode(400)->setData(['error' => true]);
        }

        if (!$this->orderPaymentState->canStartPayment($order)) {
            return $response->setData(['status' => $this->orderPaymentState->isPaid($order) ? 'success' : 'error']);
        }

        try {
            return $this->service->withOrderLock($order->getIncrementId(), function (?Order $freshOrder) use ($transactionId, $response): ResultInterface {
                if (null === $freshOrder || !$this->orderOwnership->isCurrentTransaction($freshOrder, $transactionId)) {
                    return $response->setData(['status' => 'error']);
                }

                if (!$this->orderPaymentState->canStartPayment($freshOrder)) {
                    return $response->setData(['status' => $this->orderPaymentState->isPaid($freshOrder) ? 'success' : 'error']);
                }

                return $this->retry($freshOrder, $freshOrder->getPayment(), $transactionId, $response);
            });
        } catch (LocalizedException|TpayException $e) {
            return $response->setData(['status' => 'error']);
        } catch (\Throwable $e) {
            return $response->setData(['status' => 'error']);
        }
    }

    private function retry(OrderInterface $order, $payment, string $transactionId, Json $response): ResultInterface
    {
        $status = $this->transactionApi->getStatus($transactionId);

        if (in_array($status['status'], ['paid', 'correct', 'success'])) {
            return $response->setData(['status' => 'success']);
        }

        if (null !== $payment->getAdditionalInformation('old_transaction_id')) {
            return $response->setData(['status' => 'error']);
        }

        $paymentAttemptsCount = (int) ($payment->getAdditionalInformation('payment_attempts_count') ?? 1);
        $disableBlik = $paymentAttemptsCount >= 3;

        $blikCode = $this->request->getParam('blikCode');

        if (is_string($blikCode) && 1 === preg_match('/^\d{6}$/', $blikCode) && $paymentAttemptsCount <= 3) {
            if (!$this->service->savePaymentAdditionalInformation($order->getIncrementId(), ['payment_attempts_count' => $paymentAttemptsCount + 1])) {
                return $response->setData(['status' => 'error']);
            }

            $result = $this->transactionApi->blik($transactionId, $blikCode, null);

            if (!empty($result['payments']['errors'])) {
                return $response->setData(['status' => 'failed', 'errorMessage' => $result['payments']['errors'][0]['errorMessage'], 'disableBlik' => $disableBlik]);
            }

            if (!empty($result['errors']) || 'success' !== ($result['result'] ?? 'success')) {
                return $response->setData([
                    'status' => 'failed',
                    'errorMessage' => $result['errors'][0]['errorMessage'] ?? (string) __('Payment failed. Try again.'),
                    'disableBlik' => $disableBlik,
                ]);
            }

            return $response->setData(['status' => 'wait', 'disableBlik' => $disableBlik]);
        }

        $this->transactionApi->cancel($transactionId);

        $data = $this->tpay->getTpayFormData($order->getIncrementId());
        $data = $this->transactionApi->originApiFieldCorrect($data);
        $transaction = $this->transactionApi->createTransaction($data);
        if (!is_array($transaction) || empty($transaction['transactionId']) || empty($transaction['transactionPaymentUrl'])) {
            return $response->setData(['status' => 'error']);
        }

        $saved = $this->service->savePaymentAdditionalInformation(
            $order->getIncrementId(),
            ['transaction_id' => $transaction['transactionId'], 'old_transaction_id' => $transactionId]
        );

        if (!$saved) {
            return $response->setData(['status' => 'success']);
        }

        $this->service->addCommentToHistory($order->getIncrementId(), __('Retrying payment with redirect to paywall and new transaction %1, link: %2', $transaction['title'] ?? $transaction['transactionId'], $transaction['transactionPaymentUrl']));

        $this->checkoutSession->setLastRealOrderId($order->getIncrementId());
        $this->checkoutSession->setLastSuccessQuoteId($order->getQuoteId());
        $this->checkoutSession->setLastQuoteId($order->getQuoteId());
        $this->checkoutSession->setLastOrderId((int) $order->getEntityId());

        return $response->setData(['redirect' => $transaction['transactionPaymentUrl']]);
    }

    private function loadOrder($orderId): ?OrderInterface
    {
        if (!is_string($orderId) || !ctype_digit($orderId)) {
            return null;
        }

        try {
            return $this->orderRepository->get((int) $orderId);
        } catch (LocalizedException $e) {
            return null;
        }
    }
}
