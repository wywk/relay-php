<?php

declare(strict_types=1);

/**
 * Reasoning content — fully offline demo.
 *
 * Shows how reasoning text and reasoning tokens are parsed for DeepSeek
 * (OpenAI-compatible) and Claude (Anthropic), both synchronous and streaming,
 * and how the convenience helpers behave. No real HTTP calls (MockHandler).
 *
 * Usage: php examples/reasoning.php
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Providers\AnthropicProvider;
use Relay\Providers\OpenAICompatibleProvider;

function section(string $title): void
{
    echo "\n=== {$title} ===\n";
}

$openaiJson = json_encode([
    'id' => 'chatcmpl-demo',
    'model' => 'deepseek-reasoner',
    'choices' => [[
        'message' => [
            'role' => 'assistant',
            'content' => '答案是 6。',
            'reasoning_content' => '设数为 x，x × x/2 = 8，即 x² = 16，故 x = 4… 等等，重算：x²/2 = 8 → x² = 16 → x = 4。',
        ],
        'finish_reason' => 'stop',
    ]],
    'usage' => [
        'prompt_tokens' => 20,
        'completion_tokens' => 80,
        'total_tokens' => 100,
        'completion_tokens_details' => ['reasoning_tokens' => 62],
    ],
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

$anthropicJson = json_encode([
    'id' => 'msg_demo',
    'model' => 'claude-3-7-sonnet',
    'content' => [
        ['type' => 'thinking', 'thinking' => '先用代入法试试…'],
        ['type' => 'thinking', 'thinking' => '再验证边界条件…'],
        ['type' => 'text', 'text' => '结论：成立。'],
    ],
    'usage' => ['input_tokens' => 15, 'output_tokens' => 45, 'reasoning_tokens' => 30],
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

section('1. DeepSeek 非流式：思考与答案分开');
$deepseek = new OpenAICompatibleProvider(
    'deepseek', 'sk-demo', 'https://api.deepseek.com/v1',
    new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], $openaiJson)]))])
);
$resp = $deepseek->chat(new ChatRequest('deepseek-reasoner', [Message::user('一道数学题')]));
echo '答案: ', $resp->content, "\n";
echo '有思考: ', $resp->hasReasoning() ? 'yes' : 'no', "\n";
echo '思考: ', $resp->reasoning, "\n";
echo '推理 token: ', $resp->usage !== null && $resp->usage->hasReasoningMetrics()
    ? $resp->usage->reasoningTokens : 0, "\n";

section('2. Claude 非流式：多个 thinking 块自动拼接');
$anthropic = new AnthropicProvider(
    'anthropic', 'sk-ant-demo', 'https://api.anthropic.com/v1',
    new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], $anthropicJson)]))])
);
$resp2 = $anthropic->chat(new ChatRequest('claude-3-7-sonnet', [Message::user('判断命题')]));
echo '答案: ', $resp2->content, "\n";
echo '思考: ', $resp2->reasoning, "\n";
echo '推理 token: ', $resp2->usage !== null ? $resp2->usage->reasoningTokens : 0, "\n";

section('3. 流式：思考增量与答案增量交错下发');
$sse = "data: {\"choices\":[{\"delta\":{\"reasoning_content\":\"第一步…\"}}]}\n\n"
    ."data: {\"choices\":[{\"delta\":{\"reasoning_content\":\"第二步…\"}}]}\n\n"
    ."data: {\"choices\":[{\"delta\":{\"content\":\"最终答案\"}}]}\n\n"
    ."data: [DONE]\n\n";
$streamProvider = new OpenAICompatibleProvider(
    'deepseek', 'sk-demo', 'https://api.deepseek.com/v1',
    new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], $sse)]))])
);
foreach ($streamProvider->stream(new ChatRequest('r1', [Message::user('q')])) as $delta) {
    $kind = $delta->isReasoning() ? '[思考]' : '[答案]';
    $text = $delta->isReasoning() ? $delta->reasoning : $delta->content;
    echo $kind, ' ', $text, "\n";
}

section('4. 无推理的普通响应：便利方法返回 false');
$plain = new OpenAICompatibleProvider(
    'p', 'k', 'https://example.com/v1',
    new Client(['handler' => HandlerStack::create(new MockHandler([
        new Response(200, [], json_encode([
            'model' => 'm',
            'choices' => [['message' => ['content' => 'plain'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ], JSON_THROW_ON_ERROR)),
    ]))])
);
$resp3 = $plain->chat(new ChatRequest('m', [Message::user('hi')]));
echo 'hasReasoning: ', $resp3->hasReasoning() ? 'yes' : 'no', "\n";
echo 'reasoning 值: ', var_export($resp3->reasoning, true), "\n";
