<?php

declare(strict_types=1);

namespace Relay\Mcp;

use Relay\Agent\ToolRegistry;
use Relay\Async\PromiseInterface;
use Relay\DTO\Tool;

/**
 * Minimal MCP (Model Context Protocol) server over JSON-RPC 2.0 (v2.15.0).
 *
 * Exposes Relay tools, resources and prompts to external MCP clients such as
 * Claude Desktop, Cursor or another Relay\Mcp\McpClient. Transport-agnostic:
 * handle() takes one decoded JSON-RPC message and returns the response array
 * (or null for notifications); serve() drives a loop over any
 * McpServerTransport (StdioServerTransport ships in the box); McpServerHttp
 * wraps the same protocol for Streamable HTTP POST endpoints.
 *
 * Supported methods:
 *  - initialize / notifications/initialized (capabilities derived from what is
 *    registered: tools, resources, prompts; protocol version negotiated against
 *    2025-06-18 / 2025-03-26 / 2024-11-05)
 *  - ping -> {}
 *  - tools/list, tools/call
 *  - resources/list, resources/read
 *  - prompts/list, prompts/get
 *
 * Tool handlers receive the decoded arguments array and may return a string,
 * scalar, array/object (JSON-encoded as text), McpToolResult, or an MCP result
 * array with a `content` key. Thrown exceptions become an `isError: true`
 * result by default (so the calling model sees the failure as tool feedback);
 * pass `tool_errors_as_results => false` to surface them as JSON-RPC -32603.
 * Unknown methods answer -32601, malformed requests -32600, bad params -32602.
 *
 * Typical stdio server entry point:
 *
 *     $server = new McpServer(['name' => 'my-app', 'version' => '1.0.0']);
 *     $server->tool('echo', 'Echo text', [
 *         'type' => 'object',
 *         'properties' => ['text' => ['type' => 'string']],
 *         'required' => ['text'],
 *     ], static function (array $args): string {
 *         return (string) $args['text'];
 *     });
 *     $server->serve(new StdioServerTransport());
 *
 * To publish an existing Relay ToolRegistry instead:
 *
 *     $server->addToolsFrom($registry, ['prefix' => 'app_']);
 *
 * The server is deliberately stateless (no session id, no server-initiated
 * requests or notifications), which keeps McpServerHttp safe behind
 * PHP-FPM-style per-request processes.
 */
final class McpServer
{
    public const PROTOCOL_VERSION = '2025-06-18';

    public const PARSE_ERROR = -32700;

    public const INVALID_REQUEST = -32600;

    public const METHOD_NOT_FOUND = -32601;

    public const INVALID_PARAMS = -32602;

    public const INTERNAL_ERROR = -32603;

    private const SUPPORTED_PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    private string $name;

    private string $version;

    private ?string $instructions;

    private string $protocolVersion;

    private bool $toolErrorsAsResults;

    /** @var array<string, array{tool: Tool, handler: callable}> */
    private array $tools = [];

    /** @var array<string, array{uri: string, name: string, description: ?string, mimeType: ?string, loader: callable}> */
    private array $resources = [];

    /** @var array<string, array{name: string, description: ?string, arguments: list<array{name: string, description: ?string, required: bool}>, renderer: callable}> */
    private array $prompts = [];

    /**
     * @param array<string, mixed> $options name (default relay-mcp-server),
     *        version (default 1.0.0), instructions (string), protocol_version
     *        (default 2025-06-18), tool_errors_as_results (bool, default true)
     */
    public function __construct(array $options = [])
    {
        $this->name = isset($options['name']) && is_string($options['name']) && $options['name'] !== ''
            ? $options['name']
            : 'relay-mcp-server';
        $this->version = isset($options['version']) && is_string($options['version']) && $options['version'] !== ''
            ? $options['version']
            : '1.0.0';
        $this->instructions = isset($options['instructions']) && is_string($options['instructions']) && $options['instructions'] !== ''
            ? $options['instructions']
            : null;
        $this->protocolVersion = isset($options['protocol_version']) && is_string($options['protocol_version']) && $options['protocol_version'] !== ''
            ? $options['protocol_version']
            : self::PROTOCOL_VERSION;
        $this->toolErrorsAsResults = ! array_key_exists('tool_errors_as_results', $options)
            || (bool) $options['tool_errors_as_results'];
    }

