<?php

declare(strict_types=1);

namespace Relay\Mcp;

/**
 * Synchronous MCP (Model Context Protocol) client over JSON-RPC 2.0.
 *
 * Current scope — deliberately small and dependency-free:
 *  - transports: stdio (local server process) and Streamable HTTP (HttpTransport,
 *    including GET SSE polling); pass any McpTransport to the constructor
 *  - handshake: `initialize` -> `notifications/initialized`
 *  - tools: `tools/list` (cursor pagination) and `tools/call` (timeout /
 *    progress callbacks / timeout cancellation)
 *  - resources / prompts read-only APIs
 *  - server-initiated requests via onRequest() (roots / sampling / elicitation;
 *    ping answered automatically; unsupported methods reply -32601)
 *  - notifications buffered + onNotification handlers; pollNotifications()
 *    drains queues and, with HttpTransport, polls the GET SSE stream
 *
 * Typical use:
 *
 *     $client = McpClient::stdio(['php', 'mcp-server.php']);
 *     foreach ($client->listTools() as $tool) { ... }
 *     $result = $client->callTool('get_weather', ['city' => '北京']);
 *     echo $result->text();
 *     $client->close();
 *
 * Or let {@see McpToolBridge} register the server's tools on an AgentRunner
 * in one call. The handshake is performed lazily on the first operation, so
 * constructing a client never spawns a process or does I/O by itself.
 */
final class McpClient
{
    private const DEFAULT_PROTOCOL_VERSION = '2025-06-18';

    private const DEFAULT_CLIENT_NAME = 'relay-mcp';

    private const DEFAULT_CLIENT_VERSION = '2.1.0';

    private McpTransport $transport;

    private float $timeout;

    private string $protocolVersion;

    private string $clientName;

    private string $clientVersion;

    private int $nextId = 0;

    private bool $initialized = false;

    private bool $closed = false;

    /** @var array<string, mixed>|null */
    private ?array $initializeResult = null;

    private ?string $negotiatedVersion = null;

    private bool $includeIcons;

    private bool $cancelOnTimeout;

    /** @var list<array<string, mixed>> buffered server notifications not yet drained */
    private array $notifications = [];

    /** @var list<callable> fn(array $notification): void */
    private array $notificationHandlers = [];

    /** @var array<string, callable> server-initiated request method => fn(array $params): mixed */
    private array $requestHandlers = [];

    /**
     * @param array<string, mixed> $options client_name, client_version,
     *        protocol_version, timeout (seconds, default 30),
     *        include_icons (default false: drop the presentational
     *        serverInfo.icons array, which can be hundreds of KB of base64
     *        SVG/PNG data URIs on servers like server-everything; pass true
     *        to keep the initialize result verbatim),
     *        cancel_on_timeout (bool, default true: send
     *        notifications/cancelled when a request times out)
     */
    public function __construct(McpTransport $transport, array $options = [])
    {
        $this->transport = $transport;
        $this->includeIcons = (bool) ($options['include_icons'] ?? false);
        $this->cancelOnTimeout = ! array_key_exists('cancel_on_timeout', $options)
            || (bool) $options['cancel_on_timeout'];
        $this->timeout = isset($options['timeout']) && is_numeric($options['timeout'])
            ? max(0.01, (float) $options['timeout'])
            : 30.0;
        $this->protocolVersion = isset($options['protocol_version']) && is_string($options['protocol_version'])
            && $options['protocol_version'] !== ''
            ? $options['protocol_version']
            : self::DEFAULT_PROTOCOL_VERSION;
        $this->clientName = isset($options['client_name']) && is_string($options['client_name'])
            && $options['client_name'] !== ''
            ? $options['client_name']
            : self::DEFAULT_CLIENT_NAME;
        $this->clientVersion = isset($options['client_version']) && is_string($options['client_version'])
            && $options['client_version'] !== ''
            ? $options['client_version']
            : self::DEFAULT_CLIENT_VERSION;
    }

