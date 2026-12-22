<?php

namespace Tpay\Magento2\Notification\Strategy;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tpay\Magento2\Api\Notification\Strategy\NotificationProcessorInterface;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Notification\Validator\Amount;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Service\TpayTokensService;
use Tpay\OriginApi\Dictionaries\ISO_codes\CurrencyCodesDictionary;

class CardNotificationProcessor implements NotificationProcessorInterface
{
    /** @var TpayConfigInterface */
    protected $tpayConfig;

    /** @var TpayService */
    protected $tpayService;

    /** @var TpayTokensService */
    protected $tokensService;

    /** @var TpayInterface */
    protected $tpay;

    /** @var LoggerInterface */
    protected $logger;

    /** @var PaymentMethod */
    private $paymentMethod;

    /** @var Amount */
    private $amount;

    public function __construct(
        TpayConfigInterface $tpayConfig,
        TpayService $tpayService,
        TpayTokensService $tokensService,
        TpayInterface $tpay,
        LoggerInterface $logger,
        PaymentMethod $paymentMethod,
        Amount $amount
    ) {
        $this->paymentMethod = $paymentMethod;
        $this->amount = $amount;
        $this->tpayConfig = $tpayConfig;
        $this->tpayService = $tpayService;
        $this->tokensService = $tokensService;
        $this->tpay = $tpay;
        $this->logger = $logger;
    }

    public function process($notification)
    {
        if (!is_array($notification)) {
            throw new RuntimeException('Invalid card notification type');
        }

        if ('sale' !== ($notification['type'] ?? null) || 'correct' !== ($notification['status'] ?? null)) {
            return;
        }

        $orderId = $this->decodeOrderId($notification['order_id'] ?? null);
        $order = $this->tpayService->getOrderById($orderId);

        if (!$this->paymentMethod->isTpayCard($order->getPayment() ? $order->getPayment()->getMethod() : null)) {
            throw new RuntimeException('Order was not placed with Tpay card payment method');
        }

        if (1 === (int) ($notification['test_mode'] ?? 0)) {
            $this->tpayService->addCommentToHistory(
                $orderId,
                __('Received test mode payment confirmation notification. No funds have been collected form customer.')
            );

            return;
        }

        if (!$this->isCurrencyValid($order, $notification['currency'] ?? null)) {
            $this->log(sprintf('Card notification currency mismatch for order %s', $order->getIncrementId()));

            throw new RuntimeException('Order currency mismatch');
        }

        if (!$this->isAmountValid($order, $notification['amount'] ?? null)) {
            $this->log(sprintf('Card notification amount mismatch for order %s', $order->getIncrementId()));

            throw new RuntimeException('Order amount mismatch');
        }

        $this->tpayService->confirmPayment($order, (float) $notification['amount'], (string) $notification['sale_auth'], []);
        $this->saveOriginCard($notification, $orderId);
    }

    private function decodeOrderId($encodedOrderId): string
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- order_id is Base64 per the Tpay card notification protocol
        $orderId = is_string($encodedOrderId) ? base64_decode($encodedOrderId, true) : false;

        if (false === $orderId || '' === $orderId) {
            throw new RuntimeException('Invalid card notification order id');
        }

        return $orderId;
    }

    /** @param mixed $currency ISO 4217 numeric code from the notification */
    private function isCurrencyValid($order, $currency): bool
    {
        if (!is_int($currency) && !(is_string($currency) && ctype_digit($currency))) {
            return false;
        }

        $baseCurrency = $order->getBaseCurrencyCode();

        if (!is_string($baseCurrency) || '' === $baseCurrency) {
            return false;
        }

        $expected = array_search(strtoupper($baseCurrency), CurrencyCodesDictionary::CODES, true);

        return false !== $expected && (int) $expected === (int) $currency;
    }

    private function isAmountValid($order, $amount): bool
    {
        try {
            return $this->amount->toMinorUnits($amount) === $this->amount->toMinorUnits($order->getBaseGrandTotal());
        } catch (InvalidArgumentException $e) {
            return false;
        }
    }

    private function log(string $message): void
    {
        $this->logger->error($message);
    }

    private function saveOriginCard(array $notification, string $orderId)
    {
        $order = $this->tpayService->getOrderById($orderId);

        $payment = $this->tpayService->getPayment($orderId);
        $paymentData = $payment->getData();
        $additionalPaymentInformation = is_array($paymentData['additional_information'] ?? null) ? $paymentData['additional_information'] : [];
        $storeId = null !== $order->getStoreId() ? (int) $order->getStoreId() : null;

        if (
            !empty($additionalPaymentInformation[TpayInterface::CARD_SAVE])
            && isset($notification['cli_auth'])
            && '' !== (string) $notification['cli_auth']
            && $this->tpayConfig->getCardSaveEnabled($storeId)
            && !$this->tpay->isCustomerGuest($orderId)
        ) {
            $this->tokensService->setCustomerToken(
                (string) $order->getCustomerId(),
                (string) $notification['cli_auth'],
                (string) ($notification['card'] ?? ''),
                (string) ($additionalPaymentInformation['card_vendor'] ?? 'undefined')
            );
        }
    }
}
