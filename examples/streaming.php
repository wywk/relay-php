<?php

declare(strict_types=1);

use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

require __DIR__.'/../vendor/autoload.php';

// null = Relay's built-in cURL transport. The trailing number is the total
// request timeout in seconds; streaming answers are slow, so raise it.
$http = null;

$relay = (new Relay(2, 300))
    ->addProvider(new OpenAICompatibleProvider(
        'deepseek', getenv('DEEPSEEK_API_KEY') ?: '', 'https://api.deepseek.com/v1', $http, 120.0,
    ))
    ->addProvider(new OpenAICompatibleProvider(
        'qwen', getenv('DASHSCOPE_API_KEY') ?: '', 'https://dashscope.aliyuncs.com/compatible-mode/v1', $http, 120.0,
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
