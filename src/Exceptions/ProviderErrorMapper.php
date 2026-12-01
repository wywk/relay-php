<?php

declare(strict_types=1);

namespace Relay\Exceptions;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;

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
     * Map a non-2xx response into a specific provider exception.
     */
    public static function fromResponse(
        string $provider,
        ResponseInterface $response,
        ?\Throwable $previous = null
    ): ProviderException {
        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        $requestId = self::extractRequestId($response, $body);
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
                self::parseRetryAfter($response->getHeaderLine('Retry-After'))
            );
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

    private static function extractRequestId(ResponseInterface $response, string $body): ?string
    {
        foreach (['x-request-id', 'x-requestid', 'request-id', 'cf-ray'] as $header) {
            $value = trim($response->getHeaderLine($header));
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

    private static function excerpt(string $body): string
    {
        $body = trim($body);

        return strlen($body) > 500 ? substr($body, 0, 500).'...' : $body;
    }
}
