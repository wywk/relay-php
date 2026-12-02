<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\CacheStore;
use Relay\Exceptions\RelayException;

/**
 * Redis-backed CacheStore. Works out of the box with:
 *  - ext-redis:        new RedisCacheStore(new \Redis()) / \RedisArray / \RedisCluster
 *  - Predis:           new RedisCacheStore(new \Predis\Client($params))
 *  - any object with   get / set / setex / del / keys methods (duck-typed)
 *
 * Values are JSON-encoded (retrieval results are arrays of scalars /
 * arrays, which JSON handles natively). All keys live under the given
 * prefix, so clear() only removes Relay-owned entries.
 *
 * clear() uses SCAN on ext-redis (non-blocking); other clients fall back
 * to KEYS on the prefixed namespace.
 */
final class RedisCacheStore implements CacheStore
{
    /** @var object */
    private $client;

    private string $prefix;

    /**
     * @param object $client a \Redis / \RedisArray / \RedisCluster /
     *        \Predis\Client instance, or any object exposing
     *        get / set / setex / del / keys.
     */
    public function __construct($client, string $prefix = 'relay:retrieval:')
    {
        if (! is_object($client)
            || ! method_exists($client, 'get')
            || ! method_exists($client, 'set')
            || ! method_exists($client, 'del')
        ) {
            throw new RelayException(
                'RedisCacheStore expects an ext-redis client (\Redis), a Predis client, or an object with get/set/del methods.'
            );
        }

        $this->client = $client;
        $this->prefix = $prefix;
    }

    public function get(string $key)
    {
        $raw = $this->client->get($this->prefix . $key);
        if ($raw === false || $raw === null) {
            return null;
        }

        return json_decode((string) $raw, true);
    }

    public function set(string $key, $value, ?int $ttlSeconds = null): void
    {
        $full = $this->prefix . $key;
        $json = json_encode($value, JSON_UNESCAPED_UNICODE);

        if ($ttlSeconds === null || $ttlSeconds <= 0) {
            $this->client->set($full, $json);

            return;
        }

        if (method_exists($this->client, 'setex')) {
            $this->client->setex($full, $ttlSeconds, $json);

            return;
        }

        $this->client->set($full, $json, $ttlSeconds);
    }

    public function delete(string $key): void
    {
        $this->client->del($this->prefix . $key);
    }

    public function clear(): void
    {
        $pattern = $this->prefix . '*';

        if (method_exists($this->client, 'scan')) {
            $iterator = null;
            while (false !== ($keys = $this->client->scan($iterator, $pattern, 200))) {
                if ($keys !== [] && $keys !== null) {
                    $this->client->del(...$keys);
                }
                if ($iterator === 0) {
                    break;
                }
            }

            return;
        }

        if (method_exists($this->client, 'keys')) {
            $keys = $this->client->keys($pattern);
            if (is_array($keys) && $keys !== []) {
                $this->client->del(...$keys);
            }
        }
    }
}
