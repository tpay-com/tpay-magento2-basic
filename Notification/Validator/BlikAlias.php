<?php

declare(strict_types=1);

namespace Tpay\Magento2\Notification\Validator;

use InvalidArgumentException;

class BlikAlias
{
    /** @throws InvalidArgumentException */
    public function getCustomerId(string $alias): int
    {
        if (1 !== preg_match('/^[A-Za-z0-9]+-([1-9][0-9]{0,9})$/', $alias, $matches)) {
            throw new InvalidArgumentException('Unsupported BLIK alias format');
        }

        $customerId = (int) $matches[1];

        if ($customerId <= 0 || $customerId > 4294967295) {
            throw new InvalidArgumentException('Unsupported BLIK alias format');
        }

        return $customerId;
    }
}
