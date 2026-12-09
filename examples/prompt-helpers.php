<?php

declare(strict_types=1);

/**
 * Prompt helpers: Prompt::chat() / fewShot() / template() and the
 * Conversation builder.
 *
 * Fully offline until the final call — the helpers just assemble DTOs.
 *
 * Run with: php examples/prompt-helpers.php
 * Requires DEEPSEEK_API_KEY in the environment (or adjust the provider).
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Conversation;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Prompt;
use Relay\Relay;

// --- One-shot: optional system + one user turn, straight to ChatRequest ---
$single = Prompt::chat('deepseek-chat', '用一句话介绍依赖注入', '你是编程导师', 0.5);

// --- Few-shot: example pairs become alternating user/assistant turns ---
$fewShot = Prompt::fewShot(
    'Translate "sunrise"',
    [
        ['dog', '狗'],
        ['bird', '鸟'],
    ],
    '你是英译中翻译器，只输出译文。'
);

// --- Template interpolation; missing variables throw instead of silently
// --- sending a half-filled prompt ---
$prompt = Prompt::template(
    '给 {{name}} 写一句生日祝福，语气要 {{tone}}。',
    ['name' => '小明', 'tone' => '轻松幽默']
);

// --- Fluent multi-turn builder ---
$conversation = Conversation::create('你是一名英译中翻译器，只输出译文。')
    ->user('hello')
    ->assistant('你好')
    ->user('context window')
    ->assistant('上下文窗口')
    ->user('pluggable');

echo 'few-shot assembled '.count($fewShot).' messages (system + pairs + instruction).'.PHP_EOL;
echo 'template says: '.$prompt.PHP_EOL;
echo 'conversation history has '.count($conversation->toMessages()).' turns.'.PHP_EOL;

// --- They are plain DTOs, so any Relay entry point accepts them ---
// null = Relay's built-in cURL transport, so nothing extra has to be installed.
$http = null;
$relay = new Relay(2, 300);
$relay->addProvider(new OpenAICompatibleProvider(
    'deepseek',
    getenv('DEEPSEEK_API_KEY') ?: 'sk-xxx',
    'https://api.deepseek.com/v1',
    $http,
));

echo 'one-shot answer: '.$relay->chat(['deepseek'], $single)->content.PHP_EOL;
echo 'few-shot answer: '.$relay->chat(['deepseek'], $conversation->request('deepseek-chat', 0.2))->content.PHP_EOL;
