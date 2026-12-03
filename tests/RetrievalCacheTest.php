<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Exceptions\RelayException;
use Relay\Retrieval\ArrayCache;
use Relay\Retrieval\CacheStoreFactory;
use Relay\Retrieval\CachedRetriever;
use Relay\Retrieval\ClosureRetriever;
use Relay\Retrieval\HyperfCacheStore;
use Relay\Retrieval\LaravelCacheStore;
use Relay\Retrieval\QueryNormalizer;
use Relay\Retrieval\RedisCacheStore;
use Relay\Retrieval\SimpleCacheStore;
use Relay\Retrieval\ThinkCacheStore;
use Relay\RelayFactory;

final class RetrievalCacheTest extends TestCase
{
    // ------------------------------------------------------------------
    // QueryNormalizer
    // ------------------------------------------------------------------

    public function testNormalizerTrimsAndFoldsWhitespace(): void
    {
        $normalizer = new QueryNormalizer();

        self::assertSame('如何 退货', $normalizer->normalize('  如何   退货  '));
    }

    public function testNormalizerConvertsFullWidthToHalfWidth(): void
    {
        $normalizer = new QueryNormalizer();

        self::assertSame('order no.123,ok?!', $normalizer->normalize('Ｏｒｄｅｒ　Ｎｏ．１２３，ｏｋ？！'));
    }

    public function testNormalizerConvertsIdeographicSpace(): void
    {
        $normalizer = new QueryNormalizer();

        self::assertSame('退货 政策', $normalizer->normalize("退货\xE3\x80\x80政策"));
    }

    public function testNormalizerLowercases(): void
    {
        $normalizer = new QueryNormalizer();

        self::assertSame('how to refund', $normalizer->normalize('How TO Refund'));
    }

    public function testNormalizerStripPunctuationIsOptIn(): void
    {
        $default = new QueryNormalizer();
        $stripping = new QueryNormalizer(['strip_punctuation' => true]);

        self::assertSame('c++命中率怎么提高?', $default->normalize('C++命中率怎么提高？'));
        self::assertSame('c 命中率怎么提高', $stripping->normalize('C++命中率怎么提高？'));
    }

    public function testNormalizerAppliesSynonymsAndNormalizesTheirKeys(): void
    {
        $normalizer = new QueryNormalizer([
            'synonyms' => ['怎么做' => '如何'],
        ]);

        self::assertSame('如何 退款', $normalizer->normalize('怎么做 退款'));
        self::assertSame('如何退款', $normalizer->normalize('怎么做退款'));
    }

    public function testNormalizerRunsCustomStepsLast(): void
    {
        $normalizer = new QueryNormalizer([
            'steps' => [
                static function (string $q): string {
                    return str_replace('订单', 'order', $q);
                },
            ],
        ]);

        self::assertSame('order 状态', $normalizer->normalize('订单 状态'));
    }

    public function testNormalizerCanBeDisabledStepByStep(): void
    {
        $normalizer = new QueryNormalizer([
            'lowercase' => false,
            'collapse_whitespace' => false,
        ]);

        self::assertSame('Hello  World', $normalizer->normalize('Hello  World'));
    }

    // ------------------------------------------------------------------
    // ArrayCache
    // ------------------------------------------------------------------

    public function testArrayCacheSetGetDeleteClear(): void
    {
        $cache = new ArrayCache();

        $cache->set('a', [1, 2]);
        self::assertSame([1, 2], $cache->get('a'));
        self::assertNull($cache->get('missing'));

        $cache->delete('a');
        self::assertNull($cache->get('a'));

        $cache->set('b', 'x');
        $cache->clear();
        self::assertNull($cache->get('b'));
    }

    public function testArrayCacheExpiry(): void
    {
        $cache = new ArrayCache();

        $cache->set('k', 'v', 1);
        self::assertSame('v', $cache->get('k'));

        // Simulate expiry without sleeping: the expiry check is time-based.
        $ref = new \ReflectionProperty(ArrayCache::class, 'items');
        $ref->setAccessible(true);
        $items = $ref->getValue($cache);
        $items['k']['expires'] = time() - 10;
        $ref->setValue($cache, $items);

        self::assertNull($cache->get('k'));
    }

