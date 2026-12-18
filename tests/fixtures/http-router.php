<?php

declare(strict_types=1);

/**
 * Router for PHP's built-in server, used by HttpTransportTest to exercise
 * CurlTransport against a real socket (streaming and concurrency cannot be
 * faked with a mock handler).
 *
 * Started as: php -S 127.0.0.1:<port> tests/fixtures/http-router.php
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

$flushAll = static function (): void {
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
};

if ($path === '/redirect') {
    http_response_code(302);
    header('Location: /echo');

    return;
}

if ($path === '/fail') {
    http_response_code(429);
    header('Content-Type: application/json');
    header('Retry-After: 2');
    header('X-Request-Id: req_abc123');
    echo json_encode(['error' => 'rate limited', 'code' => 'rate_limit']);

    return;
}

if ($path === '/sse') {
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    $flushAll();

    foreach (['one', 'two', 'three'] as $i => $word) {
        echo 'data: '.json_encode(['i' => $i, 'word' => $word])."\n\n";
        $flushAll();
        usleep(40000);
    }

    echo "data: [DONE]\n\n";
    $flushAll();

    return;
}

if ($path === '/slow') {
    usleep(300000);
    header('Content-Type: application/json');
    echo json_encode(['slow' => true]);

    return;
}

if ($path === '/v1/chat/completions') {
    $request = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $model = $request['model'] ?? 'mock-model';

    if (! empty($request['stream'])) {
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        $flushAll();

        foreach (['Hel', 'lo', ' from', ' curl'] as $piece) {
            echo 'data: '.json_encode([
                'id' => 'chatcmpl-stream',
                'object' => 'chat.completion.chunk',
                'model' => $model,
                'choices' => [['index' => 0, 'delta' => ['content' => $piece], 'finish_reason' => null]],
            ])."\n\n";
            $flushAll();
            usleep(10000);
        }

        echo 'data: '.json_encode([
            'id' => 'chatcmpl-stream',
            'object' => 'chat.completion.chunk',
            'model' => $model,
            'choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 4, 'completion_tokens' => 4, 'total_tokens' => 8],
        ])."\n\n";
        echo "data: [DONE]\n\n";
        $flushAll();

        return;
    }

    header('Content-Type: application/json');
    echo json_encode([
        'id' => 'chatcmpl-1',
        'object' => 'chat.completion',
        'model' => $model,
        'choices' => [[
            'index' => 0,
            'message' => ['role' => 'assistant', 'content' => 'Hello from curl'],
            'finish_reason' => 'stop',
        ]],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3, 'total_tokens' => 8],
    ]);

    return;
}

if ($path === '/api' || strpos($path, '/api/') === 0) {
    header('Content-Type: application/json');
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($auth === '') {
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $auth = (string) $value;
                break;
            }
        }
    }
    echo json_encode([
        'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
        'path' => $path,
        'query' => $_GET,
        'authorization' => $auth,
        'x_trace' => $_SERVER['HTTP_X_TRACE'] ?? null,
        'content_type' => $_SERVER['CONTENT_TYPE'] ?? null,
        'body' => file_get_contents('php://input'),
    ]);

    return;
}

if ($path === '/mcp-plain' || $path === '/mcp-auth') {
    header('Content-Type: application/json');
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($authHeader === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $authHeader = (string) $value;
                break;
            }
        }
    }
    if ($path === '/mcp-auth' && $authHeader !== 'Bearer at-2') {
        http_response_code(401);
        header('WWW-Authenticate: Bearer error="invalid_token"');
        echo json_encode(['error' => 'invalid_token']);

        return;
    }

    $request = json_decode((string) file_get_contents('php://input'), true);
    if (! is_array($request)) {
        http_response_code(400);
        echo json_encode(['error' => 'bad json']);

        return;
    }
    $method = $request['method'] ?? '';
    $id = $request['id'] ?? null;
    if ($id === null) {
        http_response_code(202);
        header('Mcp-Session-Id: sess-oauth');

        return;
    }

    if ($method === 'initialize') {
        header('Mcp-Session-Id: sess-oauth');
        $result = [
            'protocolVersion' => '2025-06-18',
            'capabilities' => ['tools' => new stdClass()],
            'serverInfo' => ['name' => 'relay-fixture', 'version' => '1.0'],
        ];
    } elseif ($method === 'tools/list') {
        $result = ['tools' => [[
            'name' => 'echo',
            'description' => 'Echo text',
            'inputSchema' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]],
        ]]];
    } elseif ($method === 'tools/call') {
        $arguments = $request['params']['arguments'] ?? [];
        $delay = isset($arguments['delay_ms']) ? (int) $arguments['delay_ms'] : 0;
        if ($delay > 0) {
            usleep($delay * 1000);
        }
        $name = $request['params']['name'] ?? '';
        if ($name === 'fail') {
            $result = ['content' => [['type' => 'text', 'text' => 'boom']], 'isError' => true];
        } else {
            $text = isset($arguments['text'])
                ? (string) $arguments['text']
                : (isset($arguments['value']) ? (string) $arguments['value'] : '');
            $result = ['content' => [['type' => 'text', 'text' => $text]]];
        }
    } else {
        echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found']]);

        return;
    }

    echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);

    return;
}

if ($path === '/.well-known/oauth-protected-resource' || strpos($path, '/.well-known/oauth-protected-resource/') === 0) {
    header('Content-Type: application/json');
    $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
    echo json_encode([
        'resource' => 'http://'.$host.'/mcp-auth',
        'authorization_servers' => ['http://'.$host.'/auth'],
        'bearer_methods_supported' => ['header'],
    ]);

    return;
}

if ($path === '/.well-known/oauth-authorization-server' || strpos($path, '/.well-known/oauth-authorization-server/') === 0) {
    header('Content-Type: application/json');
    $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
    echo json_encode([
        'issuer' => 'http://'.$host.'/auth',
        'authorization_endpoint' => 'http://'.$host.'/auth/authorize',
        'token_endpoint' => 'http://'.$host.'/auth/token',
        'registration_endpoint' => 'http://'.$host.'/auth/register',
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token', 'client_credentials'],
        'code_challenge_methods_supported' => ['S256'],
        'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
    ]);

    return;
}

if ($path === '/auth/token') {
    header('Content-Type: application/json');
    $form = [];
    parse_str((string) file_get_contents('php://input'), $form);
    $grant = $form['grant_type'] ?? '';
    if ($grant === 'refresh_token' && ($form['refresh_token'] ?? '') === 'rt-1') {
        echo json_encode([
            'access_token' => 'at-2',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'refresh_token' => 'rt-2',
            'scope' => 'mcp:tools',
        ]);

        return;
    }
    http_response_code(400);
    echo json_encode(['error' => 'invalid_grant', 'error_description' => 'unknown grant or refresh token']);

    return;
}

header('Content-Type: application/json');
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
    'body' => file_get_contents('php://input'),
    'content_type' => $_SERVER['CONTENT_TYPE'] ?? null,
]);
