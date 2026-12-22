<?php

declare(strict_types=1);

namespace Tpay\Magento2\Provider;

use Composer\InstalledVersions;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Locale\Resolver;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Tpay\Magento2\Api\TpayConfigInterface;
use Tpay\Magento2\Validator\RsaKey;

class ConfigurationProvider implements TpayConfigInterface
{
    private const BASE_CONFIG_PATH = 'payment/tpaycom_magento2basic/';
    private const PRODUCTION_PREFIX = 'https://secure.tpay.com';
    private const SANDBOX_PREFIX = 'https://secure.sandbox.tpay.com';
    private const IMAGE_URL_PATTERN = '%s/tpay/web/groups/%u/normal-white-bg.png';

    protected $termsURL = 'https://secure.tpay.com/regulamin.pdf';
    protected $termsEnURL = 'https://tpay.com/user/assets/files_for_download/payment-terms-and-conditions.pdf';
    protected $regulationsURL = 'https://tpay.com/user/assets/files_for_download/klauzula-informacyjna-platnik.pdf';
    protected $regulationsEnURL = 'https://tpay.com/user/assets/files_for_download/information-clause-payer.pdf';

    /** @var ScopeConfigInterface */
    protected $scopeConfig;

    /** @var ProductMetadataInterface */
    protected $productMetadataInterface;

    /** @var StoreManagerInterface */
    private $storeManager;

    /** @var Resolver */
    private $localeResolver;

    /** @var ComponentRegistrarInterface */
    private $componentRegistrar;

    /** @var File */
    private $fileDriver;