    /**
     * Launch a local MCP server over stdio and return a client bound to it.
     *
     * $command accepts either an argument vector or a config array:
     *
     *     McpClient::stdio(['npx', '-y', '@modelcontextprotocol/server-filesystem', '/tmp'])
     *     McpClient::stdio([
     *         'command' => 'npx',
     *         'args'    => ['-y', '@modelcontextprotocol/server-filesystem', '/tmp'],
     *         'cwd'     => null,
     *         'env'     => ['NODE_NO_WARNINGS' => '1'],   // merged with current env
     *     ], ['timeout' => 30.0])
     *
     * @param array<int|string, mixed> $command
     * @param array<string, mixed>     $options client options (see __construct)
     */
    public static function stdio(array $command, array $options = []): self
    {
        if (isset($command['command']) && is_string($command['command'])) {
            $args = isset($command['args']) && is_array($command['args']) ? array_values($command['args']) : [];
            $argv = array_merge([$command['command']], $args);
            $cwd = isset($command['cwd']) && is_string($command['cwd']) ? $command['cwd'] : null;
            $env = isset($command['env']) && is_array($command['env']) ? $command['env'] : null;
        } else {
            $argv = array_values($command);
            $cwd = null;
            $env = null;
        }

        return new self(new StdioTransport($argv, $cwd, $env), $options);
    }

    /**
     * Build a client that talks MCP Streamable HTTP to a single endpoint.
     *
     * Options: endpoint headers (array<string,string>, e.g. Authorization:
     * Bearer ...), timeout (seconds), protocol_version, transport
     * (?Relay\Http\Transport to override the default CurlTransport), plus the
     * regular client options (client_name, client_version, include_icons).
     *
     * @param array<string, mixed> $options
     */
    public static function http(string $endpoint, array $options = []): self
    {
        $timeout = isset($options['timeout']) && is_numeric($options['timeout'])
            ? max(0.01, (float) $options['timeout'])
            : 30.0;
        $protocolVersion = isset($options['protocol_version']) && is_string($options['protocol_version'])
            && $options['protocol_version'] !== ''
            ? $options['protocol_version']
            : self::DEFAULT_PROTOCOL_VERSION;

        $transport = new HttpTransport($endpoint, [
            'headers' => isset($options['headers']) && is_array($options['headers']) ? $options['headers'] : [],
            'timeout' => $timeout,
            'protocol_version' => $protocolVersion,
            'transport' => $options['transport'] ?? null,
        ]);

        return new self($transport, $options);
    }

    /**
     * Perform the MCP handshake: `initialize`, then the `notifications/initialized`
     * notification. Idempotent — subsequent calls return the cached result.
     *
     * `serverInfo.icons` is stripped unless the client was built with
     * `include_icons => true`: icons are presentational data URIs that Relay
     * never renders and that can bloat the payload to hundreds of KB.
     *
     * @return array<string, mixed> the initialize result (capabilities, serverInfo, ...)
     */
    public function initialize(): array
    {
        if ($this->initialized) {
            return $this->initializeResult ?? [];
        }
        $this->assertOpen();

        $result = $this->sendRequest('initialize', [
            'protocolVersion' => $this->protocolVersion,
            // Encode as {} (JSON object), not [] (JSON array): capabilities
            // is an object in the MCP schema.
            'capabilities' => new \stdClass(),
            'clientInfo' => [
                'name' => $this->clientName,
                'version' => $this->clientVersion,
            ],
        ]);

        if (! $this->includeIcons) {
            $result = self::stripServerIcons($result);
        }

        $this->initializeResult = $result;
        $this->negotiatedVersion = isset($result['protocolVersion']) && is_string($result['protocolVersion'])
            ? $result['protocolVersion']
            : $this->protocolVersion;

        $this->notify('notifications/initialized');
        $this->initialized = true;

        return $result;
    }

    /**
     * Fetch the server's tool list (all pages).
     *
     * @return list<McpTool>
     */
    public function listTools(): array
    {
        $tools = [];
        $cursor = null;
        $seen = [];

        for ($page = 0; $page < 100; $page++) {
            $result = $this->request('tools/list', $cursor === null ? [] : ['cursor' => $cursor]);

            $entries = isset($result['tools']) && is_array($result['tools']) ? $result['tools'] : [];
            foreach ($entries as $entry) {
                if (is_array($entry)) {
                    $tools[] = McpTool::fromArray($entry);
                }
            }

            $next = isset($result['nextCursor']) && is_string($result['nextCursor']) && $result['nextCursor'] !== ''
                ? $result['nextCursor']
                : null;
            if ($next === null || isset($seen[$next])) {
                break;
            }
            $seen[$next] = true;
            $cursor = $next;
        }

        return $tools;
    }

