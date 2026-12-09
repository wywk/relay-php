<?php

declare(strict_types=1);

namespace Relay\Http;

/**
 * A transport-neutral HTTP response with a fully buffered body.
 *
 * Header names are normalised to lower case so lookups are case-insensitive,
 * matching how HTTP actually works.
 */
final class HttpResponse
{
    /** @var int */
    private int $status;

    /** @var array<string, string> */
    private array $headers;

    /** @var string */
    private string $body;

    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(int $status, array $headers = [], string $body = '')
    {
        $this->status = $status;
        $this->headers = [];

        foreach ($headers as $name => $value) {
            $this->headers[strtolower((string) $name)] = (string) $value;
        }

        $this->body = $body;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function isSuccessful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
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

    public function body(): string
    {
        return $this->body;
    }

    /**
     * Decode the body as JSON.
     *
     * @return array<string, mixed>
     */
    public function json(): array
    {
        $decoded = json_decode($this->body, true);

        if (! is_array($decoded)) {
            throw new TransportException(
                sprintf('Response body is not valid JSON (status %d): %s', $this->status, self::shorten($this->body))
            );
        }

        return $decoded;
    }

    public function excerpt(int $limit = 300): string
    {
        return self::shorten($this->body, $limit);
    }

    private static function shorten(string $text, int $limit = 300): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

        if (strlen($text) <= $limit) {
            return $text;
        }

        return substr($text, 0, $limit).'…';
    }
}