    /** @var RsaKey */
    private $rsaKey;

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        ProductMetadataInterface $productMetadataInterface,
        StoreManagerInterface $storeManager,
        Resolver $localeResolver,
        ComponentRegistrarInterface $componentRegistrar,
        RsaKey $rsaKey,
        File $fileDriver
    ) {
        $this->rsaKey = $rsaKey;
        $this->scopeConfig = $scopeConfig;
        $this->productMetadataInterface = $productMetadataInterface;
        $this->storeManager = $storeManager;
        $this->localeResolver = $localeResolver;
        $this->componentRegistrar = $componentRegistrar;
        $this->fileDriver = $fileDriver;
    }

    public function isTpayActive(): bool
    {
        return (bool) $this->getConfigData('active');
    }

    public function getBlikLevelZeroStatus(): bool
    {
        return (bool) $this->getConfigData('general_settings/blik_level_zero');
    }

    public function getTitle(): ?string
    {
        return $this->getConfigData('general_settings/title');
    }

    public function getApiKey(?int $storeId = null): ?string
    {
        return $this->getConfigData('originapi_settings/api_key_tpay', $storeId);
    }

    public function getCardApiKey(?int $storeId = null): ?string
    {
        return $this->getConfigData('cardpayment_settings/cardpayment_originapi_settings/card_api_key_tpay', $storeId);
    }

    public function getApiPassword(?int $storeId = null): ?string
    {
        return $this->getConfigData('originapi_settings/api_password', $storeId);
    }

    public function getCardApiPassword(?int $storeId = null): ?string
    {
        return $this->getConfigData('cardpayment_settings/cardpayment_originapi_settings/card_api_password', $storeId);
    }

    public function getInvoiceSendMail(): string
    {
        return $this->getConfigData('sale_settings/send_invoice_email');
    }

    public function getTermsURL(): string
    {
        if ('pl' == substr($this->localeResolver->getLocale(), 0, 2)) {
            return $this->termsURL;
        }

        return $this->termsEnURL;
    }

    public function getRegulationsURL(): string
    {
        if ('pl' == substr($this->localeResolver->getLocale(), 0, 2)) {
            return $this->regulationsURL;
        }

        return $this->regulationsEnURL;
    }

    public function getOpenApiPassword(?int $storeId = null): ?string
    {
        return $this->getConfigData('openapi_settings/open_api_password', $storeId);
    }

    public function getMerchantId(?int $storeId = null): ?int
    {
        return (int) $this->getConfigData('general_settings/merchant_id', $storeId);
    }

    public function getOpenApiClientId(?int $storeId = null): ?string
    {
        return $this->getConfigData('openapi_settings/open_api_client_id', $storeId);
    }

    public function getSecurityCode(?int $storeId = null): ?string
    {
        return $this->getConfigData('general_settings/security_code', $storeId);
    }

    public function onlyOnlineChannels(): bool
    {
        return (bool) $this->getConfigData('general_settings/show_payment_channels_online');
    }

    public function redirectToChannel(): bool
    {
        return (bool) $this->getConfigData('general_settings/redirect_directly_to_channel');
    }

    public function getCardTitle(): ?string
    {
        return $this->getConfigData('cardpayment_settings/card_title') ?? '';
    }

    public function isOriginApiEnabled(?int $storeId = null): bool
    {
        return (bool) $this->getConfigData('originapi_settings/origin_api_active', $storeId);
    }

    public function isOpenApiEnabled(?int $storeId = null): bool
    {
        return (bool) $this->getConfigData('openapi_settings/open_api_active', $storeId);
    }

    public function isCardEnabled(?int $storeId = null): bool
    {
        return (bool) $this->getConfigData('cardpayment_settings/cardpayment_api_active', $storeId);
    }

    public function isOriginApiCardUse(): bool
    {
        return (bool) $this->getConfigData('cardpayment_settings/cardpayment_origin_api_use');
    }

    public function useSandboxMode(?int $storeId = null): bool
    {
        return (bool) $this->getConfigData('general_settings/use_sandbox', $storeId);
    }

    public function getMinOrderTotal(): float
    {
        return (float) ($this->getConfigData('sale_settings/min_order_total') ?? 0.01);
    }

    public function getMaxOrderTotal(): float
    {
        return (float) $this->getConfigData('sale_settings/max_order_total');
    }

    public function getCardSaveEnabled(?int $storeId = null): bool
    {
        return (bool) $this->getConfigData('cardpayment_settings/card_save_enabled', $storeId);
    }

    public function getRSAKey(?int $storeId = null): ?string
    {
        $key = $this->getConfigData('cardpayment_settings/rsa_key', $storeId);

        if (null === $key) {
            return null;
        }

        return $this->rsaKey->normalize($key);
    }

    public function getHashType(?int $storeId = null): ?string
    {
        return $this->getConfigData('cardpayment_settings/cardpayment_originapi_settings/hash_type', $storeId);
    }

    public function getVerificationCode(?int $storeId = null): ?string
    {
        return $this->getConfigData('cardpayment_settings/cardpayment_originapi_settings/verification_code', $storeId);
    }

    public function isAllowSpecific(): bool
    {
        return (bool) $this->getConfigData('sale_settings/allowspecific');
    }

    public function getSpecificCountry(): array
    {
        return $this->getConfigData('sale_settings/specificcountry') ? explode(',', $this->getConfigData('sale_settings/specificcountry')) : [];
    }

    public function isCartValid(?float $grandTotal = null): bool
    {
        $minAmount = $this->getConfigData('sale_settings/min_order_total');
        $maxAmount = $this->getConfigData('sale_settings/max_order_total');

        if ($grandTotal && ($grandTotal < $minAmount || ($maxAmount && $grandTotal > $maxAmount))) {
            return false;
        }

        if (!$this->getMerchantId()) {
            return false;
        }

        return null !== $grandTotal;
    }

    public function getMagentoVersion(): string
    {
        return $this->productMetadataInterface->getVersion();
    }

    public function buildMagentoInfo(): string
    {
        $apiVersions = $this->getApisVersions();

        return sprintf(
            'magento2:%s|tpay-openapi-php:%s|tpay-php:%s|magento2basic:%s|PHP:%s',
            $this->getMagentoVersion(),
            $apiVersions[0],
            $apiVersions[1],
            $this->getTpayPluginVersion(),
            phpversion()
        );
    }

    public function getConfigData($field, $storeId = null)
    {
        return $this->scopeConfig->getValue(self::BASE_CONFIG_PATH.$field, ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function isPlnPayment(): bool
    {
        return 'PLN' == $this->storeManager->getStore()->getBaseCurrencyCode();
    }

    public function getCardImageUrl(): string
    {
        return sprintf(self::IMAGE_URL_PATTERN, $this->getBaseUrl(), 103);
    }

    public function generateRandomString(int $length = 46): string
    {
        $characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $randomString = '';

        for ($i = 0; $i < $length; $i++) {
            $index = random_int(0, strlen($characters) - 1);
            $randomString .= $characters[$index];
        }

        return $randomString;
    }

    private function getBaseUrl(): string
    {
        if (false === $this->useSandboxMode()) {
            return self::PRODUCTION_PREFIX;
        }

        return self::SANDBOX_PREFIX;
    }

    private function getTpayPluginVersion(): string
    {
        if (class_exists(InstalledVersions::class)) {
            foreach (['tpaycom/magento2basic', 'tpay/magento2'] as $package) {
                $version = InstalledVersions::isInstalled($package)
                    ? InstalledVersions::getPrettyVersion($package)
                    : null;
                if (null !== $version) {
                    return $version;
                }
            }
        }

        $path = $this->componentRegistrar->getPath(ComponentRegistrar::MODULE, 'Tpay_Magento2');

        $versionFile = $path.'/.version';
        try {
            if ($this->fileDriver->isFile($versionFile)) {
                return rtrim($this->fileDriver->fileGetContents($versionFile), "\n");
            }
        } catch (FileSystemException $e) {
            return 'n/a';
        }

        return 'n/a';
    }

    private function getApisVersions(): array
    {
        if (!class_exists(InstalledVersions::class)) {
            return ['n/a', 'n/a'];
        }

        return array_map(
            static function (string $package): ?string {
                return InstalledVersions::isInstalled($package) ? InstalledVersions::getPrettyVersion($package) : 'n/a';
            },
            ['tpay-com/tpay-openapi-php', 'tpay-com/tpay-php']
        );
    }
}
