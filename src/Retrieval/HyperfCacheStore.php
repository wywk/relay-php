<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Exceptions\RelayException;

/**
 * CacheStore adapter for Hyperf (2.2 / 3.x, Swoole resident processes).
 *
 * hyperf/cache drivers natively implement PSR-16, so this adapter is a
 * thin, explicitly-named subclass of SimpleCacheStore — plus a
 * fromContainer() helper that pulls the cache service out of the Hyperf
 * DI container automatically:
 *
 *   use Hyperf\Utils\ApplicationContext;
 *   use Relay\Retrieval\HyperfCacheStore;
 *
 *   $store = HyperfCacheStore::fromContainer(ApplicationContext::getContainer());
 *
 * Alternative backends in Hyperf (no adapter needed):
 *  - resident single-process: the built-in ArrayCache (memory survives
 *    across requests inside the Swoole worker);
 *  - multi-machine shared: Relay\Retrieval\RedisCacheStore wrapping the
 *    \Redis from Hyperf\Redis\RedisFactory.
 */
final class HyperfCacheStore extends SimpleCacheStore
{
    /**
     * Resolve the cache from a Hyperf (or any PSR-11) container.
     * Prefers the Hyperf\Cache\Cache proxy (respects the configured driver:
     * redis / memory / file...); falls back to whatever PSR-16 cache the
     * container exposes.
     *
     * @param object $container a PSR-11 container, e.g.
     *        Hyperf\Utils\ApplicationContext::getContainer()
     */
    public static function fromContainer(object $container): self
    {
        if (! method_exists($container, 'has') || ! method_exists($container, 'get')) {
            throw new RelayException(
                'HyperfCacheStore::fromContainer() expects a PSR-11 container, e.g. Hyperf\Utils\ApplicationContext::getContainer().'
            );
        }

        $ids = [
            'Hyperf\Cache\Cache',                       // configured driver proxy (PSR-16)
            'Psr\SimpleCache\CacheInterface',           // any PSR-16 binding
        ];

        foreach ($ids as $id) {
            if ($container->has($id)) {
                return new self($container->get($id));
            }
        }

        throw new RelayException(
            'HyperfCacheStore: no cache service found — install hyperf/cache (config/cache.php) or bind a PSR-16 cache.'
        );
    }
}
