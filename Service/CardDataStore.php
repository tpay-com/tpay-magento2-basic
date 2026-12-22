<?php

declare(strict_types=1);

namespace Tpay\Magento2\Service;

use Magento\Checkout\Model\Session;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Payment\Model\InfoInterface;
use Tpay\Magento2\Api\TpayInterface;

class CardDataStore
{
    public const CARD_FLOW_FLAG = 'card_payment';
    public const SESSION_KEY = 'tpay_card_data';
    private const MAX_ENTRIES = 3;

    /** @var Session */
    private $checkoutSession;

    /** @var EncryptorInterface */
    private $encryptor;

    /** @var TpayService */
    private $tpayService;

    public function __construct(Session $checkoutSession, EncryptorInterface $encryptor, TpayService $tpayService)
    {
        $this->checkoutSession = $checkoutSession;
        $this->encryptor = $encryptor;
        $this->tpayService = $tpayService;
    }

    public function put(string $orderIncrementId, string $cardData): void
    {
        if ('' === $orderIncrementId || '' === $cardData) {
            return;
        }

        $entries = $this->entries();
        unset($entries[$orderIncrementId]);
        $entries[$orderIncrementId] = $this->encryptor->encrypt($cardData);

        $this->checkoutSession->setTpayCardData(array_slice($entries, -self::MAX_ENTRIES, null, true));
    }

    public function has(string $orderIncrementId): bool
    {
        return isset($this->entries()[$orderIncrementId]);
    }

    public function take(string $orderIncrementId): string
    {
        $entries = $this->entries();

        if (!isset($entries[$orderIncrementId])) {
            return '';
        }

        $cardData = $this->encryptor->decrypt($entries[$orderIncrementId]);
        unset($entries[$orderIncrementId]);
        $this->checkoutSession->setTpayCardData($entries);

        return $cardData;
    }

    public function consume(string $orderIncrementId, array $additionalInformation): string
    {
        $fromSession = $this->take($orderIncrementId);
        $passed = $additionalInformation[TpayInterface::CARDDATA] ?? '';

        return is_string($passed) && '' !== $passed ? $passed : $fromSession;
    }

    public function purgeOrderPayment(string $orderIncrementId): void
    {
        $payment = $this->tpayService->getPayment($orderIncrementId);

        if ($this->strip($payment)) {
            $this->tpayService->saveOrderPayment($payment);
        }
    }

    /** @return bool true when the payment carried card data */
    public function moveToSession(InfoInterface $payment, string $orderIncrementId): bool
    {
        $cardData = $payment->getAdditionalInformation(TpayInterface::CARDDATA);

        if (!$this->strip($payment)) {
            return false;
        }

        if (is_string($cardData) && '' !== $cardData) {
            $this->put($orderIncrementId, $cardData);
            $payment->setAdditionalInformation(self::CARD_FLOW_FLAG, true);
        }

        return true;
    }

    /** @return bool true when the key was present */
    public function strip(InfoInterface $payment): bool
    {
        $additionalInformation = $payment->getAdditionalInformation();

        if (!is_array($additionalInformation) || !array_key_exists(TpayInterface::CARDDATA, $additionalInformation)) {
            return false;
        }

        $payment->unsAdditionalInformation(TpayInterface::CARDDATA);

        return true;
    }

    /** @return array<string, string> */
    private function entries(): array
    {
        $entries = $this->checkoutSession->getTpayCardData();

        return is_array($entries) ? $entries : [];
    }
}
