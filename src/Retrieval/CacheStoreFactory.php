<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\CacheStore;
use Relay\Exceptions\RelayException;

/**
 * One entry point for every cache backend and framework.
 *
 *   CacheStoreFactory::create();                       // auto-detect the framework
 *   CacheStoreFactory::create('redis');                // Redis via ext-redis
 *   CacheStoreFactory::create(['type' => 'redis', 'host' => '127.0.0.1']);
 *   CacheStoreFactory::create('array');                // in-process memory
 *
 * Also used by RelayFactory::cachedRetriever() for the "store" config key:
 * pass an instance, a type string or a config array — no adapter classes
 * need to be named in application code.
 *
 * Detection order for 'auto': Hyperf container -> Laravel app('cache') ->
 * ThinkPHP Cache facade -> ArrayCache. All checks are guarded with
 * class_exists / function_exists / try-catch, so no framework is required.
 */
final class CacheStoreFactory
{
    /**
     * @param mixed $spec  CacheStore instance | type string | config array | null (auto)
     */
    public static function create($spec = null): CacheStore
    {
        if ($spec instanceof CacheStore) {
            return $spec;
        }

        if ($spec === null || $spec === 'auto') {
            return self::auto();
        }

        if (is_string($spec)) {
            $spec = ['type' => $spec];
        }

        if (! is_array($spec)) {
            throw new RelayException(
                'Cache store config must be a CacheStore instance, a type string, an array, or null.'
            );
        }

        $type = $spec['type'] ?? 'auto';

        switch ($type) {
            case 'auto':
                return self::auto();

            case 'array':
                return new ArrayCache();

            case 'redis':
                return self::redis($spec);

            case 'laravel':
                return new LaravelCacheStore($spec['cache'] ?? self::laravelStore($spec['store'] ?? null));

            case 'hyperf':
                $container = $spec['container'] ?? null;
                if ($container === null && class_exists('Hyperf\Utils\ApplicationContext')) {
                    $container = \Hyperf\Utils\ApplicationContext::getContainer();
                }

                return HyperfCacheStore::fromContainer($container);

            case 'thinkphp':
                return new ThinkCacheStore($spec['cache'] ?? self::thinkStore($spec['store'] ?? null));

            case 'psr16':
            case 'symfony':
                if (! isset($spec['cache'])) {
                    throw new RelayException('Cache store type "'.$type.'" requires a "cache" object (PSR-16 shaped).');
                }

                return new SimpleCacheStore($spec['cache']);

            default:
                throw new RelayException(sprintf(
                    'Unknown cache store type "%s". Expected: auto / array / redis / laravel / hyperf / thinkphp / psr16.',
                    $type
                ));
        }
    }

    /**
     * Auto-detect the hosting framework. Failures during detection are
     * swallowed — an unavailable framework simply means "keep looking".
     */
    private static function auto(): CacheStore
    {
        // Hyperf / Swoole: DI container exposes a PSR-16 cache.
        if (class_exists('Hyperf\Utils\ApplicationContext')) {
            try {
                $container = \Hyperf\Utils\ApplicationContext::getContainer();
                if ($container !== null) {
                    return HyperfCacheStore::fromContainer($container);
                }
            } catch (\Throwable $e) {
                // No cache binding — fall through.
            }
        }

        // Laravel: the app() helper exposes the configured cache store.
        if (function_exists('app')) {
            try {
                $store = app('cache');
                if (is_object($store) && method_exists($store, 'store')) {
                    return new LaravelCacheStore($store->store());
                }
                if (is_object($store) && method_exists($store, 'put')) {
                    return new LaravelCacheStore($store);
                }
            } catch (\Throwable $e) {
                // Not in a Laravel app — fall through.
            }
        }

        // ThinkPHP: facade resolves the configured cache driver.
        if (class_exists('think\facade\Cache')) {
            try {
                return new ThinkCacheStore(self::thinkStore(null));
            } catch (\Throwable $e) {
                // No TP cache — fall through.
            }
        }

        return new ArrayCache();
    }

    /**
     * @param array<string, mixed> $spec
     */
    private static function redis(array $spec): CacheStore
    {
        if (isset($spec['client'])) {
            return new RedisCacheStore($spec['client'], isset($spec['prefix']) ? (string) $spec['prefix'] : 'relay:retrieval:');
        }

        if (! class_exists('Redis')) {
            throw new RelayException(
                'Cache store type "redis" requires ext-redis; pass ["type" => "redis", "client" => $redis] to use Predis or your own client.'
            );
        }

        $redis = new \Redis();
        $host = isset($spec['host']) ? (string) $spec['host'] : (getenv('REDIS_HOST') ?: '127.0.0.1');
        $port = isset($spec['port']) ? (int) $spec['port'] : (int) (getenv('REDIS_PORT') ?: 6379);
        $timeout = isset($spec['timeout']) ? (float) $spec['timeout'] : 1.0;

        try {
            if (! @$redis->connect($host, $port, $timeout)) {
                throw new RelayException("Cannot connect to Redis at {$host}:{$port}.");
            }
            if (isset($spec['password']) && ! $redis->auth((string) $spec['password'])) {
                throw new RelayException('Redis authentication failed.');
            }
            if (isset($spec['database']) && ! $redis->select((int) $spec['database'])) {
                throw new RelayException('Redis database selection failed.');
            }
        } catch (RelayException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new RelayException('Redis cache store failed: '.$e->getMessage(), 0, $e);
        }

        return new RedisCacheStore($redis, isset($spec['prefix']) ? (string) $spec['prefix'] : 'relay:retrieval:');
    }

    /**
     * @param mixed $storeName
     * @return object
     */
    private static function laravelStore($storeName)
    {
        if (! function_exists('app')) {
            throw new RelayException('Cache store type "laravel" requires a Laravel app (the app() helper).');
        }

        $cache = app('cache');
        if (! is_object($cache) || ! method_exists($cache, 'store')) {
            throw new RelayException('Laravel cache manager is not available in this container.');
        }

        return $storeName === null || $storeName === '' ? $cache->store() : $cache->store((string) $storeName);
    }

    /**
     * @param mixed $storeName
     * @return object
     */
    private static function thinkStore($storeName)
    {
        $class = 'think\facade\Cache';
        if (! class_exists($class) || ! method_exists($class, 'store')) {
            throw new RelayException('Cache store type "thinkphp" requires ThinkPHP 6/8 (think\facade\Cache).');
        }

        return $storeName === null || $storeName === ''
            ? call_user_func([$class, 'store'])
            : call_user_func([$class, 'store'], (string) $storeName);
    }
}
