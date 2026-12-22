<?php

declare(strict_types=1);

namespace Tpay\OpenApi\Api;

use LogicException;

if (!class_exists(TpayApiFactory::class)) {
    class TpayApiFactory
    {
        public function create(array $data = [])
        {
            throw new LogicException('Mock create() in the test.');
        }
    }
}
