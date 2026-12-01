<?php

declare(strict_types=1);

namespace Relay\Retry;

use Relay\Contracts\RetryStrategy;

/**
 * Fixed delay before every retry — the historical Relay behaviour.
 *
 * Kept as the default so existing installs keep their exact timing semantics;
 * opt into ExponentialRetryStrategy for exponential backoff with jitter.
 */
final class LinearRetryStrategy implements RetryStrategy
{
    /** @var int */
    private int $delayMs;

    public function __construct(int $delayMs)
    {
        $this->delayMs = max(0, $delayMs);
    }

    public function delayMs(int $attempt, ?\Throwable $error = null): int
    {
        return $this->delayMs;
    }
}