    /**
     * Register an existing Relay Tool definition with its handler.
     */
    public function addTool(Tool $tool, callable $handler): self
    {
        if (trim($tool->name) === '') {
            throw new McpException('MCP server tool name must not be empty.');
        }
        $this->tools[$tool->name] = ['tool' => $tool, 'handler' => $handler];

        return $this;
    }

    /**
     * Register a tool from a name, description and JSON Schema.
     *
     * @param array<string, mixed> $inputSchema JSON Schema for the arguments object
     */
    public function tool(string $name, string $description, array $inputSchema, callable $handler): self
    {
        if ($inputSchema === []) {
            $inputSchema = ['type' => 'object', 'properties' => []];
        }

        return $this->addTool(new Tool($name, $description, $inputSchema), $handler);
    }

    /**
     * Publish every tool of a Relay ToolRegistry (definitions + handlers).
     *
     * Options: prefix (string prepended to exposed names), only (list of
     * original names), exclude (list of original names). Promise-returning
     * handlers are waited on so async registries work in the synchronous loop.
     *
     * @param array<string, mixed> $options
     * @return int number of tools registered
     */
    public function addToolsFrom(ToolRegistry $registry, array $options = []): int
    {
        $prefix = isset($options['prefix']) && is_string($options['prefix']) ? $options['prefix'] : '';
        $only = self::nameSet($options['only'] ?? null);
        $exclude = self::nameSet($options['exclude'] ?? null);
        $handlers = $registry->handlers();
        $count = 0;

        foreach ($registry->definitions() as $tool) {
            if (! isset($handlers[$tool->name])) {
                continue;
            }
            if ($only !== [] && ! isset($only[$tool->name])) {
                continue;
            }
            if (isset($exclude[$tool->name])) {
                continue;
            }
            $exposed = $prefix === '' ? $tool->name : $prefix.$tool->name;
            $handler = $handlers[$tool->name];
            $this->addTool(
                new Tool($exposed, $tool->description, $tool->parameters),
                static function (array $arguments) use ($handler) {
                    $value = $handler($arguments);
                    if ($value instanceof PromiseInterface || (is_object($value) && method_exists($value, 'wait'))) {
                        $value = $value->wait();
                    }

                    return $value;
                }
            );
            $count++;
        }

        return $count;
    }

    /**
     * Register a static resource. The loader receives the requested URI and
     * returns a string, an McpResourceContent, or a content array / list of
     * them (`uri`, `mimeType`, `text` or `blob`).
     */
    public function addResource(
        string $uri,
        string $name,
        callable $loader,
        ?string $mimeType = null,
        ?string $description = null
    ): self {
        if (trim($uri) === '') {
            throw new McpException('MCP server resource uri must not be empty.');
        }
        $this->resources[$uri] = [
            'uri' => $uri,
            'name' => $name !== '' ? $name : $uri,
            'description' => $description,
            'mimeType' => $mimeType,
            'loader' => $loader,
        ];

        return $this;
    }

    /**
     * Register a prompt template. The renderer receives the arguments array
     * and returns a string (single user message), a list of messages, an
     * McpPromptResult, or an array with `messages` (and optional description).
     *
     * @param list<array{name: string, description?: string, required?: bool}> $arguments
     */
    public function addPrompt(string $name, string $description, callable $renderer, array $arguments = []): self
    {
        if (trim($name) === '') {
            throw new McpException('MCP server prompt name must not be empty.');
        }
        $normalized = [];
        foreach ($arguments as $argument) {
            if (! is_array($argument) || ! isset($argument['name']) || ! is_string($argument['name']) || $argument['name'] === '') {
                continue;
            }
            $normalized[] = [
                'name' => $argument['name'],
                'description' => isset($argument['description']) && is_string($argument['description'])
                    ? $argument['description']
                    : null,
                'required' => (bool) ($argument['required'] ?? false),
            ];
        }
        $this->prompts[$name] = [
            'name' => $name,
            'description' => $description !== '' ? $description : null,
            'arguments' => $normalized,
            'renderer' => $renderer,
        ];

        return $this;
    }

