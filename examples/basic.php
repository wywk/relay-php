<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

// null = Relay's built-in cURL transport, so no HTTP client is required.
// Pass a Guzzle client, a PSR-18 client or any Relay\Http\Transport to bring
// your own middleware, signing or mTLS instead.
$http = null;

$relay = (new Relay(2, 300))
    ->addProvider(new OpenAICompatibleProvider(
        'deepseek',
        getenv('DEEPSEEK_API_KEY') ?: 'sk-xxx',
        'https://api.deepseek.com/v1',
        $http,
    ))
    ->addProvider(new OpenAICompatibleProvider(
        'qwen',
        getenv('DASHSCOPE_API_KEY') ?: 'sk-xxx',
        'https://dashscope.aliyuncs.com/compatible-mode/v1',
        $http,
    ));

$response = $relay->chat(
    ['deepseek', 'qwen'],
    new ChatRequest('deepseek-chat', [Message::user('用一句话解释什么是人工智能')]),
);

echo $response->content.PHP_EOL;
echo sprintf(
    'provider=%s tokens=%d'.PHP_EOL,
    (string) $response->provider,
    $response->usage !== null ? $response->usage->totalTokens : 0,
);
