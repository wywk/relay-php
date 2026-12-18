<?php

declare(strict_types=1);

/**
 * Child-process MCP server fixture built with Relay\Mcp\McpServer, used by
 * McpServerTest to verify the full stdio round-trip against McpClient.
 */

require __DIR__.'/../../vendor/autoload.php';

use Relay\Agent\ToolRegistry;
use Relay\DTO\Tool;
use Relay\Mcp\McpResourceContent;
use Relay\Mcp\McpServer;
use Relay\Mcp\McpToolResult;
use Relay\Mcp\StdioServerTransport;

$server = new McpServer([
    'name' => 'relay-fixture-server',
    'version' => '1.2.3',
    'instructions' => 'Fixture server built with Relay McpServer.',
]);

$server->tool(
    'echo',
    'Echo text back',
    [
        'type' => 'object',
        'properties' => ['text' => ['type' => 'string']],
        'required' => ['text'],
    ],
    static function (array $arguments): string {
        return (string) ($arguments['text'] ?? '');
    }
);

$server->tool(
    'json_data',
    'Return a structured result',
    ['type' => 'object', 'properties' => []],
    static function (): array {
        return ['ok' => true, 'items' => [1, 2, 3]];
    }
);

$server->tool(
    'fail_tool',
    'Always throws',
    ['type' => 'object', 'properties' => []],
    static function (): string {
        throw new RuntimeException('tool blew up');
    }
);

$server->tool(
    'error_result',
    'Returns an isError result',
    ['type' => 'object', 'properties' => []],
    static function (): McpToolResult {
        return new McpToolResult([['type' => 'text', 'text' => 'bad input']], true, ['field' => 'x']);
    }
);

$registry = new ToolRegistry();
$registry->register(
    new Tool('reg_add', 'Add two numbers', [
        'type' => 'object',
        'properties' => ['a' => ['type' => 'number'], 'b' => ['type' => 'number']],
        'required' => ['a', 'b'],
    ]),
    static function (array $arguments): string {
        return (string) (((float) ($arguments['a'] ?? 0)) + ((float) ($arguments['b'] ?? 0)));
    }
);
$registry->register(
    new Tool('skip_me', 'Registry tool excluded from the server', ['type' => 'object', 'properties' => []]),
    static function (): string {
        return 'should not be registered';
    }
);
$server->addToolsFrom($registry, ['prefix' => 'app_', 'exclude' => ['skip_me']]);

$server->addResource(
    'file:///readme',
    'readme',
    static function (): string {
        return 'hello resource';
    },
    'text/plain',
    'Fixture text resource'
);
$server->addResource(
    'mem://blob',
    'blob',
    static function (): McpResourceContent {
        return new McpResourceContent('mem://blob', 'application/octet-stream', null, base64_encode("\x00\x01"));
    }
);

$server->addPrompt(
    'greet',
    'Greeting prompt',
    static function (array $arguments): string {
        return 'Hello '.($arguments['name'] ?? 'world');
    },
    [['name' => 'name', 'description' => 'Who to greet', 'required' => true]]
);
$server->addPrompt(
    'chat',
    'Two-message prompt',
    static function (): array {
        return [
            ['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Hi']],
            ['role' => 'assistant', 'content' => ['type' => 'text', 'text' => 'Hello!']],
        ];
    }
);

$server->serve(new StdioServerTransport());
