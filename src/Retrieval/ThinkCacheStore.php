<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\CacheStore;
use Relay\Exceptions\RelayException;

/**
 * CacheStore adapter for ThinkPHP's cache layer (think\cache\Driver,
 * TP 6.x / 8.x). Wrap the driver your app already configured:
 *
 *   use think\facade\Cache;
 *   new ThinkCacheStore(Cache::store('redis'));
 *
 * Works with any TP cache driver: redis, memcached, file, array.
 */
final class ThinkCacheStore implements CacheStore
{
    /** @var object think\cache\Driver instance */
    private $cache;

    /**
     * @param object $cache a think\cache\Driver (get / set / delete|rm / clear).
     */
    public function __construct($cache)
    {
        if (! is_object($cache)
            || ! method_exists($cache, 'get')
            || ! method_exists($cache, 'set')
        ) {
            throw new RelayException(
                'ThinkCacheStore expects a think\cache\Driver, e.g. think\facade\Cache::store("redis").'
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
        if (method_exists($this->cache, 'delete')) {
            $this->cache->delete($key);

            return;
        }

        if (method_exists($this->cache, 'rm')) {
            $this->cache->rm($key);
        }
    }

    public function clear(): void
    {
        if (method_exists($this->cache, 'clear')) {
            $this->cache->clear();
        }
    }
}
