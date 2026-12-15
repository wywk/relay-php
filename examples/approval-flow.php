<?php

declare(strict_types=1);

/**
 * Resumable agent + deferred approval example — fully offline, no API key.
 *
 * Run 1 pauses before executing tool calls (stopReason = awaiting_approval)
 * and persists a checkpoint in a CheckpointStore (backed by ArrayCache here;
 * use CacheStoreFactory::create('redis') to survive across requests).
 * The caller inspects the pending calls, decides, then resumeRun() executes
 * approved tools, feeds rejected ones back as policy errors, and finishes.
 *
 * Run with: php examples/approval-flow.php
 *
 * Start a run that can crash/resume without approvals:
 *   $runner->runResumable($runId, $prompt);   // 'defer_approvals' off
 *   $runner->resumeRun($runId);               // after a provider error
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Relay\Agent\AgentRunner;
use Relay\Agent\CheckpointStore;
use Relay\DTO\Tool;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\Retrieval\ArrayCache;

function reply(string $content): Response
{
    return new Response(200, [], json_encode([
        'model' => 'deepseek-chat',
        'choices' => [[
            'index' => 0,
            'finish_reason' => 'stop',
            'message' => ['role' => 'assistant', 'content' => $content],
        ]],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

function toolCalls(array $calls): Response
{
    return new Response(200, [], json_encode([
        'model' => 'deepseek-chat',
        'choices' => [[
            'index' => 0,
            'finish_reason' => 'tool_calls',
            'message' => [
                'role' => 'assistant',
                'content' => '',
                'tool_calls' => array_map(static function (array $call): array {
                    return [
                        'id' => $call['id'],
                        'type' => 'function',
                        'function' => [
                            'name' => $call['name'],
                            'arguments' => json_encode($call['args'], JSON_UNESCAPED_UNICODE),
                        ],
                    ];
                }, $calls),
            ],
        ]],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

$mock = new MockHandler([
    toolCalls([
        ['id' => 'call_1', 'name' => 'refund', 'args' => ['amount' => 99]],
        ['id' => 'call_2', 'name' => 'delete_orders', 'args' => []],
    ]),
    reply('已为订单退款 99 元；删除订单的操作未获批准，已跳过。'),
]);

$relay = (new Relay(0, 0))->addProvider(
    new OpenAICompatibleProvider('deepseek', 'demo-key', 'https://api.deepseek.com/v1', new Client([
        'handler' => HandlerStack::create($mock),
    ]))
);

$checkpoints = new CheckpointStore(new ArrayCache(), 3600);
$executed = [];

$runner = new AgentRunner($relay, ['deepseek'], 'deepseek-chat', null, [
    'checkpoints' => $checkpoints,
    'defer_approvals' => true,
]);
$runner->register(new Tool('refund', 'Refund an order', ['type' => 'object']), static function (array $args) use (&$executed): string {
    $executed[] = 'refund('.$args['amount'].')';

    return 'refunded '.$args['amount'];
});
$runner->register(new Tool('delete_orders', 'Delete orders', ['type' => 'object']), static function () use (&$executed): string {
    $executed[] = 'delete_orders()';

    return 'deleted';
});

// 1. Start: pauses before running any tool.
$paused = $runner->runResumable('demo:run-1', '帮用户退款 99 元并删除他的订单');

echo "=== paused ===\n";
echo 'stopReason: '.$paused->stopReason.' (awaitingApproval='.($paused->awaitingApproval() ? 'true' : 'false').")\n";
echo 'executed so far: '.json_encode($executed)."\n";
foreach ($paused->pendingToolCalls as $call) {
    echo "  pending: {$call->id} {$call->name}({$call->arguments})\n";
}
$saved = $checkpoints->load('demo:run-1');
echo 'checkpoint status: '.($saved !== null ? $saved->status : 'missing')."\n";

// 2. Human decision: approve refund, reject deletion with a reason.
$done = $runner->resumeRun('demo:run-1', [
    'call_1' => true,
    'call_2' => '删除订单风险太高，需人工复核',
]);

echo "\n=== resumed ===\n";
echo 'stopReason: '.$done->stopReason."\n";
echo 'executed: '.json_encode($executed)."\n";
foreach ($done->toolResults as $i => $result) {
    echo "  result[{$i}]: {$result}\n";
}
echo 'answer: '.$done->answer."\n";
echo 'checkpoint after completion: '.($checkpoints->load('demo:run-1') === null ? 'deleted' : 'still present')."\n";
