<?php

declare(strict_types=1);

/**
 * Concurrent batch requests.
 *
 * batch() fans out many chat requests over Guzzle promises. Each item runs
 * through the same retry / fallback / circuit-breaker logic as a plain
 * chat(), and middleware applies per item too. Results come back as
 * BatchResult keyed by the input keys — a failed item never aborts the batch.
 *
 * Run with: php examples/batch.php
 * Requires DEEPSEEK_API_KEY in the environment (or adjust the provider).
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Prompt;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

// null = Relay's built-in cURL transport, which is what makes batch()
// concurrent (curl_multi) without any extra dependency.
$http = null;

$relay = new Relay(1, 300);

$relay->addProvider(new OpenAICompatibleProvider(
    'deepseek',
    getenv('DEEPSEEK_API_KEY') ?: 'sk-xxx',
    'https://api.deepseek.com/v1',
    $http,
));

// Keyed input keeps keys on the way out. Prompt::chat() builds the requests.
$requests = [
    'zh' => Prompt::chat('deepseek-chat', '用一句话介绍 PHP'),
    'en' => Prompt::chat('deepseek-chat', 'Describe PHP in one sentence'),
    'ja' => Prompt::chat('deepseek-chat', '一言でPHPを説明して'),
];

// Third arg = concurrency cap (4 at a time). 0 means unlimited.
$results = $relay->batch(['deepseek'], $requests, 2);

foreach ($results as $lang => $result) {
    if ($result->ok) {
        echo '['.$lang.'] '.$result->response->content.PHP_EOL;
    } else {
        // One failed item doesn't affect the others.
        echo '['.$lang.'] FAILED: '.get_class($result->error).': '.$result->error->getMessage().PHP_EOL;
    }
}
