<?php

declare(strict_types=1);

namespace Relay\Exceptions;

/**
 * A guard refused the call for this provider only — the chain may continue.
 *
 * Used by {@see \Relay\Guard\RateLimitGuard}: the local token bucket for one
 * provider is empty, but a different provider has its own bucket and its own
 * quota. Falling through is exactly the behaviour you want there.
 *
 * Not to be confused with {@see RateLimitException}, which is the *upstream*
 * answering HTTP 429 after the request was already sent.
 */
final class ThrottledException extends GuardException
{
    /** @var string provider whose local quota is exhausted */
    public string $provider;

    /** @var int milliseconds until a token is expected to be available */
    public int $retryAfterMs;

    public function __construct(string $provider, int $retryAfterMs = 0, ?string $message = null)
    {
        $this->provider = $provider;
        $this->retryAfterMs = max(0, $retryAfterMs);
        parent::__construct($message ?? sprintf(
            'Local rate limit reached for provider "%s"; retry in %d ms.',
            $provider,
            $this->retryAfterMs
        ));
    }

    public function allowsFallback(): bool
    {
        return true;
    }
}
