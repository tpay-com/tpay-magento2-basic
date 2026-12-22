<?php

namespace Tpay\Magento2\Model;

use Magento\Framework\App\CacheInterface;
use Psr\SimpleCache\CacheInterface as PsrCacheInterface;
use Tpay\OpenApi\Utilities\Cache;

class CacheProvider extends Cache implements PsrCacheInterface
{
    public const CERTIFICATE_CACHE_TAG = 'TPAY_CERTIFICATES';
    private const CERTIFICATE_KEY_PREFIXES = ['cert_', 'trusted_'];

    /** @var CacheInterface */
    private $cache;

    public function __construct(CacheInterface $cache)
    {
        $this->cache = $cache;
        parent::__construct(null, $this);
    }

    public function set($key, $value, $ttl = null)
    {
        $json = json_encode($value);
        if (false === $json) {
            return false;
        }

        return $this->cache->save($json, $key, [$this->getTag((string) $key)], $ttl);
    }

    public function get($key, $default = null)
    {
        $json = (string) $this->cache->load($key);
        if ('' === $json) {
            return $default;
        }

        $value = json_decode($json, true);

        return null === $value ? $default : $value;
    }

    public function delete($key)
    {
        return $this->cache->remove($key);
    }

    public function clear(): bool
    {
        return $this->cache->clean([TpayConfigProvider::CACHE_TAG, self::CERTIFICATE_CACHE_TAG]);
    }

    public function getMultiple($keys, $default = null)
    {
        $elements = [];
        foreach ($keys as $key) {
            $elements[] = $this->get($key, $default);
        }

        return $elements;
    }

    public function setMultiple($values, $ttl = null)
    {
        foreach ($values as $key => $value) {
            if (false === $this->set($key, $value, $ttl)) {
                return false;
            }
        }

        return true;
    }

    public function deleteMultiple($keys)
    {
        foreach ($keys as $key) {
            if (false === $this->delete($key)) {
                return false;
            }
        }

        return true;
    }

    public function has($key)
    {
        return null !== $this->get($key);
    }

    private function getTag(string $key): string
    {
        foreach (self::CERTIFICATE_KEY_PREFIXES as $prefix) {
            if (0 === strpos($key, $prefix)) {
                return self::CERTIFICATE_CACHE_TAG;
            }
        }

        return TpayConfigProvider::CACHE_TAG;
    }
}
