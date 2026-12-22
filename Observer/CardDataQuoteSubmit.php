<?php

declare(strict_types=1);

namespace Tpay\Magento2\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Payment\Model\InfoInterface;
use Magento\Sales\Model\Order;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Service\CardDataStore;

class CardDataQuoteSubmit implements ObserverInterface
{
    /** @var CardDataStore */
    private $cardDataStore;

    /** @var PaymentMethod */
    private $paymentMethod;

    public function __construct(
        CardDataStore $cardDataStore,
        PaymentMethod $paymentMethod
    ) {
        $this->paymentMethod = $paymentMethod;
        $this->cardDataStore = $cardDataStore;
    }

    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        /** @var null|Order $order */
        $order = $event->getData('order');
        $quote = $event->getData('quote');

        if ('sales_model_service_quote_submit_success' === $event->getName()) {
            $this->stripQuotePayment($quote);

            return;
        }

        if (null === $order) {
            return;
        }

        $payment = $order->getPayment();

        if ($payment instanceof InfoInterface && $this->paymentMethod->isTpay($payment->getMethod())) {
            $this->cardDataStore->moveToSession($payment, (string) $order->getIncrementId());
        }
    }

    /** @param mixed $quote Magento\Quote\Model\Quote */
    private function stripQuotePayment($quote): void
    {
        if (!is_object($quote) || !method_exists($quote, 'getPayment')) {
            return;
        }

        $payment = $quote->getPayment();

        if ($payment instanceof InfoInterface) {
            $this->cardDataStore->strip($payment);
        }
    }
}
