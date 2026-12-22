<?php

namespace Tpay\Magento2\Notification\Strategy;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tpay\Magento2\Api\Notification\Strategy\NotificationProcessorInterface;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Notification\Validator\Amount;
use Tpay\Magento2\Notification\Validator\PaidAmountVerifier;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Service\TpayTokensService;
use Tpay\OpenApi\Model\Objects\NotificationBody\BasicPayment;

class DefaultNotificationProcessor implements NotificationProcessorInterface
{
    private const DEFAULT_NOTIFICATION_CURRENCY = 'PLN';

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

    /** @var PaidAmountVerifier */
    private $paidAmountVerifier;

    /** @var Amount */
    private $amount;

    public function __construct(
        TpayService $tpayService,
        TpayTokensService $tokensService,
        TpayInterface $tpay,
        LoggerInterface $logger,
        PaymentMethod $paymentMethod,
        PaidAmountVerifier $paidAmountVerifier,
        Amount $amount
    ) {
        $this->paymentMethod = $paymentMethod;
        $this->paidAmountVerifier = $paidAmountVerifier;
        $this->amount = $amount;
        $this->tpayService = $tpayService;
        $this->tokensService = $tokensService;
        $this->tpay = $tpay;
        $this->logger = $logger;
    }

    public function process($notification)
    {
        if (!$notification instanceof BasicPayment) {
            throw new RuntimeException('Invalid payment notification type');
        }

        if ($notification->isTestNotification()) {
            $this->logger->info('Received test notification');

            return;
        }

        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- tr_crc is Base64 per the Tpay notification protocol
        $orderId = base64_decode($notification->tr_crc->getValue());
        $order = $this->tpayService->getOrderById($orderId);

        if (!$this->paymentMethod->isTpay($order->getPayment() ? $order->getPayment()->getMethod() : null)) {
            $this->logger->error(sprintf('Tpay notification for order %s placed with a non-Tpay payment method', $order->getIncrementId()));

            throw new RuntimeException('Order was not placed with Tpay payment method');
        }

        if (!$this->validateCurrency($order, $notification)) {
            $this->logger->error(sprintf(
                'Currency mismatch for order %s: order=%s, notification=%s',
                $order->getIncrementId(),
                $order->getBaseCurrencyCode(),
                $this->getNotificationCurrency($notification)
            ));

            throw new RuntimeException('Order currency mismatch');
        }

        if (!$this->validateAmount($order, $notification)) {
            $this->logger->error(sprintf(
                'Amount mismatch for order %s: order=%s, notification=%s',
                $order->getIncrementId(),
                $order->getBaseGrandTotal(),
                $notification->tr_amount->getValue()
            ));

            throw new RuntimeException('Order amount mismatch');
        }

        if (1 === $notification->test_mode->getValue()) {
            $this->tpayService->addCommentToHistory(
                $orderId,
                __('Received test mode payment confirmation notification. No funds have been collected form customer.')
            );

            return;
        }

        switch ($notification->tr_status->getValue()) {
            case 'TRUE':
            case 'PAID':
                $this->handlePaidNotification($order, $notification);
                break;
            case 'CHARGEBACK':
                $this->tpayService->handleChargeback($orderId, (string) $notification->tr_id->getValue());
                break;
        }

        $this->saveCard($notification, $orderId);
    }

    private function handlePaidNotification($order, BasicPayment $notification): void
    {
        $trError = $notification->tr_error ? $notification->tr_error->getValue() : null;
        $trPaid = $notification->tr_paid ? $notification->tr_paid->getValue() : null;

        $result = $this->paidAmountVerifier->verify($trError, $trPaid, $order->getBaseGrandTotal());

        if (PaidAmountVerifier::RESULT_PAID !== $result) {
            $this->logger->error(sprintf(
                'Rejected Tpay payment notification for order %s: result=%s, tr_error=%s, tr_paid=%s, order base total=%s',
                $order->getIncrementId(),
                $result,
                is_scalar($trError) ? (string) $trError : 'null',
                is_scalar($trPaid) ? (string) $trPaid : 'null',
                $order->getBaseGrandTotal()
            ));

            throw new RuntimeException('Paid amount mismatch');
        }

        $this->tpayService->confirmPayment(
            $order,
            $this->amount->toMinorUnits($trPaid) / 100,
            $notification->tr_id->getValue(),
            []
        );
    }

    private function saveCard(BasicPayment $notification, string $orderId)
    {
        $cardTokenValue = $notification->card_token ? $notification->card_token->getValue() : null;
        if ((!is_string($cardTokenValue) || '' === $cardTokenValue) && isset($notification->tokenPaymentData_tokenValue) && $notification->tokenPaymentData_tokenValue) {
            $cardTokenValue = $notification->tokenPaymentData_tokenValue->getValue();
        }

        if (!is_string($cardTokenValue) || '' === $cardTokenValue) {
            return;
        }

        if ($this->tpay->isCustomerGuest($orderId)) {
            return;
        }

        $order = $this->tpayService->getOrderById($orderId);

        $token = $this->tokensService->getWithoutAuthCustomerTokens(
            (string) $order->getCustomerId(),
            $notification->tr_crc->getValue()
        );

        if (!empty($token)) {
            $this->tokensService->updateTokenById((int) $token['tokenId'], $cardTokenValue);
        }
    }

    private function validateAmount($order, BasicPayment $notification): bool
    {
        try {
            return $this->amount->toMinorUnits($order->getBaseGrandTotal()) === $this->amount->toMinorUnits($notification->tr_amount->getValue());
        } catch (InvalidArgumentException $e) {
            return false;
        }
    }

    private function validateCurrency($order, BasicPayment $notification): bool
    {
        $orderCurrency = $order->getBaseCurrencyCode();

        if (!is_string($orderCurrency) || '' === trim($orderCurrency)) {
            return false;
        }

        return strtoupper(trim($orderCurrency)) === $this->getNotificationCurrency($notification);
    }

    private function getNotificationCurrency(BasicPayment $notification): string
    {
        $value = null;

        if (isset($notification->tr_currency) && $notification->tr_currency) {
            $value = $notification->tr_currency->getValue();
        }

        if (null === $value || (is_string($value) && '' === trim($value))) {
            return self::DEFAULT_NOTIFICATION_CURRENCY;
        }

        return is_string($value) ? strtoupper(trim($value)) : '';
    }
}
