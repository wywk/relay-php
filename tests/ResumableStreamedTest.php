<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Agent\AgentRunner;
use Relay\Agent\ApprovalQueue;
use Relay\Agent\CheckpointStore;
use Relay\Agent\Session;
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

/**
 * AgentRunner::runResumableStreamed() (v2.16.0): streamed tokens combined with
 * checkpointed runs and deferred approvals.
 */
final class ResumableStreamedTest extends TestCase
{
    public function testStreamsPlainAnswerAndPersistsSession(): void
    {
        $provider = new ResumableStreamedProvider([
            new ChatResponse('你好，我是 AI 客服。', 'demo-model', 'demo', new Usage(10, 6, 16), null, [], 'stop'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore(new ArrayCache(), 3600);
        $session = new Session(new ArrayCache(), 'chat:1', 3600);
        $runner = new AgentRunner($relay, ['demo'], 'demo-model', null, [
            'checkpoints' => $checkpoints,
            'session' => $session,
            'max_turns' => 3,
        ]);

        $deltas = [];
        $result = $runner->runResumableStreamed('run:plain', '你好', [], static function (StreamDelta $delta, int $turn) use (&$deltas): void {
            if ($delta->content !== null && $delta->content !== '') {
                $deltas[] = [$turn, $delta->content];
            }
        });

        self::assertSame('你好，我是 AI 客服。', $result->answer);
        self::assertSame('answer', $result->stopReason);
        self::assertNotEmpty($deltas);
        self::assertSame('你好，我是 AI 客服。', implode('', array_map(static function (array $row): string {
            return $row[1];
        }, $deltas)), 'streamed chunks reassemble the full answer');
        self::assertSame(1, $deltas[0][0], 'deltas carry the turn number');

        $history = $session->messages();
        self::assertCount(2, $history);
        self::assertSame('你好', $history[0]->content);
        self::assertSame('你好，我是 AI 客服。', $history[1]->content);
    }

    public function testStreamsUntilDeferredApprovalPauseThenResumesWithStreaming(): void
    {
        $provider = new ResumableStreamedProvider([
            new ChatResponse('', 'demo-model', 'demo', new Usage(12, 4, 16), null, [
                new ToolCall('call_1', 'refund', '{"order_id":"ORD-1"}'),
            ], 'tool_calls'),
            new ChatResponse('已为您提交退款申请。', 'demo-model', 'demo', new Usage(14, 8, 22), null, [], 'stop'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore(new ArrayCache(), 3600);
        $session = new Session(new ArrayCache(), 'chat:refund', 3600);
        $calls = [];

        $runner = new AgentRunner($relay, ['demo'], 'demo-model', null, [
            'checkpoints' => $checkpoints,
            'session' => $session,
            'defer_approvals' => true,
            'max_turns' => 4,
        ]);
        $runner->register(new Tool('refund', 'Refund an order (needs approval)', [
            'type' => 'object',
            'properties' => ['order_id' => ['type' => 'string']],
            'required' => ['order_id'],
        ]), static function (array $arguments) use (&$calls): string {
            $calls[] = $arguments['order_id'] ?? '';

            return '{"refund_id":"RF-1","order_id":"'.($arguments['order_id'] ?? '').'"}';
        });

        $firstDeltas = [];
        $paused = $runner->runResumableStreamed('run:refund', '订单 ORD-1 申请退款', [], static function (StreamDelta $delta, int $turn) use (&$firstDeltas): void {
            if ($delta->content !== null && $delta->content !== '') {
                $firstDeltas[] = $delta->content;
            }
        });
        self::assertTrue($paused->awaitingApproval());
        self::assertSame('awaiting_approval', $paused->stopReason);
        self::assertCount(1, $paused->pendingToolCalls);
        self::assertSame('call_1', $paused->pendingToolCalls[0]->id);
        self::assertSame([], $calls, 'tool must not run before approval');
        self::assertSame([], $firstDeltas, 'tool-call turn emits no text chunks');

        $resumeDeltas = [];
        $finished = $runner->resumeRunStreamed('run:refund', ['call_1' => true], static function (StreamDelta $delta, int $turn) use (&$resumeDeltas): void {
            if ($delta->content !== null && $delta->content !== '') {
                $resumeDeltas[] = $delta->content;
            }
        });
        self::assertSame('answer', $finished->stopReason);
        self::assertSame('已为您提交退款申请。', $finished->answer);
        self::assertSame(['ORD-1'], $calls);
        self::assertSame('已为您提交退款申请。', implode('', $resumeDeltas), 'resumed answer is streamed');

        // Rejected approval: the tool never runs and the model sees the rejection.
        $provider2 = new ResumableStreamedProvider([
            new ChatResponse('', 'demo-model', 'demo', new Usage(12, 4, 16), null, [
                new ToolCall('call_2', 'refund', '{"order_id":"ORD-2"}'),
            ], 'tool_calls'),
            new ChatResponse('退款未获批准，已为您转人工处理。', 'demo-model', 'demo', new Usage(14, 8, 22), null, [], 'stop'),
        ]);
        $relay2 = (new Relay(0, 0))->addProvider($provider2);
        $checkpoints2 = new CheckpointStore(new ArrayCache(), 3600);
        $calls2 = [];
        $runner2 = new AgentRunner($relay2, ['demo'], 'demo-model', null, [
            'checkpoints' => $checkpoints2,
            'defer_approvals' => true,
            'max_turns' => 4,
        ]);
        $runner2->register(new Tool('refund', 'Refund', ['type' => 'object', 'properties' => []]), static function (array $arguments) use (&$calls2): string {
            $calls2[] = $arguments;

            return 'should not run';
        });
        $paused2 = $runner2->runResumableStreamed('run:reject', '退款');
        self::assertTrue($paused2->awaitingApproval());
        $rejected = $runner2->resumeRunStreamed('run:reject', ['call_2' => '超出退款期限']);
        self::assertSame('answer', $rejected->stopReason);
        self::assertSame('退款未获批准，已为您转人工处理。', $rejected->answer);
        self::assertSame([], $calls2, 'rejected tool must not execute');
        self::assertStringContainsString('rejected', (string) ($rejected->toolResults[0] ?? ''));
    }

    public function testSelectiveDeferredApprovalRunsReadOnlyToolsAndPausesOnlySensitiveOnes(): void
    {
        $provider = new ResumableStreamedProvider([
            new ChatResponse('', 'demo-model', 'demo', new Usage(20, 10, 30), null, [
                new ToolCall('call_lookup', 'lookup_order', '{"order_id":"ORD-1"}'),
                new ToolCall('call_refund', 'refund_order', '{"order_id":"ORD-1"}'),
            ], 'tool_calls'),
            new ChatResponse('已查询订单并提交退款申请。', 'demo-model', 'demo', new Usage(18, 9, 27), null, [], 'stop'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore(new ArrayCache(), 3600);
        $session = new Session(new ArrayCache(), 'chat:selective', 3600);
        $lookups = [];
        $refunds = [];

        $runner = new AgentRunner($relay, ['demo'], 'demo-model', null, [
            'checkpoints' => $checkpoints,
            'session' => $session,
            'defer_approvals' => true,
            'approval_required' => static function (Tool $tool, array $arguments): bool {
                return $tool->name === 'refund_order';
            },
            'max_turns' => 4,
        ]);
        $runner->register(new Tool('lookup_order', 'Lookup', ['type' => 'object']), static function (array $arguments) use (&$lookups): string {
            $lookups[] = $arguments['order_id'] ?? '';

            return '{"status":"shipping"}';
        });
        $runner->register(new Tool('refund_order', 'Refund', ['type' => 'object']), static function (array $arguments) use (&$refunds): string {
            $refunds[] = $arguments['order_id'] ?? '';

            return '{"refund_id":"RF-1"}';
        });

        $paused = $runner->runResumable('run:selective', '查订单并申请退款');
        self::assertTrue($paused->awaitingApproval());
        self::assertSame(['ORD-1'], $lookups, 'read-only tool runs immediately in the same turn');
        self::assertSame([], $refunds, 'sensitive tool must wait for approval');
        self::assertCount(1, $paused->pendingToolCalls, 'only the approval-required call is pending');
        self::assertSame('refund_order', $paused->pendingToolCalls[0]->name);

        $queue = new ApprovalQueue($checkpoints);
        $pending = $queue->pending();
        self::assertCount(1, $pending);
        self::assertCount(1, $pending[0]['pending_calls'], 'ApprovalQueue also lists only calls still awaiting approval');
        self::assertSame('refund_order', $pending[0]['pending_calls'][0]->name);

        $queue->approve('run:selective', 'call_refund');
        $finished = $queue->resume($runner, 'run:selective');
        self::assertSame('answer', $finished->stopReason);
        self::assertSame('已查询订单并提交退款申请。', $finished->answer);
        self::assertSame(['ORD-1'], $refunds);
        self::assertCount(2, $finished->toolResults);
        self::assertSame('{"status":"shipping"}', $finished->toolResults[0], 'results preserve original call order');
        self::assertSame('{"refund_id":"RF-1"}', $finished->toolResults[1]);
        $history = $session->messages();
        self::assertCount(5, $history, 'user + assistant tool_calls + two tool results + final answer');
        self::assertSame(['user', 'assistant', 'tool', 'tool', 'assistant'], array_map(static function ($message): string {
            return $message->role;
        }, $history));
    }

    public function testSelectiveDeferredApprovalRejectsSensitiveToolAndFilterFailureFailsClosed(): void
    {
        // Rejected sensitive tool never runs; read-only tool still ran.
        $provider = new ResumableStreamedProvider([
            new ChatResponse('', 'demo-model', 'demo', new Usage(20, 10, 30), null, [
                new ToolCall('call_lookup', 'lookup_order', '{"order_id":"ORD-2"}'),
                new ToolCall('call_refund', 'refund_order', '{"order_id":"ORD-2"}'),
            ], 'tool_calls'),
            new ChatResponse('退款被拒绝，已告知用户。', 'demo-model', 'demo', new Usage(15, 8, 23), null, [], 'stop'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore(new ArrayCache(), 3600);
        $lookups = [];
        $refunds = [];
        $runner = new AgentRunner($relay, ['demo'], 'demo-model', null, [
            'checkpoints' => $checkpoints,
            'defer_approvals' => true,
            'approval_required' => static function (Tool $tool): bool {
                return $tool->name === 'refund_order';
            },
            'max_turns' => 4,
        ]);
        $runner->register(new Tool('lookup_order', 'Lookup', ['type' => 'object']), static function () use (&$lookups): string {
            $lookups[] = true;

            return '{"status":"delivered"}';
        });
        $runner->register(new Tool('refund_order', 'Refund', ['type' => 'object']), static function () use (&$refunds): string {
            $refunds[] = true;

            return 'should not run';
        });

        $paused = $runner->runResumable('run:reject-selective', '查订单并退款');
        self::assertTrue($paused->awaitingApproval());
        self::assertSame([true], $lookups);
        self::assertSame([], $refunds);

        $rejected = $runner->resumeRun('run:reject-selective', ['call_refund' => '超出退款期限']);
        self::assertSame('answer', $rejected->stopReason);
        self::assertSame([], $refunds, 'rejected tool must not execute');
        self::assertCount(1, $lookups, 'read-only tool is not re-executed on resume');
        self::assertStringContainsString('rejected', $rejected->toolResults[1]);
        self::assertSame('{"status":"delivered"}', $rejected->toolResults[0]);

        // A throwing filter fails closed: the call is treated as approval-required.
        $provider2 = new ResumableStreamedProvider([
            new ChatResponse('', 'demo-model', 'demo', new Usage(10, 4, 14), null, [
                new ToolCall('call_x', 'refund_order', '{"order_id":"ORD-3"}'),
            ], 'tool_calls'),
            new ChatResponse('已提交。', 'demo-model', 'demo', new Usage(10, 4, 14), null, [], 'stop'),
        ]);
        $relay2 = (new Relay(0, 0))->addProvider($provider2);
        $checkpoints2 = new CheckpointStore(new ArrayCache(), 3600);
        $filterErrors = [];
        $runner2 = new AgentRunner($relay2, ['demo'], 'demo-model', null, [
            'checkpoints' => $checkpoints2,
            'defer_approvals' => true,
            'approval_required' => static function (Tool $tool): bool {
                throw new \RuntimeException('filter exploded');
            },
            'on_approval_error' => static function (string $name, \Throwable $e) use (&$filterErrors): void {
                $filterErrors[] = $name.':'.$e->getMessage();
            },
            'max_turns' => 3,
        ]);
        $runner2->register(new Tool('refund_order', 'Refund', ['type' => 'object']), static function (): string {
            return '{"refund_id":"RF-2"}';
        });
        $paused2 = $runner2->runResumable('run:filter-error', '退款');
        self::assertTrue($paused2->awaitingApproval(), 'filter error must fail closed and pause for approval');
        self::assertSame(['refund_order:filter exploded'], $filterErrors);
        $done = $runner2->resumeRun('run:filter-error', ['call_x' => true]);
        self::assertSame('answer', $done->stopReason);

        // Read-only-only turn does not pause at all.
        $provider3 = new ResumableStreamedProvider([
            new ChatResponse('', 'demo-model', 'demo', new Usage(10, 4, 14), null, [
                new ToolCall('call_l', 'lookup_order', '{"order_id":"ORD-4"}'),
            ], 'tool_calls'),
            new ChatResponse('订单已发货。', 'demo-model', 'demo', new Usage(10, 4, 14), null, [], 'stop'),
        ]);
        $relay3 = (new Relay(0, 0))->addProvider($provider3);
        $checkpoints3 = new CheckpointStore(new ArrayCache(), 3600);
        $runner3 = new AgentRunner($relay3, ['demo'], 'demo-model', null, [
            'checkpoints' => $checkpoints3,
            'defer_approvals' => true,
            'approval_required' => static function (Tool $tool): bool {
                return $tool->name === 'refund_order';
            },
            'max_turns' => 4,
        ]);
        $runner3->register(new Tool('lookup_order', 'Lookup', ['type' => 'object']), static function (): string {
            return '{"status":"shipped"}';
        });
        $answer = $runner3->runResumable('run:auto-only', '查订单');
        self::assertSame('answer', $answer->stopReason);
        self::assertSame('订单已发货。', $answer->answer);
        self::assertNull($checkpoints3->load('run:auto-only'), 'completed run cleans its checkpoint');
    }
}

/**
 * Scripted provider whose stream() yields real StreamDelta chunks (including
 * tool-call fragments), so AgentRunner's streaming path is exercised end to end.
 */
final class ResumableStreamedProvider implements Provider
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
        if ($response->toolCalls !== null && $response->toolCalls !== []) {
            $fragments = [];
            foreach ($response->toolCalls as $index => $call) {
                $fragments[] = [
                    'index' => $index,
                    'id' => $call->id,
                    'type' => 'function',
                    'function' => ['name' => $call->name, 'arguments' => $call->arguments],
                ];
            }
            yield new StreamDelta('', 'assistant', 'tool_calls', $response->usage, 'demo', $fragments);

            return;
        }
        $content = (string) $response->content;
        $chunks = preg_split('//u', $content, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $step = max(1, (int) ceil(count($chunks) / 4));
        $groups = array_chunk($chunks, $step);
        foreach ($groups as $i => $group) {
            $last = $i === count($groups) - 1;
            yield new StreamDelta(implode('', $group), $i === 0 ? 'assistant' : null, $last ? 'stop' : null, $last ? $response->usage : null, 'demo');
        }
    }
}
