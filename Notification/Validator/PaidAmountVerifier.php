<?php

declare(strict_types=1);

namespace Tpay\Magento2\Notification\Validator;

use InvalidArgumentException;

class PaidAmountVerifier
{
    public const RESULT_PAID = 'paid';
    public const RESULT_AMOUNT_MISMATCH = 'amount_mismatch';
    public const RESULT_SURCHARGE = 'surcharge';
    public const RESULT_OVERPAY = 'overpay';
    public const RESULT_UNKNOWN_ERROR = 'unknown_error';
    public const RESULT_INVALID_AMOUNT = 'invalid_amount';

    /** @var Amount */
    private $amount;

    public function __construct(Amount $amount)
    {
        $this->amount = $amount;
    }

    /**
     * @param mixed $trError   tr_error from the verified notification
     * @param mixed $trPaid    tr_paid from the verified notification
     * @param mixed $amountDue amount the order was registered with in Tpay (order base grand total)
     */
    public function verify($trError, $trPaid, $amountDue): string
    {
        if (self::RESULT_SURCHARGE === $trError) {
            return self::RESULT_SURCHARGE;
        }

        if (self::RESULT_OVERPAY === $trError) {
            return self::RESULT_OVERPAY;
        }

        if ('none' !== $trError) {
            return self::RESULT_UNKNOWN_ERROR;
        }

        try {
            $paid = $this->amount->toMinorUnits($trPaid);
            $due = $this->amount->toMinorUnits($amountDue);
        } catch (InvalidArgumentException $e) {
            return self::RESULT_INVALID_AMOUNT;
        }

        if ($due <= 0 || $paid !== $due) {
            return self::RESULT_AMOUNT_MISMATCH;
        }

        return self::RESULT_PAID;
    }
}
