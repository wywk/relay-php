<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Agent\ToolRegistry;
use Relay\Async\Promise;
use Relay\Async\PromiseInterface;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\StreamingResponse;
use Relay\Http\Transport;
use Relay\Http\TransportException;
use Relay\Mcp\HttpTransport;
use Relay\Mcp\McpClient;
use Relay\Mcp\McpException;
use Relay\Mcp\McpToolBridge;
use Relay\Mcp\McpToolResult;
use Relay\Mcp\McpTransport;

/**
 * MCP concurrent requests (v2.14.0): HttpTransport::sendRequestAsync via
 * curl_multi, McpClient::callTools()/callToolsSettled()/callToolAsync(),
 * per-call error isolation, sequential fallback for non-async transports,
 * McpToolBridge's promise handlers on ToolRegistry, and a real-socket timing
 * check against the PHP built-in server with multiple workers.
 */
final class McpConcurrencyTest extends TestCase
{
    /** @var resource|null */
    private static $server;

    /** @var string */
    private static string $base = '';

    /** @var string */
    private static string $unavailable = '';

    public static function setUpBeforeClass(): void
    {
        if (! function_exists('curl_init')) {
            self::$unavailable = 'the curl extension is not loaded';

            return;
        }
        $port = self::freePort();
        if ($port === 0) {
            self::$unavailable = 'could not reserve a local port';

            return;
        }
        // A single-process event-loop fixture server: it accepts many sockets
        // and schedules delayed responses with stream_select(), so parallel
        // requests overlap deterministically (no PHP built-in server worker
        // distribution randomness).
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', sys_get_temp_dir().'/relay-mcp-concurrency-server.log', 'a'],
        ];
        $process = @proc_open(
            [PHP_BINARY, __DIR__.'/fixtures/mcp-event-server.php', (string) $port],
            $descriptors,
            $pipes
        );
        if (! is_resource($process)) {
            self::$unavailable = 'the PHP built-in server could not be started';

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
        self::$unavailable = 'the PHP built-in server did not accept connections';
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        self::$server = null;
    }

    private static function freePort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            return 0;
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        if (! is_string($name) || strrpos($name, ':') === false) {
            return 0;
        }

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    public function testCallToolsStartsAllRequestsBeforeWaitingAndAlignsResults(): void
    {
        $fake = new ConcFakeHttpTransport();
        $client = new McpClient(new HttpTransport('https://mcp.example.test/mcp', ['transport' => $fake]));
        self::assertTrue($client->supportsConcurrency());

        $results = $client->callTools([
            ['name' => 'echo', 'arguments' => ['value' => 'slow', 'tick_delay' => 3]],
            ['name' => 'echo', 'arguments' => ['value' => 'mid', 'tick_delay' => 2]],
            ['name' => 'echo', 'arguments' => ['value' => 'fast', 'tick_delay' => 1]],
        ]);

        self::assertCount(3, $results);
        foreach ($results as $result) {
            self::assertInstanceOf(McpToolResult::class, $result);
        }
        self::assertSame('echo:slow', $results[0]->text());
        self::assertSame('echo:mid', $results[1]->text());
        self::assertSame('echo:fast', $results[2]->text());

        self::assertSame(3, $fake->asyncStarted, 'all requests must be started before the client waits');
        self::assertSame(['fast', 'mid', 'slow'], $fake->resolvedOrder, 'results align by JSON-RPC id, not completion order');

        $ids = [];
        foreach ($fake->asyncRequests as $request) {
            $payload = json_decode((string) $request->body(), true);
            $ids[] = $payload['id'];
            self::assertSame('tools/call', $payload['method']);
        }
        self::assertCount(3, array_unique($ids), 'each concurrent call gets its own JSON-RPC id');

        // Single non-blocking call.
        $promise = $client->callToolAsync('echo', ['value' => 'single']);
        self::assertInstanceOf(PromiseInterface::class, $promise);
        self::assertSame('echo:single', $promise->wait()->text());
    }

