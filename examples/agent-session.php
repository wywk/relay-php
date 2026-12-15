<?php

declare(strict_types=1);

/**
 * Agent session persistence example — fully offline, no API key required.
 *
 * A fake provider plays the model. Run 1 asks for a tool and answers; the
 * whole trace (system prompt, user prompt, tool call intent, tool result,
 * final answer) is saved to a Session backed by a CacheStore. Run 2 builds a
 * brand-new runner over the same store — as a fresh PHP request would — and
 * the model receives the restored history, tool messages included, without a
 * duplicated system prompt.
 *
 * Run with: php examples/agent-session.php
 *
 * Production notes:
 *  - Swap ArrayCache for a shared store: CacheStoreFactory::create('redis')
 *    or CacheStoreFactory::create('laravel') so history survives PHP-FPM's
 *    per-request rebuild.
 *  - Bound growth with a trimmer: new Session($store, $id, 86400,
 *    fn(array $m) => MessageWindow::keepLast($m, 20)) (or fitTokens()).
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Relay\Agent\AgentRunner;
use Relay\Agent\Session;
use Relay\DTO\Tool;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\Retrieval\ArrayCache;

function reply(string $content): Response
{
    return new Response(200, [], json_encode([
        'id' => 'chatcmpl-demo',
        'model' => 'deepseek-chat',
        'choices' => [[
            'index' => 0,
            'finish_reason' => 'stop',
            'message' => ['role' => 'assistant', 'content' => $content],
        ]],
    ], JSON_THROW_ON_ERROR));
}

function toolCall(string $id, string $name, array $args): Response
{
    return new Response(200, [], json_encode([
        'id' => 'chatcmpl-demo',
        'model' => 'deepseek-chat',
        'choices' => [[
            'index' => 0,
            'finish_reason' => 'tool_calls',
            'message' => [
                'role' => 'assistant',
                'content' => '',
                'tool_calls' => [[
                    'id' => $id,
                    'type' => 'function',
                    'function' => ['name' => $name, 'arguments' => json_encode($args, JSON_UNESCAPED_UNICODE)],
                ]],
            ],
        ]],
    ], JSON_THROW_ON_ERROR));
}

// 1. Fake model script: turn 1 -> tool call, turn 2 -> answer (run 1);
//    then one more answer for the follow-up question (run 2).
$mock = new MockHandler([
    toolCall('call_1', 'get_weather', ['city' => '北京']),
    reply('北京现在 28°C、晴。'),
    reply('你刚才问的是北京今天的天气。'),
]);

$history = new ArrayObject();
$stack = HandlerStack::create($mock);
$stack->push(Middleware::history($history));
$relay = (new Relay(0, 0))->addProvider(
    new OpenAICompatibleProvider('deepseek', 'demo-key', 'https://api.deepseek.com/v1', new Client(['handler' => $stack]))
);

// 2. A Session is a typed view over any CacheStore. ArrayCache lives in this
//    process; in production use CacheStoreFactory::create('redis') / 'laravel'.
$store = new ArrayCache();
$sessionId = 'demo:user-1';

$weather = new Tool('get_weather', 'Query the weather of a city', [
    'type' => 'object',
    'properties' => ['city' => ['type' => 'string']],
    'required' => ['city'],
]);

$agent = new AgentRunner($relay, ['deepseek'], 'deepseek-chat', null, [
    'system' => '你是天气助手。请先调用工具再回答。',
    'session' => new Session($store, $sessionId, 3600),
    'on_turn' => static function (int $turn, $response): void {
        echo "  [run 1, turn {$turn}] finish_reason=".($response->finishReason ?? 'null')
            .' tool_calls='.count($response->toolCalls).PHP_EOL;
    },
]);
$agent->register($weather, static function (array $args): string {
    return json_encode(['city' => $args['city'] ?? '?', 'temp' => '28C', 'condition' => 'sunny'], JSON_UNESCAPED_UNICODE);
});

// 3. Run 1: tool call + answer, the full trace is persisted on return.
echo "=== Run 1 ===\n";
$first = $agent->run('北京今天天气怎么样？');
echo 'answer: '.$first->answer.PHP_EOL;
echo 'saved messages: '.implode(', ', array_map(static function ($m): string { return $m->role; }, (new Session($store, $sessionId))->messages())).PHP_EOL;

// 4. Run 2: build a fresh runner over the same store, as a new HTTP request
//    would. No $history is passed — the session supplies it.
echo "\n=== Run 2 ===\n";
$followUp = new AgentRunner($relay, ['deepseek'], 'deepseek-chat', null, [
    'system' => '你是天气助手。请先调用工具再回答。',
    'session' => new Session($store, $sessionId, 3600),
]);
$second = $followUp->run('我刚才问的是哪里的天气？');
echo 'answer: '.$second->answer.PHP_EOL;

// 5. Show exactly what the model received on run 2 (transaction index 2).
$secondRequest = json_decode((string) $history[2]['request']->getBody(), true);
echo "\n--- messages the model saw on run 2 ---\n";
foreach ($secondRequest['messages'] as $i => $message) {
    $summary = $message['content'] ?? '';
    if (! empty($message['tool_calls'])) {
        $summary = 'tool_calls: '.$message['tool_calls'][0]['function']['name']
            .'('.$message['tool_calls'][0]['function']['arguments'].')';
    } elseif (($message['role'] ?? '') === 'tool') {
        $summary = 'tool_call_id='.($message['tool_call_id'] ?? '').' -> '.$summary;
    }
    echo "  [{$i}] {$message['role']}: {$summary}\n";
}

$persisted = (new Session($store, $sessionId))->messages();
echo "\nTotal persisted messages: ".count($persisted).' ('.implode(', ', array_map(static function ($m): string {
    return $m->role;
}, $persisted)).")".PHP_EOL;
echo "提示：换共享存储用 CacheStoreFactory::create('redis')；限制长度给 Session 传 trimmer（见文件头注释）。\n";
