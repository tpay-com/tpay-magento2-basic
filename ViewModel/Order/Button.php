<?php

namespace Tpay\Magento2\ViewModel\Order;

use Magento\Framework\Registry;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Tpay\Magento2\Model\TpayPayment;

class Button implements ArgumentInterface
{
    /** @var Registry */
    private $registry;

    public function __construct(Registry $registry)
    {
        $this->registry = $registry;
    }

    public function shouldShowButton(): bool
    {
        $order = $this->getOrder();
        if (null === $order || TpayPayment::ORDER_STATUS_PENDING !== $order->getStatus()) {
            return false;
        }

        return !empty($this->getPaymentUrl());
    }

    public function getPaymentUrl(): ?string
    {
        $order = $this->getOrder();
        $payment = null !== $order ? $order->getPayment() : null;
        if (null === $payment) {
            return null;
        }
        $info = $payment->getAdditionalInformation();
        $url = is_array($info) ? ($info['transaction_url'] ?? null) : null;

        if (!is_string($url) || 1 !== preg_match('#^https?://#i', $url)) {
            return null;
        }

        return $url;
    }

    private function getOrder(): ?OrderInterface
    {
        $order = $this->registry->registry('current_order');

        return $order instanceof OrderInterface ? $order : null;
    }
}