    /**
     * Handle one decoded JSON-RPC message.
     *
     * Returns the JSON-RPC response array for requests, or null for
     * notifications (messages without an id, including malformed frames with
     * no id).
     *
     * @param array<string, mixed> $message
     * @return array<string, mixed>|null
     */
    public function handle(array $message): ?array
    {
        $hasId = array_key_exists('id', $message) && $message['id'] !== null;
        $id = $hasId ? $message['id'] : null;

        $validVersion = isset($message['jsonrpc']) && $message['jsonrpc'] === '2.0';
        $hasMethod = isset($message['method']) && is_string($message['method']) && $message['method'] !== '';
        if (! $validVersion || ! $hasMethod) {
            return $this->errorResponse($id, self::INVALID_REQUEST, 'Invalid Request');
        }

        if (! $hasId) {
            // Client notifications (notifications/initialized, cancelled, ...)
            // never produce a response.
            return null;
        }

        $method = $message['method'];
        $params = isset($message['params']) && is_array($message['params']) ? $message['params'] : [];

        try {
            $result = $this->dispatch($method, $params);

            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        } catch (McpException $e) {
            return $this->errorResponse($id, $e->rpcCode() ?? self::INTERNAL_ERROR, $e->getMessage(), $e->rpcData());
        } catch (\Throwable $e) {
            return $this->errorResponse($id, self::INTERNAL_ERROR, $e->getMessage());
        }
    }

    /**
     * Handle a JSON-RPC batch (list of messages), returning the list of
     * responses (notifications are omitted). An empty batch answers with a
     * single Invalid Request error.
     *
     * @param list<mixed> $messages
     * @return list<array<string, mixed>>
     */
    public function handleBatch(array $messages): array
    {
        if ($messages === []) {
            return [$this->errorResponse(null, self::INVALID_REQUEST, 'Invalid Request')];
        }
        $responses = [];
        foreach ($messages as $message) {
            if (! is_array($message)) {
                $responses[] = $this->errorResponse(null, self::INVALID_REQUEST, 'Invalid Request');
                continue;
            }
            $response = $this->handle($message);
            if ($response !== null) {
                $responses[] = $response;
            }
        }

        return $responses;
    }

    /**
     * True when a decoded payload is a non-empty JSON-RPC batch (a list whose
     * first element is an object/array).
     *
     * @param array<int|string, mixed> $decoded
     */
    public static function isBatchMessage(array $decoded): bool
    {
        if ($decoded === [] || ! array_key_exists(0, $decoded)) {
            return false;
        }
        if (array_keys($decoded) !== range(0, count($decoded) - 1)) {
            return false;
        }

        return is_array($decoded[0]);
    }

