<?php

namespace Tpay\Magento2\Controller\Adminhtml\Order;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\HttpRequestInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\OrderRepository;
use Throwable;
use Tpay\Magento2\Model\TpayPayment;
use Tpay\Magento2\Service\ReminderService;

class Reminder extends Action implements HttpPostActionInterface
{
    /** @var ReminderService */
    private $reminderService;

    /** @var OrderRepository */
    private $orderRepository;

    public function __construct(
        Context $context,
        ReminderService $reminderService,
        OrderRepository $orderRepository
    ) {
        parent::__construct($context);
        $this->reminderService = $reminderService;
        $this->orderRepository = $orderRepository;
    }

    public function execute()
    {
        $request = $this->getRequest();
        if (
            ($request instanceof HttpRequestInterface && !$request->isPost())
            || !$this->_formKeyValidator->validate($request)
        ) {
            $this->messageManager->addErrorMessage(__('Invalid Form Key. Please refresh the page.'));

            return $this->redirectBack();
        }

        $orderId = $request->getParam('order_id');
        if ((!is_string($orderId) && !is_int($orderId)) || !ctype_digit((string) $orderId) || (int) $orderId <= 0) {
            $this->messageManager->addErrorMessage(__('This order no longer exists.'));

            return $this->resultRedirectFactory->create()->setPath('sales/order/index');
        }

        try {
            $order = $this->orderRepository->get((int) $orderId);
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage(__('This order no longer exists.'));

            return $this->resultRedirectFactory->create()->setPath('sales/order/index');
        }

        if (TpayPayment::ORDER_STATUS_PENDING !== $order->getStatus()) {
            $this->messageManager->addErrorMessage(__('Reminder allowed only for pending payments.'));

            return $this->redirectBack();
        }

        $payment = $order->getPayment();
        if (null === $payment) {
            $this->messageManager->addErrorMessage(__('No payment found for this order.'));

            return $this->redirectBack();
        }

        $info = $payment->getAdditionalInformation();
        if (empty($info['transaction_url'])) {
            $this->messageManager->addErrorMessage(__('Payment does not contain transaction url.'));

            return $this->redirectBack();
        }

        try {
            if ($this->reminderService->reminder($order)) {
                $this->messageManager->addSuccessMessage(__('Reminder has been sent.'));

                return $this->redirectBack();
            }
        } catch (Throwable $exception) {
            $this->messageManager->addErrorMessage(__('Problem during sending reminder.'));

            return $this->redirectBack();
        }

        $this->messageManager->addErrorMessage(__('Problem during sending reminder.'));

        return $this->redirectBack();
    }

    // phpcs:ignore
    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed('Tpay_Magento2::send_reminder');
    }

    private function redirectBack()
    {
        $orderId = $this->getRequest()->getParam('order_id');
        if ((!is_string($orderId) && !is_int($orderId)) || !ctype_digit((string) $orderId) || (int) $orderId <= 0) {
            return $this->resultRedirectFactory->create()->setPath('sales/order/index');
        }

        return $this->resultRedirectFactory->create()->setPath('sales/order/view', ['order_id' => (int) $orderId]);
    }
}
