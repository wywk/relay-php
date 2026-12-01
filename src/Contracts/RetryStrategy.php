<?php

declare(strict_types=1);

namespace Relay\Contracts;

/**
 * Computes the wait before a retry attempt.
 *
 * Relay calls this after a provider fails and before it retries the same
 * provider. The circuit breaker and fallback chain are unaffected — this only
 * controls the backoff between attempts on one provider.
 */
interface RetryStrategy
{
    /**
     * @param  int  $attempt  zero-based retry index (0 = first retry after the initial call failed)
     * @param  \Throwable|null  $error  the failure that triggered this retry
     * @return int delay in milliseconds; 0 means no wait
     */
    public function delayMs(int $attempt, ?\Throwable $error = null): int;
}
