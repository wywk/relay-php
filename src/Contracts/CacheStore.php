<?php

declare(strict_types=1);

namespace Relay\Contracts;

/**
 * Minimal cache storage contract used by Relay\Retrieval\CachedRetriever.
 *
 * Deliberately tiny and dependency-free: any backend (Redis, Memcached,
 * APCu, a database table) can be adapted in a few lines. The built-in
 * Relay\Retrieval\ArrayCache covers single-request / single-process use.
 *
 * Values passed through this contract are always serializable arrays
 * (retrieval results) or null.
 */
interface CacheStore
{
    /**
     * Returns the cached value for $key, or null on miss / expiry.
     *
     * @return mixed|null
     */
    public function get(string $key);

    /**
     * Stores $value under $key. When $ttlSeconds is null the entry does not
     * expire (backend-specific defaults may still apply).
     *
     * @param mixed $value
     */
    public function set(string $key, $value, ?int $ttlSeconds = null): void;

    public function delete(string $key): void;

    /**
     * Removes every entry. Implementations should scope this to the
     * namespace they were given if they share storage with other systems.
     */
    public function clear(): void;
}
