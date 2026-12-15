<?php

declare(strict_types=1);

/**
 * MCP tool bridge example — fully offline, no API key required.
 *
 * A fake model (Guzzle MockHandler) asks for two tools in one turn. The tools
 * are not hand-written handlers: they come from a real MCP server running as a
 * child process over stdio (examples/mcp-demo-server.php), discovered through
 * `tools/list` and invoked through `tools/call` by Relay's MCP client.
 *
 * Run with: php examples/mcp-tools.php
 *
 * Production: point McpClient::stdio() at any MCP server, e.g.
 *   McpClient::stdio(['npx', '-y', '@modelcontextprotocol/server-filesystem', '/tmp']);
 * and swap the MockHandler for a real provider (AI::preset(...)->agent()).
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Relay\Agent\AgentRunner;
use Relay\Mcp\McpClient;
use Relay\Mcp\McpToolBridge;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

function reply(string $content): Response
{
    return new Response(200, [], json_encode([
        'id' => 'chatcmpl-demo',
        'model' => 'deepseek-chat',
        'choices' => [[
            'index' => 0,
            'finish_reason' => 'stop',
            'message' => ['role' => 'assistant', 'content' => $content],
        ]],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

function toolCalls(array $calls): Response
{
    return new Response(200, [], json_encode([
        'id' => 'chatcmpl-demo',
        'model' => 'deepseek-chat',
        'choices' => [[
            'index' => 0,
            'finish_reason' => 'tool_calls',
            'message' => [
                'role' => 'assistant',
                'content' => '',
                'tool_calls' => array_map(static function (array $call): array {
                    return [
                        'id' => $call['id'],
                        'type' => 'function',
                        'function' => [
                            'name' => $call['name'],
                            'arguments' => json_encode($call['args'], JSON_UNESCAPED_UNICODE),
                        ],
                    ];
                }, $calls),
            ],
        ]],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

// 1. Launch the MCP server as a child process over stdio.
$mcp = McpClient::stdio([PHP_BINARY, __DIR__.'/mcp-demo-server.php'], ['timeout' => 5.0]);

try {
    $bridge = new McpToolBridge($mcp);

    // 2. Discover tools through the MCP handshake + tools/list.
    echo "--- MCP tools discovered ---\n";
    foreach ($bridge->tools() as $tool) {
        $required = $tool->parameters['required'] ?? [];
        echo sprintf(
            "  %s(%s) — %s\n",
            $tool->name,
            implode(', ', $required),
            $tool->description
        );
    }

    // 3. Fake model: one turn with two tool calls, then a final answer.
    $mock = new MockHandler([
        toolCalls([
            ['id' => 'call_1', 'name' => 'get_weather', 'args' => ['city' => '北京']],
            ['id' => 'call_2', 'name' => 'add', 'args' => ['a' => 2, 'b' => 40]],
        ]),
        reply('北京今天 28°C、晴；2 + 40 = 42。两个结果都来自 MCP server。'),
    ]);
    $relay = (new Relay(0, 0))->addProvider(
        new OpenAICompatibleProvider('deepseek', 'demo-key', 'https://api.deepseek.com/v1', new GuzzleClient([
            'handler' => HandlerStack::create($mock),
        ]))
    );

    // 4. Register every MCP tool on the agent in one call.
    //    Options: 'prefix' => 'mcp_', 'only' => [...], 'exclude' => [...]
    $agent = new AgentRunner($relay, ['deepseek'], 'deepseek-chat', null, ['max_turns' => 5]);
    $registered = $bridge->register($agent);
    echo "\nRegistered {$registered} MCP tool(s) on the agent.\n\n";

    // 5. Run: the agent loop calls tools/call on the live server and feeds
    //    the flattened text back to the model.
    echo "--- Run ---\n";
    $result = $agent->run('北京今天天气怎么样？顺便算一下 2 + 40。');

    echo 'stop_reason: '.$result->stopReason.PHP_EOL;
    echo 'turns: '.$result->turns.PHP_EOL;
    foreach ($result->toolCalls as $i => $call) {
        echo "  {$call->name}({$call->arguments}) => {$result->toolResults[$i]}\n";
    }
    echo 'answer: '.$result->answer.PHP_EOL;
} finally {
    // 6. Always close: this sends EOF to stdin, then terminates the server
    //    process so no child is left behind.
    $mcp->close();
}

echo "\nServer closed. Production usage: McpClient::stdio(['npx', '-y', '<server-package>', ...]).\n";
