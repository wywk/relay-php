<?php

declare(strict_types=1);

namespace Relay\Retry;

use Relay\Contracts\RetryStrategy;

/**
 * Exponential backoff with full jitter.
 *
 * delay(attempt) = min(base * multiplier^attempt, maxDelayMs), then a jitter
 * in [1 - jitterRatio, 1 + jitterRatio] is applied. Jitter spreads retries
 * from many client instances over time, avoiding a thundering herd against a
 * recovering upstream.
 */
final class ExponentialRetryStrategy implements RetryStrategy
{
    /** @var int */
    private int $baseDelayMs;

    /** @var float */
    private float $multiplier;

    /** @var int */
    private int $maxDelayMs;

    /** @var float */
    private float $jitterRatio;

    /** @var callable|null fn(int $min, int $max): int — injectable for deterministic tests */
    private $random;

    public function __construct(
        int $baseDelayMs = 300,
        float $multiplier = 2.0,
        int $maxDelayMs = 30000,
        float $jitterRatio = 0.2,
        ?callable $random = null
    ) {
        $this->baseDelayMs = max(0, $baseDelayMs);
        $this->multiplier = $multiplier > 0 ? $multiplier : 2.0;
        $this->maxDelayMs = max($this->baseDelayMs, $maxDelayMs);
        $this->jitterRatio = max(0.0, min(1.0, $jitterRatio));
        $this->random = $random;
    }

    public function delayMs(int $attempt, ?\Throwable $error = null): int
    {
        $attempt = max(0, $attempt);
        $delay = $this->baseDelayMs * pow($this->multiplier, $attempt);
        $delay = min($delay, $this->maxDelayMs);

        if ($this->jitterRatio <= 0.0) {
            return (int) round($delay);
        }

        $spread = (int) round($delay * $this->jitterRatio);
        $min = max(0, (int) round($delay) - $spread);
        $max = (int) round($delay) + $spread;

        $random = $this->random;
        $value = $random !== null ? $random($min, $max) : random_int($min, $max);

        return max(0, (int) $value);
    }
}
