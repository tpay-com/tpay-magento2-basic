<?php

declare(strict_types=1);

namespace Tpay\Magento2\Validator;

use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use Tpay\Magento2\Notification\Validator\PaymentMethod;

class OrderPaymentState
{
    private const STARTABLE_STATES = [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT];

    /** @var PaymentMethod */
    private $paymentMethod;

    public function __construct(PaymentMethod $paymentMethod)
    {
        $this->paymentMethod = $paymentMethod;
    }

    public function canStartPayment(OrderInterface $order): bool
    {
        $payment = $order->getPayment();

        if (null === $payment || !$this->paymentMethod->isTpay($payment->getMethod())) {
            return false;
        }

        if (!in_array($order->getState(), self::STARTABLE_STATES, true)) {
            return false;
        }

        if ($this->isPaid($order)) {
            return false;
        }

        return !method_exists($order, 'canInvoice') || $order->canInvoice();
    }

    public function isPaid(OrderInterface $order): bool
    {
        return (float) $order->getTotalPaid() > 0 || (float) $order->getBaseTotalPaid() > 0;
    }

    public function hasTransaction(OrderInterface $order): bool
    {
        $payment = $order->getPayment();

        if (null === $payment) {
            return false;
        }

        $additionalInformation = $payment->getAdditionalInformation();
        $transactionId = is_array($additionalInformation) ? ($additionalInformation['transaction_id'] ?? null) : null;

        return is_string($transactionId) && '' !== $transactionId;
    }
}
