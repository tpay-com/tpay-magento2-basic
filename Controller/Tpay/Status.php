<?php

declare(strict_types=1);

namespace Tpay\Magento2\Controller\Tpay;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Tpay\Magento2\Model\ApiFacade\Transaction\TransactionApiFacade;
use Tpay\Magento2\Validator\OrderOwnership;
use Tpay\OpenApi\Utilities\TpayException;

class Status implements ActionInterface, HttpGetActionInterface
{
    /** @var JsonFactory */
    private $resultJsonFactory;

    /** @var OrderRepositoryInterface */
    private $orderRepository;

    /** @var TransactionApiFacade */
    private $transactionApi;

    /** @var RequestInterface */
    private $request;

    /** @var CheckoutSession */
    private $checkoutSession;

    /** @var CustomerSession */
    private $customerSession;

    /** @var OrderOwnership */
    private $orderOwnership;

    public function __construct(
        JsonFactory $resultJsonFactory,
        OrderRepositoryInterface $orderRepository,
        TransactionApiFacade $transactionApi,
        RequestInterface $request,
        OrderOwnership $orderOwnership,
        CheckoutSession $checkoutSession,
        CustomerSession $customerSession
    ) {
        $this->orderOwnership = $orderOwnership;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->orderRepository = $orderRepository;
        $this->transactionApi = $transactionApi;
        $this->request = $request;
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

        $payment = $order->getPayment();
        if (null === $payment) {
            return $response->setHttpResponseCode(400)->setData(['error' => true]);
        }

        try {
            $status = $this->transactionApi->getStatus($transactionId);
        } catch (TpayException $e) {
            return $response->setData(['status' => 'error']);
        } catch (\Throwable $e) {
            return $response->setData(['status' => 'error']);
        }

        if (!is_array($status)) {
            return $response->setData(['status' => 'error']);
        }

        if (isset($status['status']) && in_array($status['status'], ['paid', 'correct', 'success'], true)) {
            return $response->setData(['status' => 'success']);
        }

        $previousAttempts = (int) ($payment->getAdditionalInformation('payment_attempts_count') ?? 1);
        $attempts = $status['payments']['attempts'] ?? [];
        if (is_array($attempts) && count($attempts) >= $previousAttempts) {
            return $response->setData(['status' => 'failed', 'errorMessage' => __('Payment failed. Try again.')]);
        }

        return $response->setData(['status' => 'wait']);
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
