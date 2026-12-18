<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Agent\ToolRegistry;
use Relay\Async\Promise;
use Relay\DTO\Tool;
use Relay\Http\HttpRequest;
use Relay\Mcp\McpClient;
use Relay\Mcp\McpException;
use Relay\Mcp\McpPromptMessage;
use Relay\Mcp\McpPromptResult;
use Relay\Mcp\McpResourceContent;
use Relay\Mcp\McpServer;
use Relay\Mcp\McpServerHttp;
use Relay\Mcp\McpServerTransport;
use Relay\Mcp\McpToolResult;

/**
 * MCP server (v2.15.0): protocol handling (initialize / tools / resources /
 * prompts / errors / batches), JSON-RPC over HTTP, serve loop, and a full
 * stdio round-trip against Relay's own McpClient child process.
 */
final class McpServerTest extends TestCase
{
    public function testInitializeNegotiatesProtocolCapabilitiesAndPing(): void
    {
        $empty = new McpServer();
        $response = $empty->handle([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-03-26', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']],
        ]);
        self::assertNotNull($response);
        self::assertSame(1, $response['id']);
        self::assertSame('2025-03-26', $response['result']['protocolVersion']);
        self::assertSame('{}', json_encode($response['result']['capabilities']));
        self::assertSame(['name' => 'relay-mcp-server', 'version' => '1.0.0'], $response['result']['serverInfo']);
        self::assertArrayNotHasKey('instructions', $response['result']);

        // Unknown requested version falls back to the server's configured version.
        $fallback = $empty->handle([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2099-01-01'],
        ]);
        self::assertSame(McpServer::PROTOCOL_VERSION, $fallback['result']['protocolVersion']);

        $server = new McpServer([
            'name' => 'my-server',
            'version' => '2.3.4',
            'instructions' => 'Use echo for testing.',
        ]);
        $server->tool('echo', 'Echo', ['type' => 'object', 'properties' => []], static function (): string {
            return 'x';
        });
        $server->addResource('mem://r', 'r', static function (): string {
            return 'v';
        }, 'text/plain');
        $server->addPrompt('p', 'Prompt', static function (): string {
            return 'hi';
        });

        $init = $server->handle(['jsonrpc' => '2.0', 'id' => 'abc', 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']]);
        self::assertSame('abc', $init['id']);
        self::assertSame('2025-06-18', $init['result']['protocolVersion']);
        self::assertSame(['listChanged' => false], $init['result']['capabilities']['tools']);
        self::assertSame(['subscribe' => false, 'listChanged' => false], $init['result']['capabilities']['resources']);
        self::assertSame(['listChanged' => false], $init['result']['capabilities']['prompts']);
        self::assertSame(['name' => 'my-server', 'version' => '2.3.4'], $init['result']['serverInfo']);
        self::assertSame('Use echo for testing.', $init['result']['instructions']);

        $ping = $server->handle(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'ping']);
        self::assertNotNull($ping);
        self::assertSame('{}', json_encode($ping['result']));

        // Notifications never produce a response; notes with id are answered by dispatch.
        self::assertNull($server->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
        self::assertNull($server->handle(['jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => ['requestId' => 1]]));

        $unknown = $server->handle(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'nope/method']);
        self::assertSame(-32601, $unknown['error']['code']);
        self::assertStringContainsString('nope/method', $unknown['error']['message']);

        $invalid = $server->handle(['jsonrpc' => '2.0', 'id' => 4]);
        self::assertSame(-32600, $invalid['error']['code']);
        $malformed = $server->handle(['jsonrpc' => '2.0', 'method' => '']);
        self::assertSame(-32600, $malformed['error']['code']);
        self::assertNull($malformed['id']);
    }

    public function testInvalidRequestWithoutMethodAndWithIdIsAnError(): void
    {
        $server = new McpServer();
        $response = $server->handle(['id' => 5]);
        self::assertSame(-32600, $response['error']['code']);
        self::assertSame(5, $response['id']);
    }

    public function testToolsListCallResultNormalizationAndErrors(): void
    {
        $server = new McpServer();
        $schema = [
            'type' => 'object',
            'properties' => ['text' => ['type' => 'string']],
            'required' => ['text'],
        ];
        $server->tool('echo', 'Echo text', $schema, static function (array $arguments): string {
            return (string) ($arguments['text'] ?? '');
        });
        $server->addTool(new Tool('json_data', 'Structured', ['type' => 'object', 'properties' => []]), static function (): array {
            return ['ok' => true, 'items' => [1, 2]];
        });
        $server->tool('number', 'Number', ['type' => 'object', 'properties' => []], static function (): int {
            return 42;
        });
        $server->tool('flag', 'Flag', ['type' => 'object', 'properties' => []], static function (): bool {
            return false;
        });
        $server->tool('nothing', 'Null', ['type' => 'object', 'properties' => []], static function () {
            return null;
        });
        $server->tool('mcp_result', 'McpToolResult passthrough', ['type' => 'object', 'properties' => []], static function (): McpToolResult {
            return new McpToolResult([['type' => 'text', 'text' => 'structured']], true, ['x' => 1]);
        });
        $server->tool('raw_result', 'Result array passthrough', ['type' => 'object', 'properties' => []], static function (): array {
            return ['content' => [['type' => 'text', 'text' => 'raw']], 'isError' => true, 'structuredContent' => ['y' => 2]];
        });
        $server->tool('boom', 'Throws', ['type' => 'object', 'properties' => []], static function (): string {
            throw new \RuntimeException('kaboom');
        });

        $list = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        self::assertCount(8, $list['result']['tools']);
        self::assertSame(['name' => 'echo', 'description' => 'Echo text', 'inputSchema' => $schema], $list['result']['tools'][0]);
        self::assertSame(['echo' => 'Echo text', 'json_data' => 'Structured'], array_slice($server->toolNames(), 0, 2, true));

        $call = static function (McpServer $srv, string $name, array $args = [], $id = 7): array {
            $response = $srv->handle(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => [
                'name' => $name,
                'arguments' => $args,
            ]]);
            self::assertNotNull($response);
            self::assertSame($id, $response['id']);

            return $response;
        };

        self::assertSame('hello', $call($server, 'echo', ['text' => 'hello'])['result']['content'][0]['text']);
        self::assertSame('{"ok":true,"items":[1,2]}', $call($server, 'json_data')['result']['content'][0]['text']);
        self::assertSame('42', $call($server, 'number')['result']['content'][0]['text']);
        self::assertSame('false', $call($server, 'flag')['result']['content'][0]['text']);
        self::assertSame('', $call($server, 'nothing')['result']['content'][0]['text']);

        $mcp = $call($server, 'mcp_result')['result'];
        self::assertTrue($mcp['isError']);
        self::assertSame('structured', $mcp['content'][0]['text']);
        self::assertSame(['x' => 1], $mcp['structuredContent']);

        $raw = $call($server, 'raw_result')['result'];
        self::assertTrue($raw['isError']);
        self::assertSame('raw', $raw['content'][0]['text']);
        self::assertSame(['y' => 2], $raw['structuredContent']);

        $boom = $call($server, 'boom')['result'];
        self::assertTrue($boom['isError']);
        self::assertStringContainsString('kaboom', $boom['content'][0]['text']);

        $unknown = $call($server, 'missing');
        self::assertSame(-32602, $unknown['error']['code']);
        self::assertStringContainsString('Unknown tool: missing', $unknown['error']['message']);

        $missingName = $server->handle(['jsonrpc' => '2.0', 'id' => 8, 'method' => 'tools/call', 'params' => []]);
        self::assertSame(-32602, $missingName['error']['code']);

        $strict = new McpServer(['tool_errors_as_results' => false]);
        $strict->tool('boom', 'Throws', ['type' => 'object', 'properties' => []], static function (): string {
            throw new \RuntimeException('kaboom strict');
        });
        $strictResult = $call($strict, 'boom');
        self::assertSame(-32603, $strictResult['error']['code']);
        self::assertStringContainsString('kaboom strict', $strictResult['error']['message']);
    }

    public function testAddToolsFromToolRegistryPrefixesFiltersAndAwaitsPromises(): void
    {
        $registry = new ToolRegistry();
        $registry->register(new Tool('add', 'Add', ['type' => 'object', 'properties' => ['a' => ['type' => 'number'], 'b' => ['type' => 'number']]]), static function (array $args): string {
            return (string) (((int) ($args['a'] ?? 0)) + ((int) ($args['b'] ?? 0)));
        });
        $registry->register(new Tool('async_echo', 'Async echo', ['type' => 'object', 'properties' => ['v' => ['type' => 'string']]]), static function (array $args) {
            return Promise::value('async:'.($args['v'] ?? ''));
        });
        $registry->register(new Tool('skip', 'Skip', ['type' => 'object', 'properties' => []]), static function (): string {
            return 'skip';
        });

        $server = new McpServer();
        self::assertSame(2, $server->addToolsFrom($registry, ['prefix' => 'p_', 'exclude' => ['skip']]));
        self::assertSame(2, count($server->toolNames()));
        self::assertArrayHasKey('p_add', $server->toolNames());
        self::assertArrayNotHasKey('p_skip', $server->toolNames());
        self::assertArrayNotHasKey('skip', $server->toolNames());

        $add = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'p_add', 'arguments' => ['a' => 2, 'b' => 5]]]);
        self::assertSame('7', $add['result']['content'][0]['text']);
        $async = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'p_async_echo', 'arguments' => ['v' => 'x']]]);
        self::assertSame('async:x', $async['result']['content'][0]['text']);

        $onlyServer = new McpServer();
        self::assertSame(1, $onlyServer->addToolsFrom($registry, ['only' => ['skip']]));
        self::assertSame(['skip' => 'Skip'], $onlyServer->toolNames());
    }

    public function testResourcesListReadAndNormalization(): void
    {
        $server = new McpServer();
        $server->addResource('file:///a.txt', 'a', static function (): string {
            return 'alpha';
        }, 'text/plain', 'First resource');
        $server->addResource('mem://blob', 'blob', static function (): McpResourceContent {
            return new McpResourceContent('mem://blob', 'application/octet-stream', null, base64_encode("\x00\x01"));
        });
        $server->addResource('multi://x', 'multi', static function (): array {
            return [
                ['uri' => 'multi://x/1', 'mimeType' => 'text/plain', 'text' => 'one'],
                new McpResourceContent('multi://x/2', 'text/markdown', '# two'),
            ];
        });
        $server->addResource('bad://throws', 'bad', static function (): string {
            throw new \RuntimeException('loader failed');
        });

        $list = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/list']);
        self::assertCount(4, $list['result']['resources']);
        self::assertSame([
            'uri' => 'file:///a.txt',
            'name' => 'a',
            'description' => 'First resource',
            'mimeType' => 'text/plain',
        ], $list['result']['resources'][0]);
        self::assertSame(['uri' => 'mem://blob', 'name' => 'blob'], $list['result']['resources'][1]);

        $read = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/read', 'params' => ['uri' => 'file:///a.txt']]);
        self::assertSame([['uri' => 'file:///a.txt', 'mimeType' => 'text/plain', 'text' => 'alpha']], $read['result']['contents']);

        $blob = $server->handle(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'resources/read', 'params' => ['uri' => 'mem://blob']]);
        self::assertSame(base64_encode("\x00\x01"), $blob['result']['contents'][0]['blob']);
        self::assertSame('application/octet-stream', $blob['result']['contents'][0]['mimeType']);
        self::assertArrayNotHasKey('text', $blob['result']['contents'][0]);

        $multi = $server->handle(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'resources/read', 'params' => ['uri' => 'multi://x']]);
        self::assertCount(2, $multi['result']['contents']);
        self::assertSame('multi://x/1', $multi['result']['contents'][0]['uri']);
        self::assertSame('# two', $multi['result']['contents'][1]['text']);
        self::assertSame('text/markdown', $multi['result']['contents'][1]['mimeType']);

        $unknown = $server->handle(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'resources/read', 'params' => ['uri' => 'nope://']]);
        self::assertSame(-32602, $unknown['error']['code']);
        $missing = $server->handle(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'resources/read', 'params' => []]);
        self::assertSame(-32602, $missing['error']['code']);
        $bad = $server->handle(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'resources/read', 'params' => ['uri' => 'bad://throws']]);
        self::assertSame(-32603, $bad['error']['code']);
        self::assertStringContainsString('loader failed', $bad['error']['message']);

        try {
            $server->addResource('   ', 'x', static function (): string {
                return '';
            });
            self::fail('blank resource uri must throw');
        } catch (McpException $e) {
            self::assertStringContainsString('uri', $e->getMessage());
        }
    }

    public function testPromptsListGetAndRendererShapes(): void
    {
        $server = new McpServer();
        $server->addPrompt('greet', 'Greets someone', static function (array $arguments): string {
            return 'Hello '.($arguments['name'] ?? 'world');
        }, [['name' => 'name', 'description' => 'Who to greet', 'required' => true], ['name' => 'style']]);
        $server->addPrompt('two', 'Two messages', static function (): array {
            return [
                ['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Hi']],
                ['role' => 'assistant', 'text' => 'Hello!'],
            ];
        });
        $server->addPrompt('object_result', 'Returns McpPromptResult', static function (): McpPromptResult {
            return new McpPromptResult('From result', [
                new McpPromptMessage('system', ['type' => 'text', 'text' => 'Sys']),
                new McpPromptMessage('user', ['type' => 'text', 'text' => 'Usr']),
            ]);
        });
        $server->addPrompt('bad', 'Throws', static function (): string {
            throw new \RuntimeException('render failed');
        });

        $list = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'prompts/list']);
        self::assertCount(4, $list['result']['prompts']);
        self::assertSame(['name' => 'greet', 'description' => 'Greets someone'], array_slice($list['result']['prompts'][0], 0, 2));
        self::assertSame([
            ['name' => 'name', 'description' => 'Who to greet', 'required' => true],
            ['name' => 'style', 'required' => false],
        ], $list['result']['prompts'][0]['arguments']);

        $greet = $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'prompts/get', 'params' => ['name' => 'greet', 'arguments' => ['name' => 'Bob']]]);
        self::assertSame('Greets someone', $greet['result']['description']);
        self::assertSame([['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Hello Bob']]], $greet['result']['messages']);

        $two = $server->handle(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'prompts/get', 'params' => ['name' => 'two']]);
        self::assertCount(2, $two['result']['messages']);
        self::assertSame('assistant', $two['result']['messages'][1]['role']);
        self::assertSame('Hello!', $two['result']['messages'][1]['content']['text']);

        $object = $server->handle(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'prompts/get', 'params' => ['name' => 'object_result']]);
        self::assertSame('From result', $object['result']['description']);
        self::assertCount(2, $object['result']['messages']);
        self::assertSame('system', $object['result']['messages'][0]['role']);
        self::assertSame('Sys', $object['result']['messages'][0]['content']['text']);

        $unknown = $server->handle(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'prompts/get', 'params' => ['name' => 'missing']]);
        self::assertSame(-32602, $unknown['error']['code']);
        $missing = $server->handle(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'prompts/get', 'params' => []]);
        self::assertSame(-32602, $missing['error']['code']);
        $bad = $server->handle(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'prompts/get', 'params' => ['name' => 'bad']]);
        self::assertSame(-32603, $bad['error']['code']);
        self::assertStringContainsString('render failed', $bad['error']['message']);
    }

    public function testHttpEndpointHandlesRequestsNotificationsBatchesAndErrors(): void
    {
        $server = new McpServer(['name' => 'http-server']);
        $server->tool('echo', 'Echo', ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]], static function (array $args): string {
            return (string) ($args['text'] ?? '');
        });
        $http = new McpServerHttp($server);

        $post = static function (string $body) use ($http) {
            return $http->handle(new HttpRequest('POST', '/mcp', ['Content-Type' => 'application/json'], $body));
        };

        $init = $post((string) json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18'],
        ]));
        self::assertSame(200, $init->status());
        self::assertSame('application/json', $init->header('content-type'));
        $decoded = json_decode($init->body(), true);
        self::assertSame(1, $decoded['id']);
        self::assertSame('2025-06-18', $decoded['result']['protocolVersion']);
        self::assertSame(['name' => 'http-server', 'version' => '1.0.0'], $decoded['result']['serverInfo']);

        $notification = $post((string) json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
        self::assertSame(202, $notification->status());
        self::assertSame('', $notification->body());

        $call = $post((string) json_encode([
            'jsonrpc' => '2.0',
            'id' => 'call-1',
            'method' => 'tools/call',
            'params' => ['name' => 'echo', 'arguments' => ['text' => 'over http']],
        ]));
        self::assertSame(200, $call->status());
        $callDecoded = json_decode($call->body(), true);
        self::assertSame('call-1', $callDecoded['id']);
        self::assertSame('over http', $callDecoded['result']['content'][0]['text']);

        $batch = $post((string) json_encode([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 'b', 'method' => 'tools/call', 'params' => ['name' => 'echo', 'arguments' => ['text' => 'batch']]],
        ]));
        self::assertSame(200, $batch->status());
        $batchDecoded = json_decode($batch->body(), true);
        self::assertCount(2, $batchDecoded);
        self::assertSame(1, $batchDecoded[0]['id']);
        self::assertSame('b', $batchDecoded[1]['id']);
        self::assertSame('batch', $batchDecoded[1]['result']['content'][0]['text']);

        $notificationsOnly = $post((string) json_encode([
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => ['requestId' => 1]],
        ]));
        self::assertSame(202, $notificationsOnly->status());
        self::assertSame('', $notificationsOnly->body());

        $get = $http->handle(new HttpRequest('GET', '/mcp'));
        self::assertSame(405, $get->status());
        self::assertSame('POST', $get->header('allow'));
        self::assertSame(-32600, json_decode($get->body(), true)['error']['code']);

        $invalidJson = $post('{not json');
        self::assertSame(400, $invalidJson->status());
        self::assertSame(-32700, json_decode($invalidJson->body(), true)['error']['code']);

        $emptyBody = $post('   ');
        self::assertSame(400, $emptyBody->status());
        self::assertSame(-32700, json_decode($emptyBody->body(), true)['error']['code']);

        $emptyBatch = $post('[]');
        self::assertSame(400, $emptyBatch->status());
        self::assertSame(-32600, json_decode($emptyBatch->body(), true)['error']['code']);

        $notARequest = $post('{"foo":"bar"}');
        self::assertSame(200, $notARequest->status());
        $notARequestDecoded = json_decode($notARequest->body(), true);
        self::assertSame(-32600, $notARequestDecoded['error']['code']);
        self::assertNull($notARequestDecoded['id']);

        $raw = $http->handleRaw('POST', (string) json_encode(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'ping']));
        self::assertSame(200, $raw->status());
        self::assertSame(9, json_decode($raw->body(), true)['id']);

        self::assertFalse(McpServer::isBatchMessage(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']));
        self::assertTrue(McpServer::isBatchMessage([['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']]));
        self::assertFalse(McpServer::isBatchMessage([]));
    }

    public function testServeLoopHandlesSingleBatchParseErrorAndEof(): void
    {
        $server = new McpServer();
        $server->tool('echo', 'Echo', ['type' => 'object', 'properties' => []], static function (): string {
            return 'ok';
        });

        $transport = new McpServerFakeTransport([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'],
            [
                ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'echo']],
                ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ],
            new McpException('bad line'),
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
        ]);
        $errors = [];
        $server->serve($transport, static function (\Throwable $e) use (&$errors): void {
            $errors[] = $e->getMessage();
        });

        self::assertCount(3, $transport->sent);
        self::assertSame(1, $transport->sent[0]['id']);
        self::assertSame('{}', json_encode($transport->sent[0]['result']));
        self::assertIsArray($transport->sent[1]);
        self::assertCount(1, $transport->sent[1]);
        self::assertSame(2, $transport->sent[1][0]['id']);
        self::assertSame('ok', $transport->sent[1][0]['result']['content'][0]['text']);
        self::assertSame(-32700, $transport->sent[2]['error']['code']);
        self::assertStringContainsString('bad line', $transport->sent[2]['error']['message']);
        self::assertSame(['bad line'], $errors);
        self::assertTrue($transport->eof());
    }

    public function testStdioEndToEndWithMcpClient(): void
    {
        $client = McpClient::stdio(
            [PHP_BINARY, __DIR__.'/fixtures/mcp-relay-server.php'],
            ['timeout' => 8.0]
        );

        try {
            $info = $client->initialize();
            self::assertSame('2025-06-18', $info['protocolVersion']);
            self::assertSame(['name' => 'relay-fixture-server', 'version' => '1.2.3'], $info['serverInfo']);
            self::assertArrayHasKey('tools', $info['capabilities']);
            self::assertArrayHasKey('resources', $info['capabilities']);
            self::assertArrayHasKey('prompts', $info['capabilities']);

            $tools = $client->listTools();
            $names = array_map(static function ($tool): string {
                return $tool->name;
            }, $tools);
            self::assertContains('echo', $names);
            self::assertContains('json_data', $names);
            self::assertContains('fail_tool', $names);
            self::assertContains('error_result', $names);
            self::assertContains('app_reg_add', $names);
            self::assertNotContains('skip_me', $names);
            self::assertNotContains('app_skip_me', $names);

            $echo = $client->callTool('echo', ['text' => 'hello server']);
            self::assertSame('hello server', $echo->text());
            self::assertFalse($echo->isError);

            $json = $client->callTool('json_data');
            self::assertSame('{"ok":true,"items":[1,2,3]}', $json->text());

            $failed = $client->callTool('fail_tool');
            self::assertTrue($failed->isError);
            self::assertStringContainsString('tool blew up', $failed->text());

            $errorResult = $client->callTool('error_result');
            self::assertTrue($errorResult->isError);
            self::assertSame('bad input', $errorResult->text());

            $added = $client->callTool('app_reg_add', ['a' => 4, 'b' => 6]);
            self::assertSame('10', $added->text());

            $resources = $client->listResources();
            self::assertCount(2, $resources);
            self::assertSame('file:///readme', $resources[0]->uri);
            self::assertSame('text/plain', $resources[0]->mimeType);

            $contents = $client->readResource('file:///readme');
            self::assertCount(1, $contents);
            self::assertTrue($contents[0]->isText());
            self::assertSame('hello resource', $contents[0]->asString());

            $blob = $client->readResource('mem://blob');
            self::assertSame(base64_encode("\x00\x01"), $blob[0]->blob);
            self::assertSame('application/octet-stream', $blob[0]->mimeType);

            $prompts = $client->listPrompts();
            $promptNames = array_map(static function ($prompt): string {
                return $prompt->name;
            }, $prompts);
            self::assertSame(['greet', 'chat'], $promptNames);
            self::assertSame('name', $prompts[0]->arguments[0]['name']);
            self::assertTrue($prompts[0]->arguments[0]['required']);

            $greeting = $client->getPrompt('greet', ['name' => 'Ada']);
            self::assertSame('Hello Ada', $greeting->messages[0]->text());
            self::assertSame('user', $greeting->messages[0]->role);

            $chat = $client->getPrompt('chat');
            self::assertCount(2, $chat->messages);
            self::assertSame('Hi', $chat->messages[0]->text());
            self::assertSame('Hello!', $chat->messages[1]->text());

            try {
                $client->callTool('missing_tool');
                self::fail('unknown tool must surface as an MCP error');
            } catch (McpException $e) {
                self::assertSame(-32602, $e->rpcCode());
                self::assertStringContainsString('Unknown tool: missing_tool', $e->getMessage());
            }
        } finally {
            $client->close();
        }
    }
}

/**
 * In-memory McpServerTransport for exercising McpServer::serve().
 */
final class McpServerFakeTransport implements McpServerTransport
{
    /** @var list<array<int|string, mixed>> */
    public array $sent = [];

    /** @var list<array<string, mixed>|\Throwable> */
    private array $incoming;

    private bool $closed = false;

    /**
     * @param list<array<string, mixed>|\Throwable> $incoming
     */
    public function __construct(array $incoming)
    {
        $this->incoming = array_values($incoming);
    }

    public function receive(float $timeoutSeconds): ?array
    {
        if ($this->incoming === []) {
            return null;
        }
        $next = array_shift($this->incoming);
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    public function send(array $message): void
    {
        $this->sent[] = $message;
    }

    public function eof(): bool
    {
        return $this->incoming === [];
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
