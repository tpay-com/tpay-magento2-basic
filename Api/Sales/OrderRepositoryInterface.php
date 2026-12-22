<?php

declare(strict_types=1);

namespace Tpay\Magento2\Api\Sales;

use Magento\Sales\Api\OrderRepositoryInterface as MagentoOrderRepositoryInterface;

interface OrderRepositoryInterface extends MagentoOrderRepositoryInterface
{
    public function getByIncrementId(string $incrementId): \Magento\Sales\Api\Data\OrderInterface;
}