    public function testCallToolsSettledIsolatesErrorsAndHandlesSseNotifications(): void
    {
        $fake = new ConcFakeHttpTransport();
        $client = new McpClient(new HttpTransport('https://mcp.example.test/mcp', ['transport' => $fake]));

        $settled = $client->callToolsSettled([
            ['name' => 'echo', 'arguments' => ['value' => 'ok']],
            ['name' => 'echo', 'arguments' => ['value' => 'rpcerr']],
            ['name' => 'echo', 'arguments' => ['value' => 'missing']],
            ['name' => 'echo', 'arguments' => ['value' => 'transport']],
            ['name' => 'echo', 'arguments' => ['value' => 'sse']],
        ]);

        self::assertCount(5, $settled);
        self::assertSame('fulfilled', $settled[0]['state']);
        self::assertSame('echo:ok', $settled[0]['result']->text());

        self::assertSame('rejected', $settled[1]['state']);
        self::assertInstanceOf(McpException::class, $settled[1]['error']);
        self::assertSame(-32000, $settled[1]['error']->rpcCode());
        self::assertSame(['tool' => 'echo'], $settled[1]['error']->rpcData());
        self::assertStringContainsString('tool exploded', $settled[1]['error']->getMessage());

        self::assertSame('rejected', $settled[2]['state']);
        self::assertStringContainsString('received no response', $settled[2]['error']->getMessage());

        self::assertSame('rejected', $settled[3]['state']);
        self::assertStringContainsString('network down', $settled[3]['error']->getMessage());

        self::assertSame('fulfilled', $settled[4]['state']);
        self::assertSame('sse-ok', $settled[4]['result']->text());

        $notifications = $client->drainNotifications('notifications/progress');
        self::assertCount(1, $notifications);
        self::assertSame(1, $notifications[0]['params']['progress']);

        // callTools throws the first failure in input order after all settled.
        $throwing = new McpClient(new HttpTransport('https://mcp.example.test/mcp', ['transport' => new ConcFakeHttpTransport()]));
        try {
            $throwing->callTools([
                ['name' => 'echo', 'arguments' => ['value' => 'ok']],
                ['name' => 'echo', 'arguments' => ['value' => 'rpcerr']],
            ]);
            self::fail('callTools must throw when any call failed');
        } catch (McpException $e) {
            self::assertSame(-32000, $e->rpcCode());
            self::assertStringContainsString('tool exploded', $e->getMessage());
        }

        // Input validation fails before anything is sent.
        $untouched = new ConcFakeHttpTransport();
        $validator = new McpClient(new HttpTransport('https://mcp.example.test/mcp', ['transport' => $untouched]));
        try {
            $validator->callTools([['name' => '  ']]);
            self::fail('blank tool name must throw');
        } catch (McpException $e) {
            self::assertStringContainsString('must not be empty', $e->getMessage());
        }
        self::assertSame(0, $untouched->asyncStarted);
        self::assertSame([], $untouched->requests, 'validation errors must not trigger the handshake');

        self::assertSame([], $validator->callTools([]));
        self::assertSame(0, $untouched->asyncStarted);
        self::assertSame([], $untouched->requests);
    }

    public function testSequentialFallbackForNonAsyncTransports(): void
    {
        $transport = new ConcScriptedMcpTransport();
        $client = new McpClient($transport, ['timeout' => 5.0]);
        self::assertFalse($client->supportsConcurrency());

        $results = $client->callTools([
            ['name' => 'echo', 'arguments' => ['value' => 'a']],
            ['name' => 'echo', 'arguments' => ['value' => 'b']],
        ]);
        self::assertSame('seq:a', $results[0]->text());
        self::assertSame('seq:b', $results[1]->text());

        $settled = $client->callToolsSettled([
            ['name' => 'echo', 'arguments' => ['value' => 'c']],
            ['name' => 'echo', 'arguments' => ['value' => 'rpcerr']],
        ]);
        self::assertSame('fulfilled', $settled[0]['state']);
        self::assertSame('seq:c', $settled[0]['result']->text());
        self::assertSame('rejected', $settled[1]['state']);
        self::assertSame(-32000, $settled[1]['error']->rpcCode());

        $promise = $client->callToolAsync('echo', ['value' => 'async']);
        self::assertInstanceOf(PromiseInterface::class, $promise);
        self::assertSame('seq:async', $promise->wait()->text());

        $toolCalls = array_values(array_filter($transport->sent, static function (array $message): bool {
            return ($message['method'] ?? '') === 'tools/call';
        }));
        self::assertCount(5, $toolCalls);
    }

