<?php

declare(strict_types=1);

namespace Tpay\Magento2\Test\Unit\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Event\Observer as EventObserver;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tpay\Magento2\Model\CacheProvider;
use Tpay\Magento2\Model\TpayConfigProvider;
use Tpay\Magento2\Observer\FlushConnectionCache;
use Tpay\OpenApi\Api\TpayApi;
use Tpay\OpenApi\Http\Psr7\Response;
use Tpay\OpenApi\Http\Psr7Factory;
use Tpay\OpenApi\Http\Transport;
use Tpay\OpenApi\Model\Objects\Authorization\Token;

class CacheProviderTest extends TestCase
{
    /** @var array<string, string> */
    private $stored = [];

    public function testAccessTokenIsRequestedOnceForManyApiObjects(): void
    {
        $client = $this->tpayClient();
        $cache = $this->cacheProvider();

        $this->tpayApi($cache, $client)->transactions()->getTransactions();
        $this->tpayApi($cache, $client)->transactions()->getTransactions();

        $this->assertSame(['/oauth/auth', '/transactions', '/transactions'], $client->paths);
        $this->assertSame(['Bearer token-1', 'Bearer token-1'], $client->authorizations);
    }

    public function testTokenIsStoredAsJsonWithTheModuleCacheTag(): void
    {
        $before = time();
        $backend = $this->createMock(CacheInterface::class);
        $backend->method('load')->willReturn(false);
        $backend->expects($this->once())->method('save')->with(
            $this->callback(static function ($data) use ($before): bool {
                $entry = json_decode($data, true);

                return ['issued_at', 'expires_in', 'access_token'] === array_keys($entry)
                    && $entry['issued_at'] >= $before
                    && 7200 === $entry['expires_in']
                    && 'token-1' === $entry['access_token'];
            }),
            $this->isType('string'),
            [TpayConfigProvider::CACHE_TAG],
            // SDK: expires_in - 60 s, counted from issued_at
            $this->logicalAnd($this->greaterThanOrEqual(7130), $this->lessThanOrEqual(7140))
        )->willReturn(true);

        $this->tpayApi(new CacheProvider($backend), $this->tpayClient())->transactions()->getTransactions();
    }

    public function testSerializedTokenOfAnOlderVersionIsNotUnserialized(): void
    {
        $client = $this->tpayClient();
        $cache = $this->cacheProvider();
        $this->tpayApi($cache, $client)->transactions()->getTransactions();
        $key = array_key_first($this->stored);
        $token = (new Token())->fill(['issued_at' => time(), 'expires_in' => 7200, 'access_token' => 'old-token']);
        // phpcs:ignore Magento2.Security.InsecureFunction
        $this->stored[$key] = serialize($token);
        $client->paths = [];

        $this->assertNull($cache->get($key));
        $this->tpayApi($cache, $client)->transactions()->getTransactions();
        $this->tpayApi($cache, $client)->transactions()->getTransactions();

        $this->assertSame(['/oauth/auth', '/transactions', '/transactions'], $client->paths);
    }

    public function testValuesAreReadBackAsWritten(): void
    {
        $cache = $this->cacheProvider();
        $certificate = "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n";

        $this->assertTrue($cache->set('cert', $certificate, 60));
        $this->assertTrue($cache->set('marker', '1', 60));
        $this->assertTrue($cache->set('list', ['a' => 1, 'b' => ['c']], 60));

        $this->assertSame($certificate, $cache->get('cert'));
        $this->assertSame('1', $cache->get('marker'));
        $this->assertSame(['a' => 1, 'b' => ['c']], $cache->get('list'));
        $this->assertTrue($cache->has('cert'));
    }

    public function testMissingEntryGivesTheDefault(): void
    {
        $cache = $this->cacheProvider();

        $this->assertNull($cache->get('missing'));
        $this->assertSame('default', $cache->get('missing', 'default'));
        $this->assertFalse($cache->has('missing'));
    }