    /**
     * Invoke one tool and return its flattened result. JSON-RPC / transport
     * failures throw McpException; a tool-level failure is reported through
     * McpToolResult::$isError instead (callers decide whether that is fatal).
     *
     * Options:
     *  - timeout (float): per-call timeout override in seconds
     *  - progress_token (string|int): MCP progressToken sent in _meta
     *  - on_progress (callable): fn(array $progressParams): void, invoked for
     *    matching notifications/progress frames while waiting for the result
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $options
     */
    public function callTool(string $name, array $arguments = [], array $options = []): McpToolResult
    {
        if (trim($name) === '') {
            throw new McpException('MCP tool name must not be empty.');
        }

        $params = [
            'name' => $name,
            'arguments' => $arguments === [] ? new \stdClass() : $arguments,
        ];

        $onProgress = isset($options['on_progress']) && is_callable($options['on_progress'])
            ? $options['on_progress']
            : null;
        $hasToken = isset($options['progress_token']) && (is_string($options['progress_token']) || is_int($options['progress_token']));
        $token = $hasToken
            ? $options['progress_token']
            : ($onProgress !== null ? 'relay-'.bin2hex(random_bytes(8)) : null);

        if ($token !== null) {
            $meta = ['progressToken' => $token];
            $params['_meta'] = $meta;
        }

        $timeout = isset($options['timeout']) && is_numeric($options['timeout'])
            ? max(0.01, (float) $options['timeout'])
            : null;

        $handler = null;
        $finished = false;
        if ($onProgress !== null) {
            $handler = static function (array $notification) use (&$finished, $token, $onProgress): void {
                if ($finished || ($notification['method'] ?? '') !== 'notifications/progress') {
                    return;
                }
                $progress = $notification['params'] ?? null;
                if (! is_array($progress)) {
                    return;
                }
                if (isset($progress['progressToken']) && (string) $progress['progressToken'] !== (string) $token) {
                    return;
                }
                $onProgress($progress);
            };
            $this->notificationHandlers[] = $handler;
        }

        try {
            // `arguments` must be a JSON object; an empty PHP array encodes as []
            // unless we hand json_encode an object.
            $result = $this->request('tools/call', $params, $timeout);
        } finally {
            $finished = true;
            if ($handler !== null) {
                $this->removeNotificationHandler($handler);
            }
        }

        return McpToolResult::fromArray($result);
    }

    /**
     * Fetch the server's resource list (all pages).
     *
     * @return list<McpResource>
     */
    public function listResources(): array
    {
        $resources = [];
        $cursor = null;
        $seen = [];

        for ($page = 0; $page < 100; $page++) {
            $result = $this->request('resources/list', $cursor === null ? [] : ['cursor' => $cursor]);
            $entries = isset($result['resources']) && is_array($result['resources']) ? $result['resources'] : [];
            foreach ($entries as $entry) {
                if (is_array($entry)) {
                    $resources[] = McpResource::fromArray($entry);
                }
            }
            $next = isset($result['nextCursor']) && is_string($result['nextCursor']) && $result['nextCursor'] !== ''
                ? $result['nextCursor']
                : null;
            if ($next === null || isset($seen[$next])) {
                break;
            }
            $seen[$next] = true;
            $cursor = $next;
        }

        return $resources;
    }

    /**
     * Read one resource by URI (`resources/read`). Returns every content
     * entry the server sent (text and/or base64 blob).
     *
     * @return list<McpResourceContent>
     */
    public function readResource(string $uri): array
    {
        if (trim($uri) === '') {
            throw new McpException('MCP resource uri must not be empty.');
        }
        $result = $this->request('resources/read', ['uri' => $uri]);
        $contents = isset($result['contents']) && is_array($result['contents']) ? $result['contents'] : [];

        $out = [];
        foreach ($contents as $entry) {
            if (is_array($entry)) {
                $out[] = McpResourceContent::fromArray($entry);
            }
        }

        return $out;
    }

