<?php

declare(strict_types=1);

namespace Tpay\Magento2\Notification\Validator;

use InvalidArgumentException;

class Amount
{
    private const MAX_INTEGER_DIGITS = 15;

    /** @throws InvalidArgumentException */
    public function toMinorUnits($amount): int
    {
        $decimal = $this->toDecimalString($amount);

        if (1 !== preg_match('/^(-?)(\d+)(?:\.(\d*))?$/', $decimal, $matches)) {
            throw new InvalidArgumentException('Invalid amount');
        }

        $negative = '-' === $matches[1];
        $integerPart = ltrim($matches[2], '0');
        $fraction = $matches[3] ?? '';

        if (strlen($integerPart) > self::MAX_INTEGER_DIGITS) {
            throw new InvalidArgumentException('Amount out of range');
        }

        $fraction = str_pad($fraction, 3, '0');
        $minor = ((int) $integerPart) * 100 + (int) substr($fraction, 0, 2);

        if ((int) $fraction[2] >= 5) {
            $minor++;
        }

        return $negative ? -$minor : $minor;
    }

    private function toDecimalString($amount): string
    {
        if (is_int($amount)) {
            return (string) $amount;
        }

        if (is_float($amount)) {
            if (!is_finite($amount)) {
                throw new InvalidArgumentException('Invalid amount');
            }

            return sprintf('%.6F', $amount);
        }

        if (is_string($amount)) {
            $amount = trim($amount);

            if (1 === preg_match('/^-?\d+(?:\.\d*)?$/', $amount)) {
                return $amount;
            }
        }

        throw new InvalidArgumentException('Invalid amount');
    }
}
