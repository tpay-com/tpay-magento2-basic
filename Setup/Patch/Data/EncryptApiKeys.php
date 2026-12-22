<?php

declare(strict_types=1);

namespace Tpay\Magento2\Setup\Patch\Data;

class EncryptApiKeys extends EncryptApiSecrets
{
    public const SECRET_PATHS = [
        'payment/tpaycom_magento2basic/originapi_settings/api_key_tpay',
        'payment/tpaycom_magento2basic/cardpayment_settings/cardpayment_originapi_settings/card_api_key_tpay',
    ];

    public static function getDependencies()
    {
        return [EncryptApiSecrets::class];
    }
}
