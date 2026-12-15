<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Agent\AgentRunner;
use Relay\Agent\ToolRegistry;
use Relay\Async\Promise;
use Relay\Contracts\AsyncProvider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\StreamDelta;
use Relay\DTO\ToolCall;
use Relay\Exceptions\RelayException;
use Relay\Mcp\McpClient;
use Relay\Mcp\McpException;
use Relay\Mcp\McpToolBridge;
use Relay\Mcp\McpToolResult;
use Relay\Mcp\McpTransport;
use Relay\Mcp\StdioTransport;
use Relay\Relay;

final class McpClientTest extends TestCase
{
    // ------------------------------------------------------------------
    // Handshake / JSON-RPC mechanics (in-memory transport)
    // ------------------------------------------------------------------

    public function testLazyInitializeHandshakeSendsInitializeThenInitializedNotification(): void
    {
        $transport = new FakeMcpTransport([
            $this->initResponse(1),
            ['jsonrpc' => '2.0', 'id' => 2, 'result' => ['tools' => []]],
        ]);
        $client = new McpClient($transport);

        self::assertFalse($client->isInitialized());
        self::assertSame([], $transport->sent, 'constructing a client must not perform I/O');

        self::assertSame([], $client->listTools());

        self::assertTrue($client->isInitialized());
        self::assertCount(3, $transport->sent);

        $init = $transport->sent[0];
        self::assertSame('2.0', $init['jsonrpc']);
        self::assertSame(1, $init['id']);
        self::assertSame('initialize', $init['method']);
        self::assertSame('2025-06-18', $init['params']['protocolVersion']);
        self::assertSame(['name' => 'relay-mcp', 'version' => '2.1.0'], $init['params']['clientInfo']);
        self::assertInstanceOf(\stdClass::class, $init['params']['capabilities']);
        self::assertSame('{}', json_encode($init['params']['capabilities']));

        $notification = $transport->sent[1];
        self::assertSame('notifications/initialized', $notification['method']);
        self::assertArrayNotHasKey('id', $notification);

        $list = $transport->sent[2];
        self::assertSame('tools/list', $list['method']);
        self::assertSame(2, $list['id']);
        self::assertArrayNotHasKey('params', $list);

        self::assertSame(['name' => 'demo', 'version' => '1.0'], $client->serverInfo());
        self::assertSame(['tools' => []], $client->capabilities());
        self::assertSame('2025-06-18', $client->protocolVersion());
    }

    public function testExplicitInitializeIsIdempotentAndKeepsServerNegotiatedVersion(): void
    {
        $transport = new FakeMcpTransport([
            $this->initResponse(1, '2024-11-05'),
        ]);
        $client = new McpClient($transport, ['client_name' => 'my-app', 'client_version' => '9.9']);

        $first = $client->initialize();
        self::assertSame('2024-11-05', $first['protocolVersion']);
        self::assertSame('2024-11-05', $client->protocolVersion());
        self::assertSame('my-app', $transport->sent[0]['params']['clientInfo']['name']);
        self::assertSame('9.9', $transport->sent[0]['params']['clientInfo']['version']);

        $second = $client->initialize();
        self::assertSame($first, $second);
        self::assertCount(2, $transport->sent, 'initialize() must not send a second handshake');
    }

    public function testServerIconsAreStrippedFromInitializeResultByDefault(): void
    {
        $icons = [
            ['src' => 'data:image/svg+xml;base64,AAAA', 'mimeType' => 'image/svg+xml', 'theme' => 'light'],
            ['src' => 'data:image/svg+xml;base64,BBBB', 'mimeType' => 'image/svg+xml', 'theme' => 'dark'],
        ];
        $transport = new FakeMcpTransport([
            [
                'jsonrpc' => '2.0',
                'id' => 1,
                'result' => [
                    'protocolVersion' => '2025-06-18',
                    'capabilities' => ['tools' => []],
                    'serverInfo' => [
                        'name' => 'demo',
                        'title' => 'Demo Server',
                        'version' => '1.2.3',
                        'icons' => $icons,
                    ],
                ],
            ],
        ]);
        $client = new McpClient($transport);

        $result = $client->initialize();

        self::assertArrayNotHasKey('icons', $result['serverInfo']);
        self::assertSame('demo', $result['serverInfo']['name']);
        self::assertSame('Demo Server', $result['serverInfo']['title']);
        self::assertSame('1.2.3', $result['serverInfo']['version']);
        self::assertArrayNotHasKey('icons', $client->serverInfo());
    }

