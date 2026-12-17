<?php

declare(strict_types=1);

/**
 * Minimal MCP Streamable HTTP fixture server for McpPhase2Test (php -S router).
 *
 * Requires Authorization: Bearer test-token and, after initialize, a matching
 * Mcp-Session-Id header plus MCP-Protocol-Version.
 *
 * Methods:
 *  - initialize  -> JSON response, Mcp-Session-Id: sess-relay-1
 *  - tools/list  -> SSE stream: data frame with notifications/tools/list_changed,
 *                   then the JSON-RPC response with [get_time]
 *  - tools/call  -> get_time (JSON text), long (SSE progress notifications +
 *                   result), fail (JSON-RPC error -32602)
 *  - resources/list, resources/read, prompts/list, prompts/get
 *  - notifications (no id) -> 202 Accepted
 *  - DELETE -> 204
 */

function emit_json(array $message, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function emit_sse(array $messages): void
{
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    foreach ($messages as $message) {
        echo 'data: '.json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
    }
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path !== '/mcp') {
    http_response_code(404);
    echo 'not found';
    return;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'DELETE') {
    http_response_code(204);
    return;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer test-token') {
        emit_json(['error' => 'unauthorized'], 401);
        return;
    }
    if (($_SERVER['HTTP_MCP_SESSION_ID'] ?? '') !== 'sess-relay-1'
        || ($_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '') !== '2025-06-18'
    ) {
        emit_json(['error' => 'missing session id or protocol version'], 400);
        return;
    }
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    $lastEventId = $_SERVER['HTTP_LAST_EVENT_ID'] ?? '';
    if ($lastEventId === '7') {
        echo "id: 8\n";
        echo 'data: '.json_encode([
            'jsonrpc' => '2.0',
            'id' => 77,
            'method' => 'roots/list',
            'params' => [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
    } else {
        echo "id: 7\n";
        echo 'data: '.json_encode([
            'jsonrpc' => '2.0',
            'method' => 'notifications/message',
            'params' => ['level' => 'info', 'data' => 'hello from GET SSE'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
    }
    return;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    return;
}

if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer test-token') {
    emit_json(['error' => 'unauthorized'], 401);
    return;
}

$message = json_decode((string) file_get_contents('php://input'), true);
if (! is_array($message)) {
    emit_json(['error' => 'bad json'], 400);
    return;
}

$id = $message['id'] ?? null;
$method = isset($message['method']) && is_string($message['method']) ? $message['method'] : '';
$params = isset($message['params']) && is_array($message['params']) ? $message['params'] : [];

if ($id === null) {
    http_response_code(202);
    return;
}

// A response to a server-initiated request (id + result/error, no method).
if (isset($message['result']) || isset($message['error'])) {
    if ($method === '' && ($_SERVER['HTTP_MCP_SESSION_ID'] ?? '') !== 'sess-relay-1') {
        emit_json(['error' => 'missing session id'], 400);
        return;
    }
    http_response_code(202);
    return;
}

if ($method !== 'initialize') {
    if (($_SERVER['HTTP_MCP_SESSION_ID'] ?? '') !== 'sess-relay-1') {
        emit_json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32600, 'message' => 'missing session id']], 400);
        return;
    }
    if (($_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '') !== '2025-06-18') {
        emit_json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32600, 'message' => 'missing protocol version']], 400);
        return;
    }
}

if ($method === 'initialize') {
    header('Mcp-Session-Id: sess-relay-1');
    emit_json([
        'jsonrpc' => '2.0',
        'id' => $id,
        'result' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => ['tools' => new stdClass(), 'resources' => new stdClass(), 'prompts' => new stdClass()],
            'serverInfo' => ['name' => 'mcp-http-fixture', 'version' => '1.0.0'],
        ],
    ]);
    return;
}

if ($method === 'tools/list') {
    emit_sse([
        ['jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed'],
        [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'tools' => [[
                    'name' => 'get_time',
                    'description' => 'Current time',
                    'inputSchema' => ['type' => 'object', 'properties' => []],
                ]],
            ],
        ],
    ]);
    return;
}

if ($method === 'tools/call') {
    $name = isset($params['name']) && is_string($params['name']) ? $params['name'] : '';

    if ($name === 'long') {
        $token = $params['_meta']['progressToken'] ?? 'unknown';
        emit_sse([
            ['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => ['progressToken' => $token, 'progress' => 50, 'total' => 100]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => ['progressToken' => $token, 'progress' => 100, 'total' => 100]],
            ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => 'long done']]]],
        ]);
        return;
    }

    if ($name === 'fail') {
        emit_json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => 'Tool fail not allowed']]);
        return;
    }

    emit_json([
        'jsonrpc' => '2.0',
        'id' => $id,
        'result' => ['content' => [['type' => 'text', 'text' => '12:00']]],
    ]);
    return;
}

if ($method === 'resources/list') {
    emit_json([
        'jsonrpc' => '2.0',
        'id' => $id,
        'result' => ['resources' => [
            ['uri' => 'file:///readme', 'name' => 'Readme', 'description' => 'Demo', 'mimeType' => 'text/plain'],
        ]],
    ]);
    return;
}

if ($method === 'resources/read') {
    emit_json([
        'jsonrpc' => '2.0',
        'id' => $id,
        'result' => ['contents' => [
            ['uri' => $params['uri'] ?? '', 'mimeType' => 'text/plain', 'text' => 'hello resource'],
        ]],
    ]);
    return;
}

if ($method === 'prompts/list') {
    emit_json([
        'jsonrpc' => '2.0',
        'id' => $id,
        'result' => ['prompts' => [[
            'name' => 'greet',
            'description' => 'Greeting prompt',
            'arguments' => [['name' => 'name', 'description' => 'Who to greet', 'required' => true]],
        ]]],
    ]);
    return;
}

if ($method === 'prompts/get') {
    $name = $params['arguments']['name'] ?? 'world';
    emit_json([
        'jsonrpc' => '2.0',
        'id' => $id,
        'result' => [
            'description' => 'Greeting',
            'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Hello '.$name]]],
        ],
    ]);
    return;
}

emit_json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found: '.$method]]);
