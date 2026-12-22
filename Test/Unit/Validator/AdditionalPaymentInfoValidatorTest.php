<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Validator;

use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Validator\AdditionalPaymentInfoValidator;

class AdditionalPaymentInfoValidatorTest extends TestCase
{
    public function testMissingBlikCodeIsNotBlik(): void
    {
        $this->assertFalse((new AdditionalPaymentInfoValidator())->validateBlikIfPresent(['group' => 150]));
    }

    public function testNullBlikCodeIsNotBlik(): void
    {
        $this->assertFalse((new AdditionalPaymentInfoValidator())->validateBlikIfPresent(['blik_code' => null]));
    }

    public function testSixDigitCodeOrAliasIsBlik(): void
    {
        $validator = new AdditionalPaymentInfoValidator();

        $this->assertTrue($validator->validateBlikIfPresent(['blik_code' => '123456']));
        $this->assertTrue($validator->validateBlikIfPresent(['blik_alias' => true]));
    }

    public function testArrayOrNonDigitBlikCodeIsNotBlik(): void
    {
        $validator = new AdditionalPaymentInfoValidator();

        $this->assertFalse($validator->validateBlikIfPresent(['blik_code' => ['123456']]));
        $this->assertFalse($validator->validateBlikIfPresent(['blik_code' => '12345a']));
        $this->assertFalse($validator->validateBlikIfPresent(['blik_alias' => 'false']));
    }
}
