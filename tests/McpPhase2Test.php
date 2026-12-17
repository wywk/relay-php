<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Agent\AgentRunner;
use Relay\Agent\ToolRegistry;
use Relay\Contracts\Provider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\StreamDelta;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;
use Relay\Mcp\HttpTransport;
use Relay\Mcp\McpClient;
use Relay\Mcp\McpException;
use Relay\Mcp\McpToolBridge;
use Relay\Mcp\McpTransport;
use Relay\Relay;

final class McpPhase2Test extends TestCase
{
    /** @var resource|null */
    private static $server;

    /** @var string */
    private static string $base = '';

    /** @var string */
    private static string $unavailable = '';

    public static function setUpBeforeClass(): void
    {
        if (! function_exists('curl_init') || ! function_exists('proc_open')) {
            self::$unavailable = 'curl or proc_open is not available';

            return;
        }

        $port = self::freePort();
        if ($port === 0) {
            self::$unavailable = 'could not reserve a port';

            return;
        }

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', sys_get_temp_dir().'/relay-mcp-http.log', 'a'],
        ];
        $process = @proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.$port, __DIR__.'/fixtures/mcp-http-router.php'],
            $descriptors,
            $pipes
        );
        if (! is_resource($process)) {
            self::$unavailable = 'fixture server failed to start';

            return;
        }
        self::$server = $process;

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($probe)) {
                fclose($probe);
                self::$base = 'http://127.0.0.1:'.$port;

                return;
            }
            usleep(50000);
        }
        self::$unavailable = 'fixture server did not accept connections';
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        self::$server = null;
    }

    protected function setUp(): void
    {
        if (self::$unavailable !== '') {
            $this->markTestSkipped(self::$unavailable);
        }
    }

    public function testHttpClientEndToEndWithSessionSseNotificationsProgressResourcesAndPrompts(): void
    {
        $transport = new HttpTransport(self::$base.'/mcp', [
            'headers' => ['Authorization' => 'Bearer test-token'],
            'timeout' => 5.0,
        ]);
        $client = new McpClient($transport, ['timeout' => 5.0]);

        $init = $client->initialize();
        self::assertSame('mcp-http-fixture', $init['serverInfo']['name']);
        self::assertSame('sess-relay-1', $transport->sessionId());
        self::assertSame(self::$base.'/mcp', $transport->endpoint());

        // tools/list answers with an SSE stream carrying a notification before
        // the actual response: both must be handled.
        $tools = $client->listTools();
        self::assertCount(1, $tools);
        self::assertSame('get_time', $tools[0]->name);
        self::assertCount(1, $client->drainNotifications('notifications/tools/list_changed'));
        self::assertSame([], $client->drainNotifications('notifications/tools/list_changed'));

        self::assertSame('12:00', $client->callTool('get_time', [])->text());

        // Progress notifications over an SSE tools/call response.
        $progress = [];
        $result = $client->callTool('long', [], [
            'progress_token' => 'tok-1',
            'on_progress' => static function (array $params) use (&$progress): void {
                $progress[] = $params['progress'] ?? null;
            },
        ]);
        self::assertSame('long done', $result->text());
        self::assertSame([50, 100], $progress);

        try {
            $client->callTool('fail');
            self::fail('Expected McpException for JSON-RPC error.');
        } catch (McpException $e) {
            self::assertSame(-32602, $e->rpcCode());
            self::assertStringContainsString('Tool fail not allowed', $e->getMessage());
        }

        $resources = $client->listResources();
        self::assertCount(1, $resources);
        self::assertSame('file:///readme', $resources[0]->uri);
        $contents = $client->readResource('file:///readme');
        self::assertCount(1, $contents);
        self::assertTrue($contents[0]->isText());
        self::assertSame('hello resource', $contents[0]->asString());

        $prompts = $client->listPrompts();
        self::assertCount(1, $prompts);
        self::assertSame('greet', $prompts[0]->name);
        self::assertSame('name', $prompts[0]->arguments[0]['name']);
        self::assertTrue($prompts[0]->arguments[0]['required']);
        $prompt = $client->getPrompt('greet', ['name' => 'Relay']);
        self::assertCount(1, $prompt->messages);
        self::assertSame('user', $prompt->messages[0]->role);
        self::assertSame('Hello Relay', $prompt->messages[0]->text());
        self::assertStringContainsString('Hello Relay', $prompt->text());

        $client->close();
        $client->close();

        $this->expectException(McpException::class);
        $this->expectExceptionMessage('closed');
        $client->listTools();
    }

    public function testHttpClientFactoryAndErrorStatuses(): void
    {
        $client = McpClient::http(self::$base.'/mcp', [
            'headers' => ['Authorization' => 'Bearer test-token'],
            'timeout' => 5.0,
        ]);
        self::assertSame('mcp-http-fixture', $client->initialize()['serverInfo']['name']);
        $client->close();

        $bad = McpClient::http(self::$base.'/mcp', [
            'headers' => ['Authorization' => 'Bearer wrong'],
            'timeout' => 5.0,
        ]);
        try {
            $bad->initialize();
            self::fail('Expected McpException for HTTP 401.');
        } catch (McpException $e) {
            self::assertSame(401, $e->rpcCode());
            self::assertStringContainsString('401', $e->getMessage());
        } finally {
            $bad->close();
        }

        try {
            new HttpTransport('ftp://example.com/mcp');
            self::fail('Expected McpException for non-http endpoint.');
        } catch (McpException $e) {
            self::assertStringContainsString('http', $e->getMessage());
        }

        try {
            new HttpTransport('https://example.com/mcp', ['transport' => new \stdClass()]);
            self::fail('Expected McpException for invalid transport.');
        } catch (McpException $e) {
            self::assertStringContainsString('Relay\\Http\\Transport', $e->getMessage());
        }
    }

    public function testHttpTransportTimeoutAccessors(): void
    {
        $transport = new HttpTransport('https://example.com/mcp', ['timeout' => 2.5]);
        self::assertSame(2.5, $transport->timeout());
        $transport->setTimeout(7.0);
        self::assertSame(7.0, $transport->timeout());
        $transport->setTimeout(0);
        self::assertSame(7.0, $transport->timeout(), 'non-positive timeouts are ignored');
        $transport->close();
        $transport->close();
    }

    public function testBridgeSyncReconcilesToolsOnListChangedNotification(): void
    {
        $transport = new Phase2FakeMcpTransport([
            [
                'jsonrpc' => '2.0',
                'id' => 1,
                'result' => [
                    'protocolVersion' => '2025-06-18',
                    'capabilities' => ['tools' => []],
                    'serverInfo' => ['name' => 'fake', 'version' => '1'],
                ],
            ],
            ['jsonrpc' => '2.0', 'id' => 2, 'result' => ['tools' => [
                ['name' => 'alpha', 'description' => 'A1'],
            ]]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed'],
            ['jsonrpc' => '2.0', 'id' => 3, 'result' => ['tools' => [
                ['name' => 'alpha', 'description' => 'A2'],
                ['name' => 'beta', 'description' => 'B'],
            ]]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed'],
            ['jsonrpc' => '2.0', 'id' => 4, 'result' => ['tools' => [
                ['name' => 'beta', 'description' => 'B'],
            ]]],
        ]);
        $client = new McpClient($transport);
        $bridge = new McpToolBridge($client);
        $registry = new ToolRegistry();
        $registry->register(new Tool('manual', 'User tool', ['type' => 'object']), static function (): string {
            return 'manual';
        });

        self::assertSame(1, $bridge->register($registry));
        self::assertFalse($bridge->isDirty());
        self::assertNull($bridge->syncIfDirty($registry));

        // Deliver the queued notification, then sync: alpha updated, beta added.
        self::assertCount(1, $client->pollNotifications());
        self::assertTrue($bridge->isDirty());
        $diff = $bridge->syncIfDirty($registry);
        self::assertSame(['added' => 1, 'updated' => 1, 'removed' => 0], $diff);
        self::assertFalse($bridge->isDirty());

        $names = array_map(static function (Tool $tool): string {
            return $tool->name;
        }, $registry->definitions());
        self::assertSame(['manual', 'alpha', 'beta'], $names);
        $alpha = null;
        foreach ($registry->definitions() as $tool) {
            if ($tool->name === 'alpha') {
                $alpha = $tool;
            }
        }
        self::assertNotNull($alpha);
        self::assertSame('A2', $alpha->description);

        // Second change removes alpha and keeps the user's tool untouched.
        self::assertCount(1, $client->pollNotifications());
        $diff2 = $bridge->sync($registry);
        self::assertSame(['added' => 0, 'updated' => 1, 'removed' => 1], $diff2);
        $names2 = array_map(static function (Tool $tool): string {
            return $tool->name;
        }, $registry->definitions());
        self::assertSame(['manual', 'beta'], $names2);
        self::assertTrue($registry->has('manual'));
        self::assertFalse($registry->has('alpha'));
    }

    public function testBridgeSyncRejectsInvalidTargetsAndCustomTransportsWork(): void
    {
        $transport = new Phase2FakeMcpTransport([
            [
                'jsonrpc' => '2.0',
                'id' => 1,
                'result' => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'serverInfo' => ['name' => 'f']],
            ],
        ]);
        $client = new McpClient($transport);
        $bridge = new McpToolBridge($client);

        $this->expectException(\Relay\Exceptions\RelayException::class);
        $bridge->sync(new \stdClass());
    }

    public function testAgentRunnerRereadsToolDefinitionsEachTurnAndRunsBeforeTurnHook(): void
    {
        $provider = new Phase2ScriptedProvider([
            new ChatResponse('', 'm', 'p', null, null, [new ToolCall('c1', 'early', '{}')], 'tool_calls'),
            new ChatResponse('', 'm', 'p', null, null, [new ToolCall('c2', 'late', '{}')], 'tool_calls'),
            new ChatResponse('both tools ran', 'm', 'p', null, null, [], 'stop'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $turns = [];
        $runner = null;
        $runner = new AgentRunner($relay, ['p'], 'm', null, [
            'before_turn' => static function (int $turn) use (&$turns, &$runner): void {
                $turns[] = $turn;
                if ($turn === 2) {
                    $runner->register(new Tool('late', 'Registered before turn 2', ['type' => 'object']), static function (): string {
                        return 'late-result';
                    });
                }
            },
        ]);
        $runner->register(new Tool('early', 'Early tool', ['type' => 'object']), static function (): string {
            return 'early-result';
        });

        $result = $runner->run('go');

        self::assertSame('both tools ran', $result->answer);
        self::assertSame([1, 2, 3], $turns);
        self::assertCount(3, $provider->requests);

        $turn1Tools = array_map(static function (Tool $tool): string {
            return $tool->name;
        }, $provider->requests[0]->tools ?? []);
        $turn2Tools = array_map(static function (Tool $tool): string {
            return $tool->name;
        }, $provider->requests[1]->tools ?? []);
        self::assertSame(['early'], $turn1Tools);
        self::assertSame(['early', 'late'], $turn2Tools);
        self::assertSame(['early-result', 'late-result'], $result->toolResults);
    }

    public function testHttpGetSsePollingUsesLastEventIdAndPostsServerRequestReplies(): void
    {
        $transport = new HttpTransport(self::$base.'/mcp', [
            'headers' => ['Authorization' => 'Bearer test-token'],
            'timeout' => 5.0,
        ]);

        $transport->send([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'relay-test', 'version' => '1.0'],
            ],
        ]);
        self::assertNotNull($transport->receive(0.0));
        self::assertSame('sess-relay-1', $transport->sessionId());

        $first = $transport->poll(3.0);
        self::assertIsArray($first);
        self::assertSame('notifications/message', $first['method']);
        self::assertSame('hello from GET SSE', $first['params']['data']);
        self::assertSame('7', $transport->lastEventId());

        // Second poll reconnects with Last-Event-ID: 7; the fixture then sends
        // a server-initiated roots/list request with id 8.
        $second = $transport->poll(3.0);
        self::assertIsArray($second);
        self::assertSame(77, $second['id']);
        self::assertSame('roots/list', $second['method']);
        self::assertSame('8', $transport->lastEventId());

        // Replying to the server request is POSTed without a method -> 202.
        $transport->send([
            'jsonrpc' => '2.0',
            'id' => 77,
            'result' => ['roots' => [['uri' => 'file:///workspace']]],
        ]);
        self::assertSame(0, $transport->reconnectCount());
    }

    private static function freePort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            return 0;
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $pos = strrpos($name, ':');

        return $pos === false ? 0 : (int) substr($name, $pos + 1);
    }
}

/**
 * In-memory MCP transport for Phase 2 unit tests.
 */
final class Phase2FakeMcpTransport implements McpTransport
{
    /** @var list<array<string, mixed>> */
    public array $sent = [];

    /** @var list<array<string, mixed>> */
    private array $incoming;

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
    }
}

/**
 * Scripted provider for dynamic tool definitions test.
 */
final class Phase2ScriptedProvider implements Provider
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
        return 'p';
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        $this->requests[] = $request;
        if ($this->script === []) {
            throw new \RuntimeException('Phase2ScriptedProvider script exhausted.');
        }

        return array_shift($this->script);
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->chat($request);

        yield new StreamDelta($response->content, 'assistant', 'stop', null, 'p');
    }
}
