<?php

declare(strict_types=1);

/**
 * Anthropic Messages provider.
 *
 * The built-in AnthropicProvider speaks the /v1/messages protocol (x-api-key,
 * top-level system, content blocks, tool_use) and maps it onto the same Relay
 * DTOs as the OpenAI-compatible provider. Retry / fallback / streaming /
 * structured output / tools all work identically — including falling back
 * from an Anthropic model to an OpenAI-compatible one mid-chain.
 *
 * Run with: php examples/anthropic.php
 * Requires ANTHROPIC_API_KEY and DEEPSEEK_API_KEY in the environment
 * (or adjust the providers).
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Providers\AnthropicProvider;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

// null = Relay's built-in cURL transport, so nothing extra has to be installed.
$http = null;

$relay = new Relay(2, 300);

$relay
    ->addProvider(new AnthropicProvider(
        'claude',
        getenv('ANTHROPIC_API_KEY') ?: 'sk-xxx',
        'https://api.anthropic.com/v1',
        $http,
    ))
    ->addProvider(new OpenAICompatibleProvider(
        'deepseek',
        getenv('DEEPSEEK_API_KEY') ?: 'sk-xxx',
        'https://api.deepseek.com/v1',
        $http,
    ));

// Same DTOs regardless of which provider actually answers.
$request = new ChatRequest(
    'claude-sonnet-4-5',
    [
        Message::system('You answer in exactly one sentence.'),
        Message::user('What is a circuit breaker?'),
    ]
);

// Tries Claude first; on failure falls through to the OpenAI-compatible one.
$response = $relay->chat(['claude', 'deepseek'], $request);

echo 'answered by '.$response->provider.': '.$response->content.PHP_EOL;
echo 'model reported: '.$response->model.PHP_EOL;

if ($response->usage !== null) {
    echo 'tokens: in='.$response->usage->promptTokens.' out='.$response->usage->completionTokens.PHP_EOL;
}
