<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\CacheStore;
use Relay\Exceptions\RelayException;

/**
 * CacheStore adapter for PSR-16 (SimpleCache) shaped objects — without
 * requiring the psr/simple-cache package itself (duck typing only).
 *
 * Typical use: Symfony. Symfony ships the PSR-16 bridge natively, so any
 * Symfony cache pool becomes a retrieval-cache backend:
 *
 *   use Symfony\Component\Cache\Adapter\RedisAdapter;
 *   use Symfony\Component\Cache\Psr16Cache;
 *
 *   new SimpleCacheStore(new Psr16Cache(new RedisAdapter($redis, 'relay')));
 *
 * Also works with Laravel's Psr16Adapter, any psr/simple-cache v1/v2/v3
 * implementation, or your own object with get / set / delete / clear.
 *
 * Not final: HyperfCacheStore extends it (hyperf/cache drivers are
 * natively PSR-16 shaped).
 */
class SimpleCacheStore implements CacheStore
{
    /** @var object PSR-16 shaped cache (get / set / delete / clear) */
    private $cache;

    /**
     * @param object $cache anything PSR-16 shaped: get($key, $default),
     *        set($key, $value, $ttl), delete($key), clear().
     */
    public function __construct($cache)
    {
        if (! is_object($cache)
            || ! method_exists($cache, 'get')
            || ! method_exists($cache, 'set')
            || ! method_exists($cache, 'delete')
        ) {
            throw new RelayException(
                'SimpleCacheStore expects a PSR-16 shaped object (get/set/delete/clear), e.g. Symfony Psr16Cache.'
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
        $this->cache->set($key, $value, $ttlSeconds);
    }

    public function delete(string $key): void
    {
        $this->cache->delete($key);
    }

    public function clear(): void
    {
        if (method_exists($this->cache, 'clear')) {
            $this->cache->clear();
        }
    }
}