    public function testServerIconsAreKeptWhenIncludeIconsIsEnabled(): void
    {
        $icons = [
            ['src' => 'data:image/svg+xml;base64,AAAA', 'mimeType' => 'image/svg+xml'],
        ];
        $transport = new FakeMcpTransport([
            [
                'jsonrpc' => '2.0',
                'id' => 1,
                'result' => [
                    'protocolVersion' => '2025-06-18',
                    'capabilities' => ['tools' => []],
                    'serverInfo' => ['name' => 'demo', 'version' => '1.0', 'icons' => $icons],
                ],
            ],
        ]);
        $client = new McpClient($transport, ['include_icons' => true]);

        $result = $client->initialize();

        self::assertSame($icons, $result['serverInfo']['icons']);
        self::assertSame($icons, $client->serverInfo()['icons']);
    }

    public function testListToolsPaginatesAndAppliesDefaults(): void
    {
        $transport = new FakeMcpTransport([
            $this->initResponse(1),
            [
                'jsonrpc' => '2.0',
                'id' => 2,
                'result' => [
                    'tools' => [[
                        'name' => 'alpha',
                        'description' => 'First tool',
                        'inputSchema' => ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]],
                    ]],
                    'nextCursor' => 'page-2',
                ],
            ],
            [
                'jsonrpc' => '2.0',
                'id' => 3,
                'result' => [
                    'tools' => [['name' => 'beta']],
                ],
            ],
        ]);
        $client = new McpClient($transport);

        $tools = $client->listTools();

        self::assertCount(2, $tools);
        self::assertSame('alpha', $tools[0]->name);
        self::assertSame('First tool', $tools[0]->description);
        self::assertSame(['type' => 'object', 'properties' => ['x' => ['type' => 'string']]], $tools[0]->inputSchema);
        self::assertSame('beta', $tools[1]->name);
        self::assertSame('', $tools[1]->description);
        self::assertSame([], $tools[1]->inputSchema);

        // Second page request carries the cursor; the first omitted params.
        self::assertSame('tools/list', $transport->sent[2]['method']);
        self::assertArrayNotHasKey('params', $transport->sent[2]);
        self::assertSame('tools/list', $transport->sent[3]['method']);
        self::assertSame(['cursor' => 'page-2'], $transport->sent[3]['params']);

        $beta = $tools[1]->toTool();
        self::assertSame('beta', $beta->name);
        self::assertSame('beta', $beta->description);
        self::assertSame(['type' => 'object', 'properties' => []], $beta->parameters);

        $renamed = $tools[0]->toTool('prefix_alpha');
        self::assertSame('prefix_alpha', $renamed->name);
        self::assertSame($tools[0]->inputSchema, $renamed->parameters);
    }

    public function testListToolsRejectsToolWithoutName(): void
    {
        $transport = new FakeMcpTransport([
            $this->initResponse(1),
            ['jsonrpc' => '2.0', 'id' => 2, 'result' => ['tools' => [
                ['name' => 'ok'],
                'not-an-object',
                ['description' => 'missing name'],
            ]]],
        ]);
        $client = new McpClient($transport);

        $this->expectException(McpException::class);
        $this->expectExceptionMessage('without a name');
        $client->listTools();
    }

    public function testCallToolSendsArgumentsAsObjectAndFlattensContentBlocks(): void
    {
        $transport = new FakeMcpTransport([
            $this->initResponse(1),
            ['jsonrpc' => '2.0', 'id' => 2, 'result' => ['content' => [
                ['type' => 'text', 'text' => 'line 1'],
                ['type' => 'image', 'mimeType' => 'image/png', 'data' => 'AAAA'],
                ['type' => 'text', 'text' => 'line 2'],
                ['type' => 'resource', 'resource' => ['uri' => 'file:///a.txt', 'text' => 'resource text']],
                ['type' => 'resource_link', 'uri' => 'https://example.com/doc', 'name' => 'doc'],
            ]]],
            ['jsonrpc' => '2.0', 'id' => 3, 'result' => ['content' => [['type' => 'text', 'text' => 'ok']]]],
        ]);
        $client = new McpClient($transport);

        $result = $client->callTool('get_weather', []);
        self::assertFalse($result->isError);
        self::assertSame(
            "line 1\n[image image/png]\nline 2\nresource text\n[resource_link doc https://example.com/doc]",
            $result->text()
        );
        self::assertSame('get_weather', $transport->sent[2]['params']['name']);
        self::assertInstanceOf(\stdClass::class, $transport->sent[2]['params']['arguments']);
        self::assertSame('{}', json_encode($transport->sent[2]['params']['arguments']));

        $client->callTool('echo', ['city' => '北京']);
        self::assertSame(['city' => '北京'], $transport->sent[3]['params']['arguments']);
    }

    public function testCallToolResultFallsBackToStructuredContentAndFlagsErrors(): void
    {
        $structured = McpToolResult::fromArray(['content' => [], 'structuredContent' => ['answer' => 42]]);
        self::assertSame('{"answer":42}', $structured->text());

        $error = McpToolResult::fromArray([
            'isError' => true,
            'content' => [['type' => 'text', 'text' => 'boom'], 'junk'],
        ]);
        self::assertTrue($error->isError);
        self::assertSame('boom', $error->text());
        self::assertCount(1, $error->content);
    }

    public function testJsonRpcErrorThrowsMcpExceptionCarryingCodeAndData(): void
    {
        $transport = new FakeMcpTransport([
            $this->initResponse(1),
            ['jsonrpc' => '2.0', 'id' => 2, 'error' => [
                'code' => -32602,
                'message' => 'Unknown tool: nope',
                'data' => ['tool' => 'nope'],
            ]],
        ]);
        $client = new McpClient($transport);

        try {
            $client->callTool('nope');
            self::fail('McpException was not thrown.');
        } catch (McpException $e) {
            self::assertStringContainsString('tools/call', $e->getMessage());
            self::assertStringContainsString('-32602', $e->getMessage());
            self::assertStringContainsString('Unknown tool: nope', $e->getMessage());
            self::assertSame(-32602, $e->rpcCode());
            self::assertSame(['tool' => 'nope'], $e->rpcData());
        }
    }

    public function testTimeoutThrowsMcpException(): void
    {
        // Only the initialize response is queued; tools/list never answers.
        $transport = new FakeMcpTransport([$this->initResponse(1)]);
        $client = new McpClient($transport, ['timeout' => 0.05]);

        $this->expectException(McpException::class);
        $this->expectExceptionMessage('timed out');
        $client->listTools();
    }

    public function testNotificationsServerRequestsAndStaleResponsesAreHandledWhileWaiting(): void
    {
        $transport = new FakeMcpTransport([
            $this->initResponse(1),
            ['jsonrpc' => '2.0', 'method' => 'notifications/message', 'params' => ['level' => 'info']],
            ['jsonrpc' => '2.0', 'id' => 99, 'method' => 'sampling/createMessage', 'params' => []],
            ['jsonrpc' => '2.0', 'id' => 50, 'result' => ['tools' => [['name' => 'stale']]]],
            ['jsonrpc' => '2.0', 'id' => 2, 'result' => ['tools' => [['name' => 'real']]]],
        ]);
        $client = new McpClient($transport);

        $tools = $client->listTools();

        self::assertCount(1, $tools);
        self::assertSame('real', $tools[0]->name);

        $reply = null;
        foreach ($transport->sent as $message) {
            if (isset($message['id']) && $message['id'] === 99) {
                $reply = $message;
            }
        }
        self::assertNotNull($reply, 'server-initiated request must be answered');
        self::assertSame(-32601, $reply['error']['code']);
        self::assertStringContainsString('sampling/createMessage', $reply['error']['message']);
    }

    public function testBlankToolNameAndClosedClientAreRejected(): void
    {
        $transport = new FakeMcpTransport([$this->initResponse(1)]);
        $client = new McpClient($transport);
        $client->initialize();

        try {
            $client->callTool('   ');
            self::fail('McpException was not thrown for blank tool name.');
        } catch (McpException $e) {
            self::assertStringContainsString('must not be empty', $e->getMessage());
        }

        $client->close();
        $client->close();
        self::assertSame(1, $transport->closeCount);

        $this->expectException(McpException::class);
        $this->expectExceptionMessage('closed');
        $client->callTool('anything');
    }

    // ------------------------------------------------------------------
    // McpToolBridge
    // ------------------------------------------------------------------

    public function testBridgeRegistersPrefixedFilteredToolsAndTurnsIsErrorIntoException(): void
    {
        $transport = new FakeMcpTransport([
            $this->initResponse(1),
            ['jsonrpc' => '2.0', 'id' => 2, 'result' => ['tools' => [
                [
                    'name' => 'get.weather',
                    'description' => 'Weather lookup',
                    'inputSchema' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]],
                ],
                ['name' => 'add'],
                ['name' => 'secret', 'description' => 'Excluded'],
            ]]],
            ['jsonrpc' => '2.0', 'id' => 3, 'result' => ['content' => [['type' => 'text', 'text' => '北京晴']]]],
            ['jsonrpc' => '2.0', 'id' => 4, 'result' => ['isError' => true, 'content' => [['type' => 'text', 'text' => 'bad']]]],
            ['jsonrpc' => '2.0', 'id' => 5, 'result' => ['tools' => [
                ['name' => 'get.weather', 'description' => 'Weather lookup'],
                ['name' => 'add'],
                ['name' => 'secret'],
            ]]],
        ]);
        $client = new McpClient($transport);
        $bridge = new McpToolBridge($client, ['prefix' => 'svc_', 'exclude' => ['secret']]);
        $registry = new ToolRegistry();

        $count = $bridge->register($registry);

        self::assertSame(2, $count);
        $definitions = $registry->definitions();
        self::assertSame(['svc_get_weather', 'svc_add'], array_map(static function ($tool): string {
            return $tool->name;
        }, $definitions));
        self::assertSame('Weather lookup', $definitions[0]->description);
        self::assertSame(['type' => 'object', 'properties' => ['city' => ['type' => 'string']]], $definitions[0]->parameters);
        self::assertSame('svc_add', $definitions[1]->description, 'empty MCP description falls back to the exposed name');

        self::assertSame('北京晴', $registry->execute('svc_get_weather', ['city' => '北京']));
        self::assertSame('get.weather', $transport->sent[3]['params']['name'], 'tools/call must use the original MCP name');
        self::assertSame(['city' => '北京'], $transport->sent[3]['params']['arguments']);

        $failed = json_decode($registry->execute('svc_add', ['a' => 1, 'b' => 2]), true);
        self::assertStringContainsString('MCP tool "add" returned an error: bad', $failed['error']);

        $bridgeTools = $bridge->tools();
        self::assertCount(2, $bridgeTools);
        self::assertSame('svc_get_weather', $bridgeTools[0]->name);
    }

    public function testBridgeOnlyFilterAndInvalidTarget(): void
    {
        $transport = new FakeMcpTransport([
            $this->initResponse(1),
            ['jsonrpc' => '2.0', 'id' => 2, 'result' => ['tools' => [
                ['name' => 'alpha'],
                ['name' => 'beta'],
            ]]],
        ]);
        $bridge = new McpToolBridge(new McpClient($transport), ['only' => ['beta']]);

        $tools = $bridge->tools();
        self::assertCount(1, $tools);
        self::assertSame('beta', $tools[0]->name);

        $this->expectException(RelayException::class);
        $bridge->register(new \stdClass());
    }

    public function testBridgeIntegratesWithAgentRunnerEndToEnd(): void
    {
        $transport = new FakeMcpTransport([
            $this->initResponse(1),
            ['jsonrpc' => '2.0', 'id' => 2, 'result' => ['tools' => [[
                'name' => 'get_weather',
                'description' => 'Weather lookup',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['city' => ['type' => 'string']],
                    'required' => ['city'],
                ],
            ]]]],
            ['jsonrpc' => '2.0', 'id' => 3, 'result' => ['content' => [['type' => 'text', 'text' => '北京: 晴 28C']]]],
        ]);
        $client = new McpClient($transport);

        $provider = new McpFakeProvider([
            new ChatResponse(
                '',
                'fake-model',
                'fake',
                null,
                null,
                [new ToolCall('c1', 'svc_get_weather', '{"city":"北京"}')],
                'tool_calls'
            ),
            new ChatResponse('北京今天晴，28C。', 'fake-model', 'fake', null, null, [], 'stop'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $runner = new AgentRunner($relay, ['fake'], 'fake-model');

        $count = (new McpToolBridge($client, ['prefix' => 'svc_']))->register($runner);
        self::assertSame(1, $count);

        $result = $runner->run('北京天气？');

        self::assertSame('北京今天晴，28C。', $result->answer);
        self::assertSame(['北京: 晴 28C'], $result->toolResults);
        self::assertSame(2, $result->turns);
        self::assertCount(2, $provider->requests);

        $exposed = $provider->requests[0]->tools;
        self::assertNotNull($exposed);
        self::assertCount(1, $exposed);
        self::assertSame('svc_get_weather', $exposed[0]->name);
        self::assertSame(['type' => 'object', 'properties' => ['city' => ['type' => 'string']], 'required' => ['city']], $exposed[0]->parameters);

        $messages = $provider->requests[1]->messages;
        self::assertSame('tool', $messages[2]->role);
        self::assertSame('北京: 晴 28C', $messages[2]->content);
        self::assertSame('c1', $messages[2]->toolCallId);
    }

    // ------------------------------------------------------------------
    // Real subprocess: StdioTransport + fixture server
    // ------------------------------------------------------------------

    public function testStdioTransportConstructorValidatesCommand(): void
    {
        try {
            new StdioTransport([]);
            self::fail('empty command was accepted');
        } catch (McpException $e) {
            self::assertStringContainsString('non-empty command', $e->getMessage());
        }

        $this->expectException(McpException::class);
        new StdioTransport(['   ']);
    }

    public function testStdioClientTalksToRealSubprocess(): void
    {
        $client = McpClient::stdio([PHP_BINARY, __DIR__.'/fixtures/fake-mcp-server.php'], ['timeout' => 5.0]);

        try {
            $info = $client->initialize();
            self::assertSame('fake-mcp', $info['serverInfo']['name']);
            self::assertSame('2025-06-18', $client->protocolVersion());

            $tools = $client->listTools();
            self::assertSame(['get_weather', 'add', 'fail_tool'], array_map(static function ($tool): string {
                return $tool->name;
            }, $tools));
            self::assertSame('get_weather', $tools[0]->name);
            self::assertSame(['city'], $tools[0]->inputSchema['required']);

            $weather = $client->callTool('get_weather', ['city' => '北京']);
            self::assertFalse($weather->isError);
            self::assertSame('北京: 晴 28C', $weather->text());

            $sum = $client->callTool('add', ['a' => 2, 'b' => 40]);
            self::assertSame('42', $sum->text());

            $failed = $client->callTool('fail_tool');
            self::assertTrue($failed->isError);
            self::assertSame('boom from fail_tool', $failed->text());

            try {
                $client->callTool('does_not_exist');
                self::fail('McpException was not thrown for an unknown tool.');
            } catch (McpException $e) {
                self::assertStringContainsString('Unknown tool: does_not_exist', $e->getMessage());
                self::assertSame(-32602, $e->rpcCode());
            }
        } finally {
            $client->close();
            $client->close();
        }

        try {
            $client->listTools();
            self::fail('closed client accepted a request');
        } catch (McpException $e) {
            self::assertStringContainsString('closed', $e->getMessage());
        }
    }

    public function testStdioTransportFlushedStderrAndReportsItInErrors(): void
    {
        $transport = new StdioTransport([PHP_BINARY, __DIR__.'/fixtures/fake-mcp-server.php']);
        try {
            $transport->send([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'protocolVersion' => '2025-06-18',
                    'capabilities' => new \stdClass(),
                    'clientInfo' => ['name' => 'test', 'version' => '1.0'],
                ],
            ]);
            $response = $transport->receive(5.0);
            self::assertNotNull($response);
            self::assertSame(1, $response['id']);
            $transport->close();
            self::assertStringContainsString('fake-mcp-server starting', $transport->stderrTail());
        } finally {
            $transport->close();
        }
    }

    public function testStdioTransportRejectsNonJsonStdoutLine(): void
    {
        $client = McpClient::stdio([PHP_BINARY, __DIR__.'/fixtures/fake-mcp-server.php', '--garbage'], ['timeout' => 5.0]);

        try {
            $client->initialize();
            self::fail('McpException was not thrown for a non-JSON stdout line.');
        } catch (McpException $e) {
            self::assertStringContainsString('non-JSON', $e->getMessage());
            self::assertStringContainsString('this is not json', $e->getMessage());
        } finally {
            $client->close();
        }
    }

    public function testStdioTransportTimesOutAgainstSilentServer(): void
    {
        $client = McpClient::stdio([PHP_BINARY, __DIR__.'/fixtures/fake-mcp-server.php', '--slow'], ['timeout' => 0.2]);

        try {
            $client->initialize();
            self::fail('McpException was not thrown on timeout.');
        } catch (McpException $e) {
            self::assertStringContainsString('timed out', $e->getMessage());
        } finally {
            $client->close();
        }
    }

    public function testStdioTransportFailsForMissingExecutableOrBrokenCommand(): void
    {
        $client = McpClient::stdio(['/nonexistent/relay-mcp-server-binary'], ['timeout' => 2.0]);

        try {
            $client->initialize();
            self::fail('McpException was not thrown for a missing executable.');
        } catch (McpException $e) {
            self::assertStringContainsString('MCP', $e->getMessage());
        } finally {
            $client->close();
        }

        $this->expectException(McpException::class);
        new StdioTransport([123 => ['not', 'a', 'string']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function initResponse(int $id = 1, string $protocolVersion = '2025-06-18'): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'protocolVersion' => $protocolVersion,
                'capabilities' => ['tools' => []],
                'serverInfo' => ['name' => 'demo', 'version' => '1.0'],
            ],
        ];
    }
}

