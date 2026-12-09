<?php

declare(strict_types=1);

/**
 * Structured output with JSON Schema.
 *
 * chatJson() attaches a JSON Schema to the request (response_format), then
 * validates the model's reply against it. Invalid JSON or schema violations
 * automatically retry the same provider, then fail over down the chain —
 * you only ever see a clean, validated payload.
 *
 * Run with: php examples/structured-output.php
 * Requires DEEPSEEK_API_KEY in the environment (or adjust the provider).
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

// null = Relay's built-in cURL transport, so nothing extra has to be installed.
$http = null;

$relay = new Relay(2, 300);

$relay->addProvider(new OpenAICompatibleProvider(
    'deepseek',
    getenv('DEEPSEEK_API_KEY') ?: 'sk-xxx',
    'https://api.deepseek.com/v1',
    $http,
));

$request = new ChatRequest(
    'deepseek-chat',
    [Message::user('Analyze: "The new update broke my workflow, but support fixed it fast."')]
);

$schema = [
    'type' => 'object',
    'properties' => [
        'sentiment' => ['type' => 'string', 'enum' => ['positive', 'negative', 'neutral']],
        'score' => ['type' => 'number'],
        'topics' => ['type' => 'array', 'items' => ['type' => 'string']],
    ],
    'required' => ['sentiment', 'score'],
];

// Returns the validated, decoded JSON as a plain array — guaranteed to match
// the schema, or RelayException after every provider has been exhausted.
$result = $relay->chatJson(['deepseek'], $request, $schema);

echo 'sentiment: '.$result['sentiment'].PHP_EOL;
echo 'score: '.$result['score'].PHP_EOL;
echo 'topics: '.implode(', ', $result['topics'] ?? []).PHP_EOL;
