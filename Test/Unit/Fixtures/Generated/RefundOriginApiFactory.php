<?php

declare(strict_types=1);

namespace Tpay\Magento2\Model\ApiFacade\Refund;

use LogicException;

if (!class_exists(RefundOriginApiFactory::class)) {
    class RefundOriginApiFactory
    {
        public function create(array $data = [])
        {
            throw new LogicException('Mock create() in the test.');
        }
    }
}
