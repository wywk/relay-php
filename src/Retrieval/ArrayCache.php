<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\CacheStore;

/**
 * In-memory CacheStore implementation. Zero dependencies, no persistence:
 * entries live for the lifetime of the process (a request, a CLI run,
 * a long-running worker — one instance each).
 *
 * For cross-process caching wrap Redis / Memcached / APCu in a small
 * CacheStore implementation instead.
 */
final class ArrayCache implements CacheStore
{
    /** @var array<string, array{value: mixed, expires: int|null}> */
    private array $items = [];

    public function get(string $key)
    {
        if (! isset($this->items[$key])) {
            return null;
        }

        $expires = $this->items[$key]['expires'];
        if ($expires !== null && $expires <= $this->now()) {
            unset($this->items[$key]);

            return null;
        }

        return $this->items[$key]['value'];
    }

    public function set(string $key, $value, ?int $ttlSeconds = null): void
    {
        $this->items[$key] = [
            'value' => $value,
            'expires' => $ttlSeconds === null ? null : $this->now() + $ttlSeconds,
        ];
    }

    public function delete(string $key): void
    {
        unset($this->items[$key]);
    }

    public function clear(): void
    {
        $this->items = [];
    }

    /**
     * Number of live (non-expired) entries. Useful in tests and stats.
     */
    public function count(): int
    {
        $count = 0;
        foreach ($this->items as $item) {
            if ($item['expires'] === null || $item['expires'] > $this->now()) {
                $count++;
            }
        }

        return $count;
    }

    private function now(): int
    {
        return time();
    }
}
