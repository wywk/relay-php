<?php

declare(strict_types=1);

namespace Relay\Mcp;

use Relay\Async\Promise;
use Relay\Async\PromiseInterface;
use Relay\Http\CurlTransport;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\Transport;
use Relay\Http\TransportException;
use Relay\Mcp\OAuth\TokenProvider;

/**
 * MCP Streamable HTTP transport (Phase 2, extended in v2.14.0).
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
 * receive() then hands them out one by one. Since v2.7.0 poll() opens a GET
 * SSE stream (with session id, protocol version and Last-Event-ID) to pull
 * server-initiated notifications / requests between POST calls, returning null
 * on timeout or dropped connection and reconnecting on the next poll; auth is
 * configured with static headers (e.g. Authorization: Bearer ...).
 *
 * v2.14.0 adds:
 *  - OAuth bearer injection: option `token_provider` (a TokenProvider such as
 *    Relay\Mcp\OAuth\OAuthClient, or a callable returning an access token
 *    string) supplies a fresh `Authorization: Bearer ...` header on every
 *    request (overriding a static Authorization header). When the server
 *    answers HTTP 401, the provider's refreshAfterUnauthorized() is called
 *    once and the request is replayed with the new token — on send(), poll()
 *    and sendRequestAsync() alike;
 *  - concurrency: implements AsyncMcpTransport, so sendRequestAsync() issues a
 *    POST via Transport::sendAsync() (curl_multi in CurlTransport) and
 *    resolves to the decoded JSON-RPC messages; several in flight at once are
 *    driven by the promise tick while McpClient waits on them.
 *
 * The underlying HTTP layer is Relay\Http\Transport (default CurlTransport),
 * so no new dependency is introduced and tests can inject a fake Transport.
 */
