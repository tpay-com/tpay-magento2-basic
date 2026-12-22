<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Fixtures;

use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * @mixin \PHPUnit\Framework\TestCase
 */
trait OrderLockTrait
{
    /** @param string[] $calls */
    private function orderLock(array &$calls, bool $acquired = true, int $entityId = 100): LockManagerInterface
    {
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->method('lock')->willReturnCallback(function (string $name, int $timeout) use (&$calls, $acquired, $entityId): bool {
            $this->assertSame('tpay_order_'.$entityId, $name);
            $this->assertGreaterThan(0, $timeout, 'the lock must not be waited for forever');
            $calls[] = 'lock';

            return $acquired;
        });
        $lock->method('unlock')->willReturnCallback(function (string $name) use (&$calls, $entityId): bool {
            $this->assertSame('tpay_order_'.$entityId, $name);
            $calls[] = 'unlock';

            return true;
        });

        return $lock;
    }

    private function orderSearchCriteriaBuilder(int $entityId = 100): SearchCriteriaBuilder
    {
        $builder = $this->createMock(SearchCriteriaBuilder::class);
        $builder->method('addFilter')->willReturnCallback(function ($field, $value) use ($builder, $entityId) {
            $this->assertSame('entity_id', $field);
            $this->assertSame($entityId, $value);

            return $builder;
        });
        $builder->method('setPageSize')->willReturnSelf();
        $builder->method('create')->willReturn($this->createMock(SearchCriteria::class));

        return $builder;
    }

    /**
     * @param MockObject $orderRepository mock of OrderRepositoryInterface
     * @param string[]   $calls
     */
    private function stubFreshOrder(MockObject $orderRepository, ?Order $fresh, array &$calls): void
    {
        $orderRepository->method('getList')->willReturnCallback(function () use ($fresh, &$calls) {
            $calls[] = 'load';
            $result = $this->createMock(OrderSearchResultInterface::class);
            $result->method('getItems')->willReturn(null === $fresh ? [] : [$fresh]);

            return $result;
        });
    }
}