    public function testArrayCacheCountsLiveEntries(): void
    {
        $cache = new ArrayCache();

        $cache->set('a', 1);
        $cache->set('b', 2);
        self::assertSame(2, $cache->count());
    }

    // ------------------------------------------------------------------
    // CachedRetriever
    // ------------------------------------------------------------------

    private function countingRetriever(int &$calls): ClosureRetriever
    {
        return new ClosureRetriever(static function (string $query, array $options) use (&$calls): array {
            $calls++;

            return [['text' => 'answer for ' . $query, 'options' => $options]];
        });
    }

    public function testSecondIdenticalQueryHitsCache(): void
    {
        $calls = 0;
        $retriever = new CachedRetriever(
            $this->countingRetriever($calls),
            new QueryNormalizer(),
            new ArrayCache()
        );

        $first = $retriever->retrieve('怎么退货');
        $second = $retriever->retrieve('怎么退货');

        self::assertSame(1, $calls);
        self::assertSame($first, $second);
        self::assertSame(['hits' => 1, 'misses' => 1, 'writes' => 1, 'hit_rate' => 0.5], $retriever->getStats());
    }

    public function testNormalizedQueriesShareOneEntry(): void
    {
        $calls = 0;
        $retriever = new CachedRetriever(
            $this->countingRetriever($calls),
            new QueryNormalizer(['synonyms' => ['怎么做' => '如何']]),
            new ArrayCache()
        );

        $retriever->retrieve('怎么做退货');
        $retriever->retrieve('如何退货');
        $retriever->retrieve('  如何退货  ');

        self::assertSame(1, $calls);
    }

    public function testDifferentOptionsProduceDifferentEntries(): void
    {
        $calls = 0;
        $retriever = new CachedRetriever(
            $this->countingRetriever($calls),
            new QueryNormalizer(),
            new ArrayCache()
        );

        $retriever->retrieve('退货', ['top_k' => 5]);
        $retriever->retrieve('退货', ['top_k' => 10]);

        self::assertSame(2, $calls);
    }

    public function testEmptyResultsAreNotCachedByDefault(): void
    {
        $calls = 0;
        $inner = new ClosureRetriever(static function () use (&$calls): array {
            $calls++;

            return [];
        });
        $retriever = new CachedRetriever($inner, new QueryNormalizer(), new ArrayCache());

        $retriever->retrieve('不存在的问题');
        $retriever->retrieve('不存在的问题');

        self::assertSame(2, $calls);
    }

    public function testEmptyResultsCachedWhenEnabled(): void
    {
        $calls = 0;
        $inner = new ClosureRetriever(static function () use (&$calls): array {
            $calls++;

            return [];
        });
        $retriever = new CachedRetriever($inner, new QueryNormalizer(), new ArrayCache(), ['cache_empty' => true]);

        $retriever->retrieve('不存在的问题');
        $retriever->retrieve('不存在的问题');

        self::assertSame(1, $calls);
    }

    public function testInvalidateForcesUpstreamCall(): void
    {
        $calls = 0;
        $retriever = new CachedRetriever(
            $this->countingRetriever($calls),
            new QueryNormalizer(),
            new ArrayCache()
        );

        $retriever->retrieve('退货');
        $retriever->invalidate();
        $retriever->retrieve('退货');

        self::assertSame(2, $calls);
    }

    public function testHooksFireOnHitAndMiss(): void
    {
        $events = [];
        $calls = 0;
        $retriever = new CachedRetriever(
            $this->countingRetriever($calls),
            new QueryNormalizer(),
            new ArrayCache(),
            [
                'on_cache_hit' => static function (string $index, string $key, string $query) use (&$events): void {
                    $events[] = 'hit:' . $query;
                },
                'on_cache_miss' => static function (string $index, string $key, string $query) use (&$events): void {
                    $events[] = 'miss:' . $query;
                },
            ]
        );

        $retriever->retrieve('退货');
        $retriever->retrieve('退货');

        self::assertSame(['miss:退货', 'hit:退货'], $events);
    }

