<?php

declare(strict_types=1);

namespace Tpay\Magento2\Notification\Validator;

use Tpay\Magento2\Api\TpayInterface;

class PaymentMethod
{
    public const CARDS_CODE = 'Tpay_Magento2_Cards';

    public function isTpay(?string $methodCode): bool
    {
        if (null === $methodCode) {
            return false;
        }

        if (TpayInterface::CODE === $methodCode || self::CARDS_CODE === $methodCode) {
            return true;
        }

        return 1 === preg_match('/^generic-[0-9]+$/', $methodCode);
    }

    public function isTpayCard(?string $methodCode): bool
    {
        return TpayInterface::CODE === $methodCode || self::CARDS_CODE === $methodCode;
    }
}
