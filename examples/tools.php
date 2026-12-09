<?php

declare(strict_types=1);

/**
 * Function calling / tools example.
 *
 * Relay only transports the tool-call intent — it never executes tools.
 * Execution and feeding results back are application-side decisions, which
 * keeps the library out of the "agent framework" business.
 *
 * Run with: php examples/tools.php
 * Requires DEEPSEEK_API_KEY in the environment (or adjust the provider).
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\DTO\Tool;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

// null = Relay's built-in cURL transport, so nothing extra has to be installed.
$http = null;

$relay = (new Relay(2, 300))
    ->addProvider(new OpenAICompatibleProvider(
        'deepseek',
        getenv('DEEPSEEK_API_KEY') ?: '',
        'https://api.deepseek.com/v1',
        $http
    ));

$getWeather = new Tool('get_weather', 'Get the current weather for a city', [
    'type' => 'object',
    'properties' => [
        'city' => ['type' => 'string', 'description' => 'City name'],
    ],
    'required' => ['city'],
]);

$messages = [Message::user('What is the weather in Beijing?')];

// First call: the model may return a tool-call intent instead of an answer.
$response = $relay->chat(
    ['deepseek'],
    new ChatRequest('deepseek-chat', $messages, null, null, null, null, [$getWeather], 'auto')
);

echo "finish_reason: ".($response->finishReason ?? 'null').PHP_EOL;

if ($response->toolCalls !== []) {
    // Append the assistant's tool-call message so the model sees its own intent.
    $messages[] = Message::assistantWithToolCalls($response->toolCalls);

    foreach ($response->toolCalls as $call) {
        $args = $call->argumentsArray();
        echo "tool call: {$call->name}(".json_encode($args).")".PHP_EOL;

        // Your tool implementation goes here.
        $result = sprintf('Sunny, 28 C in %s', isset($args['city']) ? $args['city'] : 'unknown');

        $messages[] = Message::toolResult($call->id, $result);
    }

    // Second call: the model produces the final answer with the results in context.
    $response = $relay->chat(
        ['deepseek'],
        new ChatRequest('deepseek-chat', $messages, null, null, null, null, [$getWeather], 'auto')
    );
}

echo 'answer: '.$response->content.PHP_EOL;
