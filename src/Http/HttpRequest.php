<?php

declare(strict_types=1);

namespace Relay\Http;

/**
 * A transport-neutral HTTP request.
 *
 * Deliberately not PSR-7: Relay only needs a method, a URI, headers and an
 * optional body. Keeping it plain means the default transport has zero
 * third-party dependencies, and adapters (Psr18Transport / GuzzleTransport)
 * do the conversion in one place.
 */
final class HttpRequest
{
    /** @var string */
    private string $method;

    /** @var string */
    private string $uri;

    /** @var array<string, string|list<string>> */
    private array $headers;

    /** @var string|null */
    private ?string $body;

    /** @var float total timeout in seconds; 0 means "use the transport default" */
    private float $timeout;

    /** @var float connect timeout in seconds; 0 means "use the transport default" */
    private float $connectTimeout;

    /**
     * @param  array<string, string|list<string>>  $headers
     */
    public function __construct(
        string $method,
        string $uri,
        array $headers = [],
        ?string $body = null,
        float $timeout = 0.0,
        float $connectTimeout = 0.0
    ) {
        $this->method = strtoupper($method);
        $this->uri = $uri;
        $this->headers = $headers;
        $this->body = $body;
        $this->timeout = $timeout;
        $this->connectTimeout = $connectTimeout;
    }

    /**
     * Build a request with a JSON body and the matching content type.
     *
     * JSON_THROW_ON_ERROR is not used on purpose: PHP 7.4 supports it, but the
     * error message it throws is far less useful than our own here.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, string|list<string>>  $headers
     */
    public static function json(
        string $method,
        string $uri,
        array $payload,
        array $headers = [],
        float $timeout = 0.0
    ): self {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($encoded === false) {
            throw new TransportException('Unable to encode the request body as JSON: '.json_last_error_msg());
        }

        $headers['Content-Type'] = 'application/json';

        return new self($method, $uri, $headers, $encoded, $timeout);
    }

    public function method(): string
    {
        return $this->method;
    }

    public function uri(): string
    {
        return $this->uri;
    }

    /**
     * @return array<string, string|list<string>>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return is_array($value) ? (string) reset($value) : (string) $value;
            }
        }

        return null;
    }

    public function body(): ?string
    {
        return $this->body;
    }

    public function timeout(): float
    {
        return $this->timeout;
    }

    public function connectTimeout(): float
    {
        return $this->connectTimeout;
    }
}