    public function testValueThatCannotBeEncodedIsNotStored(): void
    {
        $this->assertFalse($this->cacheProvider()->set('binary', "\xB1\x31", 60));
        $this->assertSame([], $this->stored);
    }

    public function testSavingPaymentConfigurationKeepsCertificatesAndKnownUrlMarkers(): void
    {
        $tags = [];
        $backend = $this->taggedBackend($tags);
        $cache = new CacheProvider($backend);
        $certificateKeys = ['cert_0cc175b9', 'cert_known_0cc175b9', 'cert_fail_0cc175b9', 'cert_download_failures', 'trusted_0cc175b9'];
        foreach ($certificateKeys as $key) {
            $cache->set($key, 'x', 60);
        }
        $cache->set('access_token_key', ['access_token' => 't'], 60);

        $observer = new EventObserver(['configData' => ['section' => 'payment']]);
        (new FlushConnectionCache($backend))->execute($observer);

        foreach ($certificateKeys as $key) {
            $this->assertSame([CacheProvider::CERTIFICATE_CACHE_TAG], $tags[$key], $key);
            $this->assertSame('x', $cache->get($key), $key.' must survive a configuration save');
        }
        $this->assertNull($cache->get('access_token_key'), 'credential bound entries are flushed on a configuration save');
    }

    public function testClearRemovesOnlyEntriesOfTheModule(): void
    {
        $backend = $this->createMock(CacheInterface::class);
        $backend->expects($this->once())->method('clean')
            ->with([TpayConfigProvider::CACHE_TAG, CacheProvider::CERTIFICATE_CACHE_TAG])
            ->willReturn(true);

        $this->assertTrue((new CacheProvider($backend))->clear());
    }

    private function taggedBackend(array &$tags): CacheInterface
    {
        $backend = $this->createMock(CacheInterface::class);
        $backend->method('load')->willReturnCallback(function ($key) {
            return $this->stored[$key] ?? false;
        });
        $backend->method('save')->willReturnCallback(function ($data, $key, $entryTags) use (&$tags) {
            $this->stored[$key] = $data;
            $tags[$key] = $entryTags;

            return true;
        });
        $backend->method('clean')->willReturnCallback(function ($cleanTags) use (&$tags) {
            foreach ($tags as $key => $entryTags) {
                if ([] !== array_intersect($entryTags, (array) $cleanTags)) {
                    unset($this->stored[$key], $tags[$key]);
                }
            }

            return true;
        });

        return $backend;
    }

    private function cacheProvider(): CacheProvider
    {
        $backend = $this->createMock(CacheInterface::class);
        $backend->method('load')->willReturnCallback(function ($key) {
            return $this->stored[$key] ?? false;
        });
        $backend->method('save')->willReturnCallback(function ($data, $key) {
            $this->stored[$key] = $data;

            return true;
        });

        return new CacheProvider($backend);
    }

    private function tpayApi(CacheProvider $cache, ClientInterface $client): TpayApi
    {
        return new TpayApi($cache, '1010-abc', 'secret', false, null, null, new Transport($client));
    }

    /** @return ClientInterface client issuing token-1, token-2, ... and answering other requests with an empty list */
    private function tpayClient(): ClientInterface
    {
        return new class () implements ClientInterface {
            /** @var list<string> */
            public $paths = [];

            /** @var list<string> */
            public $authorizations = [];

            /** @var int */
            private $issued = 0;

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $path = $request->getUri()->getPath();
                $this->paths[] = $path;
                $body = '[]';
                if ('/oauth/auth' === $path) {
                    $body = json_encode(['issued_at' => time(), 'expires_in' => 7200, 'access_token' => 'token-'.++$this->issued]);
                } else {
                    $this->authorizations[] = $request->getHeaderLine('Authorization');
                }

                return new Response(200, [], (new Psr7Factory())->createStream($body));
            }
        };
    }
}
