<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\CacheStore;
use Relay\Exceptions\RelayException;

/**
 * CacheStore adapter for Laravel's cache layer (Illuminate cache manager /
 * repository). Passing Cache::store('redis') means the retrieval cache
 * lives in whatever Redis Laravel already has configured — connection,
 * prefix and serializer all reuse Laravel's own settings.
 *
 * Works with any Laravel cache driver: redis, memcached, apc, database,
 * file, array. Requires illuminate/cache, which ships with Laravel 7-11.
 *
 *   new LaravelCacheStore(Cache::store('redis'));
 */
final class LaravelCacheStore implements CacheStore
{
    /** @var object Illuminate cache repository or store */
    private $cache;

    /**
     * @param object $cache Illuminate\Contracts\Cache\Repository or Store —
     *        anything exposing get / put / forget / flush.
     */
    public function __construct($cache)
    {
        if (! is_object($cache)
            || ! method_exists($cache, 'get')
            || ! method_exists($cache, 'put')
            || ! method_exists($cache, 'forget')
        ) {
            throw new RelayException(
                'LaravelCacheStore expects an Illuminate cache repository, e.g. Illuminate\Support\Facades\Cache::store("redis").'
            );
        }

        $this->cache = $cache;
    }

    public function get(string $key)
    {
        return $this->cache->get($key);
    }

    public function set(string $key, $value, ?int $ttlSeconds = null): void
    {
        $this->cache->put($key, $value, $ttlSeconds);
    }

    public function delete(string $key): void
    {
        $this->cache->forget($key);
    }

    public function clear(): void
    {
        $this->cache->flush();
    }
}
