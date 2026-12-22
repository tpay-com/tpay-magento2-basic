<?php

declare(strict_types=1);

namespace Tpay\Magento2\Validator;

class RsaKey
{
    public function normalize($value): ?string
    {
        if (null === $value) {
            return '';
        }

        if (!is_string($value)) {
            return null;
        }

        $key = (string) preg_replace('/\s+/', '', $value);

        if ('' === $key) {
            return '';
        }

        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- the key is Base64 by definition (strict mode validation)
        if (1 !== preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $key) || false === base64_decode($key, true)) {
            return null;
        }

        return $key;
    }

    public function isValid($value): bool
    {
        return null !== $this->normalize($value);
    }
}
