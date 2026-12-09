<?php

declare(strict_types=1);

namespace Relay\Http;

use RuntimeException;

/**
 * Network-level failure, or a non-2xx status surfaced from a stream.
 *
 * Providers translate this into their typed ProviderException hierarchy, so
 * callers still see the same exception types they did before the transport
 * abstraction existed.
 */
class TransportException extends RuntimeException
{
    /** @var int|null HTTP status when the failure came from a response */
    private ?int $status;

    /** @var array<string, string> */
    private array $headers;

    /** @var string */
    private string $responseBody;

    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        string $message,
        int $code = 0,
        ?\Throwable $previous = null,
        ?int $status = null,
        array $headers = [],
        string $responseBody = ''
    ) {
        parent::__construct($message, $code, $previous);
        $this->status = $status;
        $this->headers = $headers;
        $this->responseBody = $responseBody;
    }

    /**
     * @param  array<string, string>  $headers
     */
    public static function fromStatus(int $status, array $headers, string $body): self
    {
        return new self(
            sprintf('HTTP %d: %s', $status, trim($body) === '' ? '(empty body)' : self::excerpt($body)),
            $status,
            null,
            $status,
            $headers,
            $body
        );
    }

    public function status(): ?int
    {
        return $this->status;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function responseBody(): string
    {
        return $this->responseBody;
    }

    public function isHttpError(): bool
    {
        return $this->status !== null;
    }

    private static function excerpt(string $text, int $limit = 300): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

        return strlen($text) <= $limit ? $text : substr($text, 0, $limit).'…';
    }
}
