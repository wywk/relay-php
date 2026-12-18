<?php

declare(strict_types=1);

/**
 * Minimal OpenAI-compatible mock endpoint for offline tests of the real-LLM
 * support-service example (check-llm.php / examples/support-service/).
 *
 * POST /v1/chat/completions — inspects the conversation and returns either a
 * tool call (get_weather / search_kb) or a plain text answer. Supports JSON
 * and SSE (`stream: true`).
 */

header('Content-Type: application/json');
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method !== 'POST' || substr($path, -17) !== '/chat/completions') {
    http_response_code(404);
    echo json_encode(['error' => ['message' => 'not found', 'type' => 'invalid_request_error']]);

    return;
}

$raw = (string) file_get_contents('php://input');
$request = json_decode($raw, true);
$request = is_array($request) ? $request : [];
$messages = isset($request['messages']) && is_array($request['messages']) ? $request['messages'] : [];
$tools = [];
if (isset($request['tools']) && is_array($request['tools'])) {
    foreach ($request['tools'] as $tool) {
        $name = $tool['function']['name'] ?? ($tool['name'] ?? null);
        if (is_string($name)) {
            $tools[] = $name;
        }
    }
}
$model = isset($request['model']) && is_string($request['model']) ? $request['model'] : 'mock-model';

$lastUser = '';
$lastTool = null;
foreach ($messages as $message) {
    if (! is_array($message)) {
        continue;
    }
    if (($message['role'] ?? '') === 'user') {
        $lastUser = (string) ($message['content'] ?? '');
    }
    if (($message['role'] ?? '') === 'tool') {
        $lastTool = (string) ($message['content'] ?? '');
    }
}

$toolCallName = null;
$toolCallArgs = null;
$text = 'OK';

if ($lastTool !== null) {
    $decoded = json_decode($lastTool, true);
    if (is_array($decoded) && isset($decoded['city'])) {
        $text = sprintf('%s今天晴，%s。', (string) $decoded['city'], (string) ($decoded['temperature'] ?? '25℃'));
    } elseif (is_array($decoded) && isset($decoded['results'][0]['text'])) {
        $snippet = trim(preg_replace('/\s+/u', ' ', (string) $decoded['results'][0]['text']) ?? '');
        $source = (string) ($decoded['results'][0]['source'] ?? '知识库');
        $text = '根据《'.$source.'》的说明：'.mb_substr($snippet, 0, 120).' [来源: '.$source.']';
    } else {
        $text = '工具已返回结果。';
    }
} elseif (strpos($lastUser, '天气') !== false && in_array('get_weather', $tools, true)) {
    $toolCallName = 'get_weather';
    $toolCallArgs = ['city' => '北京'];
} elseif (strpos($lastUser, '退货') !== false && in_array('search_kb', $tools, true)) {
    $toolCallName = 'search_kb';
    $toolCallArgs = ['query' => '七天无理由退货'];
} elseif (strpos($lastUser, 'OK') !== false) {
    $text = 'OK';
}

$id = 'chatcmpl-mock-'.substr(sha1($raw), 0, 8);

if (! empty($request['stream'])) {
    header('Content-Type: text/event-stream');
    $chunks = [];
    if ($toolCallName !== null) {
        $chunks[] = [
            'choices' => [[
                'index' => 0,
                'delta' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'index' => 0,
                        'id' => 'call_mock_1',
                        'type' => 'function',
                        'function' => [
                            'name' => $toolCallName,
                            'arguments' => (string) json_encode($toolCallArgs, JSON_UNESCAPED_UNICODE),
                        ],
                    ]],
                ],
                'finish_reason' => null,
            ]],
        ];
        $finish = 'tool_calls';
    } else {
        $chunks[] = [
            'choices' => [[
                'index' => 0,
                'delta' => ['role' => 'assistant', 'content' => $text],
                'finish_reason' => null,
            ]],
        ];
        $finish = 'stop';
    }
    $chunks[] = [
        'choices' => [[
            'index' => 0,
            'delta' => [],
            'finish_reason' => $finish,
        ]],
        'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 4, 'total_tokens' => 16],
    ];
    foreach ($chunks as $chunk) {
        echo 'data: '.json_encode(array_merge([
            'id' => $id,
            'object' => 'chat.completion.chunk',
            'created' => time(),
            'model' => $model,
        ], $chunk), JSON_UNESCAPED_UNICODE)."\n\n";
    }
    echo "data: [DONE]\n\n";

    return;
}

if ($toolCallName !== null) {
    echo json_encode([
        'id' => $id,
        'object' => 'chat.completion',
        'created' => time(),
        'model' => $model,
        'choices' => [[
            'index' => 0,
            'message' => [
                'role' => 'assistant',
                'content' => null,
                'tool_calls' => [[
                    'id' => 'call_mock_1',
                    'type' => 'function',
                    'function' => [
                        'name' => $toolCallName,
                        'arguments' => (string) json_encode($toolCallArgs, JSON_UNESCAPED_UNICODE),
                    ],
                ]],
            ],
            'finish_reason' => 'tool_calls',
        ]],
        'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 4, 'total_tokens' => 16],
    ], JSON_UNESCAPED_UNICODE);

    return;
}

echo json_encode([
    'id' => $id,
    'object' => 'chat.completion',
    'created' => time(),
    'model' => $model,
    'choices' => [[
        'index' => 0,
        'message' => ['role' => 'assistant', 'content' => $text],
        'finish_reason' => 'stop',
    ]],
    'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 4, 'total_tokens' => 16],
], JSON_UNESCAPED_UNICODE);