    public function testStoreMustImplementContract(): void
    {
        $calls = 0;
        $this->expectException(\Relay\Exceptions\RelayException::class);

        new CachedRetriever(
            $this->countingRetriever($calls),
            new QueryNormalizer(),
            new \stdClass()
        );
    }

    // ------------------------------------------------------------------
    // RelayFactory
    // ------------------------------------------------------------------

    public function testFactoryBuildsCachedRetrieverFromConfig(): void
    {
        $calls = 0;
        $retriever = RelayFactory::cachedRetriever([
            'inner' => static function (string $query, array $options) use (&$calls): array {
                $calls++;

                return [['chunk' => $query]];
            },
            'ttl' => 60,
            'index' => 'faq',
            'normalizer' => ['synonyms' => ['怎么做' => '如何']],
        ]);

        self::assertSame('faq', $retriever->index());

        $first = $retriever->retrieve('怎么做退款');
        $second = $retriever->retrieve('如何退款');

        self::assertSame(1, $calls);
        self::assertSame($first, $second);
    }

    public function testFactoryRequiresInner(): void
    {
        $this->expectException(RelayException::class);

        RelayFactory::cachedRetriever([]);
    }

    // ------------------------------------------------------------------
    // Backend adapters
    // ------------------------------------------------------------------

    public function testLaravelCacheStoreAdapter(): void
    {
        $store = new LaravelCacheStore(new class {
            /** @var array<string, mixed> */
            public array $data = [];

            public function get(string $key)
            {
                return $this->data[$key] ?? null;
            }

            public function put(string $key, $value, $ttl = null): void
            {
                $this->data[$key] = $value;
            }

            public function forget(string $key): void
            {
                unset($this->data[$key]);
            }

            public function flush(): void
            {
                $this->data = [];
            }
        });

        $store->set('k', ['a' => 1], 300);
        self::assertSame(['a' => 1], $store->get('k'));
        $store->delete('k');
        self::assertNull($store->get('k'));
        $store->set('k2', 'x');
        $store->clear();
        self::assertNull($store->get('k2'));
    }

    public function testThinkCacheStoreAdapter(): void
    {
        $store = new ThinkCacheStore(new class {
            /** @var array<string, mixed> */
            public array $data = [];

            public function get(string $name, $default = null)
            {
                return $this->data[$name] ?? $default;
            }

            public function set(string $name, $value, $ttl = null): void
            {
                $this->data[$name] = $value;
            }

            public function delete(string $name): void
            {
                unset($this->data[$name]);
            }

            public function clear(): void
            {
                $this->data = [];
            }
        });

        $store->set('k', ['b' => 2], 60);
        self::assertSame(['b' => 2], $store->get('k'));
        $store->delete('k');
        self::assertNull($store->get('k'));
    }

    public function testSimpleCacheStoreAdapter(): void
    {
        $store = new SimpleCacheStore(new class {
            /** @var array<string, mixed> */
            public array $data = [];

            public function get(string $key, $default = null)
            {
                return $this->data[$key] ?? $default;
            }

            public function set(string $key, $value, $ttl = null): void
            {
                $this->data[$key] = $value;
            }

            public function delete(string $key): void
            {
                unset($this->data[$key]);
            }

            public function clear(): void
            {
                $this->data = [];
            }
        });

        $store->set('k', ['c' => 3], 60);
        self::assertSame(['c' => 3], $store->get('k'));
        $store->delete('k');
        self::assertNull($store->get('k'));
    }

    public function testAdapterRejectsForeignObjects(): void
    {
        $this->expectException(RelayException::class);
        new LaravelCacheStore(new \stdClass());
    }

