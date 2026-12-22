<?php

declare(strict_types=1);

namespace Tpay\Magento2\Model\ApiFacade\Refund;

use LogicException;

if (!class_exists(RefundCardOriginApiFactory::class)) {
    class RefundCardOriginApiFactory
    {
        public function create(array $data = [])
        {
            throw new LogicException('Mock create() in the test.');
        }
    }
}
