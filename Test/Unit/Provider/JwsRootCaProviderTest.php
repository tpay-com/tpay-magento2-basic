<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Provider;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Filesystem\Driver\File;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tpay\Magento2\Provider\JwsRootCaProvider;

class JwsRootCaProviderTest extends TestCase
{
    private const PEM = "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n";

    /** @var string[] */
    private $temporaryFiles = [];

    protected function tearDown(): void
    {
        array_map('unlink', $this->temporaryFiles);
        $this->temporaryFiles = [];
    }

    /** @dataProvider notConfigured */
    public function testDownloadedTpayCaIsUsedWhenNothingIsConfigured($value): void
    {
        $this->assertNull($this->provider($value)->getRootCa());
    }

    public function notConfigured(): array
    {
        return ['no key' => [null], 'empty string' => ['']];
    }

    public function testConfiguredFileIsReturned(): void
    {
        $this->assertSame(self::PEM, $this->provider($this->temporaryFile(self::PEM))->getRootCa());
    }

    public function testOnlyTheDeploymentConfigurationKeyIsRead(): void
    {
        $deploymentConfig = $this->createMock(DeploymentConfig::class);
        $deploymentConfig->expects($this->once())->method('get')->with('tpay/jws_root_ca_file')->willReturn(null);

        (new JwsRootCaProvider($deploymentConfig, new File()))->getRootCa();
    }

    /** @dataProvider unusableValues */
    public function testUnusableValueIsRejectedWithoutFallback($value): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tpay/jws_root_ca_file');

        $this->provider($value)->getRootCa();
    }

    public function unusableValues(): array
    {
        return [
            'missing file' => [sys_get_temp_dir().'/tpay-missing-root-ca-'.bin2hex(random_bytes(8)).'.pem'],
            'directory' => [sys_get_temp_dir()],
            'relative path' => ['root-ca.pem'],
            'remote URL' => ['https://secure.tpay.com/x509/tpay-jws-root.pem'],
            'stream wrapper' => ['php://input'],
            'file wrapper' => ['file:///etc/hostname'],
            'array' => [['/etc/hostname']],
            'true' => [true],
        ];
    }

    /** @dataProvider windowsPaths */
    public function testAbsoluteWindowsPathIsAccepted(string $path): void
    {
        $deploymentConfig = $this->createMock(DeploymentConfig::class);
        $deploymentConfig->method('get')->willReturn($path);
        $driver = $this->createMock(File::class);
        $driver->method('isFile')->with($path)->willReturn(true);
        $driver->method('isReadable')->with($path)->willReturn(true);
        $driver->method('fileGetContents')->with($path)->willReturn(self::PEM);

        $this->assertSame(self::PEM, (new JwsRootCaProvider($deploymentConfig, $driver))->getRootCa());
    }

    public function windowsPaths(): array
    {
        return ['backslash' => ['C:\\magento\\tpay-root-ca.pem'], 'slash' => ['d:/magento/tpay-root-ca.pem']];
    }

    /** @dataProvider notAbsoluteWindowsPaths */
    public function testRelativeOrWrappedWindowsLikePathIsRejectedBeforeFileAccess(string $path): void
    {
        $deploymentConfig = $this->createMock(DeploymentConfig::class);
        $deploymentConfig->method('get')->willReturn($path);
        $driver = $this->createMock(File::class);
        $driver->expects($this->never())->method('isFile');

        $this->expectException(RuntimeException::class);
        (new JwsRootCaProvider($deploymentConfig, $driver))->getRootCa();
    }

    public function notAbsoluteWindowsPaths(): array
    {
        return ['drive relative' => ['C:tpay-root-ca.pem'], 'wrapper' => ['c://tpay-root-ca.pem'], 'relative' => ['magento\\tpay-root-ca.pem']];
    }

    public function testFileWithoutCertificateIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('contains no PEM certificate');

        $this->provider($this->temporaryFile('not a certificate'))->getRootCa();
    }

    private function provider($value): JwsRootCaProvider
    {
        $deploymentConfig = $this->createMock(DeploymentConfig::class);
        $deploymentConfig->method('get')->willReturn($value);

        return new JwsRootCaProvider($deploymentConfig, new File());
    }

    private function temporaryFile(string $content): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'tpay-root-ca-');
        file_put_contents($file, $content);
        $this->temporaryFiles[] = $file;

        return $file;
    }
}