    public function testHyperfCacheStoreFromContainer(): void
    {
        $hyperfCache = new class {
            /** @var array<string, mixed> */
            public array $data = [];

            public function get(string $key, $default = null)
            {
                return $this->data[$key] ?? $default;
            }

            public function set(string $key, $value, $ttl = null): void
            {
                $this->data[$key] = $value;
            }

            public function delete(string $key): void
            {
                unset($this->data[$key]);
            }

            public function clear(): void
            {
                $this->data = [];
            }
        };

        $container = new class($hyperfCache) {
            private object $cache;

            public function __construct(object $cache)
            {
                $this->cache = $cache;
            }

            public function has(string $id): bool
            {
                return $id === 'Hyperf\Cache\Cache';
            }

            public function get(string $id): object
            {
                if ($id !== 'Hyperf\Cache\Cache') {
                    throw new \RuntimeException('not found: ' . $id);
                }

                return $this->cache;
            }
        };

        $store = HyperfCacheStore::fromContainer($container);
        self::assertInstanceOf(SimpleCacheStore::class, $store);

        $store->set('faq:k', ['title' => '退款政策'], 300);
        self::assertSame(['title' => '退款政策'], $store->get('faq:k'));
        $store->delete('faq:k');
        self::assertNull($store->get('faq:k'));
    }

    public function testHyperfCacheStoreWithoutCacheService(): void
    {
        $container = new class {
            public function has(string $id): bool
            {
                return false;
            }

            public function get(string $id): object
            {
                throw new \RuntimeException('not found: ' . $id);
            }
        };

        $this->expectException(RelayException::class);
        HyperfCacheStore::fromContainer($container);
    }

    public function testHyperfCacheStoreRejectsNonContainers(): void
    {
        $this->expectException(RelayException::class);
        HyperfCacheStore::fromContainer(new \stdClass());
    }

    public function testRedisCacheStoreRoundTripWithFakeClient(): void
    {
        $fake = new class {
            /** @var array<string, string> */
            public array $kv = [];

            public function get(string $key)
            {
                return $this->kv[$key] ?? false;
            }

            public function set(string $key, string $value, $ttl = null): void
            {
                $this->kv[$key] = $value;
            }

            public function setex(string $key, int $ttl, string $value): void
            {
                $this->kv[$key] = $value;
            }

            public function del(string ...$keys): int
            {
                $count = 0;
                foreach ($keys as $key) {
                    if (isset($this->kv[$key])) {
                        unset($this->kv[$key]);
                        $count++;
                    }
                }

                return $count;
            }

            public function keys(string $pattern): array
            {
                $regex = str_replace(['*', '?'], ['.*', '.'], $pattern);

                return array_keys(array_filter($this->kv, static function (string $key) use ($regex): bool {
                    return (bool) preg_match('/^'.$regex.'$/', $key);
                }, ARRAY_FILTER_USE_KEY));
            }
        };

        $store = new RedisCacheStore($fake, 'relay:retrieval:');
        $store->set('faq:abc', [['title' => '退款政策']], 300);
        self::assertSame([['title' => '退款政策']], $store->get('faq:abc'));
        self::assertNull($store->get('faq:missing'));

        $store->delete('faq:abc');
        self::assertNull($store->get('faq:abc'));

        $store->set('faq:x', 1);
        $store->clear();
        self::assertNull($store->get('faq:x'));

        // 不同前缀互不影响：清 other: 不动 relay:retrieval: 下的键
        $other = new RedisCacheStore($fake, 'other:');
        $other->set('y', 2);
        $store->set('faq:z', 3);
        $other->clear();
        self::assertNull($other->get('y'));
        self::assertSame(3, $store->get('faq:z'));
    }

    public function testRedisCacheStoreRejectsForeignObjects(): void
    {
        $this->expectException(RelayException::class);
        new RedisCacheStore(new \stdClass());
    }

    public function testRedisCacheStoreAgainstRealServer(): void
    {
        if (! extension_loaded('redis')) {
            self::markTestSkipped('ext-redis not installed');
        }

        $redis = new \Redis();
        try {
            $host = getenv('REDIS_HOST') ?: 'redis';
            if (! @$redis->connect($host, 6379, 1.0)) {
                self::markTestSkipped('Redis server unreachable');
            }
        } catch (\Throwable $e) {
            self::markTestSkipped('Redis server unreachable');
        }

        $redis->select(15);
        $store = new RedisCacheStore($redis, 'relay:test:');
        $store->clear();

        $store->set('k', ['hits' => ['退款政策']], 60);
        self::assertSame(['hits' => ['退款政策']], $store->get('k'));
        self::assertNull($store->get('missing'));

        $store->delete('k');
        self::assertNull($store->get('k'));

        $store->set('a', 1);
        $store->set('b', 2);
        $store->clear();
        self::assertNull($store->get('a'));
        self::assertNull($store->get('b'));

        $redis->close();
    }