final class HttpTransport implements McpTransport, AsyncMcpTransport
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

    private ?string $lastEventId = null;

    private int $reconnectCount = 0;

    private ?string $lastPollError = null;

    private bool $closed = false;

    /** @var TokenProvider|callable|null supplies bearer tokens (v2.14.0) */
    private $tokenProvider = null;

    /**
     * @param array<string, mixed> $options headers (array<string,string>),
     *        timeout (float seconds, default 30), protocol_version (string),
     *        transport (?Relay\Http\Transport; default CurlTransport),
     *        token_provider (TokenProvider|callable|null; `oauth` is accepted
     *        as an alias — pass a Relay\Mcp\OAuth\OAuthClient)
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

        $provider = $options['token_provider'] ?? $options['oauth'] ?? null;
        if ($provider !== null && ! $provider instanceof TokenProvider && ! is_callable($provider)) {
            throw new McpException('HttpTransport option "token_provider" must implement Relay\\Mcp\\OAuth\\TokenProvider or be a callable returning an access token.');
        }
        $this->tokenProvider = $provider;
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

        // A JSON-RPC request has both id and method. A message with an id but
        // no method is a response to a server-initiated request: it is POSTed
        // like a notification and the server answers 202, not a JSON body.
        $isRequest = array_key_exists('id', $message)
            && $message['id'] !== null
            && isset($message['method'])
            && is_string($message['method'])
            && $message['method'] !== '';

        $token = $this->authorizationToken();
        $refreshed = false;

        while (true) {
            try {
                $this->sendOnce($message, $encoded, $isRequest, $token);

                return;
            } catch (McpException $e) {
                if (! $refreshed && $e->rpcCode() === 401) {
                    $refreshed = true;
                    $fresh = $this->refreshAuthorization($token);
                    if ($fresh !== null) {
                        $token = $fresh;
                        continue;
                    }
                }
                throw $e;
            }
        }
    }

    public function receive(float $timeoutSeconds): ?array
    {
        if ($this->queue !== []) {
            return array_shift($this->queue);
        }

        return null;
    }

    /**
     * Phase 3: poll the server-initiated GET SSE stream for one message.
     *
     * Opens a GET request with `Accept: text/event-stream` (carrying the MCP
     * session id, protocol version and `Last-Event-ID` when available), reads
     * SSE frames until one complete JSON-RPC message arrives or $timeoutSeconds
     * elapses, then closes the stream. The next poll reconnects automatically
     * with the last seen event id. Timeouts / dropped connections return null
     * and increment reconnectCount(); HTTP 4xx/5xx responses surface as
     * McpException. Queued messages from POST responses are returned first.
     */
    public function poll(float $timeoutSeconds = 1.0): ?array
    {
        if ($this->closed) {
            throw new McpException('MCP HTTP transport is closed.');
        }
        if ($this->queue !== []) {
            return array_shift($this->queue);
        }

        $token = $this->authorizationToken();
        $refreshed = false;

        while (true) {
            try {
                return $this->pollOnce($timeoutSeconds, $token);
            } catch (McpException $e) {
                if (! $refreshed && $e->rpcCode() === 401) {
                    $refreshed = true;
                    $fresh = $this->refreshAuthorization($token);
                    if ($fresh !== null) {
                        $token = $fresh;
                        continue;
                    }
                }
                throw $e;
            }
        }
    }

    /**
     * v2.14.0: start one JSON-RPC request without blocking.
     *
     * Uses Transport::sendAsync() (curl_multi in CurlTransport) so several
     * calls started before waiting run in parallel. The promise resolves to
     * the decoded messages of the response (buffered JSON or a complete SSE
     * body) and rejects with McpException; HTTP 401 triggers one token
     * refresh-and-retry through the configured token provider.
     */
    public function sendRequestAsync(array $message, ?float $timeout = null): PromiseInterface
    {
        if ($this->closed) {
            return Promise::error(new McpException('MCP HTTP transport is closed.'));
        }

        $encoded = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            return Promise::error(new McpException('MCP message could not be JSON-encoded: '.json_last_error_msg()));
        }
        $effectiveTimeout = $timeout !== null && $timeout > 0 ? $timeout : $this->timeout;

        try {
            $token = $this->authorizationToken();
        } catch (\Throwable $e) {
            return Promise::error($e instanceof McpException ? $e : new McpException($e->getMessage(), null, null, $e));
        }

        return $this->sendAsyncOnce($message, $encoded, $token, $effectiveTimeout, false);
    }

    public function lastEventId(): ?string
    {
        return $this->lastEventId;
    }

    public function reconnectCount(): int
    {
        return $this->reconnectCount;
    }

    public function lastPollError(): ?string
    {
        return $this->lastPollError;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->queue = [];

        if ($this->sessionId !== null) {
            try {
                $token = $this->authorizationToken();
            } catch (\Throwable $e) {
                $token = null;
            }
            $headers = $this->requestHeaders($token);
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
     * @param array<string, mixed> $message
     */
    private function sendOnce(array $message, string $encoded, bool $isRequest, ?string $token): void
    {
        if (! $isRequest) {
            try {
                $response = $this->http->send(new HttpRequest(
                    'POST',
                    $this->endpoint,
                    $this->requestHeaders($token),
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
            $this->requestHeaders($token),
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

    private function pollOnce(float $timeoutSeconds, ?string $token): ?array
    {
        $timeout = max(0.05, $timeoutSeconds);
        $deadline = microtime(true) + $timeout;
        $request = new HttpRequest('GET', $this->endpoint, $this->streamHeaders($token), null, $timeout);

        /** @var list<array<string, mixed>> $messages */
        $messages = [];
        $sseData = [];
        $stream = null;
        $lines = null;
        $seenHeaders = false;

        try {
            $stream = $this->http->stream($request);
            $lines = $stream->lines();

            foreach ($lines as $line) {
                if (! $seenHeaders) {
                    $seenHeaders = true;
                    $this->captureSessionId($stream->header('mcp-session-id'));
                }

                if ($line === '') {
                    $this->flushPollEvent($sseData, $messages);
                    if ($messages !== []) {
                        break;
                    }
                    if (microtime(true) >= $deadline) {
                        break;
                    }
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
                } elseif ($field === 'id' && $value !== '') {
                    $this->lastEventId = $value;
                }
            }

            if ($messages === [] && $sseData !== []) {
                $this->flushPollEvent($sseData, $messages);
            }

            if (! $seenHeaders) {
                $this->captureSessionId($stream->header('mcp-session-id'));
            }
            $status = $stream->status();
            if ($status < 200 || $status >= 300) {
                throw $this->httpError($status, '');
            }
        } catch (TransportException $e) {
            $status = $e->status();
            if ($status !== null && $status >= 400) {
                throw new McpException(
                    sprintf(
                        'MCP HTTP GET stream failed with status %d: %s',
                        $status,
                        self::excerpt($e->responseBody())
                    ),
                    $status,
                    null,
                    $e
                );
            }
            // Timeout / dropped connection: reconnect on the next poll.
            $this->reconnectCount++;
            $this->lastPollError = $e->getMessage();
        } finally {
            unset($lines, $stream);
        }

        foreach ($messages as $incoming) {
            $this->queue[] = $incoming;
        }

        return $this->queue !== [] ? array_shift($this->queue) : null;
    }

    /**
     * @param array<string, mixed> $message
     */
    private function sendAsyncOnce(array $message, string $encoded, ?string $token, float $timeout, bool $retried): PromiseInterface
    {
        $method = isset($message['method']) && is_string($message['method']) ? $message['method'] : 'unknown';
        $request = new HttpRequest('POST', $this->endpoint, $this->requestHeaders($token), $encoded, $timeout);

        return $this->http->sendAsync($request)->then(
            function (HttpResponse $response): array {
                $this->captureSessionId($response->header('mcp-session-id'));
                if ($response->status() < 200 || $response->status() >= 300) {
                    throw $this->httpError($response->status(), $response->body());
                }

                return $this->decodeBufferedResponse($response);
            },
            function (\Throwable $reason) use ($message, $encoded, $token, $timeout, $retried, $method) {
                $status = $reason instanceof TransportException ? $reason->status() : null;
                if ($status === 401 && ! $retried) {
                    $fresh = $this->refreshAuthorization($token);
                    if ($fresh !== null) {
                        return $this->sendAsyncOnce($message, $encoded, $fresh, $timeout, true);
                    }
                }
                if ($reason instanceof McpException) {
                    throw $reason;
                }
                throw $this->asyncTransportError($reason, $method, $timeout);
            }
        );
    }

    /**
     * Decode a fully buffered HTTP response (JSON or a complete SSE body) into
     * a list of JSON-RPC messages.
     *
     * @return list<array<string, mixed>>
     */
    private function decodeBufferedResponse(HttpResponse $response): array
    {
        $messages = [];
        $contentType = (string) $response->header('content-type');

        if (stripos($contentType, 'text/event-stream') !== false) {
            $sseData = [];
            $lines = preg_split('/\r?\n/', $response->body()) ?: [];
            foreach ($lines as $line) {
                if ($line === '') {
                    $this->flushSseEvent($sseData, $messages);
                    continue;
                }
                if ($line[0] === ':') {
                    continue;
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
            }
            $this->flushSseEvent($sseData, $messages);

            return $messages;
        }

        $body = trim($response->body());
        if ($body === '') {
            throw new McpException('MCP HTTP server returned an empty response body.');
        }
        $decoded = json_decode($body, true);
        if (! is_array($decoded)) {
            throw new McpException('MCP HTTP server returned a non-JSON body: '.self::excerpt($body));
        }
        $this->enqueueDecoded($decoded, $messages);

        return $messages;
    }

    private function asyncTransportError(\Throwable $reason, string $method, float $timeout): McpException
    {
        if ($reason instanceof TransportException) {
            $status = $reason->status();
            $timedOut = $status === null
                && ((int) $reason->getCode() === 28 || stripos($reason->getMessage(), 'timed out') !== false);
            if ($timedOut) {
                return new McpException(
                    sprintf('MCP request "%s" timed out after %.1fs.', $method, $timeout),
                    null,
                    null,
                    $reason
                );
            }
            $body = $reason->responseBody();

            return new McpException(
                sprintf(
                    '[%s] MCP HTTP request failed%s%s',
                    $method,
                    $status !== null ? ' (HTTP '.$status.')' : '',
                    $body !== '' ? ': '.self::excerpt($body) : ': '.$reason->getMessage()
                ),
                $status,
                null,
                $reason
            );
        }

        return new McpException(
            sprintf('[%s] MCP HTTP request failed: %s', $method, $reason->getMessage()),
            null,
            null,
            $reason
        );
    }

    private function authorizationToken(): ?string
    {
        $provider = $this->tokenProvider;
        if ($provider === null) {
            return null;
        }
        if ($provider instanceof TokenProvider) {
            return $provider->accessToken();
        }
        $value = $provider();
        if (! is_string($value) || $value === '') {
            throw new McpException('MCP token_provider callable did not return a non-empty access token string.');
        }

        return $value;
    }

    private function refreshAuthorization(?string $failedToken): ?string
    {
        $provider = $this->tokenProvider;
        if ($provider === null) {
            return null;
        }
        if ($provider instanceof TokenProvider) {
            $fresh = $provider->refreshAfterUnauthorized($failedToken);

            return $fresh !== '' ? $fresh : null;
        }
        $value = $provider();

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param list<string>               $sseData
     * @param list<array<string, mixed>> $messages
     */
    private function flushPollEvent(array &$sseData, array &$messages): void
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
     * @return array<string, string>
     */
    private function streamHeaders(?string $token = null): array
    {
        $headers = [
            'Accept' => 'text/event-stream',
            'MCP-Protocol-Version' => $this->protocolVersion,
        ];
        if ($this->sessionId !== null && $this->sessionId !== '') {
            $headers['Mcp-Session-Id'] = $this->sessionId;
        }
        if ($this->lastEventId !== null && $this->lastEventId !== '') {
            $headers['Last-Event-ID'] = $this->lastEventId;
        }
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

        return $this->applyAuthorization($headers, $token);
    }

    /**
     * @return array<string, string>
     */
    private function requestHeaders(?string $token = null): array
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

        return $this->applyAuthorization($headers, $token);
    }

    /**
     * Set a dynamic bearer token, replacing any static Authorization header.
     *
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private function applyAuthorization(array $headers, ?string $token): array
    {
        if ($token === null) {
            return $headers;
        }
        foreach (array_keys($headers) as $name) {
            if (strcasecmp($name, 'Authorization') === 0) {
                unset($headers[$name]);
            }
        }
        $headers['Authorization'] = 'Bearer '.$token;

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
