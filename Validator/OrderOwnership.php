<?php

declare(strict_types=1);

namespace Tpay\Magento2\Validator;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Sales\Api\Data\OrderInterface;

class OrderOwnership
{
    public function isOwnedByCurrentVisitor(OrderInterface $order, CheckoutSession $checkoutSession, CustomerSession $customerSession): bool
    {
        $incrementId = (string) $order->getIncrementId();
        $lastRealOrderId = (string) $checkoutSession->getLastRealOrderId();

        if ('' !== $incrementId && '' !== $lastRealOrderId && hash_equals($incrementId, $lastRealOrderId)) {
            return true;
        }

        $orderCustomerId = (int) $order->getCustomerId();

        return !$order->getCustomerIsGuest()
            && $orderCustomerId > 0
            && $customerSession->isLoggedIn()
            && (int) $customerSession->getCustomerId() === $orderCustomerId;
    }

    public function isCurrentTransaction(OrderInterface $order, $transactionId): bool
    {
        if (!is_string($transactionId) || '' === $transactionId) {
            return false;
        }

        $payment = $order->getPayment();
        if (null === $payment) {
            return false;
        }

        $additionalInformation = $payment->getAdditionalInformation();
        $orderTransactionId = is_array($additionalInformation) ? ($additionalInformation['transaction_id'] ?? null) : null;

        return is_string($orderTransactionId) && '' !== $orderTransactionId && hash_equals($orderTransactionId, $transactionId);
    }
}