    /**
     * Fetch the server's prompt templates (all pages).
     *
     * @return list<McpPrompt>
     */
    public function listPrompts(): array
    {
        $prompts = [];
        $cursor = null;
        $seen = [];

        for ($page = 0; $page < 100; $page++) {
            $result = $this->request('prompts/list', $cursor === null ? [] : ['cursor' => $cursor]);
            $entries = isset($result['prompts']) && is_array($result['prompts']) ? $result['prompts'] : [];
            foreach ($entries as $entry) {
                if (is_array($entry)) {
                    $prompts[] = McpPrompt::fromArray($entry);
                }
            }
            $next = isset($result['nextCursor']) && is_string($result['nextCursor']) && $result['nextCursor'] !== ''
                ? $result['nextCursor']
                : null;
            if ($next === null || isset($seen[$next])) {
                break;
            }
            $seen[$next] = true;
            $cursor = $next;
        }

        return $prompts;
    }

    /**
     * Render a prompt template (`prompts/get`).
     *
     * @param array<string, string> $arguments
     */
    public function getPrompt(string $name, array $arguments = []): McpPromptResult
    {
        if (trim($name) === '') {
            throw new McpException('MCP prompt name must not be empty.');
        }
        $params = ['name' => $name];
        if ($arguments !== []) {
            $params['arguments'] = $arguments;
        }

        return McpPromptResult::fromArray($this->request('prompts/get', $params));
    }

    /**
     * Server info reported by the initialize result, when available.
     *
     * @return array<string, mixed>|null
     */
    public function serverInfo(): ?array
    {
        $info = $this->initializeResult['serverInfo'] ?? null;

        return is_array($info) ? $info : null;
    }

    /**
     * Server capabilities reported by the initialize result, when available.
     *
     * @return array<string, mixed>|null
     */
    public function capabilities(): ?array
    {
        $caps = $this->initializeResult['capabilities'] ?? null;

        return is_array($caps) ? $caps : null;
    }

    /**
     * Protocol version agreed during the handshake (server's choice when it
     * differs from the requested one), or the requested version before init.
     */
    public function protocolVersion(): string
    {
        return $this->negotiatedVersion ?? $this->protocolVersion;
    }

    public function isInitialized(): bool
    {
        return $this->initialized;
    }

    /**
     * Close the underlying transport (for stdio: shut the server process down).
     * Idempotent; the client cannot be used afterwards.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->transport->close();
    }

    /**
     * Subscribe to server notifications (JSON-RPC messages without an id):
     * progress, logging, `notifications/tools/list_changed`, etc.
     *
     * Handlers receive the decoded notification array; exceptions thrown by a
     * handler are swallowed so observability never breaks the protocol loop.
     * Notifications are also buffered for drainNotifications().
     */
    public function onNotification(callable $handler): self
    {
        $this->notificationHandlers[] = $handler;

        return $this;
    }

    /**
     * Return buffered notifications captured so far (optionally filtered by
     * method) and remove them from the buffer.
     *
     * @return list<array<string, mixed>>
     */
    public function drainNotifications(?string $method = null): array
    {
        if ($method === null) {
            $all = $this->notifications;
            $this->notifications = [];

            return $all;
        }

        $matched = [];
        $rest = [];
        foreach ($this->notifications as $notification) {
            if (($notification['method'] ?? '') === $method) {
                $matched[] = $notification;
            } else {
                $rest[] = $notification;
            }
        }
        $this->notifications = $rest;

        return $matched;
    }

    /**
     * Register a handler for server-initiated requests (JSON-RPC messages
     * carrying both an id and a method): `roots/list`, `sampling/createMessage`,
     * `elicitation/create`, etc. The handler receives the decoded params array
     * and returns the JSON-RPC `result` value (arrays/scalars are encoded as-is;
     * null / empty array becomes `{}`). Throwing McpException replies with its
     * rpcCode()/rpcData(); any other Throwable replies with -32603.
     *
     * `ping` is answered with `{}` out of the box unless you override it.
     * Unregistered methods keep replying with -32601 until a handler is set.
     */
    public function onRequest(string $method, callable $handler): self
    {
        if (trim($method) === '') {
            throw new McpException('MCP request method must not be empty.');
        }
        $this->requestHandlers[$method] = $handler;

        return $this;
    }

