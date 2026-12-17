<?php

declare(strict_types=1);

/**
 * Async approval queue example — fully offline, no API key.
 *
 * Two deferred-approval runs pause in CheckpointStore:
 *  - run-timeout has a deadline that expires; expireOverdue() rejects its tool
 *    with "approval timed out" and continues the loop;
 *  - run-review receives approve/reject decisions via ApprovalQueue (stored
 *    separately from the checkpoint) and is resumed later.
 *
 * Run with: php examples/approval-queue.php
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Agent\AgentRunner;
use Relay\Agent\ApprovalQueue;
use Relay\Agent\CheckpointStore;
use Relay\Contracts\Provider;
use Relay\DTO\AgentResult;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\StreamDelta;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;
use Relay\DTO\Usage;
use Relay\Relay;
use Relay\Retrieval\ArrayCache;

final class DemoQueueProvider implements Provider
{
    /** @var list<ChatResponse> */
    private array $script;

    /** @var list<ChatRequest> */
    public array $requests = [];

    /**
     * @param list<ChatResponse> $script
     */
    public function __construct(array $script)
    {
        $this->script = array_values($script);
    }

    public function name(): string
    {
        return 'demo';
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        $this->requests[] = $request;
        if ($this->script === []) {
            throw new \RuntimeException('script exhausted');
        }

        return array_shift($this->script);
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->chat($request);
        yield new StreamDelta($response->content, 'assistant', $response->finishReason ?? 'stop', $response->usage, 'demo');
    }
}

function toolCall(string ...$pairs): ChatResponse
{
    $calls = [];
    foreach (array_chunk($pairs, 2) as $pair) {
        $calls[] = new ToolCall($pair[0], $pair[1], '{}');
    }

    return new ChatResponse('', 'demo-model', 'demo', new Usage(5, 2, 7), null, $calls, 'tool_calls');
}

function text(string $text): ChatResponse
{
    return new ChatResponse($text, 'demo-model', 'demo', new Usage(5, 3, 8), null, [], 'stop');
}

// A controllable clock so the demo does not sleep.
$now = 1000.0;
$clock = static function () use (&$now): float {
    return $now;
};

$provider = new DemoQueueProvider([
    toolCall('t1', 'deploy'),
    toolCall('r1', 'read', 'r2', 'delete'),
    text('run-timeout: tool was rejected after approval timeout, answer produced.'),
    text('run-review: read allowed, delete rejected, answer produced.'),
]);
$relay = (new Relay(0, 0))->addProvider($provider);
$checkpoints = new CheckpointStore(new ArrayCache(), 3600);

$runner = new AgentRunner($relay, ['demo'], 'demo-model', null, [
    'checkpoints' => $checkpoints,
    'defer_approvals' => true,
    'approval_timeout' => 60,
    'clock' => $clock,
    'on_awaiting_approval' => static function (string $runId, AgentResult $result): void {
        $names = array_map(static function (ToolCall $call): string {
            return $call->name;
        }, $result->pendingToolCalls);
        echo "  [hook] {$runId} paused awaiting approval: ".implode(', ', $names)."\n";
    },
]);
$executed = [];
$runner->register(new Tool('deploy', 'Deploy', ['type' => 'object']), static function () use (&$executed): string {
    $executed[] = 'deploy';

    return 'deployed';
});
$runner->register(new Tool('read', 'Read', ['type' => 'object']), static function () use (&$executed): string {
    $executed[] = 'read';

    return 'record-content';
});
$runner->register(new Tool('delete', 'Delete', ['type' => 'object']), static function () use (&$executed): string {
    $executed[] = 'delete';

    return 'deleted';
});

$queue = new ApprovalQueue($checkpoints, ['clock' => $clock]);

echo "== pause two runs ==\n";
$runner->runResumable('run-timeout', 'deploy to production');
$now = 1005.0;
$runner->runResumable('run-review', 'read then delete a record');

echo "\n== queue.pending() (now={$now}) ==\n";
foreach ($queue->pending() as $entry) {
    echo "  run_id={$entry['run_id']} deadline={$entry['deadline']} expired=".($entry['expired'] ? 'yes' : 'no')
        .' calls='.implode(',', array_map(static function (ToolCall $call): string {
            return $call->id.':'.$call->name;
        }, $entry['pending_calls']))."\n";
}

echo "\n== approve/reject run-review decisions ==\n";
$queue->approve('run-review', 'r1');
$queue->reject('run-review', 'r2', 'destructive operation needs manager sign-off');
echo '  stored decisions: '.json_encode($queue->decisions('run-review'))."\n";

echo "\n== advance clock past run-timeout deadline and sweep ==\n";
$now = 1062.0;
$swept = $queue->expireOverdue($runner);
foreach ($swept as $runId => $entry) {
    echo "  expired {$runId}: stopReason={$entry['result']->stopReason} answer={$entry['result']->answer}\n";
    echo "    tool result: {$entry['result']->toolResults[0]}\n";
}

echo "\n== resume remaining run with stored decisions ==\n";
$results = $queue->resumeAll($runner);
foreach ($results as $runId => $entry) {
    echo "  resumed {$runId}: stopReason={$entry['result']->stopReason} answer={$entry['result']->answer}\n";
    echo '    tool results: '.json_encode($entry['result']->toolResults)."\n";
}

echo "\n  tools actually executed: ".json_encode($executed)."\n";
echo '  remaining pending runs: '.count($queue->pending())."\n";
echo "\nBackground worker pattern:\n";
echo "  \u{2192} cron/queue worker calls \$queue->expireOverdue(\$runner) and \$queue->resumeAll(\$runner)\n";
echo "  \u{2192} UI/webhook calls \$queue->approve()/reject() and reads \$queue->pending()\n";