    /**
     * Blocking serve loop over a server transport.
     *
     * Reads messages until the transport reaches EOF (e.g. client closed
     * stdin), dispatches each one, and writes responses back. Decode errors
     * become a -32700 Parse error response and invoke $onError when given.
     */
    public function serve(McpServerTransport $transport, ?callable $onError = null): void
    {
        while (true) {
            try {
                $message = $transport->receive(0.5);
            } catch (\Throwable $e) {
                if ($onError !== null) {
                    try {
                        $onError($e);
                    } catch (\Throwable $ignored) {
                    }
                }
                try {
                    $transport->send($this->errorResponse(null, self::PARSE_ERROR, 'Parse error: '.$e->getMessage()));
                } catch (\Throwable $ignored) {
                    break;
                }
                if ($transport->eof()) {
                    break;
                }
                continue;
            }

            if ($message === null) {
                if ($transport->eof()) {
                    break;
                }
                continue;
            }

            try {
                if (self::isBatchMessage($message)) {
                    $responses = $this->handleBatch(array_values($message));
                    if ($responses !== []) {
                        $transport->send($responses);
                    }
                } else {
                    $response = $this->handle($message);
                    if ($response !== null) {
                        $transport->send($response);
                    }
                }
            } catch (\Throwable $e) {
                if ($onError !== null) {
                    try {
                        $onError($e);
                    } catch (\Throwable $ignored) {
                    }
                }
                if ($transport->eof()) {
                    break;
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function serverInfo(): array
    {
        return ['name' => $this->name, 'version' => $this->version];
    }

    /**
     * @return array<string, string> exposed tool name => description
     */
    public function toolNames(): array
    {
        $names = [];
        foreach ($this->tools as $name => $entry) {
            $names[$name] = $entry['tool']->description;
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $params
     * @return mixed
     */
    private function dispatch(string $method, array $params)
    {
        switch ($method) {
            case 'initialize':
                return $this->initialize($params);
            case 'ping':
                return new \stdClass();
            case 'tools/list':
                return $this->listTools();
            case 'tools/call':
                return $this->callTool($params);
            case 'resources/list':
                return $this->listResources();
            case 'resources/read':
                return $this->readResource($params);
            case 'prompts/list':
                return $this->listPrompts();
            case 'prompts/get':
                return $this->getPrompt($params);
            default:
                if (strpos($method, 'notifications/') === 0) {
                    return new \stdClass();
                }
                throw new McpException('Method not found: '.$method, self::METHOD_NOT_FOUND);
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $supported = self::SUPPORTED_PROTOCOL_VERSIONS;
        if (! in_array($this->protocolVersion, $supported, true)) {
            $supported[] = $this->protocolVersion;
        }
        $requested = isset($params['protocolVersion']) && is_string($params['protocolVersion'])
            ? $params['protocolVersion']
            : '';
        $version = in_array($requested, $supported, true) ? $requested : $this->protocolVersion;

        $capabilities = [];
        if ($this->tools !== []) {
            $capabilities['tools'] = ['listChanged' => false];
        }
        if ($this->resources !== []) {
            $capabilities['resources'] = ['subscribe' => false, 'listChanged' => false];
        }
        if ($this->prompts !== []) {
            $capabilities['prompts'] = ['listChanged' => false];
        }

        $result = [
            'protocolVersion' => $version,
            'capabilities' => $capabilities === [] ? new \stdClass() : $capabilities,
            'serverInfo' => $this->serverInfo(),
        ];
        if ($this->instructions !== null) {
            $result['instructions'] = $this->instructions;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function listTools(): array
    {
        $tools = [];
        foreach ($this->tools as $entry) {
            $tool = $entry['tool'];
            $tools[] = [
                'name' => $tool->name,
                'description' => $tool->description,
                'inputSchema' => $tool->parameters,
            ];
        }

        return ['tools' => $tools];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function callTool(array $params): array
    {
        $name = isset($params['name']) && is_string($params['name']) ? $params['name'] : '';
        if ($name === '') {
            throw new McpException('tools/call requires a non-empty "name".', self::INVALID_PARAMS);
        }
        if (! isset($this->tools[$name])) {
            throw new McpException('Unknown tool: '.$name, self::INVALID_PARAMS);
        }
        $arguments = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];
        $handler = $this->tools[$name]['handler'];

        try {
            $value = $handler($arguments);
            if ($value instanceof PromiseInterface || (is_object($value) && method_exists($value, 'wait'))) {
                $value = $value->wait();
            }
        } catch (\Throwable $e) {
            if ($this->toolErrorsAsResults) {
                return [
                    'content' => [['type' => 'text', 'text' => 'Error: '.$e->getMessage()]],
                    'isError' => true,
                ];
            }
            if ($e instanceof McpException && $e->rpcCode() !== null) {
                throw $e;
            }
            throw new McpException('Tool "'.$name.'" failed: '.$e->getMessage(), self::INTERNAL_ERROR, null, $e);
        }

        return $this->normalizeToolResult($value);
    }

    /**
     * @param mixed $value
     * @return array<string, mixed>
     */
    private function normalizeToolResult($value): array
    {
        if ($value instanceof McpToolResult) {
            return $value->toArray();
        }
        if (is_string($value)) {
            return ['content' => [['type' => 'text', 'text' => $value]]];
        }
        if (is_array($value) && array_key_exists('content', $value) && is_array($value['content'])) {
            $result = ['content' => array_values($value['content'])];
            if (! empty($value['isError'])) {
                $result['isError'] = true;
            }
            if (array_key_exists('structuredContent', $value) && $value['structuredContent'] !== null) {
                $result['structuredContent'] = $value['structuredContent'];
            }

            return $result;
        }
        if ($value === null) {
            return ['content' => [['type' => 'text', 'text' => '']]];
        }
        if (is_bool($value)) {
            return ['content' => [['type' => 'text', 'text' => $value ? 'true' : 'false']]];
        }
        if (is_int($value) || is_float($value)) {
            return ['content' => [['type' => 'text', 'text' => (string) $value]]];
        }
        if (is_object($value) && method_exists($value, '__toString')) {
            return ['content' => [['type' => 'text', 'text' => (string) $value]]];
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new McpException('Tool result could not be JSON-encoded: '.json_last_error_msg(), self::INTERNAL_ERROR);
        }

        return ['content' => [['type' => 'text', 'text' => $encoded]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function listResources(): array
    {
        $resources = [];
        foreach ($this->resources as $resource) {
            $entry = ['uri' => $resource['uri'], 'name' => $resource['name']];
            if ($resource['description'] !== null && $resource['description'] !== '') {
                $entry['description'] = $resource['description'];
            }
            if ($resource['mimeType'] !== null && $resource['mimeType'] !== '') {
                $entry['mimeType'] = $resource['mimeType'];
            }
            $resources[] = $entry;
        }

        return ['resources' => $resources];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function readResource(array $params): array
    {
        $uri = isset($params['uri']) && is_string($params['uri']) ? $params['uri'] : '';
        if ($uri === '') {
            throw new McpException('resources/read requires a non-empty "uri".', self::INVALID_PARAMS);
        }
        if (! isset($this->resources[$uri])) {
            throw new McpException('Unknown resource: '.$uri, self::INVALID_PARAMS);
        }
        $resource = $this->resources[$uri];
        try {
            $value = ($resource['loader'])($uri);
        } catch (\Throwable $e) {
            throw new McpException('Resource "'.$uri.'" failed: '.$e->getMessage(), self::INTERNAL_ERROR, null, $e);
        }

        return ['contents' => $this->normalizeResourceContents($value, $uri, $resource['mimeType'])];
    }

    /**
     * @param mixed $value
     * @return list<array<string, mixed>>
     */
    private function normalizeResourceContents($value, string $uri, ?string $defaultMime): array
    {
        if ($value instanceof McpResourceContent) {
            return [$this->resourceContentEntry($value, $uri, $defaultMime)];
        }
        if (is_string($value)) {
            $entry = ['uri' => $uri];
            if ($defaultMime !== null && $defaultMime !== '') {
                $entry['mimeType'] = $defaultMime;
            }
            $entry['text'] = $value;

            return [$entry];
        }
        if (! is_array($value)) {
            throw new McpException('Resource "'.$uri.'" loader returned an unsupported value.', self::INTERNAL_ERROR);
        }
        if (self::isListArray($value)) {
            $out = [];
            foreach ($value as $item) {
                if ($item instanceof McpResourceContent) {
                    $out[] = $this->resourceContentEntry($item, $uri, $defaultMime);
                } elseif (is_string($item)) {
                    $out[] = $this->textEntry($uri, $defaultMime, $item);
                } elseif (is_array($item)) {
                    $out[] = $this->resourceEntryToArray($item, $uri, $defaultMime);
                } else {
                    throw new McpException('Resource "'.$uri.'" loader returned an unsupported entry.', self::INTERNAL_ERROR);
                }
            }
            if ($out === []) {
                throw new McpException('Resource "'.$uri.'" loader returned an empty list.', self::INTERNAL_ERROR);
            }

            return $out;
        }

        return [$this->resourceEntryToArray($value, $uri, $defaultMime)];
    }

    /**
     * @return array<string, string>
     */
    private function resourceContentEntry(McpResourceContent $content, string $uri, ?string $defaultMime): array
    {
        $entryUri = $content->uri !== '' ? $content->uri : $uri;
        $mime = $content->mimeType !== null && $content->mimeType !== '' ? $content->mimeType : $defaultMime;
        $entry = ['uri' => $entryUri];
        if ($mime !== null && $mime !== '') {
            $entry['mimeType'] = $mime;
        }
        if ($content->text !== null) {
            $entry['text'] = $content->text;
        } elseif ($content->blob !== null) {
            $entry['blob'] = $content->blob;
        } else {
            $entry['text'] = '';
        }

        return $entry;
    }

    /**
     * @return array<string, string>
     */
    private function textEntry(string $uri, ?string $mime, string $text): array
    {
        $entry = ['uri' => $uri];
        if ($mime !== null && $mime !== '') {
            $entry['mimeType'] = $mime;
        }
        $entry['text'] = $text;

        return $entry;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, string>
     */
    private function resourceEntryToArray(array $data, string $uri, ?string $defaultMime): array
    {
        $entryUri = isset($data['uri']) && is_string($data['uri']) && $data['uri'] !== '' ? $data['uri'] : $uri;
        $mime = isset($data['mimeType']) && is_string($data['mimeType']) && $data['mimeType'] !== ''
            ? $data['mimeType']
            : $defaultMime;
        $entry = ['uri' => $entryUri];
        if ($mime !== null && $mime !== '') {
            $entry['mimeType'] = $mime;
        }
        if (isset($data['text']) && is_string($data['text'])) {
            $entry['text'] = $data['text'];
        } elseif (isset($data['blob']) && is_string($data['blob'])) {
            $entry['blob'] = $data['blob'];
        } else {
            throw new McpException('Resource "'.$entryUri.'" must provide a "text" or "blob" string.', self::INTERNAL_ERROR);
        }

        return $entry;
    }

    /**
     * @return array<string, mixed>
     */
    private function listPrompts(): array
    {
        $prompts = [];
        foreach ($this->prompts as $prompt) {
            $entry = ['name' => $prompt['name']];
            if ($prompt['description'] !== null && $prompt['description'] !== '') {
                $entry['description'] = $prompt['description'];
            }
            $entry['arguments'] = array_map(static function (array $argument): array {
                $out = ['name' => $argument['name']];
                if ($argument['description'] !== null && $argument['description'] !== '') {
                    $out['description'] = $argument['description'];
                }
                $out['required'] = $argument['required'];

                return $out;
            }, $prompt['arguments']);
            $prompts[] = $entry;
        }

        return ['prompts' => $prompts];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function getPrompt(array $params): array
    {
        $name = isset($params['name']) && is_string($params['name']) ? $params['name'] : '';
        if ($name === '') {
            throw new McpException('prompts/get requires a non-empty "name".', self::INVALID_PARAMS);
        }
        if (! isset($this->prompts[$name])) {
            throw new McpException('Unknown prompt: '.$name, self::INVALID_PARAMS);
        }
        $arguments = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];
        $prompt = $this->prompts[$name];
        try {
            $value = ($prompt['renderer'])($arguments);
        } catch (\Throwable $e) {
            throw new McpException('Prompt "'.$name.'" failed: '.$e->getMessage(), self::INTERNAL_ERROR, null, $e);
        }

        return $this->normalizePromptResult($value, $prompt['description']);
    }

    /**
     * @param mixed $value
     * @return array<string, mixed>
     */
    private function normalizePromptResult($value, ?string $defaultDescription): array
    {
        if ($value instanceof McpPromptResult) {
            $messages = [];
            foreach ($value->messages as $message) {
                if ($message instanceof McpPromptMessage) {
                    $messages[] = $this->promptMessageToArray($message);
                }
            }
            $result = ['messages' => $messages];
            $description = $value->description !== null && $value->description !== ''
                ? $value->description
                : $defaultDescription;
            if ($description !== null && $description !== '') {
                $result['description'] = $description;
            }

            return $result;
        }

        if (is_string($value)) {
            $result = ['messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => $value]]]];
            if ($defaultDescription !== null && $defaultDescription !== '') {
                $result['description'] = $defaultDescription;
            }

            return $result;
        }

        if (is_array($value)) {
            if (isset($value['messages']) && is_array($value['messages'])) {
                $messages = [];
                foreach ($value['messages'] as $item) {
                    $message = $this->promptMessageFromMixed($item);
                    if ($message !== null) {
                        $messages[] = $message;
                    }
                }
                $result = ['messages' => $messages];
                $description = isset($value['description']) && is_string($value['description']) && $value['description'] !== ''
                    ? $value['description']
                    : $defaultDescription;
                if ($description !== null && $description !== '') {
                    $result['description'] = $description;
                }

                return $result;
            }
            if (self::isListArray($value)) {
                $messages = [];
                foreach ($value as $item) {
                    $message = $this->promptMessageFromMixed($item);
                    if ($message !== null) {
                        $messages[] = $message;
                    }
                }
                if ($messages !== [] || $value === []) {
                    $result = ['messages' => $messages];
                    if ($defaultDescription !== null && $defaultDescription !== '') {
                        $result['description'] = $defaultDescription;
                    }

                    return $result;
                }
            }
            $message = $this->promptMessageFromMixed($value);
            if ($message !== null) {
                $result = ['messages' => [$message]];
                if ($defaultDescription !== null && $defaultDescription !== '') {
                    $result['description'] = $defaultDescription;
                }

                return $result;
            }
        }

        throw new McpException('Prompt renderer returned an unsupported value.', self::INTERNAL_ERROR);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function promptMessageFromMixed($message): ?array
    {
        if ($message instanceof McpPromptMessage) {
            return $this->promptMessageToArray($message);
        }
        if (! is_array($message)) {
            return null;
        }
        $role = isset($message['role']) && is_string($message['role']) && $message['role'] !== ''
            ? $message['role']
            : 'user';

        if (array_key_exists('content', $message)) {
            $content = $message['content'];
            if (is_string($content)) {
                return ['role' => $role, 'content' => ['type' => 'text', 'text' => $content]];
            }
            if (is_array($content)) {
                if (isset($content['type'])) {
                    return ['role' => $role, 'content' => $content];
                }
                if (self::isListArray($content)) {
                    $blocks = [];
                    foreach ($content as $block) {
                        if (is_array($block)) {
                            $blocks[] = $block;
                        }
                    }
                    if (count($blocks) === 1) {
                        return ['role' => $role, 'content' => $blocks[0]];
                    }

                    return ['role' => $role, 'content' => $blocks];
                }
            }
        }
        if (isset($message['text']) && is_string($message['text'])) {
            return ['role' => $role, 'content' => ['type' => 'text', 'text' => $message['text']]];
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function promptMessageToArray(McpPromptMessage $message): array
    {
        $blocks = array_values($message->content);
        if ($blocks === []) {
            return ['role' => $message->role, 'content' => ['type' => 'text', 'text' => '']];
        }
        if (count($blocks) === 1) {
            return ['role' => $message->role, 'content' => $blocks[0]];
        }

        return ['role' => $message->role, 'content' => $blocks];
    }

    /**
     * @param mixed $data
     */
    private function errorResponse($id, int $code, string $message, $data = null): array
    {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $error['data'] = $data;
        }

        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error];
    }

    /**
     * @param mixed $value
     * @return array<string, bool>
     */
    private static function nameSet($value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $set = [];
        foreach ($value as $name) {
            if (is_string($name) && $name !== '') {
                $set[$name] = true;
            }
        }

        return $set;
    }

    /**
     * @param array<int|string, mixed> $value
     */
    private static function isListArray(array $value): bool
    {
        if ($value === []) {
            return true;
        }

        return array_keys($value) === range(0, count($value) - 1);
    }
}
