<?php

declare(strict_types=1);

/**
 * Tiny MCP (stdio, JSON-RPC 2.0) demo server used by examples/mcp-tools.php.
 *
 * It is NOT a general-purpose MCP server — it only implements the Phase 1
 * surface Relay's client speaks: initialize, notifications/initialized,
 * tools/list and tools/call. Logs go to STDERR; STDOUT carries one JSON-RPC
 * message per line, as the MCP stdio transport requires.
 */

fwrite(STDERR, "mcp-demo-server ready\n");

$tools = [
    [
        'name' => 'get_weather',
        'description' => 'Query the weather of a city',
        'inputSchema' => [
            'type' => 'object',
            'properties' => ['city' => ['type' => 'string', 'description' => 'City name']],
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
];

$send = static function (array $message): void {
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
        continue;
    }

    if ($method === 'initialize') {
        $send([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'protocolVersion' => isset($params['protocolVersion']) ? $params['protocolVersion'] : '2025-06-18',
                'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'relay-mcp-demo', 'version' => '1.0.0'],
            ],
        ]);
        continue;
    }

    if ($method === 'tools/list') {
        $send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => $tools]]);
        continue;
    }

    if ($method === 'tools/call') {
        $name = isset($params['name']) && is_string($params['name']) ? $params['name'] : '';
        $arguments = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];

        if ($name === 'get_weather') {
            $city = isset($arguments['city']) ? (string) $arguments['city'] : 'unknown';
            $send([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => ['content' => [['type' => 'text', 'text' => $city.' 今天 28°C、晴']]],
            ]);
            continue;
        }

        if ($name === 'add') {
            $sum = (float) ($arguments['a'] ?? 0) + (float) ($arguments['b'] ?? 0);
            $send([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => ['content' => [['type' => 'text', 'text' => '结果：'.$sum]]],
            ]);
            continue;
        }

        $send([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => -32602, 'message' => 'Unknown tool: '.$name],
        ]);
        continue;
    }

    $send([
        'jsonrpc' => '2.0',
        'id' => $id,
        'error' => ['code' => -32601, 'message' => 'Method not found: '.$method],
    ]);
}
