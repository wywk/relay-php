<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use Relay\AI;

// 1) The whole framework in three lines: preset + ask.
$ai = AI::preset('deepseek', getenv('DEEPSEEK_API_KEY') ?: 'sk-xxx');
echo $ai->ask('用一句话解释什么是人工智能').PHP_EOL;

// 2) Add a fallback chain with named presets — no base_uri / model to remember.
$ai = AI::chain([
    'deepseek' => getenv('DEEPSEEK_API_KEY') ?: 'sk-xxx',
    'qwen' => getenv('DASHSCOPE_API_KEY') ?: 'sk-xxx',
]);
echo $ai->ask('用三句话介绍 PHP', '你是一个简洁的技术布道师').PHP_EOL;

// 3) Streaming: askStream() yields text chunks only.
foreach ($ai->askStream('写一句 PHP 的口号') as $chunk) {
    echo $chunk;
}
echo PHP_EOL;

// 4) Structured output: get a validated array instead of free text.
$person = $ai->askJson('编一个虚构的 PHP 开发者', [
    'type' => 'object',
    'properties' => [
        'name' => ['type' => 'string'],
        'years' => ['type' => 'integer'],
    ],
    'required' => ['name', 'years'],
]);
echo sprintf('name=%s years=%d'.PHP_EOL, $person['name'], $person['years']);

// 5) Need full control? Drop down to the low-level gateway at any time.
$response = $ai->relay()->chat($ai->chainNames(), $ai->request('再说一句'));
echo sprintf('provider=%s tokens=%d'.PHP_EOL,
    (string) $response->provider,
    $response->usage !== null ? $response->usage->totalTokens : 0
);
