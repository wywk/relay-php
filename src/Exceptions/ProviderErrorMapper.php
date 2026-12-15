<?php

declare(strict_types=1);

namespace Relay\Exceptions;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;
use Relay\Http\TransportException;

/**
 * Translates provider failures into the typed exception hierarchy.
 *
 * Two error paths are covered:
 *  - Guzzle throws (default `http_errors=true`): a RequestException may carry
 *    the response, in which case it is classified exactly like a directly
 *    returned non-2xx response;
 *  - the provider sees a non-2xx response itself (`http_errors=false`).
 *
 * Request ids and `Retry-After` are extracted along the way so the caller and
 * the orchestrator can act on them.
 */
final class ProviderErrorMapper
{
    /**
     * Map an exception thrown by the HTTP client.
     */
    public static function fromThrowable(string $provider, \Throwable $e): ProviderException
    {
        if ($e instanceof RequestException && $e->getResponse() !== null) {
            return self::fromResponse($provider, $e->getResponse(), $e);
        }

        if ($e instanceof ConnectException && self::isTimeoutMessage($e->getMessage())) {
            return new TimeoutException(
                sprintf('[%s] request timed out: %s', $provider, $e->getMessage()),
                0,
                $e
            );
        }

        return new ProviderException(
            sprintf('[%s] HTTP request failed: %s', $provider, $e->getMessage()),
            0,
            $e
        );
    }

    /**
     * Map a non-2xx PSR-7 response into a specific provider exception.
     */
    public static function fromResponse(
        string $provider,
        ResponseInterface $response,
        ?\Throwable $previous = null
    ): ProviderException {
        $headers = [];
        foreach ($response->getHeaders() as $name => $values) {
            $headers[strtolower($name)] = implode(', ', $values);
        }

        return self::fromStatus(
            $provider,
            $response->getStatusCode(),
            $headers,
            (string) $response->getBody(),
            $previous
        );
    }

    /**
     * Map a status code plus raw headers/body into a specific provider
     * exception. This is the transport-neutral core: both the PSR-7 path and
     * the default cURL path funnel through it.
     *
     * @param  array<string, string>  $headers  lower-cased header names
     */
    public static function fromStatus(
        string $provider,
        int $status,
        array $headers,
        string $body,
        ?\Throwable $previous = null
    ): ProviderException {
        $requestId = self::pickRequestId($headers, $body);
        $message = sprintf('[%s] HTTP %d: %s', $provider, $status, self::excerpt($body));

        if ($status === 401 || $status === 403) {
            return new AuthenticationException($message, $status, $previous, $requestId, $body);
        }
        if ($status === 408 || $status === 504) {
            return new TimeoutException($message, $status, $previous, $requestId, $body);
        }
        if ($status === 429) {
            return new RateLimitException(
                $message,
                $status,
                $previous,
                $requestId,
                $body,
                self::parseRetryAfter((string) ($headers['retry-after'] ?? ''))
            );
        }
        if (($status === 400 || $status === 413 || $status === 422) && self::looksLikeContextOverflow($body)) {
            return new ContextLengthException($message, $status, $previous, $requestId, $body);
        }
        if ($status >= 400 && $status < 500) {
            return new InvalidRequestException($message, $status, $previous, $requestId, $body);
        }
        if ($status >= 500) {
            return new ServerException($message, $status, $previous, $requestId, $body);
        }

        return new ProviderException($message, $status, $previous, $requestId, $body);
    }

    /**
     * Map a transport failure into a provider exception.
     *
     * A TransportException either carries an HTTP status (the transport already
     * read a non-2xx response) or represents a network-level failure.
     */
    public static function fromTransport(string $provider, TransportException $e): ProviderException
    {
        if ($e->isHttpError()) {
            return self::fromStatus(
                $provider,
                (int) $e->status(),
                $e->headers(),
                $e->responseBody(),
                $e
            );
        }

        if (self::isTimeoutMessage($e->getMessage())) {
            return new TimeoutException(
                sprintf('[%s] request timed out: %s', $provider, $e->getMessage()),
                0,
                $e
            );
        }

        return new ProviderException(
            sprintf('[%s] HTTP request failed: %s', $provider, $e->getMessage()),
            0,
            $e
        );
    }

    /**
     * Parse a Retry-After value (delta-seconds or HTTP-date) into milliseconds.
     * Returns null when absent or unparseable, and never a negative value.
     */
    public static function parseRetryAfter(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $seconds = (float) $value;

            return $seconds < 0 ? 0 : (int) round($seconds * 1000);
        }

        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return null;
        }

        $delta = $timestamp - time();

        return $delta < 0 ? 0 : $delta * 1000;
    }

    /**
     * @param  array<string, string>  $headers  lower-cased header names
     */
    private static function pickRequestId(array $headers, string $body): ?string
    {
        foreach (['x-request-id', 'x-requestid', 'request-id', 'cf-ray'] as $header) {
            $value = trim((string) ($headers[$header] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        $data = json_decode($body, true);
        if (! is_array($data)) {
            return null;
        }
        foreach (['id', 'request_id'] as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])) {
                return (string) $data[$key];
            }
        }
        if (isset($data['error']) && is_array($data['error']) && isset($data['error']['id'])) {
            return (string) $data['error']['id'];
        }

        return null;
    }

    private static function isTimeoutMessage(string $message): bool
    {
        return stripos($message, 'timed out') !== false
            || stripos($message, 'timeout') !== false;
    }

    /**
     * Best-effort recognition of "prompt too long" error bodies across
     * providers. Only consulted for 400 / 413 / 422, so unrelated 429 quota
     * messages that mention tokens never reach here.
     *
     * Covered shapes:
     *  - OpenAI / DeepSeek / Qwen compatible: code "context_length_exceeded",
     *    "This model's maximum context length is ..."
     *  - Anthropic: "prompt is too long: N tokens > M maximum"
     *  - misc: "input is too long", "reduce the length of the messages",
     *    Chinese gateways (上下文长度超限 / 输入超长 ...)
     */
    private static function looksLikeContextOverflow(string $body): bool
    {
        $haystack = strtolower($body);
        if ($haystack === '') {
            return false;
        }

        foreach ([
            'context_length_exceeded',
            'context length',
            'context window',
            'maximum context',
            'max context',
            'prompt is too long',
            'input is too long',
            'reduce the length of the messages',
            'too many tokens',
            'token limit',
            'exceeds the model',
            '上下文长度',
            '上下文超长',
            '输入超长',
            '输入过长',
            '内容过长',
        ] as $needle) {
            if (strpos($haystack, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    private static function excerpt(string $body): string
    {
        $body = trim($body);

        return strlen($body) > 500 ? substr($body, 0, 500).'...' : $body;
    }
}
