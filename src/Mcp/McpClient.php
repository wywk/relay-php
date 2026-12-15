<?php

declare(strict_types=1);

namespace Relay\Mcp;

/**
 * Synchronous MCP (Model Context Protocol) client over JSON-RPC 2.0.
 *
 * Phase 1 scope — deliberately small and dependency-free:
 *  - one transport: stdio (local server process); pass any McpTransport to the
 *    constructor for tests or custom transports
 *  - the handshake: `initialize` -> `notifications/initialized`
 *  - tool discovery and execution: `tools/list` (cursor pagination included)
 *    and `tools/call`
 *  - no resources / prompts / sampling / elicitation; server-initiated requests
 *    are answered with JSON-RPC error -32601 (method not supported)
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

    /**
     * @param array<string, mixed> $options client_name, client_version,
     *        protocol_version, timeout (seconds, default 30),
     *        include_icons (default false: drop the presentational
     *        serverInfo.icons array, which can be hundreds of KB of base64
     *        SVG/PNG data URIs on servers like server-everything; pass true
     *        to keep the initialize result verbatim)
     */
    public function __construct(McpTransport $transport, array $options = [])
    {
        $this->transport = $transport;
        $this->includeIcons = (bool) ($options['include_icons'] ?? false);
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
     * @param array<string, mixed> $arguments
     */
    public function callTool(string $name, array $arguments = []): McpToolResult
    {
        if (trim($name) === '') {
            throw new McpException('MCP tool name must not be empty.');
        }

        // `arguments` must be a JSON object; an empty PHP array encodes as []
        // unless we hand json_encode an object.
        $result = $this->request('tools/call', [
            'name' => $name,
            'arguments' => $arguments === [] ? new \stdClass() : $arguments,
        ]);

        return McpToolResult::fromArray($result);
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
    private function request(string $method, array $params = []): array
    {
        $this->assertOpen();
        if (! $this->initialized && $method !== 'initialize') {
            $this->initialize();
        }

        return $this->sendRequest($method, $params);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function sendRequest(string $method, array $params = []): array
    {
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

        $deadline = microtime(true) + $this->timeout;
        while (true) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new McpException(sprintf('MCP request "%s" timed out after %.1fs.', $method, $this->timeout));
            }

            $message = $this->transport->receive($remaining);
            if ($message === null) {
                throw new McpException(sprintf('MCP request "%s" timed out after %.1fs.', $method, $this->timeout));
            }

            // Notifications (no id) are not responses to us; skip them.
            if (! array_key_exists('id', $message) || $message['id'] === null) {
                continue;
            }

            // A server-initiated request (sampling, roots, ...) has both id and
            // method. Phase 1 implements none of them; answer so the server
            // does not wait forever, then keep waiting for our own response.
            if (isset($message['method']) && is_string($message['method'])) {
                $this->transport->send([
                    'jsonrpc' => '2.0',
                    'id' => $message['id'],
                    'error' => [
                        'code' => -32601,
                        'message' => 'Method not supported by '.$this->clientName.': '.$message['method'],
                    ],
                ]);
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

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new McpException('MCP client is closed.');
        }
    }
}
