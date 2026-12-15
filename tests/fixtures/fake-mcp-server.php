<?php

declare(strict_types=1);

/**
 * Minimal stdio MCP server used by McpClientTest.
 *
 * Speaks newline-delimited JSON-RPC 2.0 on STDIN/STDOUT and implements only
 * what the client's Phase 1 covers: initialize, notifications/initialized,
 * tools/list, tools/call. It writes a startup line to STDERR and one JSON line
 * per response to STDOUT, exactly like a well-behaved real server.
 *
 * Tools:
 *   get_weather(city)  -> "{$city}: 晴 28C"
 *   add(a, b)          -> decimal sum
 *   fail_tool()        -> result with isError=true
 *
 * Pass --garbage to emit a non-JSON line on STDOUT first (protocol violation
 * test); pass --slow to stall for two seconds before reading requests (client
 * timeout test).
 */

$garbage = in_array('--garbage', $argv, true);
$slow = in_array('--slow', $argv, true);

fwrite(STDERR, "fake-mcp-server starting\n");

if ($slow) {
    usleep(2000000);
}

if ($garbage) {
    fwrite(STDOUT, "this is not json\n");
    fflush(STDOUT);
}

$tools = [
    [
        'name' => 'get_weather',
        'description' => 'Get the weather of a city',
        'inputSchema' => [
            'type' => 'object',
            'properties' => ['city' => ['type' => 'string']],
            'required' => ['city'],
        ],
    ],
    [
        'name' => 'add',
        'description' => 'Add two numbers',
        'inputSchema' => [
            'type' => 'object',
            'properties' => ['a' => ['type' => 'number'], 'b' => ['type' => 'number']],
            'required' => ['a', 'b'],
        ],
    ],
    [
        'name' => 'fail_tool',
        'description' => 'Always fails with isError=true',
        'inputSchema' => ['type' => 'object', 'properties' => []],
    ],
];

$write = static function (array $message): void {
    $encoded = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    fwrite(STDOUT, ($encoded === false ? '{}' : $encoded)."\n");
    fflush(STDOUT);
};

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') {
        continue;
    }
    $message = json_decode($line, true);
    if (! is_array($message)) {
        continue;
    }

    $id = $message['id'] ?? null;
    $method = isset($message['method']) && is_string($message['method']) ? $message['method'] : '';
    $params = isset($message['params']) && is_array($message['params']) ? $message['params'] : [];

    if ($id === null) {
        continue; // notification (notifications/initialized)
    }

    if ($method === 'initialize') {
        $requested = isset($params['protocolVersion']) && is_string($params['protocolVersion'])
            ? $params['protocolVersion']
            : '2025-06-18';
        $write([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'protocolVersion' => $requested,
                'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'fake-mcp', 'version' => '1.0.0'],
            ],
        ]);
        continue;
    }

    if ($method === 'tools/list') {
        $write([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => ['tools' => $tools],
        ]);
        continue;
    }

    if ($method === 'tools/call') {
        $name = isset($params['name']) && is_string($params['name']) ? $params['name'] : '';
        $arguments = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];

        if ($name === 'get_weather') {
            $city = isset($arguments['city']) ? (string) $arguments['city'] : 'unknown';
            $write([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => ['content' => [['type' => 'text', 'text' => $city.': 晴 28C']]],
            ]);
            continue;
        }

        if ($name === 'add') {
            $sum = (float) ($arguments['a'] ?? 0) + (float) ($arguments['b'] ?? 0);
            $write([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => ['content' => [['type' => 'text', 'text' => (string) $sum]]],
            ]);
            continue;
        }

        if ($name === 'fail_tool') {
            $write([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'isError' => true,
                    'content' => [['type' => 'text', 'text' => 'boom from fail_tool']],
                ],
            ]);
            continue;
        }

        $write([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => -32602, 'message' => 'Unknown tool: '.$name],
        ]);
        continue;
    }

    $write([
        'jsonrpc' => '2.0',
        'id' => $id,
        'error' => ['code' => -32601, 'message' => 'Method not found: '.$method],
    ]);
}
