<?php

declare(strict_types=1);

namespace Relay\Exceptions;

/**
 * HTTP 429 — too many requests.
 *
 * Carries the server-provided retry delay when available (parsed from the
 * `Retry-After` header, in seconds or HTTP-date form). The orchestrator uses
 * it to replace the configured fixed delay for the upcoming retry.
 */
final class RateLimitException extends ProviderException
{
    /** @var int|null milliseconds until the next attempt, from Retry-After */
    public ?int $retryAfterMs;

    public function __construct(
        string $message,
        int $code = 429,
        ?\Throwable $previous = null,
        ?string $requestId = null,
        string $responseBody = '',
        ?int $retryAfterMs = null
    ) {
        parent::__construct($message, $code, $previous, $requestId, $responseBody);
        $this->retryAfterMs = $retryAfterMs;
    }
}
