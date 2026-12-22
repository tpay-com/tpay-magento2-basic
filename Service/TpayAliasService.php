<?php

declare(strict_types=1);

namespace Tpay\Magento2\Service;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use RuntimeException;
use Throwable;
use Tpay\Magento2\Api\AliasRepositoryInterface;
use Tpay\Magento2\Api\Data\AliasInterface;
use Tpay\Magento2\Model\ResourceModel\Alias\Collection;

class TpayAliasService implements TpayAliasServiceInterface
{
    private const MERCHANT_ID_PATH = 'payment/tpaycom_magento2basic/general_settings/merchant_id';
    private const ACCOUNT_SHARE_SCOPE_PATH = 'customer/account_share/scope';

    /** @var ResourceConnection */
    protected $resourceConnection;

    /** @var Collection */
    protected $collection;

    /** @var AliasRepositoryInterface */
    protected $aliasRepository;

    /** @var null|StoreManagerInterface */
    private $storeManager;

    /** @var null|ScopeConfigInterface */
    private $scopeConfig;

    public function __construct(
        ResourceConnection $resourceConnection,
        Collection $collection,
        AliasRepositoryInterface $aliasRepository,
        ?StoreManagerInterface $storeManager = null,
        ?ScopeConfigInterface $scopeConfig = null
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->collection = $collection;
        $this->aliasRepository = $aliasRepository;
        $this->storeManager = $storeManager;
        $this->scopeConfig = $scopeConfig;
    }

    public function getCustomerAlias(int $customerId, ?int $storeId = null)
    {
        $effectiveStoreId = $this->resolveStoreId($storeId);
        $connection = $this->resourceConnection->getConnection();
        $tableName = $this->resourceConnection->getTableName('tpay_blik_aliases');

        if (null !== $effectiveStoreId && $effectiveStoreId > 0) {
            if (!$this->isCustomerAllowedInStore($customerId, $effectiveStoreId)) {
                return null;
            }

            $row = $this->findMerchantAliasRow($customerId, $effectiveStoreId, true);

            return null !== $row ? $row['alias'] : null;
        }

        $select = $connection->select()
            ->from($tableName)
            ->where('cli_id = ?', $customerId)
            ->where('store_id = ?', 0)
            ->limit(1);

        $row = $connection->fetchRow($select);

        return is_array($row) && isset($row['alias']) ? $row['alias'] : null;
    }

    public function saveCustomerAlias(int $customerId, string $alias, ?int $storeId = null): void
    {
        $effectiveStoreId = $this->resolveStoreId($storeId);
        if (null !== $effectiveStoreId && $effectiveStoreId > 0 && !$this->isCustomerAllowedInStore($customerId, $effectiveStoreId)) {
            throw new RuntimeException('Customer does not belong to notification store website');
        }

        $aliasStoreId = $effectiveStoreId;
        if (null !== $effectiveStoreId && $effectiveStoreId > 0) {
            // an alias belongs to the Tpay merchant: update the one saved in any store view of the same merchant
            $row = $this->findMerchantAliasRow($customerId, $effectiveStoreId, false);
            $aliasStoreId = null !== $row ? (int) $row['store_id'] : $effectiveStoreId;
        }

        $aliasEntity = null === $aliasStoreId
            ? $this->aliasRepository->findByCustomerId($customerId)
            : $this->aliasRepository->findByCustomerId($customerId, $aliasStoreId);

        if (!$aliasEntity) {
            return;
        }

        if (!$aliasEntity->getId()) {
            $aliasEntity->setCustomerId($customerId)
                ->setStoreId((int) ($aliasStoreId ?? 0))
                ->setAlias($alias)
                ->created();

            $this->aliasRepository->save($aliasEntity);

            return;
        }

        $aliasEntity->setAlias($alias);
        $this->aliasRepository->save($aliasEntity);
    }

    public function removeCustomerAlias(int $customerId, string $alias, ?int $storeId = null): void
    {
        $effectiveStoreId = $this->resolveStoreId($storeId);
        if (null !== $effectiveStoreId && $effectiveStoreId > 0 && !$this->isCustomerAllowedInStore($customerId, $effectiveStoreId)) {
            throw new NoSuchEntityException(__('Alias for customerId %1 not found', $customerId));
        }

        if (null !== $effectiveStoreId && $effectiveStoreId > 0) {
            $this->removeMerchantAlias($customerId, $alias, $effectiveStoreId);

            return;
        }

        $aliasEntity = null === $effectiveStoreId
            ? $this->aliasRepository->findByCustomerId($customerId)
            : $this->aliasRepository->findByCustomerId($customerId, $effectiveStoreId);

        if (!$aliasEntity || !$aliasEntity->getId()) {
            throw new NoSuchEntityException(__('Alias for customerId %1 not found', $customerId));
        }

        $storedAlias = $aliasEntity->getAlias();

        if (null === $storedAlias || '' === $alias || !hash_equals($storedAlias, $alias)) {
            return;
        }

        $this->aliasRepository->remove($aliasEntity);
    }

    /** The alias entity that getCustomerAlias() returns the value of. */
    public function getCustomerAliasEntity(int $customerId, ?int $storeId = null): ?AliasInterface
    {
        $effectiveStoreId = $this->resolveStoreId($storeId);
        if (null === $effectiveStoreId || $effectiveStoreId <= 0) {
            $entity = $this->aliasRepository->findByCustomerId($customerId, 0);

            return $entity && $entity->getId() ? $entity : null;
        }

        if (!$this->isCustomerAllowedInStore($customerId, $effectiveStoreId)) {
            return null;
        }

        $row = $this->findMerchantAliasRow($customerId, $effectiveStoreId, true);
        if (null === $row) {
            return null;
        }

        $entity = $this->aliasRepository->findByCustomerId($customerId, (int) $row['store_id']);

        return $entity && $entity->getId() && hash_equals((string) $row['alias'], (string) $entity->getAlias()) ? $entity : null;
    }

