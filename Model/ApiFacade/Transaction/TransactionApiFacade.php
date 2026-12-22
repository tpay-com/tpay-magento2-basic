<?php

namespace Tpay\Magento2\Model\ApiFacade\Transaction;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Tpay\Magento2\Model\ApiFacade\OpenApi;
use Tpay\Magento2\Model\ApiFacade\Transaction\Dto\Channel;
use Tpay\Magento2\Model\TpayConfigProvider;
use Tpay\OpenApi\Utilities\TpayException;

class TransactionApiFacade
{
    public const CACHE_LIFETIME = 86400;

    /** @var OpenApi */
    private $openApi;

    /** @var CacheInterface */
    private $cache;

    /** @var bool */
    private $useOpenApi;

    /** @var StoreManagerInterface */
    private $storeManager;

    /** @var ScopeConfigInterface */
    private $storeConfig;

    public function __construct(OpenApi $openApi, ScopeConfigInterface $storeConfig, CacheInterface $cache, StoreManagerInterface $storeManager)
    {
        $this->openApi = $openApi;
        $this->cache = $cache;
        $this->storeManager = $storeManager;
        $this->storeConfig = $storeConfig;
        $this->useOpenApi = $storeConfig->isSetFlag('payment/tpaycom_magento2basic/openapi_settings/open_api_active', ScopeInterface::SCOPE_STORE);
    }

    public function isOpenApiUse(): bool
    {
        return $this->useOpenApi;
    }

    public function create(array $config): array
    {
        return $this->getCurrentApi()->create($config);
    }

    public function createTransaction(array $config): array
    {
        return $this->getCurrentApi()->createTransaction($config);
    }

    public function createWithInstantRedirection(array $config): array
    {
        if (!$this->useOpenApi) {
            throw new TpayException('OpenAPI not availabile - Failed to create transaction with instant redirection');
        }

        return $this->openApi->createWithInstantRedirect($config);
    }

    public function blik($blikTransactionId, $blikCode, $blikAlias): array
    {
        $blikData = [
            'blikToken' => $blikCode,
        ];
        if (!empty($blikAlias)) {
            $blikData['aliases'] = ['type' => 'UID', 'value' => $blikAlias, 'label' => 'tpay-magento2'];
        }

        return $this->getCurrentApi()->blik($blikTransactionId, $blikData);
    }

    public function blikAlias($blikAliasTransactionId, $blikAlias): array
    {
        return $this->getCurrentApi()->blikAlias($blikAliasTransactionId, $blikAlias);
    }

    /** @return array<int|string, Channel> */
    public function channels(): array
    {
        if (!$this->useOpenApi) {
            return [];
        }

        $store = $this->storeManager->getStore();
        $storeId = $store->getId();
        $isSandbox = $this->storeConfig->isSetFlag('payment/tpaycom_magento2basic/general_settings/use_sandbox', ScopeInterface::SCOPE_STORE, $storeId);
        $clientId = (string) $this->storeConfig->getValue('payment/tpaycom_magento2basic/openapi_settings/open_api_client_id', ScopeInterface::SCOPE_STORE, $storeId);
        $envSuffix = substr(hash('sha256', ($isSandbox ? 'sandbox:' : 'prod:').$clientId), 0, 16);
        $cacheKey = 'tpay_channels_'.$store->getCode().'_'.$envSuffix;

        $cachedJson = $this->cache->load($cacheKey);
        if (is_string($cachedJson) && '' !== $cachedJson) {
            $decoded = json_decode($cachedJson, true);
            if (JSON_ERROR_NONE === json_last_error() && is_array($decoded)) {
                $restored = [];
                foreach ($decoded as $item) {
                    if (!is_array($item) || !isset($item['id'], $item['name'], $item['fullName'])) {
                        continue;
                    }
                    $channelId = (int) $item['id'];
                    $restored[$channelId] = new Channel(
                        $channelId,
                        (string) $item['name'],
                        (string) $item['fullName'],
                        (string) ($item['image'] ?? ''),
                        (bool) ($item['available'] ?? false),
                        (bool) ($item['onlinePayment'] ?? false),
                        (bool) ($item['instantRedirection'] ?? false),
                        is_array($item['groups'] ?? null) ? $item['groups'] : [],
                        is_array($item['constraints'] ?? null) ? $item['constraints'] : []
                    );
                }

                return $restored;
            }
        }

        try {
            $channels = array_filter($this->openApi->channels(), function (Channel $channel) {
                return true === $channel->available;
            });
        } catch (TpayException $e) {
            return [];
        }

        $serializable = [];
        foreach ($channels as $channelId => $channel) {
            $serializable[$channelId] = [
                'id' => $channel->id,
                'name' => $channel->name,
                'fullName' => $channel->fullName,
                'image' => $channel->image,
                'available' => $channel->available,
                'onlinePayment' => $channel->onlinePayment,
                'instantRedirection' => $channel->instantRedirection,
                'groups' => $channel->groups,
                'constraints' => $channel->constraints,
            ];
        }
        $encoded = json_encode($serializable);
        if (is_string($encoded)) {
            $this->cache->save($encoded, $cacheKey, [TpayConfigProvider::CACHE_TAG], self::CACHE_LIFETIME);
        }

        return $channels;
    }

    public function translateGroupToChannel(array $data, bool $redirectToChannel): array
    {
        if ($redirectToChannel && $this->useOpenApi && $data['group'] && !$data['channel'] && TransactionOriginApi::BLIK_CHANNEL != (int) $data['group']) {
            foreach ($this->openApi->channels() as $channel) {
                $group = $channel->groups[0] ?? null;
                if (isset($group['id']) && $group['id'] == $data['group']) {
                    $data['channel'] = $channel->id;
                    $data['group'] = null;

                    return $data;
                }
            }
        }

        return $data;
    }

    public function originApiFieldCorrect(array $data): array
    {
        if (!$this->isOpenApiUse()) {
            unset($data['channel']);
            unset($data['currency']);
            unset($data['language']);
            unset($data['tax_id']);
        }

        return $data;
    }

    public function getStatus(string $paymentId): ?array
    {
        return $this->openApi->getStatus($paymentId);
    }

    public function cancel($transactionId)
    {
        $this->openApi->cancel($transactionId);
    }

    private function getCurrentApi()
    {
        return $this->openApi;
    }
}
