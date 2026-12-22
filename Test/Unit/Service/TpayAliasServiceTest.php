<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Service;

use Exception;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Api\AliasRepositoryInterface;
use Tpay\Magento2\Model\Alias;
use Tpay\Magento2\Model\ResourceModel\Alias\Collection;
use Tpay\Magento2\Service\TpayAliasService;

class TpayAliasServiceTest extends TestCase
{
    /** @var AliasRepositoryInterface|MockObject */
    private $repository;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(AliasRepositoryInterface::class);
    }

    public function testStoredAliasIsRemovedWhenItIsTheUnregisteredOne(): void
    {
        $stored = $this->storedAlias('CurrentAlias-42');
        $this->repository->expects($this->once())->method('remove')->with($stored);

        $this->service()->removeCustomerAlias(42, 'CurrentAlias-42');
    }

    public function testUnregisterOfDifferentAliasDoesNotRemoveStoredAlias(): void
    {
        $this->storedAlias('CurrentAlias-42');
        $this->repository->expects($this->never())->method('remove');

        $this->service()->removeCustomerAlias(42, 'DifferentAlias-42');
    }

    public function testAliasComparisonIsCaseSensitive(): void
    {
        $this->storedAlias('CurrentAlias-42');
        $this->repository->expects($this->never())->method('remove');

        $this->service()->removeCustomerAlias(42, 'currentalias-42');
    }

    public function testMissingAliasStillThrows(): void
    {
        $empty = $this->createMock(Alias::class);
        $empty->method('getId')->willReturn(null);
        $this->repository->method('findByCustomerId')->willReturn($empty);
        $this->repository->expects($this->never())->method('remove');

        $this->expectException(Exception::class);

        $this->service()->removeCustomerAlias(42, 'CurrentAlias-42');
    }

    public function testAliasSavedInAnotherStoreViewOfTheSameMerchantIsUsed(): void
    {
        $service = $this->merchantService(['tpay_blik_aliases' => [['id' => 5, 'store_id' => 2, 'alias' => 'Alias-42']]], $storeIds);

        $this->assertSame('Alias-42', $service->getCustomerAlias(42, 1));
        $this->assertSame([1, 2, 0], $storeIds);
    }

    public function testStoreOfAnotherMerchantIsNotSearched(): void
    {
        $service = $this->merchantService(['tpay_blik_aliases' => []], $storeIds);

        $this->assertNull($service->getCustomerAlias(42, 3));
        $this->assertSame([3], $storeIds);
    }

    public function testAliasOfTheSameMerchantIsUpdatedInsteadOfAddingAnother(): void
    {
        $service = $this->merchantService(['tpay_blik_aliases' => [['id' => 5, 'store_id' => 2, 'alias' => 'Old-42']]], $storeIds);
        $stored = $this->createMock(Alias::class);
        $stored->method('getId')->willReturn(5);
        $stored->expects($this->once())->method('setAlias')->with('New-42')->willReturnSelf();
        $this->repository->method('findByCustomerId')->with(42, 2)->willReturn($stored);
        $this->repository->expects($this->once())->method('save')->with($stored);

        $service->saveCustomerAlias(42, 'New-42', 1);
    }

    /**
     * Stores 1 and 2 have merchant 1000 (also the default), store 3 has merchant 2000; customer accounts are global.
     *
     * @param array<string, array<int, array<string, mixed>>> $tables
     * @param null|int[]                                     $storeIds store ids of the alias query (by reference)
     */
    private function merchantService(array $tables, ?array &$storeIds): TpayAliasService
    {
        $merchants = [1 => '1000', 2 => '1000', 3 => '2000'];
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(function ($path, $scope = null, $storeId = null) use ($merchants) {
            if ('customer/account_share/scope' === $path) {
                return '0';
            }

            return null === $storeId ? '1000' : $merchants[(int) $storeId];
        });

        $stores = [];
        foreach (array_keys($merchants) as $id) {
            $store = $this->createMock(StoreInterface::class);
            $store->method('getId')->willReturn($id);
            $stores[] = $store;
        }
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);

        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('where')->willReturnCallback(function ($condition, $value = null) use ($select, &$storeIds) {
            if ('store_id IN (?)' === $condition) {
                $storeIds = $value;
            }

            return $select;
        });
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturnCallback(function () use ($tables, &$storeIds) {
            return array_values(array_filter($tables['tpay_blik_aliases'], fn (array $row) => in_array($row['store_id'], $storeIds, true)));
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new TpayAliasService($resource, $this->createMock(Collection::class), $this->repository, $storeManager, $scopeConfig);
    }

    private function storedAlias(string $value): Alias
    {
        $alias = $this->createMock(Alias::class);
        $alias->method('getId')->willReturn(7);
        $alias->method('getAlias')->willReturn($value);
        $this->repository->method('findByCustomerId')->with(42)->willReturn($alias);

        return $alias;
    }

    private function service(): TpayAliasService
    {
        return new TpayAliasService(
            $this->createMock(ResourceConnection::class),
            $this->createMock(Collection::class),
            $this->repository
        );
    }
}
