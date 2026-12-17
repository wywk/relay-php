<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Agent\AgentRunCheckpoint;
use Relay\Agent\AgentRunner;
use Relay\Agent\ApprovalQueue;
use Relay\Agent\CheckpointStore;
use Relay\Contracts\Provider;
use Relay\DTO\AgentResult;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;
use Relay\DTO\Usage;
use Relay\Exceptions\RelayException;
use Relay\Relay;
use Relay\Retrieval\ArrayCache;

final class ApprovalQueueTest extends TestCase
{
    public function testApprovalTimeoutSetsDeadlineAndQueueExposesMetadata(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $provider = new QueueFakeProvider([
            $this->toolCallResponse([
                ['id' => 'c1', 'name' => 'deploy', 'arguments' => '{"env":"prod"}'],
            ]),
            $this->textResponse('done'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore(new ArrayCache(), 3600);
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'checkpoints' => $checkpoints,
            'defer_approvals' => true,
            'approval_timeout' => 60,
            'clock' => $clock,
        ]);
        $runner->register(new Tool('deploy', 'Deploy', ['type' => 'object']), static function (): string {
            return 'deployed';
        });

        $runner->runResumable('run-1', 'deploy it');

        $checkpoint = $checkpoints->load('run-1');
        self::assertNotNull($checkpoint);
        self::assertSame(1060.0, $checkpoint->pendingDeadline);
        self::assertFalse($checkpoint->isApprovalExpired($now));

        $queue = new ApprovalQueue($checkpoints, ['clock' => $clock]);
        $pending = $queue->pending();
        self::assertCount(1, $pending);
        self::assertSame('run-1', $pending[0]['run_id']);
        self::assertSame(1060.0, $pending[0]['deadline']);
        self::assertFalse($pending[0]['expired']);
        self::assertSame([], $pending[0]['decisions']);
        self::assertCount(1, $pending[0]['pending_calls']);
        self::assertSame('deploy', $pending[0]['pending_calls'][0]->name);
        self::assertSame('run-1', $queue->get('run-1')['run_id']);
        self::assertNull($queue->get('missing'));

        $now = 1060.0;
        self::assertTrue($queue->pending()[0]['expired'], 'deadline reached counts as expired');
    }

    public function testDecisionsAreStoredValidatedAndMergedOnResume(): void
    {
        $provider = new QueueFakeProvider([
            $this->toolCallResponse([
                ['id' => 'c1', 'name' => 'read', 'arguments' => '{}'],
                ['id' => 'c2', 'name' => 'delete', 'arguments' => '{}'],
            ]),
            $this->textResponse('finished'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore(new ArrayCache(), 3600);
        $called = [];
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'checkpoints' => $checkpoints,
            'defer_approvals' => true,
        ]);
        $runner->register(new Tool('read', 'Read', ['type' => 'object']), static function () use (&$called): string {
            $called[] = 'read';

            return 'data';
        });
        $runner->register(new Tool('delete', 'Delete', ['type' => 'object']), static function () use (&$called): string {
            $called[] = 'delete';

            return 'deleted';
        });

        $runner->runResumable('run-1', 'go');

        $queueA = new ApprovalQueue($checkpoints);
        $queueA->approve('run-1', 'c1');
        $queueA->reject('run-1', 'c2', 'too risky');

        // A second queue instance (e.g. another worker) sees persisted decisions.
        $queueB = new ApprovalQueue($checkpoints);
        self::assertSame(['c1' => true, 'c2' => 'too risky'], $queueB->decisions('run-1'));

        foreach ([
            static function () use ($queueB): void {
                $queueB->decide('run-1', 'nope', true);
            },
            static function () use ($queueB): void {
                $queueB->decide('missing', 'c1', true);
            },
            static function () use ($queueB): void {
                $queueB->decide('run-1', 'c1', 123);
            },
        ] as $index => $attempt) {
            try {
                $attempt();
                self::fail('expected invalid decision case '.$index.' to throw');
            } catch (RelayException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }

        $done = $queueB->resume($runner, 'run-1');

        self::assertSame('answer', $done->stopReason);
        self::assertSame('finished', $done->answer);
        self::assertSame(['read'], $called);
        self::assertCount(2, $done->toolCalls);
        self::assertSame('data', $done->toolResults[0]);
        self::assertStringContainsString('too risky', $done->toolResults[1]);
        self::assertNull($checkpoints->load('run-1'));
        self::assertSame([], $queueB->decisions('run-1'), 'decisions are cleared after a successful resume');

        // Explicit overrides passed to resume() win over stored decisions.
        $provider2 = new QueueFakeProvider([
            $this->toolCallResponse([['id' => 'x1', 'name' => 'read', 'arguments' => '{}']]),
            $this->textResponse('override ok'),
        ]);
        $relay2 = (new Relay(0, 0))->addProvider($provider2);
        $checkpoints2 = new CheckpointStore(new ArrayCache());
        $ran = false;
        $runner2 = new AgentRunner($relay2, ['fake'], 'fake-model', null, [
            'checkpoints' => $checkpoints2,
            'defer_approvals' => true,
        ]);
        $runner2->register(new Tool('read', 'Read', ['type' => 'object']), static function () use (&$ran): string {
            $ran = true;

            return 'ok';
        });
        $runner2->runResumable('run-2', 'go');
        $queue2 = new ApprovalQueue($checkpoints2);
        $queue2->reject('run-2', 'x1');
        $result2 = $queue2->resume($runner2, 'run-2', ['x1' => true]);
        self::assertTrue($ran, 'explicit override should approve');
        self::assertSame('override ok', $result2->answer);
    }

    public function testExpiredApprovalsFailClosedEvenWithExplicitApproval(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $provider = new QueueFakeProvider([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'deploy', 'arguments' => '{}']]),
            $this->textResponse('continued after timeout'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore(new ArrayCache());
        $ran = false;
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'checkpoints' => $checkpoints,
            'defer_approvals' => true,
            'approval_timeout' => 10,
            'clock' => $clock,
        ]);
        $runner->register(new Tool('deploy', 'Deploy', ['type' => 'object']), static function () use (&$ran): string {
            $ran = true;

            return 'deployed';
        });

        $runner->runResumable('run-1', 'go');
        $queue = new ApprovalQueue($checkpoints, ['clock' => $clock]);
        $queue->approve('run-1', 'c1');

        $now = 1015.0; // past the 1010 deadline
        $done = $queue->resume($runner, 'run-1');

        self::assertFalse($ran, 'expired approval must never execute the tool');
        self::assertSame('answer', $done->stopReason);
        self::assertSame('continued after timeout', $done->answer);
        self::assertStringContainsString('approval timed out', $done->toolResults[0]);
        self::assertSame([], $queue->decisions('run-1'));
    }

    public function testExpireOverdueSweepsOnlyExpiredRuns(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $provider = new QueueFakeProvider([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'deploy', 'arguments' => '{}']]),
            $this->toolCallResponse([['id' => 'c2', 'name' => 'deploy', 'arguments' => '{}']]),
            $this->textResponse('expired run done'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore(new ArrayCache());
        $executed = 0;
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'checkpoints' => $checkpoints,
            'defer_approvals' => true,
            'approval_timeout' => 10,
            'clock' => $clock,
        ]);
        $runner->register(new Tool('deploy', 'Deploy', ['type' => 'object']), static function () use (&$executed): string {
            $executed++;

            return 'deployed';
        });