    public function testMcpToolBridgeReturnsPromisesForAsyncTransports(): void
    {
        $fake = new ConcFakeHttpTransport([
            ['name' => 'echo', 'description' => 'Echo', 'inputSchema' => ['type' => 'object']],
            ['name' => 'fail', 'description' => 'Fail', 'inputSchema' => ['type' => 'object']],
        ]);
        $client = new McpClient(new HttpTransport('https://mcp.example.test/mcp', ['transport' => $fake]));
        $registry = new ToolRegistry();
        $bridge = new McpToolBridge($client, ['prefix' => 'mcp_']);
        self::assertSame(2, $bridge->register($registry));
        self::assertCount(2, $registry->definitions());

        $async = $registry->executeAsync('mcp_echo', ['value' => 'x']);
        self::assertInstanceOf(PromiseInterface::class, $async);
        self::assertSame('echo:x', $async->wait());
        self::assertSame('echo:y', $registry->execute('mcp_echo', ['value' => 'y']));

        $failed = $registry->executeAsync('mcp_fail', ['value' => 'z'])->wait();
        $decoded = json_decode((string) $failed, true);
        self::assertIsArray($decoded);
        self::assertStringContainsString('MCP tool "fail" returned an error: boom', (string) $decoded['error']);

        // parallel => false keeps the plain synchronous handler.
        $syncRegistry = new ToolRegistry();
        $syncBridge = new McpToolBridge($client, ['prefix' => 's_', 'parallel' => false]);
        $syncBridge->register($syncRegistry);
        self::assertSame('echo:q', $syncRegistry->execute('s_echo', ['value' => 'q']));
    }

    public function testRealHttpConcurrencyWithCurlMulti(): void
    {
        if (self::$unavailable !== '') {
            $this->markTestSkipped(self::$unavailable);
        }

        $client = McpClient::http(self::$base.'/mcp-plain', ['timeout' => 5.0]);
        try {
            self::assertTrue($client->supportsConcurrency());
            $tools = $client->listTools();
            self::assertCount(2, $tools);
            self::assertSame('echo', $tools[0]->name);

            $start = microtime(true);
            $results = $client->callTools([
                ['name' => 'echo', 'arguments' => ['value' => 'A', 'delay_ms' => 250]],
                ['name' => 'echo', 'arguments' => ['value' => 'B', 'delay_ms' => 250]],
                ['name' => 'echo', 'arguments' => ['value' => 'C', 'delay_ms' => 250]],
            ]);
            $elapsed = microtime(true) - $start;

            self::assertSame('A', $results[0]->text());
            self::assertSame('B', $results[1]->text());
            self::assertSame('C', $results[2]->text());
            self::assertLessThan(
                0.65,
                $elapsed,
                sprintf('3 x 250ms calls took %.2fs; sequential would need >= 0.75s', $elapsed)
            );

            $settled = $client->callToolsSettled([
                ['name' => 'echo', 'arguments' => ['value' => 'ok']],
                ['name' => 'fail', 'arguments' => ['value' => 'bad']],
            ]);
            self::assertSame('fulfilled', $settled[0]['state']);
            self::assertSame('ok', $settled[0]['result']->text());
            self::assertSame('fulfilled', $settled[1]['state']);
            self::assertTrue($settled[1]['result']->isError);
        } finally {
            $client->close();
        }
    }
}

/**
 * Fake Relay\Http\Transport for concurrency tests: supports handshake via
 * stream(), notifications via send(), and non-blocking tools/call via
 * sendAsync() with configurable tick delays to force out-of-order completion.
 */
final class ConcFakeHttpTransport implements Transport
{
    /** @var list<HttpRequest> */
    public array $requests = [];

    /** @var list<HttpRequest> */
    public array $asyncRequests = [];

    public int $asyncStarted = 0;

    /** @var list<string> */
    public array $resolvedOrder = [];

    /** @var list<array<string, mixed>> */
    private array $tools;

    /**
     * @param list<array<string, mixed>> $tools
     */
    public function __construct(array $tools = [])
    {
        $this->tools = $tools;
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;

        return new HttpResponse(202, [], '');
    }

    public function stream(HttpRequest $request): StreamingResponse
    {
        $this->requests[] = $request;
        $payload = json_decode((string) $request->body(), true);
        $payload = is_array($payload) ? $payload : [];
        $method = $payload['method'] ?? '';
        $id = $payload['id'] ?? null;

        if ($method === 'initialize') {
            $result = [
                'protocolVersion' => '2025-06-18',
                'capabilities' => ['tools' => new \stdClass()],
                'serverInfo' => ['name' => 'fake', 'version' => '1.0'],
            ];
        } elseif ($method === 'tools/list') {
            $result = ['tools' => $this->tools];
        } elseif ($method === 'tools/call') {
            $response = $this->buildToolResponse($payload);
            $streamState = new \stdClass();
            $streamState->status = $response->status();
            $streamState->headers = $response->headers();
            $streamBody = $response->body();
            $streamFactory = static function () use ($streamBody): \Generator {
                if ($streamBody !== '') {
                    yield $streamBody;
                }
            };

            return new StreamingResponse($streamFactory, $streamState);
        } else {
            throw new \RuntimeException('ConcFakeHttpTransport: unexpected stream method '.$method);
        }

        $body = (string) json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
        $state = new \stdClass();
        $state->status = 200;
        $state->headers = ['content-type' => 'application/json', 'mcp-session-id' => 'conc-sess'];
        $factory = static function () use ($body): \Generator {
            yield $body;
        };

        return new StreamingResponse($factory, $state);
    }

