<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Notification\Fixtures;

use OpenSSLAsymmetricKey;
use Tpay\OpenApi\Utilities\CertificateProvider;
use Tpay\OpenApi\Utilities\phpseclib\File\X509;
use Tpay\OpenApi\Utilities\RequestParser;

class JwsTestKit
{
    public const TPAY_X5U = 'https://secure.tpay.com/x509/notifications-jws.pem';

    /** @var string[] x5u URLs passed to the certificate provider (i.e. URLs the SDK would download) */
    public static $requestedCertificates = [];

    /** @var null|OpenSSLAsymmetricKey|resource */
    private static $privateKey;

    /** @var null|string */
    private static $certificate;

    /** @var null|array{0: mixed, 1: string} private key and PEM certificate of the test root CA */
    private static $rootCa;

    public static function certificateProvider(): CertificateProvider
    {
        $certificate = self::certificate();

        return new class ($certificate) implements CertificateProvider {
            /** @var string */
            private $certificate;

            public function __construct(string $certificate)
            {
                $this->certificate = $certificate;
            }

            public function provide(string $certificatePath, bool $productionMode)
            {
                JwsTestKit::$requestedCertificates[] = $certificatePath;
                $x509 = new X509();
                $x509->loadX509($this->certificate);

                return $x509;
            }
        };
    }

    public static function requestParser(string $contentType, array $data, string $payload, string $x5u = self::TPAY_X5U): RequestParser
    {
        $signature = self::sign($payload, $x5u);

        return new class ($contentType, $data, $payload, $signature) extends RequestParser {
            private $contentType;
            private $data;
            private $payload;
            private $signature;

            public function __construct($contentType, $data, $payload, $signature)
            {
                $this->contentType = $contentType;
                $this->data = $data;
                $this->payload = $payload;
                $this->signature = $signature;
            }

            public function getContentType()
            {
                return $this->contentType;
            }

            public function getParsedContent()
            {
                return $this->data;
            }

            public function getPayload()
            {
                return $this->payload;
            }

            public function getSignature()
            {
                return $this->signature;
            }
        };
    }

    public static function sign(string $payload, string $x5u = self::TPAY_X5U): string
    {
        $headers = self::encode((string) json_encode(['alg' => 'RS256', 'x5u' => $x5u], JSON_UNESCAPED_SLASHES));
        $signature = '';
        openssl_sign($headers.'.'.self::encode($payload), $signature, self::privateKey(), OPENSSL_ALGO_SHA256);

        return $headers.'..'.self::encode($signature);
    }

    public static function certificate(): string
    {
        if (null === self::$certificate) {
            $privateKey = self::privateKey();
            $csr = openssl_csr_new(['commonName' => 'test notification signer'], $privateKey);
            $certificate = openssl_csr_sign($csr, self::rootCa(), self::rootCaKeyPair()[0], 1);
            openssl_x509_export($certificate, $pem);
            self::$certificate = $pem;
        }

        return self::$certificate;
    }

    public static function rootCa(): string
    {
        return self::rootCaKeyPair()[1];
    }

    public static function unrelatedRootCa(): string
    {
        return self::selfSignedCa('unrelated test root CA')[1];
    }

    private static function encode(string $value): string
    {
        return str_replace('=', '', strtr(base64_encode($value), '+/', '-_'));
    }

    private static function privateKey()
    {
        if (null === self::$privateKey) {
            self::$privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        }

        return self::$privateKey;
    }

    /** @return array{0: mixed, 1: string} */
    private static function rootCaKeyPair(): array
    {
        if (null === self::$rootCa) {
            self::$rootCa = self::selfSignedCa('test root CA');
        }

        return self::$rootCa;
    }

    /** @return array{0: mixed, 1: string} private key and PEM certificate */
    private static function selfSignedCa(string $commonName): array
    {
        $privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => $commonName], $privateKey);
        openssl_x509_export(openssl_csr_sign($csr, null, $privateKey, 1), $pem);

        return [$privateKey, $pem];
    }
}
