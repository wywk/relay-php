<?php

declare(strict_types=1);

/**
 * Vision / multimodal input — fully offline demo.
 *
 * Shows how ImagePart feeds a Message, how the same request is rendered into
 * OpenAI and Anthropic native formats, and how AI::askVision() runs through
 * the default chain. No real HTTP calls are made (Guzzle MockHandler).
 *
 * Usage: php examples/vision.php
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Relay\AI;
use Relay\DTO\ImagePart;
use Relay\Prompt;
use Relay\Providers\AnthropicProvider;
use Relay\Providers\OpenAICompatibleProvider;

function section(string $title): void
{
    echo "\n=== {$title} ===\n";
}

// A tiny 1x1 PNG embedded as base64 so the demo stays self-contained.
$pngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==';

section('1. 三种图片来源');
$fromB64 = ImagePart::fromBase64($pngBase64, 'image/png');
$fromUrl = ImagePart::fromUrl('https://example.com/receipt.jpg');
$fromUri = ImagePart::fromDataUri('data:image/png;base64,'.$pngBase64);
echo 'fromBase64 -> ', $fromB64->toAnthropicArray()['source']['media_type'], "\n";
echo 'fromUrl    -> ', $fromUrl->toAnthropicArray()['source']['type'], "\n";
echo 'fromDataUri-> ', $fromUri->mediaType(), "\n";

section('2. 同一请求映射到两家协议');
$request = Prompt::image('demo-model', '图里是什么？', [$fromB64], '简短回答。');

$openaiHistory = [];
$openaiStack = HandlerStack::create(new MockHandler([
    new Response(200, [], json_encode([
        'id' => 'chatcmpl-demo',
        'object' => 'chat.completion',
        'model' => 'demo-model',
        'choices' => [[
            'index' => 0,
            'message' => ['role' => 'assistant', 'content' => '一只猫'],
            'finish_reason' => 'stop',
        ]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 3],
    ])),
]));
$openaiStack->push(Middleware::history($openaiHistory));
$openai = new OpenAICompatibleProvider(
    'openai', 'sk-demo', 'https://api.openai.com/v1', new Client(['handler' => $openaiStack])
);
$openai->chat($request);
$openaiBody = json_decode((string) $openaiHistory[0]['request']->getBody(), true);
echo 'OpenAI content[1].type = ', $openaiBody['messages'][1]['content'][1]['type'], "\n";
echo 'OpenAI url prefix      = ', substr($openaiBody['messages'][1]['content'][1]['image_url']['url'], 0, 22), "...\n";

$anthropicHistory = [];
$anthropicStack = HandlerStack::create(new MockHandler([
    new Response(200, [], json_encode([
        'id' => 'msg_demo',
        'model' => 'demo-model',
        'content' => [['type' => 'text', 'text' => '一只猫']],
        'usage' => ['input_tokens' => 10, 'output_tokens' => 3],
    ])),
]));
$anthropicStack->push(Middleware::history($anthropicHistory));
$anthropic = new AnthropicProvider(
    'anthropic', 'sk-ant-demo', 'https://api.anthropic.com/v1', new Client(['handler' => $anthropicStack])
);
$anthropic->chat($request);
$anthropicBody = json_decode((string) $anthropicHistory[0]['request']->getBody(), true);
echo 'Anthropic content[1].type   = ', $anthropicBody['messages'][0]['content'][1]['type'], "\n";
echo 'Anthropic source.type       = ', $anthropicBody['messages'][0]['content'][1]['source']['type'], "\n";

section('3. AI::askVision() 走默认链');
$aiHistory = [];
$aiStack = HandlerStack::create(new MockHandler([
    new Response(200, [], json_encode([
        'id' => 'chatcmpl-demo2',
        'object' => 'chat.completion',
        'model' => 'demo-model',
        'choices' => [[
            'index' => 0,
            'message' => ['role' => 'assistant', 'content' => '图中是一只猫。'],
            'finish_reason' => 'stop',
        ]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
    ])),
]));
$aiStack->push(Middleware::history($aiHistory));
$ai = AI::make([
    'providers' => [
        [
            'name' => 'openai',
            'api_key' => 'sk-demo',
            'base_uri' => 'https://api.openai.com/v1',
            'client' => new Client(['handler' => $aiStack]),
        ],
    ],
    'model' => 'demo-model',
]);
$answer = $ai->askVision('图中是什么动物？', [$fromB64]);
echo 'answer = ', $answer, "\n";
echo 'sent image blocks = ', count($aiHistory[0]['request'] ? json_decode((string) $aiHistory[0]['request']->getBody(), true)['messages'][0]['content'] : []), "\n";

echo "\nDone. 全部离线完成，未发起真实请求。\n";
