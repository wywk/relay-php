<?php

declare(strict_types=1);

/**
 * Checkpoint hardening demo — fully offline, no API key.
 *
 * Shows what v2.4.0 adds on top of resumable agent runs:
 *  1. per-tool progress: a crash during a turn's second tool does not re-run
 *     the first tool (side effects happen once), and turn 1's model call is
 *     not re-requested;
 *  2. the run lease: a second worker trying the same runId is rejected until
 *     the active worker releases it;
 *  3. gzip compression + storage stats for checkpoints.
 *
 * Run with: php examples/checkpoint-hardening.php
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Agent\AgentRunner;
use Relay\Agent\CheckpointStore;
use Relay\Contracts\Provider;
use Relay\Contracts\ToolExecutor;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\StreamDelta;
use Relay\DTO\ToolCall;
use Relay\Exceptions\RelayException;
use Relay\Relay;
use Relay\Retrieval\ArrayCache;

/**
 * Deterministic scripted provider (no HTTP, no API key).
 */
final class DemoProvider implements Provider
{
    /** @var list<ChatResponse> */
    private array $script;

    public function __construct(array $script)
    {
        $this->script = array_values($script);
    }

    public function name(): string
    {
        return 'fake';
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        if ($this->script === []) {
            throw new \RuntimeException('DemoProvider script exhausted.');
        }

        return array_shift($this->script);
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->chat($request);

        yield new StreamDelta($response->content, 'assistant', $response->finishReason ?? 'stop', $response->usage, 'fake');
    }
}

/**
 * Serial executor with a side-effect counter; fails once on send_receipt to
 * emulate a worker crash in the middle of the turn.
 */
final class DemoExecutor implements ToolExecutor
{
    /** @var list<string> */
    public array $calls = [];

    public bool $failOnReceipt = false;

    public function execute(string $name, array $arguments): string
    {
        $this->calls[] = $name;
        if ($name === 'send_receipt') {
            if ($this->failOnReceipt) {
                throw new \RuntimeException('worker crashed during send_receipt');
            }

            return 'receipt sent for order '.($arguments['order'] ?? '?');
        }

        return 'charged '.($arguments['amount'] ?? 0).' for '.$name;
    }
}

$cache = new ArrayCache();
$store = new CheckpointStore($cache, 3600, [
    'compress' => true,   // gzip the JSON payload before storing
    'lock_ttl' => 60,     // best-effort lease: a second worker is rejected
]);

$provider = new DemoProvider([
    new ChatResponse('', 'demo-model', 'fake', null, null, [
        new ToolCall('c1', 'charge_card', '{"amount":99}'),
        new ToolCall('c2', 'send_receipt', '{"order":42}'),
    ], 'tool_calls'),
    new ChatResponse('订单已扣款并发送了收据。', 'demo-model', 'fake', null, null, [], 'stop'),
]);

$executor = new DemoExecutor();
$executor->failOnReceipt = true; // simulate a crash while the 2nd tool runs

$relay = (new Relay(0, 0))->addProvider($provider);
$runner = new AgentRunner($relay, ['fake'], 'demo-model', $executor, [
    'checkpoints' => $store,
    'max_turns' => 4,
]);

$runId = 'demo:order-42';

echo "--- 1. run crashes while the second tool is running ---\n";
try {
    $runner->runResumable($runId, '处理订单 42');
} catch (\RuntimeException $e) {
    echo 'crashed: '.$e->getMessage()."\n";
}

$stats = $store->stats($runId);
echo 'checkpoint: '.json_encode([
    'status' => $stats['status'] ?? null,
    'turns' => $stats['completed_turns'] ?? null,
    'messages' => $stats['messages'] ?? null,
    'bytes' => $stats['bytes'] ?? null,
    'compressed' => $stats['compressed'] ?? null,
], JSON_UNESCAPED_UNICODE)."\n";

$saved = $store->load($runId);
echo 'pending outputs: '.json_encode($saved !== null ? $saved->pendingOutputs : null, JSON_UNESCAPED_UNICODE)."\n";
echo 'tools executed so far: '.json_encode($executor->calls)."\n";

echo "\n--- 2. lease blocks a concurrent worker ---\n";
$lease = $store->acquire($runId, 'other-worker');
try {
    $runner->resumeRun($runId);
    echo "unexpected: concurrent resume succeeded\n";
} catch (RelayException $e) {
    echo 'rejected: '.$e->getMessage()."\n";
} finally {
    $store->release($runId, $lease);
}

echo "\n--- 3. resume finishes the turn without re-running tools ---\n";
$executor->failOnReceipt = false;
$done = $runner->resumeRun($runId);

echo 'answer: '.$done->answer."\n";
echo 'stopReason: '.$done->stopReason.' | turns: '.$done->turns."\n";
echo 'toolResults: '.json_encode($done->toolResults, JSON_UNESCAPED_UNICODE)."\n";
echo 'tools executed in total: '.json_encode($executor->calls)." (charge_card ran once)\n";
echo 'checkpoint after completion: '.($store->load($runId) === null ? 'deleted' : 'still present')."\n";
echo 'lease after completion: '.($cache->get($store->lockKey($runId)) === null ? 'released' : 'still held')."\n";
