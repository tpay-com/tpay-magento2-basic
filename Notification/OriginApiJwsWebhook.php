<?php

declare(strict_types=1);

namespace Tpay\Magento2\Notification;

use Throwable;
use Tpay\OpenApi\Utilities\CertificateProvider;
use Tpay\OpenApi\Utilities\phpseclib\Crypt\RSA as OpenApiRsa;
use Tpay\OpenApi\Utilities\RefreshableCertificateProvider;
use Tpay\OriginApi\Utilities\TException;
use Tpay\OriginApi\Webhook\JWSVerifiedPaymentNotification as OriginApiWebhook;

/**
 * Card (Origin API) notification verified with the certificate provider of the Open API notifications: root CA from
 * env.php (JwsRootCaProvider), shared Magento cache and download failure limiter.
 */
class OriginApiJwsWebhook extends OriginApiWebhook
{
    /** @var CertificateProvider */
    private $certificateProvider;

    /** @var bool */
    private $isProductionMode;

    public function __construct(
        string $verificationCode,
        bool $productionMode,
        string $hashAlgorithm,
        CertificateProvider $certificateProvider
    ) {
        parent::__construct($verificationCode, $productionMode, $hashAlgorithm);
        $this->certificateProvider = $certificateProvider;
        $this->isProductionMode = $productionMode;
    }

    /** @throws TException */
    protected function checkJwsSignature()
    {
        $jwsHeader = $this->parseJwsHeader();
        $headers = $jwsHeader['headers'];
        $signature = $jwsHeader['signature'];
        $certificateUrl = $jwsHeader['x5u'];

        try {
            $x509 = $this->certificateProvider->provide($certificateUrl, $this->isProductionMode);
        } catch (Throwable $exception) {
            throw new TException($exception->getMessage(), 0, $exception);
        }

        $body = $this->getSignedBody();
        if ('' === $body) {
            throw new TException('Empty notification body');
        }

        $payload = str_replace('=', '', strtr(base64_encode($body), '+/', '-_'));
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- JWS RFC 7515 base64url signature decoding
        $decodedSignature = base64_decode(strtr($signature, '-_', '+/'), true);
        if (!is_string($decodedSignature) || '' === $decodedSignature) {
            throw new TException('Invalid JWS header');
        }

        if ($this->verifySignature($x509, $headers.'.'.$payload, $decodedSignature)) {
            return;
        }

        $refreshed = null;
        if ($this->certificateProvider instanceof RefreshableCertificateProvider) {
            try {
                $refreshed = $this->certificateProvider->refresh($certificateUrl, $this->isProductionMode);
            } catch (Throwable $exception) {
                $refreshed = null;
            }
        }

        if (null === $refreshed || !$this->verifySignature($refreshed, $headers.'.'.$payload, $decodedSignature)) {
            throw new TException('FALSE - Invalid JWS signature');
        }
    }

    private function verifySignature($x509, string $signedData, string $signature): bool
    {
        $publicKey = $x509->withSettings($x509->getPublicKey(), 'sha256', OpenApiRsa::SIGNATURE_PKCS1);

        return (bool) $publicKey->verify($signedData, $signature);
    }
}
