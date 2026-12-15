<?php

declare(strict_types=1);

namespace Relay\Mcp;

use Relay\Http\CurlTransport;
use Relay\Http\HttpRequest;
use Relay\Http\Transport;
use Relay\Http\TransportException;

/**
 * MCP Streamable HTTP transport (Phase 2).
 *
 * Speaks JSON-RPC 2.0 over a single HTTP endpoint:
 *  - requests are POSTed with `Accept: application/json, text/event-stream`;
 *    the response is either a JSON body or an SSE stream whose `data:` frames
 *    carry the JSON-RPC response (and any interleaved notifications/progress);
 *  - client notifications (no id) are POSTed and expected to return 202/2xx;
 *  - the `Mcp-Session-Id` response header (assigned by the server on
 *    initialize) is echoed on every later request; close() sends a best-effort
 *    DELETE to terminate the session;
 *  - `MCP-Protocol-Version` is sent on every request.
 *
 * Requests are synchronous like the rest of Relay's MCP client: send() performs
 * the HTTP exchange and queues every JSON-RPC message found in the response;
 * receive() then hands them out one by one. Long-lived GET SSE background
 * streams / automatic reconnection are intentionally out of scope for this
 * transport (notifications are captured from request responses); auth is
 * configured with static headers (e.g. Authorization: Bearer ...).
 *
 * The underlying HTTP layer is Relay\Http\Transport (default CurlTransport),
 * so no new dependency is introduced and tests can inject a fake Transport.
 */
final class HttpTransport implements McpTransport
{
    private const DEFAULT_PROTOCOL_VERSION = '2025-06-18';

    private string $endpoint;

    /** @var array<string, string> */
    private array $headers;

    private float $timeout;

    private string $protocolVersion;

    private Transport $http;

    /** @var list<array<string, mixed>> */
    private array $queue = [];

    private ?string $sessionId = null;

    private bool $closed = false;

    /**
     * @param array<string, mixed> $options headers (array<string,string>),
     *        timeout (float seconds, default 30), protocol_version (string),
     *        transport (?Relay\Http\Transport; default CurlTransport)
     */
    public function __construct(string $endpoint, array $options = [])
    {
        if (! preg_match('#^https?://#i', $endpoint)) {
            throw new McpException('HttpTransport requires an http(s) endpoint URL.');
        }
        $this->endpoint = $endpoint;

        $headers = [];
        if (isset($options['headers']) && is_array($options['headers'])) {
            foreach ($options['headers'] as $name => $value) {
                if (is_scalar($value)) {
                    $headers[(string) $name] = (string) $value;
                }
            }
        }
        $this->headers = $headers;

        $this->timeout = isset($options['timeout']) && is_numeric($options['timeout'])
            ? max(0.01, (float) $options['timeout'])
            : 30.0;
        $this->protocolVersion = isset($options['protocol_version']) && is_string($options['protocol_version'])
            && $options['protocol_version'] !== ''
            ? $options['protocol_version']
            : self::DEFAULT_PROTOCOL_VERSION;

        $transport = $options['transport'] ?? null;
        if ($transport !== null && ! $transport instanceof Transport) {
            throw new McpException('HttpTransport option "transport" must implement Relay\\Http\\Transport.');
        }
        $this->http = $transport ?? new CurlTransport($this->timeout);
    }

    public function send(array $message): void
    {
        if ($this->closed) {
            throw new McpException('MCP HTTP transport is closed.');
        }

        $encoded = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new McpException('MCP message could not be JSON-encoded: '.json_last_error_msg());
        }

        $isRequest = array_key_exists('id', $message) && $message['id'] !== null;

        if (! $isRequest) {
            try {
                $response = $this->http->send(new HttpRequest(
                    'POST',
                    $this->endpoint,
                    $this->requestHeaders(),
                    $encoded,
                    $this->timeout
                ));
            } catch (TransportException $e) {
                $status = $e->status();
                throw new McpException(
                    sprintf(
                        '[%s] MCP HTTP notification failed%s%s',
                        $message['method'] ?? 'unknown',
                        $status !== null ? ' (HTTP '.$status.')' : '',
                        $e->responseBody() !== '' ? ': '.self::excerpt($e->responseBody()) : ': '.$e->getMessage()
                    ),
                    $status,
                    null,
                    $e
                );
            }
            $this->captureSessionId($response->header('mcp-session-id'));
            if (! $response->isSuccessful()) {
                throw $this->httpError($response->status(), $response->body());
            }

            return;
        }

        $stream = $this->http->stream(new HttpRequest(
            'POST',
            $this->endpoint,
            $this->requestHeaders(),
            $encoded,
            $this->timeout
        ));

        $isSse = null;
        $sseData = [];
        $jsonLines = [];
        $messages = [];