        $runner->runResumable('run-old', 'go 1');
        $now = 1005.0;
        $runner->runResumable('run-new', 'go 2');

        $queue = new ApprovalQueue($checkpoints, ['clock' => $clock]);
        self::assertSame([], $queue->expireOverdue($runner), 'nothing expired at now=1005');

        $now = 1011.0; // run-old deadline 1010 passed; run-new deadline 1015 not yet
        $swept = $queue->expireOverdue($runner);

        self::assertSame(['run-old'], array_keys($swept));
        self::assertNull($swept['run-old']['error']);
        self::assertNotNull($swept['run-old']['result']);
        self::assertSame('expired run done', $swept['run-old']['result']->answer);
        self::assertSame(0, $executed, 'expired run rejects tools instead of executing them');
        self::assertStringContainsString('approval timed out', $swept['run-old']['result']->toolResults[0]);
        self::assertNotNull($checkpoints->load('run-new'), 'non-expired run remains pending');
    }

    public function testResumeAllIsolatesPerRunFailures(): void
    {
        $provider = new QueueFakeProvider([
            $this->toolCallResponse([['id' => 'a1', 'name' => 'echo', 'arguments' => '{}']]),
            $this->toolCallResponse([['id' => 'b1', 'name' => 'echo', 'arguments' => '{}']]),
            new \RuntimeException('provider boom'),
            $this->textResponse('run b done'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore(new ArrayCache());
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'checkpoints' => $checkpoints,
            'defer_approvals' => true,
        ]);
        $runner->register(new Tool('echo', 'Echo', ['type' => 'object']), static function (): string {
            return 'ok';
        });

        $runner->runResumable('run-a', 'first');
        $runner->runResumable('run-b', 'second');

        $queue = new ApprovalQueue($checkpoints);
        $queue->approve('run-a', 'a1');
        $queue->approve('run-b', 'b1');

        $results = $queue->resumeAll($runner);

        self::assertSame(['run-a', 'run-b'], array_keys($results));
        self::assertNull($results['run-a']['result']);
        self::assertInstanceOf(RelayException::class, $results['run-a']['error']);
        self::assertNotNull($results['run-b']['result']);
        self::assertNull($results['run-b']['error']);
        self::assertSame('run b done', $results['run-b']['result']->answer);
        self::assertNull($checkpoints->load('run-b'));
        self::assertSame(['a1' => true], $queue->decisions('run-a'), 'decisions remain for the failed run');
        self::assertSame([], $queue->decisions('run-b'), 'successful resume clears decisions');
    }

    public function testOnAwaitingApprovalHookAndSwallowedHookFailure(): void
    {
        $provider = new QueueFakeProvider([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'deploy', 'arguments' => '{}']]),
            $this->toolCallResponse([['id' => 'c2', 'name' => 'deploy', 'arguments' => '{}']]),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore(new ArrayCache());
        $seen = [];
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'checkpoints' => $checkpoints,
            'defer_approvals' => true,
            'on_awaiting_approval' => static function (string $runId, AgentResult $result) use (&$seen): void {
                $seen[] = [$runId, $result->stopReason, count($result->pendingToolCalls)];
            },
        ]);
        $runner->register(new Tool('deploy', 'Deploy', ['type' => 'object']), static function (): string {
            return 'ok';
        });

        $runner->runResumable('run-hook', 'go');
        self::assertSame([['run-hook', 'awaiting_approval', 1]], $seen);

        $throwing = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'checkpoints' => $checkpoints,
            'defer_approvals' => true,
            'on_awaiting_approval' => static function (): void {
                throw new \RuntimeException('webhook down');
            },
        ]);
        $throwing->register(new Tool('deploy', 'Deploy', ['type' => 'object']), static function (): string {
            return 'ok';
        });
        $paused = $throwing->runResumable('run-throwing', 'go');
        self::assertSame('awaiting_approval', $paused->stopReason);
        self::assertNotNull($checkpoints->load('run-throwing'));
    }

    public function testDecisionStorageRoundTripAndCleanup(): void
    {
        $store = new ArrayCache();
        $checkpoints = new CheckpointStore($store, 120);
        $checkpoints->save('run-1', new AgentRunCheckpoint([Message::user('hi')]));

        self::assertSame([], $checkpoints->loadDecisions('run-1'));
        $checkpoints->saveDecisions('run-1', ['c1' => true, 'c2' => 'no']);
        self::assertSame(['c1' => true, 'c2' => 'no'], $checkpoints->loadDecisions('run-1'));
        self::assertStringContainsString('run-1', $checkpoints->decisionsKey('run-1'));

        $checkpoints->saveDecisions('run-1', []);
        self::assertSame([], $checkpoints->loadDecisions('run-1'));

        $checkpoints->saveDecisions('run-1', ['c1' => true]);
        $checkpoints->delete('run-1');
        self::assertSame([], $checkpoints->loadDecisions('run-1'), 'deleting the checkpoint clears decisions');
        self::assertNull($store->get($checkpoints->decisionsKey('run-1')));
    }

    public function testPurgeAndQueueValidation(): void
    {
        $cache = new ArrayCache();
        $checkpoints = new CheckpointStore($cache);
        $checkpoints->save('stale', new AgentRunCheckpoint(
            [Message::user('hi')],
            1,
            [],
            [],
            [],
            ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
            AgentRunCheckpoint::STATUS_AWAITING_APPROVAL,
            [new ToolCall('c1', 'x', '{}')]
        ));
        $cache->delete($checkpoints->key('stale'));

        $queue = new ApprovalQueue($checkpoints);
        self::assertSame([], $queue->pending());
        self::assertSame(0, $queue->purge(), 'pending() already lazily dropped the stale entry');

        $checkpoints->save('stale2', new AgentRunCheckpoint(
            [Message::user('hi')],
            1,
            [],
            [],
            [],
            ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
            AgentRunCheckpoint::STATUS_AWAITING_APPROVAL,
            [new ToolCall('c1', 'x', '{}')]
        ));
        $cache->delete($checkpoints->key('stale2'));
        self::assertSame(1, $queue->purge());

        try {
            new ApprovalQueue($checkpoints, ['clock' => 'not-callable']);
            self::fail('expected invalid clock to throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('clock', $e->getMessage());
        }
    }

    /**
     * @param list<array<string, mixed>> $calls
     */
    private function toolCallResponse(array $calls, string $content = ''): ChatResponse
    {
        $toolCalls = [];
        foreach ($calls as $call) {
            $toolCalls[] = new ToolCall($call['id'], $call['name'], $call['arguments']);
        }

        return new ChatResponse($content, 'fake-model', 'fake', new Usage(1, 1, 2), null, $toolCalls, 'tool_calls');
    }

    private function textResponse(string $text): ChatResponse
    {
        return new ChatResponse($text, 'fake-model', 'fake', new Usage(1, 1, 2), null, [], 'stop');
    }
}

final class QueueFakeProvider implements Provider
{
    /** @var list<ChatRequest> */
    public array $requests = [];

    /** @var list<ChatResponse|\Throwable> */
    private array $script;

    /**
     * @param list<ChatResponse|\Throwable> $script
     */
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
        $this->requests[] = $request;
        if ($this->script === []) {
            throw new \RuntimeException('QueueFakeProvider script exhausted.');
        }
        $next = array_shift($this->script);
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->chat($request);
        yield new StreamDelta($response->content, 'assistant', $response->finishReason ?? 'stop', $response->usage, 'fake');
    }
}
