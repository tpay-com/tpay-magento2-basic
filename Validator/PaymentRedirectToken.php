<?php

declare(strict_types=1);

namespace Tpay\Magento2\Validator;

use Magento\Checkout\Model\Session;

class PaymentRedirectToken
{
    public const SESSION_KEY = 'tpay_redirect_tokens';
    private const MAX_TOKENS = 10;

    public function issue(Session $checkoutSession): string
    {
        $token = bin2hex(random_bytes(16));
        $tokens = $this->tokens($checkoutSession);
        $tokens[] = $token;

        $checkoutSession->setTpayRedirectTokens(array_slice($tokens, -self::MAX_TOKENS));

        return $token;
    }

    public function isValid(Session $checkoutSession, $token): bool
    {
        if (!is_string($token) || 1 !== preg_match('/^[0-9a-f]{32}$/D', $token)) {
            return false;
        }

        foreach ($this->tokens($checkoutSession) as $issued) {
            if (is_string($issued) && hash_equals($issued, $token)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> */
    private function tokens(Session $checkoutSession): array
    {
        $tokens = $checkoutSession->getTpayRedirectTokens();

        return is_array($tokens) ? array_values($tokens) : [];
    }
}