    /**
     * Send `notifications/cancelled` for a request id (fire-and-forget). Used
     * automatically on timeouts when cancel_on_timeout is enabled; call it
     * directly when aborting a tool call early for another reason.
     *
     * @param int|string $requestId
     */
    public function cancel($requestId, string $reason = ''): void
    {
        if ($this->closed) {
            return;
        }
        $params = ['requestId' => $requestId];
        if ($reason !== '') {
            $params['reason'] = $reason;
        }
        $this->notify('notifications/cancelled', $params);
    }

    /**
     * Read pending messages from the transport without sending a request.
     * Useful for HTTP transports (drain notifications queued after a response)
     * or stdio servers that push notifications between calls.
     *
     * When $timeoutSeconds > 0 and the transport exposes poll($timeout)
     * (HttpTransport does — GET SSE background stream with Last-Event-ID
     * reconnection), blocking polls use it; otherwise receive($timeout) is used.
     * Server-initiated requests encountered here are dispatched to onRequest()
     * handlers automatically.
     *
     * @return list<array<string, mixed>> notifications captured during the poll
     */
    public function pollNotifications(float $timeoutSeconds = 0.0): array
    {
        if ($this->closed) {
            return [];
        }

        $deadline = microtime(true) + max(0.0, $timeoutSeconds);
        $found = [];
        $pollable = method_exists($this->transport, 'poll');

        while (true) {
            $remaining = $deadline - microtime(true);
            try {
                $message = $this->transport->receive(0.0);
                if ($message === null && $timeoutSeconds > 0) {
                    if ($remaining <= 0) {
                        break;
                    }
                    if ($pollable) {
                        $message = $this->transport->poll($remaining);
                    } else {
                        $message = $this->transport->receive(max(0.001, $remaining));
                    }
                }
            } catch (\Throwable $e) {
                break;
            }
            if ($message === null) {
                break;
            }

            if (! array_key_exists('id', $message) || $message['id'] === null) {
                $this->recordNotification($message);
                $found[] = $message;
            } elseif (isset($message['method']) && is_string($message['method'])) {
                $this->handleServerRequest($message);
            }

            if (microtime(true) >= $deadline) {
                break;
            }
        }

        return $found;
    }

