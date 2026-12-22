<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Helper;

use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Helper\IpValidator;

class IpValidatorTest extends TestCase
{
    /** @dataProvider notPublic */
    public function testMissingOrPrivateAddressIsNotPublic(?string $ip): void
    {
        $this->assertFalse((new IpValidator())->isPublic($ip));
    }

    public function notPublic(): array
    {
        return ['null' => [null], 'empty' => [''], 'private' => ['192.168.1.10'], 'loopback' => ['127.0.0.1'], 'not an IP' => ['abc']];
    }

    public function testPublicAddressIsPublic(): void
    {
        $this->assertTrue((new IpValidator())->isPublic('8.8.8.8'));
    }
}
