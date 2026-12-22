<?php

declare(strict_types=1);

namespace Tpay\Magento2\Model\ApiFacade;

use LogicException;

if (!class_exists(OpenApiFactory::class)) {
    class OpenApiFactory
    {
        public function create(array $data = [])
        {
            throw new LogicException('Mock create() in the test.');
        }
    }
}
