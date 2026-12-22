<?php

declare(strict_types=1);

namespace Magento\Framework\Controller\Result;

use LogicException;

if (!class_exists(JsonFactory::class)) {
    class JsonFactory
    {
        public function create(array $data = [])
        {
            throw new LogicException('Mock create() in the test.');
        }
    }
}
