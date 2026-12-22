<?php

declare(strict_types=1);

namespace Tpay\Magento2\Provider;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem\Driver\File;
use RuntimeException;

class JwsRootCaProvider
{
    public const DEPLOYMENT_CONFIG_PATH = 'tpay/jws_root_ca_file';

    /** @var DeploymentConfig */
    private $deploymentConfig;

    /** @var File */
    private $fileDriver;

    public function __construct(DeploymentConfig $deploymentConfig, File $fileDriver)
    {
        $this->deploymentConfig = $deploymentConfig;
        $this->fileDriver = $fileDriver;
    }

    /**
     * @throws RuntimeException when a file is configured but cannot be used (fail-closed: it never falls back to the downloaded Tpay CA)
     *
     * @return null|string PEM with the trusted CA certificate(s) or null for the Tpay CA downloaded from Tpay
     */
    public function getRootCa(): ?string
    {
        $file = $this->deploymentConfig->get(self::DEPLOYMENT_CONFIG_PATH);

        if (null === $file || '' === $file) {
            return null;
        }

        if (!is_string($file) || !$this->isAbsoluteLocalPath($file)) {
            throw new RuntimeException('Tpay JWS root CA file set in env.php ('.self::DEPLOYMENT_CONFIG_PATH.') is not a readable local file');
        }

        try {
            if (!$this->fileDriver->isFile($file) || !$this->fileDriver->isReadable($file)) {
                throw new RuntimeException('Tpay JWS root CA file set in env.php ('.self::DEPLOYMENT_CONFIG_PATH.') is not a readable local file');
            }

            $rootCa = $this->fileDriver->fileGetContents($file);
        } catch (FileSystemException $e) {
            throw new RuntimeException('Tpay JWS root CA file set in env.php ('.self::DEPLOYMENT_CONFIG_PATH.') is not a readable local file', 0, $e);
        }

        if (false === strpos($rootCa, '-----BEGIN CERTIFICATE-----')) {
            throw new RuntimeException('Tpay JWS root CA file set in env.php ('.self::DEPLOYMENT_CONFIG_PATH.') contains no PEM certificate');
        }

        return $rootCa;
    }

    private function isAbsoluteLocalPath(string $file): bool
    {
        if (false !== strpos($file, '://')) {
            return false;
        }

        return '/' === $file[0] || 1 === preg_match('#^[A-Za-z]:[\\\\/]#', $file);
    }
}
