<?php

declare(strict_types=1);

namespace Tpay\Magento2\Setup\Patch\Data;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

class EncryptApiSecrets implements DataPatchInterface
{
    public const SECRET_PATHS = [
        'payment/tpaycom_magento2basic/general_settings/security_code',
        'payment/tpaycom_magento2basic/openapi_settings/open_api_password',
        'payment/tpaycom_magento2basic/originapi_settings/api_password',
        'payment/tpaycom_magento2basic/cardpayment_settings/cardpayment_originapi_settings/verification_code',
        'payment/tpaycom_magento2basic/cardpayment_settings/cardpayment_originapi_settings/card_api_password',
    ];

    /** @var ModuleDataSetupInterface */
    private $moduleDataSetup;

    /** @var EncryptorInterface */
    private $encryptor;

    public function __construct(ModuleDataSetupInterface $moduleDataSetup, EncryptorInterface $encryptor)
    {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->encryptor = $encryptor;
    }

    public static function getDependencies()
    {
        return [];
    }

    public function getAliases()
    {
        return [];
    }

    public function apply()
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable('core_config_data');

        $rows = $connection->fetchAll(
            $connection->select()
                ->from($table, ['config_id', 'value'])
                ->where('path IN (?)', static::SECRET_PATHS)
        );

        foreach ($rows as $row) {
            $value = $row['value'];

            if (!is_string($value) || '' === $value || $this->isEncrypted($value)) {
                continue;
            }

            $connection->update(
                $table,
                ['value' => $this->encryptor->encrypt($value)],
                ['config_id = ?' => (int) $row['config_id']]
            );
        }

        return $this;
    }

    private function isEncrypted(string $value): bool
    {
        return 1 === preg_match('/^\d+:\d+:\S+$/', $value) && '' !== $this->encryptor->decrypt($value);
    }
}