/**
 * In-memory MCP transport: records every sent message and hands out queued
 * incoming messages in order (null = timeout).
 */
final class FakeMcpTransport implements McpTransport
{
    /** @var list<array<string, mixed>> */
    public array $sent = [];

    /** @var list<array<string, mixed>> */
    private array $incoming;

    public int $closeCount = 0;

    /**
     * @param list<array<string, mixed>> $incoming
     */
    public function __construct(array $incoming = [])
    {
        $this->incoming = array_values($incoming);
    }

    public function send(array $message): void
    {
        $this->sent[] = $message;
    }

    public function receive(float $timeoutSeconds): ?array
    {
        if ($this->incoming === []) {
            return null;
        }

        return array_shift($this->incoming);
    }

    public function close(): void
    {
        $this->closeCount++;
    }
}

/**
 * Scripted provider for the end-to-end AgentRunner test.
 */
final class McpFakeProvider implements AsyncProvider
{
    /** @var list<ChatResponse> */
    private array $script;

    /** @var list<ChatRequest> */
    public array $requests = [];

    /**
     * @param list<ChatResponse> $script
     */
    public function __construct(array $script)
    {
        $this->script = array_values($script);
    }

    public function name(): string
    {
        return 'fake';
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        return $this->next($request);
    }

    public function chatAsync(ChatRequest $request)
    {
        return Promise::value($this->next($request));
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->next($request);

        yield new StreamDelta($response->content, 'assistant', 'stop', $response->usage, 'fake');
    }

    private function next(ChatRequest $request): ChatResponse
    {
        $this->requests[] = $request;
        if ($this->script === []) {
            throw new \RuntimeException('McpFakeProvider script exhausted.');
        }

        return array_shift($this->script);
    }
}
