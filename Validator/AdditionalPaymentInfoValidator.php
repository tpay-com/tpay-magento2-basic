<?php

declare(strict_types=1);

namespace Tpay\Magento2\Validator;

use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Service\CardDataStore;

class AdditionalPaymentInfoValidator
{
    public function validateCardData(array $data): bool
    {
        return !empty($data[TpayInterface::CARDDATA]) || !empty($data[TpayInterface::CARD_ID]) || !empty($data[CardDataStore::CARD_FLOW_FLAG]);
    }

    public function validateBlikIfPresent(array $data): bool
    {
        $blikCode = $data[TpayInterface::BLIK_CODE] ?? '';

        return (is_string($blikCode) && 1 === preg_match('/^\d{6}$/', $blikCode))
            || (!empty($data[TpayInterface::BLIK_ALIAS]) && 'false' !== $data[TpayInterface::BLIK_ALIAS]);
    }

    public function validatePresenceOfGroupOrChannel(array $data): bool
    {
        return empty(array_intersect(array_keys($data), [TpayInterface::GROUP, TpayInterface::CHANNEL]));
    }
}