        try {
            foreach ($stream->lines() as $line) {
                if ($isSse === null) {
                    $isSse = stripos((string) $stream->header('content-type'), 'text/event-stream') !== false;
                    $this->captureSessionId($stream->header('mcp-session-id'));
                }

                if ($isSse) {
                    if ($line === '') {
                        $this->flushSseEvent($sseData, $messages);
                        continue;
                    }
                    if ($line[0] === ':') {
                        continue; // SSE comment / keepalive
                    }
                    $colon = strpos($line, ':');
                    $field = $colon === false ? $line : substr($line, 0, $colon);
                    $value = $colon === false ? '' : substr($line, $colon + 1);
                    if ($value !== '' && $value[0] === ' ') {
                        $value = substr($value, 1);
                    }
                    if ($field === 'data') {
                        $sseData[] = $value;
                    }
                    continue;
                }

                $jsonLines[] = $line;
            }
        } catch (TransportException $e) {
            $status = $e->status();
            $body = $e->responseBody();
            throw new McpException(
                sprintf(
                    '[%s] MCP HTTP request failed%s%s',
                    $message['method'] ?? 'unknown',
                    $status !== null ? ' (HTTP '.$status.')' : '',
                    $body !== '' ? ': '.self::excerpt($body) : ': '.$e->getMessage()
                ),
                $status,
                null,
                $e
            );
        }

        // Headers were not observed when the response had no body lines.
        if ($isSse === null) {
            $isSse = stripos((string) $stream->header('content-type'), 'text/event-stream') !== false;
            $this->captureSessionId($stream->header('mcp-session-id'));
        }
        $status = $stream->status();
        if ($status < 200 || $status >= 300) {
            throw $this->httpError($status, implode("\n", $jsonLines));
        }

        if ($isSse) {
            $this->flushSseEvent($sseData, $messages);
        } else {
            $body = trim(implode("\n", $jsonLines));
            if ($body === '') {
                throw new McpException('MCP HTTP server returned an empty response body.');
            }
            $decoded = json_decode($body, true);
            if (! is_array($decoded)) {
                throw new McpException('MCP HTTP server returned a non-JSON body: '.self::excerpt($body));
            }
            $this->enqueueDecoded($decoded, $messages);
        }

        foreach ($messages as $incoming) {
            $this->queue[] = $incoming;
        }
    }

    public function receive(float $timeoutSeconds): ?array
    {
        if ($this->queue !== []) {
            return array_shift($this->queue);
        }

        return null;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->queue = [];

        if ($this->sessionId !== null) {
            $headers = $this->requestHeaders();
            try {
                $this->http->send(new HttpRequest(
                    'DELETE',
                    $this->endpoint,
                    $headers,
                    null,
                    min($this->timeout, 5.0)
                ));
            } catch (\Throwable $e) {
                // Best-effort session termination; never throw from close().
            }
        }
        $this->sessionId = null;
    }

    public function sessionId(): ?string
    {
        return $this->sessionId;
    }

    public function endpoint(): string
    {
        return $this->endpoint;
    }

    public function timeout(): float
    {
        return $this->timeout;
    }

    public function setTimeout(float $seconds): void
    {
        if ($seconds > 0) {
            $this->timeout = $seconds;
        }
    }

    /**
     * @return array<string, string>
     */
    private function requestHeaders(): array
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => $this->protocolVersion,
        ];
        if ($this->sessionId !== null && $this->sessionId !== '') {
            $headers['Mcp-Session-Id'] = $this->sessionId;
        }

        // Custom headers first so the protocol headers above stay authoritative.
        foreach ($this->headers as $name => $value) {
            $exists = false;
            foreach (array_keys($headers) as $existing) {
                if (strcasecmp($existing, $name) === 0) {
                    $exists = true;
                    break;
                }
            }
            if (! $exists) {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    private function captureSessionId(?string $sessionId): void
    {
        if (is_string($sessionId) && $sessionId !== '') {
            $this->sessionId = $sessionId;
        }
    }

    /**
     * @param list<string>               $sseData
     * @param list<array<string, mixed>> $messages
     */
    private function flushSseEvent(array &$sseData, array &$messages): void
    {
        if ($sseData === []) {
            return;
        }
        $payload = implode("\n", $sseData);
        $sseData = [];
        if (trim($payload) === '') {
            return;
        }
        $decoded = json_decode($payload, true);
        if (! is_array($decoded)) {
            throw new McpException('MCP HTTP SSE frame is not valid JSON: '.self::excerpt($payload));
        }
        $this->enqueueDecoded($decoded, $messages);
    }

    /**
     * @param array<int|string, mixed>   $decoded
     * @param list<array<string, mixed>> $messages
     */
    private function enqueueDecoded(array $decoded, array &$messages): void
    {
        // JSON-RPC batch response: a list of message objects.
        $isList = true;
        $expected = 0;
        foreach ($decoded as $key => $ignored) {
            if ($key !== $expected) {
                $isList = false;
                break;
            }
            $expected++;
        }

        if ($isList && $decoded !== [] && isset($decoded[0]) && is_array($decoded[0])) {
            foreach ($decoded as $item) {
                if (is_array($item)) {
                    $messages[] = $item;
                }
            }

            return;
        }

        if (isset($decoded['jsonrpc']) || isset($decoded['id']) || isset($decoded['method']) || isset($decoded['result']) || isset($decoded['error'])) {
            $messages[] = $decoded;

            return;
        }

        throw new McpException('MCP HTTP response is not a JSON-RPC message.');
    }

    private function httpError(int $status, string $body): McpException
    {
        return new McpException(
            sprintf('MCP HTTP request failed with status %d: %s', $status, self::excerpt($body)),
            $status
        );
    }

    private static function excerpt(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

        return strlen($text) > 300 ? substr($text, 0, 300).'...' : $text;
    }
}
