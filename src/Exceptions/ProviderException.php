<?php

declare(strict_types=1);

namespace Relay\Exceptions;

/**
 * Base class for every failure reported by a provider.
 *
 * Kept non-final so callers can catch the whole family with one clause while
 * still being able to inspect the specific subtype (rate limit, auth, ...).
 */
class ProviderException extends RelayException
{
    /** @var int HTTP status code when the failure came from an HTTP response */
    public int $statusCode;

    /** @var string|null upstream request id, when the provider supplied one */
    public ?string $requestId;

    /** @var string raw response body (truncated for display in the message) */
    public string $responseBody;

    public function __construct(
        string $message,
        int $code = 0,
        ?\Throwable $previous = null,
        ?string $requestId = null,
        string $responseBody = ''
    ) {
        parent::__construct($message, $code, $previous);
        $this->statusCode = $code;
        $this->requestId = $requestId;
        $this->responseBody = $responseBody;
    }
}
