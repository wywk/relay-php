<?php

declare(strict_types=1);

namespace Relay\Guard;

use Relay\Contracts\CacheStore;
use Relay\Contracts\Guard;
use Relay\DTO\ChatRequest;
use Relay\DTO\Usage;
use Relay\Exceptions\ThrottledException;

/**
 * Client-side token bucket — the counterpart to the provider's own 429.
 *
 * A provider 429 is what you get *after* you have already burned the request.
 * This guard keeps you under the limit in the first place, which is the only
 * way to protect a shared quota across workers.
 *
 * The bucket holds `capacity` tokens (the burst) and refills continuously at
 * `refillPerSecond`. Every attempt costs one token, retries included — a retry
 * really does hit the provider.
 *
 * Buckets are keyed by provider name, or by `provider:model` when
 * `$perModel = true`. Some providers meter each model separately; most meter
 * the account as a whole. Default is per provider.
 *
 * ## Cross-process accounting
 *
 * Pass a shared {@see CacheStore} and every worker reads/writes the same
 * bucket. Read-modify-write is not atomic, so under heavy concurrency the
 * effective rate can exceed the configured one by roughly one in-flight
 * request per worker. That is the honest limit of a `get`/`set` contract — if
 * you need exactness, enforce it in the backend (Redis `INCR` + `EXPIRE`) and
 * wrap that in your own {@see Guard} instead.
 *
 * ## Example
 *
 *     // 60 requests per minute, burst of 10
 *     $relay->addGuard(new RateLimitGuard(10, 1.0));
 *
 *     // 900 per minute spread evenly, shared across workers via Redis
 *     $relay->addGuard(new RateLimitGuard(900, 15.0, $redisStore, 'relay:rl:'));
 */
final class RateLimitGuard implements Guard
{
    /** @var int maximum burst */
    private int $capacity;

    /** @var float tokens added per second */
    private float $refillPerSecond;

    private ?CacheStore $store;

    /** @var string prefix for store keys, so several buckets can coexist */
    private string $keyPrefix;

    private bool $perModel;

    /** @var callable(): float  returns the current time in milliseconds */
    private $clock;

    /** @var int seconds a stored bucket is kept alive */
    private int $ttlSeconds;

    /** @var array<string, array{tokens: float, at: float}> in-process buckets */
    private array $buckets = [];

    /** @var array<string, true> store keys written by this instance, for reset() */
    private array $touched = [];

    /**
     * @param int        $capacity        burst size (also the initial fill)
     * @param float      $refillPerSecond sustained rate
     * @param CacheStore|null $store      shared store for cross-process buckets
     * @param string     $keyPrefix       key namespace inside $store
     * @param bool       $perModel        meter each `provider:model` separately
     * @param callable|null $clock        injectable clock in milliseconds
     */
    public function __construct(
        int $capacity = 10,
        float $refillPerSecond = 1.0,
        ?CacheStore $store = null,
        string $keyPrefix = 'relay:ratelimit:',
        bool $perModel = false,
        ?callable $clock = null
    ) {
        if ($capacity < 1) {
            throw new \InvalidArgumentException('RateLimitGuard capacity must be at least 1.');
        }
        if ($refillPerSecond <= 0.0) {
            throw new \InvalidArgumentException('RateLimitGuard refillPerSecond must be greater than 0.');
        }

        $this->capacity = $capacity;
        $this->refillPerSecond = $refillPerSecond;
        $this->store = $store;
        $this->keyPrefix = $keyPrefix;
        $this->perModel = $perModel;
        $this->clock = $clock ?? static function (): float {
            return microtime(true) * 1000.0;
        };

        // Keep a bucket long enough to refill completely, plus a margin so a
        // burst arriving right at the TTL boundary does not see a fresh bucket.
        $this->ttlSeconds = (int) ceil($capacity / $refillPerSecond) + 60;
    }

    public function beforeCall(string $provider, ChatRequest $request): void
    {
        $key = $this->keyFor($provider, $request->model);
        $now = $this->nowMs();
        $state = $this->load($key, $now);

        $elapsedSec = max(0.0, ($now - $state['at']) / 1000.0);
        $tokens = min(
            (float) $this->capacity,
            $state['tokens'] + $elapsedSec * $this->refillPerSecond
        );

        if ($tokens < 1.0) {
            $waitMs = (int) ceil((1.0 - $tokens) / $this->refillPerSecond * 1000.0);
            $this->persist($key, ['tokens' => $tokens, 'at' => $now]);

            throw new ThrottledException($provider, $waitMs);
        }

        $this->persist($key, ['tokens' => $tokens - 1.0, 'at' => $now]);
    }

    public function afterCall(string $provider, string $model, ?Usage $usage): void
    {
        // Nothing to account for: the token was spent in beforeCall.
    }

    /**
     * Tokens available right now, refilled but not consumed.
     */
    public function available(string $provider, ?string $model = null): float
    {
        $now = $this->nowMs();
        $state = $this->load($this->keyFor($provider, $model), $now);
        $elapsedSec = max(0.0, ($now - $state['at']) / 1000.0);

        return min(
            (float) $this->capacity,
            $state['tokens'] + $elapsedSec * $this->refillPerSecond
        );
    }

    /**
     * Drop the buckets this guard has touched. Intended for tests and for an
     * explicit "reset my quota" admin action.
     *
     * Only keys this instance wrote are deleted — never `clear()` on the whole
     * store, which would wipe unrelated data (retrieval caches, breaker state)
     * sharing the same backend.
     */
    public function reset(): void
    {
        $this->buckets = [];

        if ($this->store === null) {
            return;
        }

        foreach (array_keys($this->touched) as $key) {
            try {
                $this->store->delete($key);
            } catch (\Throwable $e) {
                // best effort
            }
        }

        $this->touched = [];
    }

    private function keyFor(string $provider, ?string $model): string
    {
        if ($this->perModel) {
            return $provider.':'.($model ?? '');
        }

        return $provider;
    }

    /**
     * @return array{tokens: float, at: float}
     */
    private function load(string $key, float $now): array
    {
        if ($this->store !== null) {
            $stored = $this->safeGet($this->keyPrefix.$key);
            if (is_array($stored) && isset($stored['tokens'], $stored['at'])
                && is_numeric($stored['tokens']) && is_numeric($stored['at'])) {
                return ['tokens' => (float) $stored['tokens'], 'at' => (float) $stored['at']];
            }

            // A store miss means "full bucket right now" — no in-process cache
            // to fall back on, otherwise two workers would disagree.
            return ['tokens' => (float) $this->capacity, 'at' => $now];
        }

        if (! isset($this->buckets[$key])) {
            return ['tokens' => (float) $this->capacity, 'at' => $now];
        }

        return $this->buckets[$key];
    }

    /**
     * @param array{tokens: float, at: float} $state
     */
    private function persist(string $key, array $state): void
    {
        if ($this->store !== null) {
            $storeKey = $this->keyPrefix.$key;
            $this->touched[$storeKey] = true;
            try {
                $this->store->set($storeKey, $state, $this->ttlSeconds);
            } catch (\Throwable $e) {
                // A broken store must not take the guard down with it: the
                // call proceeds, and the next worker simply starts from a
                // full bucket (fail-open, same stance as CircuitBreaker).
            }

            return;
        }

        $this->buckets[$key] = $state;
    }

    /**
     * @return mixed|null
     */
    private function safeGet(string $key)
    {
        try {
            return $this->store->get($key);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function nowMs(): float
    {
        return (float) call_user_func($this->clock);
    }
}
