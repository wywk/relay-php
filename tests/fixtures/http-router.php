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

header('Content-Type: application/json');
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
    'body' => file_get_contents('php://input'),
    'content_type' => $_SERVER['CONTENT_TYPE'] ?? null,
]);