    public function __destruct()
    {
        try {
            $this->close();
        } catch (\Throwable $e) {
            // Destructors must never throw.
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function request(string $method, array $params = [], ?float $timeout = null): array
    {
        $this->assertOpen();
        if (! $this->initialized && $method !== 'initialize') {
            $this->initialize();
        }

        return $this->sendRequest($method, $params, $timeout);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function sendRequest(string $method, array $params = [], ?float $timeout = null): array
    {
        $effectiveTimeout = $timeout !== null && $timeout > 0 ? $timeout : $this->timeout;

        $restoreTransportTimeout = null;
        if ($timeout !== null && method_exists($this->transport, 'setTimeout') && method_exists($this->transport, 'timeout')) {
            try {
                $current = $this->transport->timeout();
                if (is_numeric($current)) {
                    $restoreTransportTimeout = (float) $current;
                    $this->transport->setTimeout($effectiveTimeout);
                }
            } catch (\Throwable $e) {
                $restoreTransportTimeout = null;
            }
        }

        try {
            $id = ++$this->nextId;
            $payload = [
                'jsonrpc' => '2.0',
                'id' => $id,
                'method' => $method,
            ];
            if ($params !== []) {
                $payload['params'] = $params;
            }

            $this->transport->send($payload);

            $deadline = microtime(true) + $effectiveTimeout;
            while (true) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    throw $this->timeoutException($method, $id, $effectiveTimeout);
                }

                $message = $this->transport->receive($remaining);
                if ($message === null) {
                    throw $this->timeoutException($method, $id, $effectiveTimeout);
                }

                // Notifications (no id) are not responses to us: record them,
                // notify subscribers and keep waiting for our own response.
                if (! array_key_exists('id', $message) || $message['id'] === null) {
                    $this->recordNotification($message);
                    continue;
                }

                // A server-initiated request (ping, roots/list, sampling, ...)
                // has both id and method: dispatch to onRequest() handlers (or
                // answer -32601 when unsupported), then keep waiting.
                if (isset($message['method']) && is_string($message['method'])) {
                    $this->handleServerRequest($message);
                    continue;
                }

                if ((string) $message['id'] !== (string) $id) {
                    continue;
                }

                if (isset($message['error']) && is_array($message['error'])) {
                    $error = $message['error'];
                    $code = isset($error['code']) && is_numeric($error['code']) ? (int) $error['code'] : null;
                    $text = isset($error['message']) && is_string($error['message']) ? $error['message'] : 'unknown error';
                    $data = $error['data'] ?? null;

                    throw new McpException(
                        sprintf(
                            'MCP request "%s" failed%s: %s',
                            $method,
                            $code === null ? '' : ' ('.$code.')',
                            $text
                        ),
                        $code,
                        $data
                    );
                }

                $result = $message['result'] ?? null;

                return is_array($result) ? $result : [];
            }
        } finally {
            if ($restoreTransportTimeout !== null) {
                try {
                    $this->transport->setTimeout($restoreTransportTimeout);
                } catch (\Throwable $e) {
                    // ignore restore failures
                }
            }
        }
    }

    /**
     * Reply to a server-initiated JSON-RPC request using onRequest() handlers.
     *
     * @param array<string, mixed> $message
     */
    private function handleServerRequest(array $message): void
    {
        $method = isset($message['method']) && is_string($message['method']) ? $message['method'] : '';
        $params = isset($message['params']) && is_array($message['params']) ? $message['params'] : [];
        $reply = ['jsonrpc' => '2.0', 'id' => $message['id']];

        try {
            if ($method === 'ping' && ! isset($this->requestHandlers['ping'])) {
                $reply['result'] = new \stdClass();
            } elseif (isset($this->requestHandlers[$method])) {
                $result = ($this->requestHandlers[$method])($params);
                if ($result === null || $result === []) {
                    $result = new \stdClass();
                }
                $reply['result'] = $result;
            } else {
                $reply['error'] = [
                    'code' => -32601,
                    'message' => 'Method not supported by '.$this->clientName.': '.$method,
                ];
            }
        } catch (McpException $e) {
            $reply['error'] = [
                'code' => $e->rpcCode() ?? -32603,
                'message' => $e->getMessage(),
            ];
            $data = $e->rpcData();
            if ($data !== null) {
                $reply['error']['data'] = $data;
            }
        } catch (\Throwable $e) {
            $reply['error'] = [
                'code' => -32603,
                'message' => sprintf('Internal error handling "%s": %s', $method, $e->getMessage()),
            ];
        }

        $this->transport->send($reply);
    }

    private function timeoutException(string $method, int $id, float $timeout): McpException
    {
        if ($this->cancelOnTimeout) {
            try {
                $this->notify('notifications/cancelled', [
                    'requestId' => $id,
                    'reason' => sprintf('Request "%s" timed out after %.1fs.', $method, $timeout),
                ]);
            } catch (\Throwable $e) {
                // Best effort: cancellation must never mask the timeout itself.
            }
        }

        return new McpException(sprintf('MCP request "%s" timed out after %.1fs.', $method, $timeout));
    }

    /**
     * @param array<string, mixed> $params
     */
    private function notify(string $method, array $params = []): void
    {
        $payload = [
            'jsonrpc' => '2.0',
            'method' => $method,
        ];
        if ($params !== []) {
            $payload['params'] = $params;
        }
        $this->transport->send($payload);
    }

    /**
     * Drop the optional serverInfo.icons array from an initialize result.
     * Icons are presentational (base64 SVG/PNG data URIs); Relay never renders
     * them, and real servers such as server-everything ship two large ones.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function stripServerIcons(array $result): array
    {
        if (isset($result['serverInfo']) && is_array($result['serverInfo'])) {
            unset($result['serverInfo']['icons']);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $notification
     */
    private function recordNotification(array $notification): void
    {
        $this->notifications[] = $notification;
        if (count($this->notifications) > 1000) {
            array_shift($this->notifications);
        }
        foreach ($this->notificationHandlers as $handler) {
            try {
                $handler($notification);
            } catch (\Throwable $e) {
                // A broken listener must not break the protocol loop.
            }
        }
    }

    private function removeNotificationHandler(callable $handler): void
    {
        foreach ($this->notificationHandlers as $index => $existing) {
            if ($existing === $handler) {
                unset($this->notificationHandlers[$index]);
            }
        }
        $this->notificationHandlers = array_values($this->notificationHandlers);
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new McpException('MCP client is closed.');
        }
    }
}
