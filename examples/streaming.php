<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

require __DIR__.'/../vendor/autoload.php';

$http = new Client(['timeout' => 60, 'read_timeout' => 120]);

$relay = (new Relay(maxRetries: 2, retryDelayMs: 300))
    ->addProvider(new OpenAICompatibleProvider(
        'deepseek', getenv('DEEPSEEK_API_KEY') ?: '', 'https://api.deepseek.com/v1', $http,
    ))
    ->addProvider(new OpenAICompatibleProvider(
        'qwen', getenv('DASHSCOPE_API_KEY') ?: '', 'https://dashscope.aliyuncs.com/compatible-mode/v1', $http,
    ));

// stream() behaves like chat(): retry + fallback chain, but yields deltas as they arrive.
// Once the first chunk is emitted the chain is locked — no replay on mid-stream failure.
foreach ($relay->stream(
    ['deepseek', 'qwen'],
    new ChatRequest('deepseek-chat', [Message::user('用三句话介绍一下 PHP')]),
) as $delta) {
    if ($delta->content !== null) {
        echo $delta->content;
        flush();
    }

    if ($delta->finishReason !== null) {
        echo PHP_EOL.'[finish: '.$delta->finishReason.']'.PHP_EOL;
    }

    if ($delta->usage !== null) {
        echo '[usage] prompt='.$delta->usage->promptTokens
            .' completion='.$delta->usage->completionTokens
            .' total='.$delta->usage->totalTokens.PHP_EOL;
    }
}
