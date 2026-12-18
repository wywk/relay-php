<?php

declare(strict_types=1);

/**
 * MCP server example — fully offline, no API key required.
 *
 * Builds a Relay McpServer exposing a ToolRegistry tool, an inline tool, a
 * static resource and a prompt. By default it demonstrates the Streamable
 * HTTP endpoint (McpServerHttp) by feeding it JSON-RPC messages in-process;
 * pass --stdio to run it as a real stdio MCP server instead:
 *
 *     php examples/mcp-server.php --stdio
 *
 * Then point any MCP client (Claude Desktop, Cursor, Relay's McpClient) at
 * `php /path/to/examples/mcp-server.php --stdio`.
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Agent\ToolRegistry;
use Relay\DTO\Tool;
use Relay\Mcp\McpServer;
use Relay\Mcp\McpServerHttp;
use Relay\Mcp\StdioServerTransport;

$registry = new ToolRegistry();
$registry->register(
    new Tool('calc', 'Multiply two numbers', [
        'type' => 'object',
        'properties' => ['a' => ['type' => 'number'], 'b' => ['type' => 'number']],
        'required' => ['a', 'b'],
    ]),
    static function (array $arguments): string {
        return (string) (((float) ($arguments['a'] ?? 0)) * ((float) ($arguments['b'] ?? 0)));
    }
);

$server = new McpServer([
    'name' => 'relay-demo-server',
    'version' => '1.0.0',
    'instructions' => 'Demo MCP server built with Relay. Use echo and demo_calc.',
]);

// Publish the whole Relay ToolRegistry, prefixed with "demo_".
$server->addToolsFrom($registry, ['prefix' => 'demo_']);

$server->tool(
    'echo',
    'Echo text back',
    ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text']],
    static function (array $arguments): string {
        return (string) ($arguments['text'] ?? '');
    }
);

$server->addResource(
    'file:///welcome.txt',
    'welcome',
    static function (): string {
        return 'Welcome to the Relay MCP server demo.';
    },
    'text/plain',
    'Static welcome text'
);

$server->addPrompt(
    'summarize',
    'Ask the model to summarize text in one sentence',
    static function (array $arguments): string {
        return 'Summarize this in one sentence: '.($arguments['text'] ?? '');
    },
    [['name' => 'text', 'description' => 'Text to summarize', 'required' => true]]
);

// Real stdio server mode (blocks reading JSON-RPC lines until stdin closes).
if (($argv[1] ?? '') === '--stdio') {
    $server->serve(new StdioServerTransport());

    return;
}

$http = new McpServerHttp($server);
$send = static function (string $label, array $payload) use ($http): void {
    $response = $http->handleRaw('POST', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $body = $response->body();
    $decoded = $body === '' ? null : json_decode($body, true);
    $pretty = is_array($decoded)
        ? (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        : $body;
    echo $label.' -> HTTP '.$response->status()."\n".$pretty."\n\n";
};

$send('initialize', [
    'jsonrpc' => '2.0',
    'id' => 1,
    'method' => 'initialize',
    'params' => ['protocolVersion' => '2025-06-18'],
]);

$send('tools/list', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']);
$send('tools/call demo_calc', [
    'jsonrpc' => '2.0',
    'id' => 3,
    'method' => 'tools/call',
    'params' => ['name' => 'demo_calc', 'arguments' => ['a' => 6, 'b' => 7]],
]);
$send('resources/read file:///welcome.txt', [
    'jsonrpc' => '2.0',
    'id' => 4,
    'method' => 'resources/read',
    'params' => ['uri' => 'file:///welcome.txt'],
]);
$send('prompts/get summarize', [
    'jsonrpc' => '2.0',
    'id' => 5,
    'method' => 'prompts/get',
    'params' => ['name' => 'summarize', 'arguments' => ['text' => 'Relay is a framework-agnostic LLM client for PHP.']],
]);
$send('notifications/initialized', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

echo "Run as a real stdio server: php examples/mcp-server.php --stdio\n";