    // ------------------------------------------------------------------
    // Unified cache store factory
    // ------------------------------------------------------------------

    private function psr16ShapedStub(): object
    {
        return new class {
            /** @var array<string, mixed> */
            public array $data = [];

            public function get(string $key, $default = null)
            {
                return $this->data[$key] ?? $default;
            }

            public function set(string $key, $value, $ttl = null): void
            {
                $this->data[$key] = $value;
            }

            public function delete(string $key): void
            {
                unset($this->data[$key]);
            }

            public function clear(): void
            {
                $this->data = [];
            }
        };
    }

    public function testCacheStoreFactoryInstanceAndArray(): void
    {
        $cache = new ArrayCache();
        self::assertSame($cache, CacheStoreFactory::create($cache));
        self::assertInstanceOf(ArrayCache::class, CacheStoreFactory::create('array'));
        self::assertInstanceOf(ArrayCache::class, CacheStoreFactory::create());
        self::assertInstanceOf(ArrayCache::class, CacheStoreFactory::create('auto'));
    }

    public function testCacheStoreFactoryExplicitRedisWithClient(): void
    {
        $client = new class {
            /** @var array<string, string> */
            public array $kv = [];

            public function get(string $key)
            {
                return $this->kv[$key] ?? false;
            }

            public function set(string $key, string $value, $ttl = null): void
            {
                $this->kv[$key] = $value;
            }

            public function setex(string $key, int $ttl, string $value): void
            {
                $this->kv[$key] = $value;
            }

            public function del(string ...$keys): int
            {
                foreach ($keys as $key) {
                    unset($this->kv[$key]);
                }

                return 0;
            }
        };

        $store = CacheStoreFactory::create(['type' => 'redis', 'client' => $client, 'prefix' => 'test:']);
        self::assertInstanceOf(RedisCacheStore::class, $store);
        $store->set('k', ['a' => 1], 60);
        self::assertSame(['a' => 1], $store->get('k'));
    }

    public function testCacheStoreFactoryFrameworkTypesWithInjectedObjects(): void
    {
        self::assertInstanceOf(LaravelCacheStore::class, CacheStoreFactory::create([
            'type' => 'laravel',
            'cache' => new class {
                public function get(string $key) { return null; }
                public function put(string $key, $value, $ttl = null): void {}
                public function forget(string $key): void {}
            },
        ]));

        self::assertInstanceOf(ThinkCacheStore::class, CacheStoreFactory::create([
            'type' => 'thinkphp',
            'cache' => new class {
                public function get(string $key, $default = null) { return null; }
                public function set(string $key, $value, $ttl = null): void {}
            },
        ]));

        self::assertInstanceOf(SimpleCacheStore::class, CacheStoreFactory::create([
            'type' => 'psr16',
            'cache' => $this->psr16ShapedStub(),
        ]));
        self::assertInstanceOf(SimpleCacheStore::class, CacheStoreFactory::create([
            'type' => 'symfony',
            'cache' => $this->psr16ShapedStub(),
        ]));
    }

    public function testCacheStoreFactoryRejectsUnknownType(): void
    {
        $this->expectException(RelayException::class);
        CacheStoreFactory::create('memcached');
    }

    public function testFactoryCachedRetrieverAcceptsStringAndArrayStoreSpec(): void
    {
        $calls = 0;
        $inner = static function () use (&$calls): array {
            $calls++;

            return [['chunk' => 'x']];
        };

        $fromString = RelayFactory::cachedRetriever(['inner' => $inner, 'store' => 'array']);
        $fromString->retrieve('q');
        $fromString->retrieve('q');
        self::assertSame(1, $calls);

        $fromArray = RelayFactory::cachedRetriever([
            'inner' => $inner,
            'store' => ['type' => 'array'],
        ]);
        $fromArray->retrieve('q2');
        $fromArray->retrieve('q2');
        self::assertSame(2, $calls);
    }
}
