<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Config;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Locale\Resolver;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Model\Config\Backend\RsaKey as RsaKeyBackend;
use Tpay\Magento2\Provider\ConfigurationProvider;
use Tpay\Magento2\Validator\RsaKey;

class RsaKeyTest extends TestCase
{
    private const PAYLOAD = '<img src=x onerror=window.__xss=1>';

    /** @dataProvider maliciousValues */
    public function testMaliciousValueIsRejectedOnSave(string $value): void
    {
        $backend = $this->backend();
        $backend->setValue($value);

        $this->expectException(LocalizedException::class);

        $backend->beforeSave();
    }

    /** @dataProvider maliciousValues */
    public function testMaliciousStoredValueIsNeverReturned(string $value): void
    {
        $this->assertNull($this->provider($value)->getRSAKey());
    }

    /** @return array<string, array{0: string}> */
    public function maliciousValues(): array
    {
        $key = self::validKey();

        return [
            'html only' => [self::PAYLOAD],
            'key followed by html' => [$key.self::PAYLOAD],
            'html followed by key' => [self::PAYLOAD.$key],
            'script' => ['<script>alert(1)</script>'],
            'quotes' => [$key.'"onmouseover="alert(1)'],
            'broken base64 padding' => ['abc=de'],
        ];
    }

    public function testValidKeyIsAcceptedAndWhitespaceRemoved(): void
    {
        $key = self::validKey();
        $backend = $this->backend();
        $backend->setValue(' '.chunk_split($key, 64, "\n"));

        $backend->beforeSave();

        $this->assertSame($key, $backend->getValue());
        $this->assertSame($key, $this->provider($key)->getRSAKey());
    }

    public function testEmptyKeyIsAllowed(): void
    {
        $backend = $this->backend();
        $backend->setValue('');
        $backend->beforeSave();

        $this->assertSame('', $backend->getValue());
        $this->assertNull($this->provider(null)->getRSAKey());
        $this->assertTrue((new RsaKey())->isValid(''));
    }

    public function testCheckoutTemplateRendersKeyAsText(): void
    {
        $template = (string) file_get_contents(__DIR__.'/../../../view/frontend/web/template/payment/card-tpay-form.html');

        $this->assertMatchesRegularExpression('/id="tpayRSA"[^>]*data-bind="text: cardGetRSAkey\(\)"/', $template);
        $this->assertStringNotContainsString('html: cardGetRSAkey', $template);
    }

    private static function validKey(): string
    {
        $resource = openssl_pkey_new(['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $details = openssl_pkey_get_details($resource);

        return base64_encode($details['key']);
    }

    private function backend(): RsaKeyBackend
    {
        $context = $this->createMock(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createMock(ManagerInterface::class));

        return new RsaKeyBackend(
            $context,
            $this->createMock(Registry::class),
            $this->createMock(ScopeConfigInterface::class),
            $this->createMock(TypeListInterface::class),
            new RsaKey()
        );
    }

    private function provider(?string $storedValue): ConfigurationProvider
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(function ($path) use ($storedValue) {
            return 'payment/tpaycom_magento2basic/cardpayment_settings/rsa_key' === $path ? $storedValue : null;
        });

        return new ConfigurationProvider(
            $scopeConfig,
            $this->createMock(ProductMetadataInterface::class),
            $this->createMock(StoreManagerInterface::class),
            $this->createMock(Resolver::class),
            $this->createMock(ComponentRegistrarInterface::class),
            new RsaKey(),
            new File()
        );
    }
}
