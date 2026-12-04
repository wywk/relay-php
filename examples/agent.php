<?php

declare(strict_types=1);

/**
 * AgentRunner example — fully offline, no API key required.
 *
 * A fake provider plays the model: it first asks for two tool calls, then
 * produces the final answer once it sees the tool results. This shows the
 * whole tool-use loop without a network connection.
 *
 * Run with: php examples/agent.php
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Relay\Agent\AgentRunner;
use Relay\DTO\Tool;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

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

function toolCalls(array $calls): Response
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
                'tool_calls' => array_map(static function (array $c): array {
                    return [
                        'id' => $c['id'],
                        'type' => 'function',
                        'function' => ['name' => $c['name'], 'arguments' => json_encode($c['args'])],
                    ];
                }, $calls),
            ],
        ]],
        'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 30, 'total_tokens' => 150],
    ], JSON_THROW_ON_ERROR));
}

// 1. Fake model responses: turn 1 asks for tools, turn 2 gives the answer.
$mock = new MockHandler([
    toolCalls([
        ['id' => 'call_1', 'name' => 'get_weather', 'args' => ['city' => '北京']],
        ['id' => 'call_2', 'name' => 'get_time', 'args' => []],
    ]),
    reply('北京现在 28°C、晴；当地时间 14:30。数据来源：get_weather + get_time。'),
]);

$history = new ArrayObject();
$stack = HandlerStack::create($mock);
$stack->push(Middleware::history($history));
$relay = (new Relay(2, 300))->addProvider(
    new OpenAICompatibleProvider('deepseek', 'demo-key', 'https://api.deepseek.com/v1', new Client(['handler' => $stack]))
);

// 2. Define the tools the model may call.
$weather = new Tool('get_weather', 'Query the weather of a city', [
    'type' => 'object',
    'properties' => ['city' => ['type' => 'string', 'description' => 'City name']],
    'required' => ['city'],
]);
$time = new Tool('get_time', 'Get the current local time', [
    'type' => 'object',
    'properties' => [],
]);

// 3. Build the agent with guard rails and a turn hook for tracing.
$agent = new AgentRunner($relay, ['deepseek'], 'deepseek-chat', null, [
    'max_turns' => 5,     // hard cap on model calls
    'max_repeats' => 3,   // stop if the same tool call repeats 3 times
    'system' => '你是天气助手。请先调用工具再回答。',
    'on_turn' => static function (int $turn, $response): void {
        echo "  [turn {$turn}] finish_reason=".($response->finishReason ?? 'null')
            .' tool_calls='.count($response->toolCalls).PHP_EOL;
    },
]);

// 4. Register handlers — your code does the real work; Relay never executes tools itself.
// A handler may return a PromiseInterface to join parallel execution of this
// turn's tool calls. Here Create::promiseFor() is used to stay offline; in real
// code return $client->getAsync(...) (or any deferred I/O) for actual concurrency.
// PHP has no fibers: wrapping a blocking handler in a promise does NOT make it
// parallel — the I/O itself must be non-blocking.
$agent->register($weather, static function (array $args): PromiseInterface {
    return Create::promiseFor(json_encode(
        ['city' => $args['city'] ?? 'unknown', 'temp' => '28C', 'condition' => 'sunny'],
        JSON_UNESCAPED_UNICODE
    ));
});
$agent->register($time, static function (array $args): string {
    return json_encode(['local_time' => '14:30'], JSON_UNESCAPED_UNICODE);
});

// 5. Run.
echo "问题：北京现在天气怎么样？几点了？\n\n";
$result = $agent->run('北京现在天气怎么样？几点了？');

echo "\n--- 结果 ---\n";
echo 'stop_reason: '.$result->stopReason.PHP_EOL;
echo 'turns: '.$result->turns.PHP_EOL;
echo 'answer: '.$result->answer.PHP_EOL;
echo 'tool calls: '.count($result->toolCalls).PHP_EOL;
foreach ($result->toolCalls as $i => $call) {
    echo "  - {$call->name}(".json_encode($call->argumentsArray(), JSON_UNESCAPED_UNICODE).') => '.$result->toolResults[$i].PHP_EOL;
}
echo 'tokens: '.$result->usage['total_tokens'].PHP_EOL;

echo "\n--- 两种停止保护（用相同响应的多个副本演示）---\n";
$loopResponses = [];
for ($i = 0; $i < 5; $i++) {
    $loopResponses[] = toolCalls([['id' => 'c'.$i, 'name' => 'get_time', 'args' => []]]);
}
$loopRelay = (new Relay(2, 300))->addProvider(
    new OpenAICompatibleProvider('deepseek', 'demo-key', 'https://api.deepseek.com/v1', new Client([
        'handler' => HandlerStack::create(new MockHandler($loopResponses)),
    ]))
);
$loopAgent = new AgentRunner($loopRelay, ['deepseek'], 'deepseek-chat', null, ['max_repeats' => 3]);
$loopAgent->register($time, static function (array $args): string {
    return '14:30';
});
$loopResult = $loopAgent->run('一直问时间');
echo 'loop detection -> stop_reason='.$loopResult->stopReason.', turns='.$loopResult->turns.', calls='.count($loopResult->toolCalls).PHP_EOL;

echo "\n并行说明：同一轮的多个工具默认并发执行（get_weather 用了 Promise handler）。\n";
echo "用 ['parallel_tools' => false] 可关闭；用 max_tool_concurrency 限制同时发起的数量。\n";
echo "提示：生产用法见 docs/agent.md；换成真实 provider 只需 AI::preset(...)->agent() 并 register 你的工具。\n";
