<?php

declare(strict_types=1);

namespace Magento\Sales\Model;

use LogicException;

if (!class_exists(OrderFactory::class)) {
    class OrderFactory
    {
        public function create(array $data = [])
        {
            throw new LogicException('Mock create() in the test.');
        }
    }
}
