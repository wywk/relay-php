<?php

declare(strict_types=1);

/**
 * JSON auto-repair (fully offline).
 *
 * Models often wrap JSON in markdown fences, add a trailing comma, or prepend
 * prose. With json_repair enabled, chatJson() first cleans the text locally
 * (no extra model call) and, if that is not enough, re-asks the model with the
 * validation error fed back. Everything stays inside one retry attempt, so the
 * usual retry/fallback semantics are unchanged.
 *
 * Run with: php examples/json-repair.php
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Observability\CallTrace;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

function ok(string $content): Response
{
    return new Response(200, [], json_encode([
        'model' => 'deepseek-chat',
        'choices' => [['message' => ['role' => 'assistant', 'content' => $content]]],
        'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 10, 'total_tokens' => 30],
    ], JSON_THROW_ON_ERROR));
}

function relayWith(MockHandler $mock, $repair): Relay
{
    $relay = new Relay(0, 0, null, 0, 30000, null, null, 0, $repair);
    $relay->addProvider(new OpenAICompatibleProvider(
        'deepseek',
        'sk-x',
        'https://a.example.com/v1',
        new Client(['handler' => HandlerStack::create($mock)])
    ));

    return $relay;
}

$schema = [
    'type' => 'object',
    'properties' => [
        'sentiment' => ['type' => 'string', 'enum' => ['positive', 'negative', 'neutral']],
        'score' => ['type' => 'number'],
    ],
    'required' => ['sentiment', 'score'],
];

$request = new ChatRequest('deepseek-chat', [Message::user('Analyze the sentiment.')]);

echo "=== 1. Local clean: fence + trailing comma, no extra model call ===\n";
$relay = relayWith(new MockHandler([
    ok("```json\n{\"sentiment\": \"positive\", \"score\": 0.9,}\n```"),
]), true);
$data = $relay->chatJson(['deepseek'], $request, $schema);
echo 'parsed: '.json_encode($data, JSON_UNESCAPED_UNICODE)."\n";

echo "\n=== 2. Repair prompt: invalid value re-asked with the error ===\n";
$relay = relayWith(new MockHandler([
    ok('{"sentiment": "great", "score": 0.9}'),  // "great" not in enum -> violates schema
    ok('{"sentiment": "positive", "score": 0.9}'), // repaired
]), ['repair_prompt' => true, 'max_repair_attempts' => 2]);
$trace = new CallTrace();
$data = $relay->chatJson(['deepseek'], $request, $schema, $trace);
echo 'parsed: '.json_encode($data, JSON_UNESCAPED_UNICODE)."\n";
$repairs = array_values(array_filter($trace->events, static fn (array $e): bool => ($e['type'] ?? '') === 'repair'));
echo 'repair steps: '.json_encode($repairs, JSON_UNESCAPED_SLASHES)."\n";

echo "\n=== 3. Prose around JSON ===\n";
$relay = relayWith(new MockHandler([
    ok('Sure, here you go: {"sentiment": "neutral", "score": 0.5} — let me know!'),
]), true);
$data = $relay->chatJson(['deepseek'], $request, $schema);
echo 'parsed: '.json_encode($data, JSON_UNESCAPED_UNICODE)."\n";

echo "\nDone.\n";