    /**
     * The alias of the customer saved in a store view of the same Tpay merchant as $storeId: the one of $storeId
     * first, then the newest one; with $withLegacy, an alias saved before aliases had a store (store_id 0).
     */
    private function findMerchantAliasRow(int $customerId, int $storeId, bool $withLegacy): ?array
    {
        $storeIds = $this->getMerchantStoreIds($storeId);
        if ($withLegacy && $this->canUseLegacyUnscopedAlias($storeId)) {
            $storeIds[] = 0;
        }

        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName('tpay_blik_aliases'))
            ->where('cli_id = ?', $customerId)
            ->where('store_id IN (?)', $storeIds)
            ->where("alias <> ''")
            ->order('id DESC');
        $rows = $connection->fetchAll($select);
        if (!is_array($rows) || [] === $rows) {
            return null;
        }

        foreach ([$storeId, null, 0] as $preferredStoreId) {
            foreach ($rows as $row) {
                $rowStoreId = (int) $row['store_id'];
                if (null === $preferredStoreId ? $rowStoreId > 0 : $rowStoreId === $preferredStoreId) {
                    return $row;
                }
            }
        }

        return null;
    }

    private function removeMerchantAlias(int $customerId, string $alias, int $storeId): void
    {
        $storeIds = $this->getMerchantStoreIds($storeId);
        if ($this->canUseLegacyUnscopedAlias($storeId)) {
            $storeIds[] = 0;
        }

        $found = false;
        foreach (array_unique($storeIds) as $aliasStoreId) {
            $aliasEntity = $this->aliasRepository->findByCustomerId($customerId, $aliasStoreId);
            if (!$aliasEntity || !$aliasEntity->getId()) {
                continue;
            }

            $found = true;
            $storedAlias = $aliasEntity->getAlias();
            if (null !== $storedAlias && '' !== $alias && hash_equals($storedAlias, $alias)) {
                $this->aliasRepository->remove($aliasEntity);
            }
        }

        if (!$found) {
            throw new NoSuchEntityException(__('Alias for customerId %1 not found', $customerId));
        }
    }

    /** @return int[] $storeId and the other store views with the same Tpay merchant ID */
    private function getMerchantStoreIds(int $storeId): array
    {
        if (null === $this->storeManager || null === $this->scopeConfig) {
            return [$storeId];
        }

        $merchantId = $this->getMerchantId($storeId);
        if ('' === $merchantId) {
            return [$storeId];
        }

        $storeIds = [$storeId];
        try {
            foreach ($this->storeManager->getStores() as $store) {
                $id = (int) $store->getId();
                if ($id > 0 && $id !== $storeId && $merchantId === $this->getMerchantId($id)) {
                    $storeIds[] = $id;
                }
            }
        } catch (Throwable $e) {
            return [$storeId];
        }

        return $storeIds;
    }

    private function getMerchantId(int $storeId): string
    {
        return trim((string) $this->scopeConfig->getValue(self::MERCHANT_ID_PATH, ScopeInterface::SCOPE_STORE, $storeId));
    }

    private function resolveStoreId(?int $storeId): ?int
    {
        if (null !== $storeId) {
            return $storeId;
        }

        if (null === $this->storeManager) {
            return null;
        }

        try {
            return (int) $this->storeManager->getStore()->getId();
        } catch (Throwable $e) {
            return null;
        }
    }

    private function canUseLegacyUnscopedAlias(int $storeId): bool
    {
        if (null === $this->scopeConfig) {
            return true;
        }

        $defaultMerchant = trim((string) $this->scopeConfig->getValue(self::MERCHANT_ID_PATH));
        $storeMerchant = trim((string) $this->scopeConfig->getValue(self::MERCHANT_ID_PATH, ScopeInterface::SCOPE_STORE, $storeId));

        return '' !== $defaultMerchant && $defaultMerchant === $storeMerchant;
    }

    private function isCustomerAllowedInStore(int $customerId, int $storeId): bool
    {
        if (null === $this->storeManager) {
            return true;
        }

        // 0 = global customer accounts across websites; 1 (Magento default) = per-website customer accounts
        if (null !== $this->scopeConfig) {
            $shareScope = $this->scopeConfig->getValue(self::ACCOUNT_SHARE_SCOPE_PATH);
            if (null !== $shareScope && '' !== (string) $shareScope && 0 === (int) $shareScope) {
                return true;
            }
        }

        try {
            $storeWebsiteId = (int) $this->storeManager->getStore($storeId)->getWebsiteId();
            if ($storeWebsiteId <= 0) {
                return true;
            }

            $connection = $this->resourceConnection->getConnection();
            $customerTable = $this->resourceConnection->getTableName('customer_entity');
            $select = $connection->select()
                ->from($customerTable, ['website_id'])
                ->where('entity_id = ?', $customerId)
                ->limit(1);
            $customerWebsiteId = $connection->fetchOne($select);
            if (false === $customerWebsiteId || null === $customerWebsiteId) {
                return false;
            }

            $customerWebsiteId = (int) $customerWebsiteId;

            return 0 === $customerWebsiteId || $customerWebsiteId === $storeWebsiteId;
        } catch (Throwable $e) {
            return false;
        }
    }
}
