<?php

declare(strict_types=1);

namespace Relay\OpenApi;

use Relay\Exceptions\RelayException;

/**
 * Raised for invalid OpenAPI documents, unknown tools, missing arguments and
 * failed HTTP calls made by OpenApiToolkit.
 *
 * Carries the HTTP status and raw response body when the failure came from
 * the remote API, so callers (or tool registries) can react to 4xx/5xx
 * responses separately from network / configuration errors.
 */
final class OpenApiException extends RelayException
{
    private ?int $status;

    private string $responseBody;

    public function __construct(string $message, ?int $status = null, string $responseBody = '', ?\Throwable $previous = null)
    {
        parent::__construct($message, $status ?? 0, $previous);
        $this->status = $status;
        $this->responseBody = $responseBody;
    }

    /**
     * HTTP status of the failed remote call, or null for local/network errors.
     */
    public function status(): ?int
    {
        return $this->status;
    }

    /**
     * Raw response body of the failed remote call (empty when unavailable).
     */
    public function responseBody(): string
    {
        return $this->responseBody;
    }
}
