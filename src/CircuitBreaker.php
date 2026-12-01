<?php

declare(strict_types=1);

namespace Relay;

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

    public function __construct(int $failureThreshold, int $resetTimeoutMs)
    {
        $this->failureThreshold = $failureThreshold;
        $this->resetTimeoutMs = $resetTimeoutMs;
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

            return false;
        }
        if ($this->openedAtMs !== null) {
            return false;
        }

        $this->failures++;
        if ($this->failures >= $this->failureThreshold) {
            $this->openedAtMs = $this->nowMs();

            return true;
        }

        return false;
    }

    public function recordSuccess(): void
    {
        $this->failures = 0;
        $this->openedAtMs = null;
        $this->probing = false;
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
        return microtime(true) * 1000;
    }

    private function elapsedMs(): float
    {
        return $this->nowMs() - $this->openedAtMs;
    }
}