    public function sendAsync(HttpRequest $request): PromiseInterface
    {
        $this->requests[] = $request;
        $this->asyncRequests[] = $request;
        $this->asyncStarted++;

        $payload = json_decode((string) $request->body(), true);
        $payload = is_array($payload) ? $payload : [];
        $arguments = $payload['params']['arguments'] ?? [];
        $value = isset($arguments['value']) ? (string) $arguments['value'] : '';
        $delay = isset($arguments['tick_delay']) ? max(1, (int) $arguments['tick_delay']) : 1;

        try {
            $response = $this->buildToolResponse($payload);
        } catch (\Throwable $e) {
            return Promise::error($e);
        }

        $promise = new Promise();
        $remaining = $delay;
        $transport = $this;
        $promise->setTick(static function () use ($transport, $promise, &$remaining, $response, $value): void {
            $remaining--;
            if ($remaining <= 0) {
                $transport->resolvedOrder[] = $value;
                $promise->resolve($response);
            }
        });

        return $promise;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function buildToolResponse(array $payload): HttpResponse
    {
        $name = $payload['params']['name'] ?? '';
        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        $value = isset($arguments['value']) ? (string) $arguments['value'] : '';
        $id = $payload['id'] ?? null;

        if ($value === 'transport') {
            throw new TransportException('network down');
        }
        if ($value === 'rpcerr') {
            return $this->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => [
                'code' => -32000,
                'message' => 'tool exploded',
                'data' => ['tool' => $name],
            ]]);
        }
        if ($value === 'missing') {
            return $this->json(['jsonrpc' => '2.0', 'id' => 999999, 'result' => ['content' => []]]);
        }
        if ($value === 'sse') {
            $body = 'data: '.json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => ['progress' => 1]])."\n\n"
                .'data: '.json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
                    'content' => [['type' => 'text', 'text' => 'sse-ok']],
                ]])."\n\n";

            return new HttpResponse(200, ['Content-Type' => 'text/event-stream'], $body);
        }
        if ($name === 'fail') {
            return $this->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
                'content' => [['type' => 'text', 'text' => 'boom']],
                'isError' => true,
            ]]);
        }

        return $this->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
            'content' => [['type' => 'text', 'text' => 'echo:'.$value]],
        ]]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data): HttpResponse
    {
        return new HttpResponse(200, ['Content-Type' => 'application/json'], (string) json_encode($data));
    }
}

/**
 * In-memory synchronous McpTransport (no AsyncMcpTransport capability).
 */
final class ConcScriptedMcpTransport implements McpTransport
{
    /** @var list<array<string, mixed>> */
    public array $sent = [];

    /** @var list<array<string, mixed>> */
    private array $incoming = [];

    public function send(array $message): void
    {
        $this->sent[] = $message;
        if (! array_key_exists('id', $message) || $message['id'] === null) {
            return;
        }
        $method = $message['method'] ?? '';
        $params = $message['params'] ?? [];
        $params = is_array($params) ? $params : [];
        $name = $params['name'] ?? '';
        $arguments = $params['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        $value = isset($arguments['value']) ? (string) $arguments['value'] : '';

        if ($method === 'initialize') {
            $result = ['protocolVersion' => '2025-06-18'];
        } elseif ($value === 'rpcerr') {
            $this->incoming[] = [
                'jsonrpc' => '2.0',
                'id' => $message['id'],
                'error' => ['code' => -32000, 'message' => 'seq error'],
            ];

            return;
        } elseif ($name === 'fail') {
            $result = ['content' => [['type' => 'text', 'text' => 'seq-boom']], 'isError' => true];
        } else {
            $result = ['content' => [['type' => 'text', 'text' => 'seq:'.$value]]];
        }
        $this->incoming[] = ['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => $result];
    }

    public function receive(float $timeoutSeconds): ?array
    {
        return $this->incoming === [] ? null : array_shift($this->incoming);
    }

    public function close(): void
    {
    }
}
