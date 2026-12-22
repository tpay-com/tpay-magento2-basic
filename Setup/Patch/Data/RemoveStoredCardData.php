<?php

declare(strict_types=1);

namespace Tpay\Magento2\Setup\Patch\Data;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Tpay\Magento2\Api\TpayInterface;

class RemoveStoredCardData implements DataPatchInterface
{
    public const TABLES = [
        'sales_order_payment' => 'entity_id',
        'quote_payment' => 'payment_id',
    ];
    private const BATCH_SIZE = 500;

    /** @var ModuleDataSetupInterface */
    private $moduleDataSetup;

    public function __construct(ModuleDataSetupInterface $moduleDataSetup)
    {
        $this->moduleDataSetup = $moduleDataSetup;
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

        foreach (self::TABLES as $table => $idField) {
            $this->cleanTable($connection, $this->moduleDataSetup->getTable($table), $idField);
        }

        return $this;
    }

    /** @return null|string the additional_information without card_data, null when the row does not need a change */
    public static function withoutCardData($additionalInformation): ?string
    {
        if (!is_string($additionalInformation) || '' === $additionalInformation) {
            return null;
        }

        $data = json_decode($additionalInformation, true);

        if (!is_array($data) || !array_key_exists(TpayInterface::CARDDATA, $data)) {
            return null;
        }

        unset($data[TpayInterface::CARDDATA]);
        $encoded = json_encode($data);

        return false === $encoded ? null : $encoded;
    }

    private function cleanTable(AdapterInterface $connection, string $table, string $idField): void
    {
        $lastId = 0;

        do {
            $rows = $connection->fetchAll(
                $connection->select()
                    ->from($table, [$idField, 'additional_information'])
                    ->where($idField.' > ?', $lastId)
                    ->where('additional_information LIKE ?', '%"'.TpayInterface::CARDDATA.'"%')
                    ->order($idField.' ASC')
                    ->limit(self::BATCH_SIZE)
            );

            foreach ($rows as $row) {
                $lastId = (int) $row[$idField];
                $cleaned = self::withoutCardData($row['additional_information']);

                if (null !== $cleaned) {
                    $connection->update($table, ['additional_information' => $cleaned], [$idField.' = ?' => $lastId]);
                }
            }
        } while (self::BATCH_SIZE === count($rows));
    }
}
