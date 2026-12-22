<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Notification\Fixtures;

use Tpay\Magento2\Notification\NotificationProcessor;
use Tpay\OpenApi\Utilities\CertificateProvider;
use Tpay\OpenApi\Utilities\RequestParser;
use Tpay\OriginApi\Webhook\JWSVerifiedPaymentNotification as OriginApiWebhook;

class TestableNotificationProcessor extends NotificationProcessor
{
    /** @var null|RequestParser */
    public $requestParser;

    /** @var array<int, array{0: string, 1: bool, 2: string}> */
    public $originWebhooks = [];

    /** @var bool true: the certificate provider built by the module (SDK CacheCertificateProvider) instead of the test one */
    public $useModuleCertificateProvider = false;

    protected function createOriginApiWebhook(string $verificationCode, bool $productionMode, string $hashAlgorithm): OriginApiWebhook
    {
        $this->originWebhooks[] = [$verificationCode, $productionMode, $hashAlgorithm];

        return new class ($verificationCode, $productionMode, $hashAlgorithm) extends OriginApiWebhook {
            // phpcs:ignore Squiz.Functions.MultiLineFunctionDeclaration.BraceOnSameLine,Squiz.WhiteSpace.ScopeClosingBrace.ContentBefore
            protected function checkJwsSignature() {}

            protected function getRequestBody()
            {
                return http_build_query($_POST);
            }
        };
    }

    protected function getCertificateProvider(): CertificateProvider
    {
        if ($this->useModuleCertificateProvider) {
            return parent::getCertificateProvider();
        }

        return JwsTestKit::certificateProvider();
    }

    protected function getRequestParser(): RequestParser
    {
        return $this->requestParser ?: new RequestParser();
    }
}
