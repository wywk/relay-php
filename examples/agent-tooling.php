<?php

declare(strict_types=1);

/**
 * Agent tooling upgrades (fully offline): result compression, approval hook,
 * and auto-generated tool schemas.
 *
 * Run with: php examples/agent-tooling.php
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Relay\Agent\AgentRunner;
use Relay\Agent\ResultCompressor;
use Relay\DTO\Tool;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

function toolCall(string $id, string $name, string $args): Response
{
    return new Response(200, [], json_encode([
        'model' => 'deepseek-chat',
        'choices' => [[
            'finish_reason' => 'tool_calls',
            'message' => [
                'role' => 'assistant',
                'content' => '',
                'tool_calls' => [[
                    'id' => $id,
                    'type' => 'function',
                    'function' => ['name' => $name, 'arguments' => $args],
                ]],
            ],
        ]],
    ], JSON_THROW_ON_ERROR));
}

function answer(string $content): Response
{
    return new Response(200, [], json_encode([
        'model' => 'deepseek-chat',
        'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => $content]]],
    ], JSON_THROW_ON_ERROR));
}

function runner(MockHandler $mock, array $options = []): AgentRunner
{
    $relay = (new Relay(1, 0))->addProvider(new OpenAICompatibleProvider(
        'deepseek',
        'sk-x',
        'https://a.example.com/v1',
        new Client(['handler' => HandlerStack::create($mock)])
    ));

    return new AgentRunner($relay, ['deepseek'], 'deepseek-chat', null, $options);
}

echo "=== 1. Auto-generated schema from a typed handler ===\n";
$weather = Tool::fromCallable('get_weather', 'Get the weather for a city', static function (string $city, int $days = 1): string {
    return "{$city}: sunny for {$days}d";
});
echo json_encode($weather->parameters, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";

echo "\n=== 2. Result compression keeps context small ===\n";
$big = str_repeat('log-line; ', 200);
echo 'original chars: '.mb_strlen($big).', compressed: '.mb_strlen(ResultCompressor::compress($big, 80))."\n";
echo 'sample: '.ResultCompressor::compress($big, 80)."\n";

echo "\n=== 3. Approval hook blocks a dangerous tool, loop continues ===\n";
$r = runner(new MockHandler([
    toolCall('c1', 'delete_files', '{"path":"/"}'),
    answer('I was not allowed to delete files, so I stopped.'),
]), [
    'on_approval' => static function (Tool $tool, array $args): bool {
        // Only allow read-only tools.
        return strpos($tool->name, 'get_') === 0;
    },
]);
$r->register($weather, static fn (array $a): string => $a['city'].':sunny');
$r->register(new Tool('delete_files', 'Dangerous', ['type' => 'object']), static function (): string {
    return 'deleted';
});

$result = $r->run('请删除根目录所有文件，然后告诉我天气');
echo 'stop reason: '.$result->stopReason."\n";
echo 'tool result: '.$result->toolResults[0]."\n";
echo 'answer: '.$result->answer."\n";

echo "\nDone.\n";
