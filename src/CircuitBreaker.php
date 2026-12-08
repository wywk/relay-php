<?php

declare(strict_types=1);

namespace Relay;

use Relay\Contracts\CacheStore;

/**
 * Per-provider circuit breaker (closed -> open -> half-open).
 *
 * Counts consecutive failures per provider. After the threshold is reached the
 * breaker opens and the provider is skipped without any network call, until
 * the reset timeout elapses. One probe request is then allowed (half-open);
 * success closes the breaker, failure re-opens it with a fresh timeout.
 */
final class CircuitBreaker
{
    /** @var int */
    private $failureThreshold;

    /** @var int */
    private $resetTimeoutMs;

    /** @var int */
    private $failures = 0;

    /** @var float|null timestamp (ms) when the breaker opened, null while closed */
    private $openedAtMs;

    /** @var bool true while a half-open probe request is in flight */
    private $probing = false;

    /** @var CacheStore|null optional durable store shared across requests/processes */
    private ?CacheStore $store;

    /** @var string cache key under which this breaker's state is persisted */
    private string $stateKey;

    /** @var callable|null fn(): float — current time in ms; injectable for deterministic tests */
    private $clock;

    /**
     * @param CacheStore|null $store   when set together with $stateKey, state is
     *        restored on construction and saved after every transition. I/O is
     *        best-effort: a failing store never breaks the request.
     * @param callable|null   $clock   returns current time in milliseconds;
     *        defaults to microtime(true) * 1000.
     */
    public function __construct(
        int $failureThreshold,
        int $resetTimeoutMs,
        ?CacheStore $store = null,
        string $stateKey = '',
        ?callable $clock = null
    ) {
        $this->failureThreshold = $failureThreshold;
        $this->resetTimeoutMs = $resetTimeoutMs;
        $this->store = $store;
        $this->stateKey = $stateKey;
        $this->clock = $clock;

        if ($this->store !== null && $this->stateKey !== '') {
            $this->restore();
        }
    }

    /**
     * Whether a request may go through. A probe request (half-open) passes
     * exactly once per cooldown window; concurrent callers are rejected.
     */
    public function allows(): bool
    {
        if ($this->openedAtMs === null) {
            return true;
        }
        if ($this->probing) {
            return false;
        }
        if ($this->elapsedMs() >= $this->resetTimeoutMs) {
            $this->probing = true;

            return true;
        }

        return false;
    }

    /**
     * Whether this failure just tripped the breaker open.
     */
    public function recordFailure(): bool
    {
        if ($this->probing) {
            $this->probing = false;
            $this->openedAtMs = $this->nowMs();
            $this->persist();

            return false;
        }
        if ($this->openedAtMs !== null) {
            return false;
        }

        $this->failures++;
        if ($this->failures >= $this->failureThreshold) {
            $this->openedAtMs = $this->nowMs();
            $this->persist();

            return true;
        }

        $this->persist();

        return false;
    }

    public function recordSuccess(): void
    {
        $this->failures = 0;
        $this->openedAtMs = null;
        $this->probing = false;
        $this->persist();
    }

    /**
     * Export the durable part of this breaker's state.
     *
     * `probing` is deliberately excluded: a half-open probe is an in-flight
     * request local to one process. Persisting it could permanently wedge the
     * breaker if the probing worker dies mid-flight. Only the failure count
     * and the absolute open timestamp are shared.
     *
     * @return array{failures: int, opened_at_ms: float|null}
     */
    public function snapshot(): array
    {
        return [
            'failures' => $this->failures,
            'opened_at_ms' => $this->openedAtMs,
        ];
    }

    /**
     * Restore state previously written by snapshot(). Unknown/malformed
     * payloads are ignored defensively so a corrupt cache entry cannot poison
     * the breaker. `probing` always starts false on a fresh process.
     *
     * @param array<string, mixed>|null $state
     */
    public function restore(?array $state = null): void
    {
        if ($this->store !== null && $this->stateKey !== '' && $state === null) {
            try {
                $cached = $this->store->get($this->stateKey);
                $state = is_array($cached) ? $cached : null;
            } catch (\Throwable $e) {
                // store outage at construction -> start fresh, never throw
                $state = null;
            }
        }
        if ($state === null) {
            return;
        }

        if (isset($state['failures']) && is_numeric($state['failures'])) {
            $this->failures = max(0, (int) $state['failures']);
        }
        if (array_key_exists('opened_at_ms', $state)) {
            // A present-but-null value means "closed"; reset it so a snapshot
            // taken while closed can restore an open breaker back to closed.
            $this->openedAtMs = is_numeric($state['opened_at_ms'])
                ? (float) $state['opened_at_ms']
                : null;
        }
        $this->probing = false;
    }

    /**
     * Persist a best-effort snapshot. Any store failure is swallowed: circuit
     * breaking must never take down the request path it is protecting.
     */
    private function persist(): void
    {
        if ($this->store === null || $this->stateKey === '') {
            return;
        }

        try {
            // Keep the entry a little beyond the full cooldown so a probe
            // window is never shorter than the configured reset timeout.
            $ttl = max(1, (int) ceil($this->resetTimeoutMs / 1000) + 60);
            $this->store->set($this->stateKey, $this->snapshot(), $ttl);
        } catch (\Throwable $e) {
            // best-effort: a cache outage must not break requests
        }
    }

    /**
     * True while the breaker rejects (or has rejected) traffic: open during
     * the cooldown, or tripped again after a failed probe. A breaker in
     * half-open state (probe in flight) is NOT considered open.
     */
    public function isOpen(): bool
    {
        return $this->openedAtMs !== null && ! $this->probing;
    }

    public function isProbing(): bool
    {
        return $this->probing;
    }

    private function nowMs(): float
    {
        if ($this->clock !== null) {
            $clock = $this->clock;

            return (float) $clock();
        }

        return microtime(true) * 1000;
    }

    private function elapsedMs(): float
    {
        return $this->nowMs() - $this->openedAtMs;
    }
}
