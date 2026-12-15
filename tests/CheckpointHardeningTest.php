<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Agent\AgentRunCheckpoint;
use Relay\Agent\AgentRunner;
use Relay\Agent\CheckpointStore;
use Relay\Agent\ToolRegistry;
use Relay\Contracts\CacheStore;
use Relay\Contracts\Provider;
use Relay\Contracts\ToolExecutor;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;
use Relay\Exceptions\RelayException;
use Relay\Relay;
use Relay\Retrieval\ArrayCache;

final class CheckpointHardeningTest extends TestCase
{
    public function testResumeMidTurnSkipsAlreadyCompletedTools(): void
    {
        $provider = new HardeningFakeProvider([
            $this->toolCallResponse([
                ['id' => 'c1', 'name' => 'first', 'arguments' => '{}'],
                ['id' => 'c2', 'name' => 'boom', 'arguments' => '{}'],
            ]),
            $this->textResponse('done'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $executor = new HardeningExecutor();
        $executor->failOnBoom = true;
        $store = new CheckpointStore(new ArrayCache(), 3600);
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', $executor, ['checkpoints' => $store]);

        try {
            $runner->runResumable('run-mid', 'go');
            self::fail('Expected tool failure to propagate.');
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        $saved = $store->load('run-mid');
        self::assertNotNull($saved);
        self::assertSame(AgentRunCheckpoint::STATUS_RUNNING, $saved->status);
        self::assertSame(1, $saved->completedTurns);
        self::assertSame(['first', 'boom'], array_map(static function (ToolCall $call): string {
            return $call->name;
        }, $saved->pendingCalls));
        self::assertSame(['one', null], $saved->pendingOutputs);
        self::assertSame([], $saved->calls, 'no finished call is appended before the turn completes');

        // "first" ran once before the crash; resume must not run it again.
        self::assertSame(['first', 'boom'], $executor->calls);
        $executor->failOnBoom = false;

        $done = $runner->resumeRun('run-mid');

        self::assertSame('done', $done->answer);
        self::assertSame('answer', $done->stopReason);
        self::assertSame(['one', 'two'], $done->toolResults);
        self::assertSame(['first', 'boom', 'boom'], $executor->calls);
        self::assertCount(2, $provider->requests, 'turn 1 must not be re-requested from the model');
        self::assertNull($store->load('run-mid'));
    }

    public function testResumeRunningCheckpointReappliesApprovalHookOutsideDeferredMode(): void
    {
        $provider = new HardeningFakeProvider([$this->textResponse('done')]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $dangerRuns = 0;
        $registry = new ToolRegistry();
        $registry->register(new Tool('first', 'First', ['type' => 'object']), static function (): string {
            return 'one';
        });
        $registry->register(new Tool('danger', 'Danger', ['type' => 'object']), static function () use (&$dangerRuns): string {
            $dangerRuns++;

            return 'boom';
        });

        $store = new CheckpointStore(new ArrayCache());
        $checkpoint = new AgentRunCheckpoint(
            [Message::user('go')],
            1,
            [],
            [],
            [],
            ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
            AgentRunCheckpoint::STATUS_RUNNING,
            [
                new ToolCall('c1', 'first', '{}'),
                new ToolCall('c2', 'danger', '{}'),
            ],
            false,
            ['one', null]
        );
        $store->save('hook-run', $checkpoint);

        $runner = new AgentRunner($relay, ['fake'], 'fake-model', $registry, [
            'checkpoints' => $store,
            'on_approval' => static function (Tool $tool): bool {
                return $tool->name !== 'danger';
            },
        ]);

        $done = $runner->resumeRun('hook-run');

        self::assertSame(0, $dangerRuns, 'the unapproved tool must not run on resumed execution');
        self::assertSame('done', $done->answer);
        self::assertSame('one', $done->toolResults[0]);
        self::assertStringContainsString('rejected by the approval policy', $done->toolResults[1]);
        self::assertNull($store->load('hook-run'));
    }

    public function testResumeAfterCrashDuringDeferredApprovedToolsDoesNotReask(): void
    {
        $provider = new HardeningFakeProvider([
            $this->toolCallResponse([
                ['id' => 'c1', 'name' => 'first', 'arguments' => '{}'],
                ['id' => 'c2', 'name' => 'boom', 'arguments' => '{}'],
            ]),
            $this->textResponse('approved done'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $executor = new HardeningExecutor();
        $executor->failOnBoom = true;
        $cache = new ArrayCache();
        $store = new CheckpointStore($cache);
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', $executor, [
            'checkpoints' => $store,
            'defer_approvals' => true,
        ]);

        $paused = $runner->runResumable('run-appr', 'go');
        self::assertSame('awaiting_approval', $paused->stopReason);
        self::assertCount(1, $store->pending());
        self::assertSame(['c1', 'c2'], array_map(static function (ToolCall $call): string {
            return $call->id;
        }, $store->pending()[0]['pending_calls']));

        try {
            $runner->resumeRun('run-appr', ['c1' => true, 'c2' => true]);
            self::fail('Expected tool failure to propagate.');
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        $saved = $store->load('run-appr');
        self::assertNotNull($saved);
        self::assertSame(AgentRunCheckpoint::STATUS_RUNNING, $saved->status);
        self::assertSame(['one', null], $saved->pendingOutputs);
        self::assertSame([], $store->pending(), 'a running checkpoint is no longer awaiting approval');
        self::assertSame(['first', 'boom'], $executor->calls);

        $executor->failOnBoom = false;
        $done = $runner->resumeRun('run-appr');

        self::assertSame('approved done', $done->answer);
        self::assertSame(['one', 'two'], $done->toolResults);
        self::assertSame(['first', 'boom', 'boom'], $executor->calls);
        self::assertNull($store->load('run-appr'));
    }

    public function testParallelToolProgressPersistsAfterEachCall(): void
    {
        $provider = new HardeningFakeProvider([
            $this->toolCallResponse([
                ['id' => 'c1', 'name' => 'first', 'arguments' => '{}'],
                ['id' => 'c2', 'name' => 'second', 'arguments' => '{}'],
            ]),
            $this->textResponse('parallel done'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $registry = new ToolRegistry();
        $registry->register(new Tool('first', 'First', ['type' => 'object']), static function (): string {
            return 'one';
        });
        $registry->register(new Tool('second', 'Second', ['type' => 'object']), static function (): string {
            return 'two';
        });
        $cache = new RecordingArrayCache();
        $store = new CheckpointStore($cache);
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', $registry, ['checkpoints' => $store]);

        $result = $runner->runResumable('run-par', 'go');

        self::assertSame('parallel done', $result->answer);
        self::assertSame(['one', 'two'], $result->toolResults);
        self::assertNull($store->load('run-par'));

        $snapshots = [];
        $key = $store->key('run-par');
        foreach ($cache->writes as $write) {
            if (($write['key'] ?? null) !== $key || ! is_array($write['value'])) {
                continue;
            }
            if (($write['value']['status'] ?? null) === AgentRunCheckpoint::STATUS_RUNNING
                && ($write['value']['pending_calls'] ?? []) !== []
            ) {
                $snapshots[] = $write['value']['pending_outputs'] ?? null;
            }
        }

        self::assertContains(['one', null], $snapshots, 'progress is persisted after the first tool settles');
        self::assertContains(['one', 'two'], $snapshots, 'progress is persisted after all tools settle');
    }

    public function testPendingApprovalIndexTracksAndPurging(): void
    {
        $provider = new HardeningFakeProvider([
            $this->toolCallResponse([['id' => 'a1', 'name' => 'first', 'arguments' => '{}']]),
            $this->toolCallResponse([['id' => 'b1', 'name' => 'first', 'arguments' => '{}']]),
            $this->textResponse('p1 done'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $executor = new HardeningExecutor();
        $cache = new ArrayCache();
        $store = new CheckpointStore($cache, 3600);
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', $executor, [
            'checkpoints' => $store,
            'defer_approvals' => true,
        ]);

        $runner->runResumable('pending-a', 'one');
        $runner->runResumable('pending-b', 'two');

        $pending = $store->pending();
        self::assertCount(2, $pending);
        self::assertSame('pending-a', $pending[0]['run_id']);
        self::assertSame('pending-b', $pending[1]['run_id']);
        self::assertSame(1, $pending[0]['completed_turns']);
        self::assertSame('a1', $pending[0]['pending_calls'][0]->id);

        $runner->resumeRun('pending-a', ['a1' => true]);
        $pending = $store->pending();
        self::assertCount(1, $pending);
        self::assertSame('pending-b', $pending[0]['run_id']);

        // Simulate a checkpoint that expired (or was evicted) behind the index's back.
        $cache->delete($store->key('pending-b'));
        self::assertSame([], $store->pending(), 'pending() lazily drops stale entries');
        self::assertSame(0, $store->purgePending(), 'the stale entry was already dropped');

        // A fresh awaiting checkpoint whose storage disappears is purged by purgePending().
        $store->save('ghost', new AgentRunCheckpoint(
            [Message::user('hi')],
            1,
            [],
            [],
            [],
            ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
            AgentRunCheckpoint::STATUS_AWAITING_APPROVAL,
            [new ToolCall('g1', 'first', '{}')]
        ));
        self::assertCount(1, $store->pending());
        $cache->delete($store->key('ghost'));
        self::assertSame(1, $store->purgePending());
        self::assertSame([], $store->pending());
    }

    public function testCompressionRoundTripAndStats(): void
    {
        $messages = [Message::system('sys')];
        for ($i = 0; $i < 30; $i++) {
            $messages[] = Message::user(str_repeat('repeated context chunk ', 40).$i);
        }
        // Add a tool-call message and a tool result to prove rich storage survives.
        $messages[] = Message::assistantWithToolCalls([new ToolCall('t1', 'first', '{"x":1}')], 'calling');
        $messages[] = Message::toolResult('t1', 'one');
        $checkpoint = new AgentRunCheckpoint($messages, 3, [new ToolCall('t1', 'first', '{"x":1}')], ['one']);

        $plainCache = new ArrayCache();
        $plain = new CheckpointStore($plainCache);
        $plain->save('cmp', $checkpoint);

        $gzCache = new ArrayCache();
        $gz = new CheckpointStore($gzCache, 3600, ['compress' => true]);
        $gz->save('cmp', $checkpoint);

        $raw = $gzCache->get($gz->key('cmp'));
        self::assertIsArray($raw);
        self::assertArrayHasKey('__relay_checkpoint_gz', $raw);

        $loaded = $gz->load('cmp');
        self::assertNotNull($loaded);
        self::assertCount(count($messages), $loaded->messages);
        self::assertSame(3, $loaded->completedTurns);
        self::assertSame('t1', $loaded->calls[0]->id);
        self::assertSame('one', $loaded->results[0]);
        self::assertSame('calling', $loaded->messages[count($messages) - 2]->content);
        self::assertSame('one', $loaded->messages[count($messages) - 1]->content);

        $plainStats = $plain->stats('cmp');
        $gzStats = $gz->stats('cmp');
        self::assertNotNull($plainStats);
        self::assertNotNull($gzStats);
        self::assertFalse($plainStats['compressed']);
        self::assertTrue($gzStats['compressed']);
        self::assertSame(3, $gzStats['completed_turns']);
        self::assertSame(1, $gzStats['calls']);
        self::assertLessThan($plainStats['bytes'], $gzStats['bytes'], 'gzip should shrink a repetitive checkpoint');
        self::assertSame($gzStats['bytes'], $gz->size('cmp'));
        self::assertNull($gz->stats('missing'));
        self::assertNull($gz->size('missing'));

        $gzCache->set($gz->key('broken-gz'), ['__relay_checkpoint_gz' => '!!!not-base64!!!']);
        try {
            $gz->load('broken-gz');
            self::fail('Expected RelayException for corrupt compressed checkpoint.');
        } catch (RelayException $e) {
            self::assertStringContainsString('corrupt', $e->getMessage());
        }
    }

    public function testRunLeaseBlocksConcurrentWorkersAndIsReleased(): void
    {
        $cache = new ArrayCache();
        $store = new CheckpointStore($cache);

        $tokenA = $store->acquire('lease-run', 'worker-a');
        self::assertNotSame('', $tokenA);
        try {
            $store->acquire('lease-run', 'worker-b');
            self::fail('Expected a second acquire to be rejected.');
        } catch (RelayException $e) {
            self::assertStringContainsString('already being driven', $e->getMessage());
        }

        // A stale token cannot overwrite progress once another lease exists.
        $store->release('lease-run', $tokenA);
        $tokenB = $store->acquire('lease-run', 'worker-b');
        try {
            $store->save('lease-run', new AgentRunCheckpoint([Message::user('hi')]), $tokenA);
            self::fail('Expected stale lease token to be rejected.');
        } catch (RelayException $e) {
            self::assertStringContainsString('lease', $e->getMessage());
        }
        self::assertNull($store->load('lease-run'), 'stale writer must not persist anything');

        // An expired lease can be taken over.
        $cache->set($store->lockKey('lease-run'), [
            'token' => $tokenB,
            'owner' => 'worker-b',
            'expires_at' => microtime(true) - 5,
        ], 10);
        $tokenC = $store->acquire('lease-run', 'worker-c');
        self::assertNotSame('', $tokenC);
        $store->release('lease-run', $tokenC);
        self::assertNull($cache->get($store->lockKey('lease-run')));

        // lock_ttl = 0 disables locking entirely.
        $unlocked = new CheckpointStore(new ArrayCache(), null, ['lock_ttl' => 0]);
        self::assertFalse($unlocked->lockingEnabled());
        self::assertSame('', $unlocked->acquire('lease-run'));
        $unlocked->save('lease-run', new AgentRunCheckpoint([Message::user('ok')]));
        self::assertNotNull($unlocked->load('lease-run'));

        try {
            new CheckpointStore(new ArrayCache(), null, ['lock_ttl' => -1]);
            self::fail('Expected negative lock_ttl to be rejected.');
        } catch (RelayException $e) {
            self::assertStringContainsString('lock_ttl', $e->getMessage());
        }
    }

    public function testRunnerRejectsBusyRunAndReleasesLeaseAfterFailure(): void
    {
        $provider = new HardeningFakeProvider([
            new \RuntimeException('provider boom'),
            $this->textResponse('recovered'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $cache = new ArrayCache();
        $store = new CheckpointStore($cache);
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, ['checkpoints' => $store]);

        $otherToken = $store->acquire('busy-run', 'other-worker');
        try {
            $runner->runResumable('busy-run', 'go');
            self::fail('Expected busy run to be rejected.');
        } catch (RelayException $e) {
            self::assertStringContainsString('already being driven', $e->getMessage());
        }
        self::assertNull($store->load('busy-run'), 'no checkpoint written for a rejected run');
        $store->release('busy-run', $otherToken);

        try {
            $runner->runResumable('busy-run', 'go');
            self::fail('Expected the provider failure to propagate.');
        } catch (RelayException $e) {
            self::assertStringContainsString('All providers failed', $e->getMessage());
        }
        self::assertNull($cache->get($store->lockKey('busy-run')), 'lease must be released after a failure');

        $done = $runner->resumeRun('busy-run');
        self::assertSame('recovered', $done->answer);
        self::assertNull($cache->get($store->lockKey('busy-run')));
        self::assertNull($store->load('busy-run'));
    }

    public function testCheckpointSchemaV2RoundTripAndV1BackwardCompatibility(): void
    {
        $cp = new AgentRunCheckpoint(
            [Message::user('hi')],
            1,
            [],
            [],
            [],
            ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
            AgentRunCheckpoint::STATUS_RUNNING,
            [new ToolCall('c1', 'first', '{}'), new ToolCall('c2', 'boom', '{}')],
            true,
            ['one', null]
        );
        $array = $cp->toArray();
        self::assertSame(2, $array['schema_version']);
        self::assertSame(['one', null], $array['pending_outputs']);

        $restored = AgentRunCheckpoint::fromArray($array);
        self::assertSame(['one', null], $restored->pendingOutputs);
        self::assertSame(['first', 'boom'], array_map(static function (ToolCall $call): string {
            return $call->name;
        }, $restored->pendingCalls));
        self::assertTrue($restored->pendingRepeated);

        // A v1 checkpoint has no pending_outputs; slots default to null.
        $v1 = $array;
        unset($v1['pending_outputs']);
        $v1['schema_version'] = 1;
        $legacy = AgentRunCheckpoint::fromArray($v1);
        self::assertSame([null, null], $legacy->pendingOutputs);

        // Misaligned pending_outputs is corruption, not silently padded.
        $bad = $array;
        $bad['pending_outputs'] = ['only-one'];
        $cache = new ArrayCache();
        $store = new CheckpointStore($cache);
        $cache->set($store->key('misaligned'), $bad);
        try {
            $store->load('misaligned');
            self::fail('Expected RelayException for misaligned pending outputs.');
        } catch (RelayException $e) {
            self::assertStringContainsString('corrupt', $e->getMessage());
        }
    }

    /**
     * @param array<int, array{id: string, name: string, arguments: string}> $calls
     */
    private function toolCallResponse(array $calls): ChatResponse
    {
        $toolCalls = [];
        foreach ($calls as $call) {
            $toolCalls[] = new ToolCall($call['id'], $call['name'], $call['arguments']);
        }

        return new ChatResponse('', 'fake-model', 'fake', null, null, $toolCalls, 'tool_calls');
    }

    private function textResponse(string $content): ChatResponse
    {
        return new ChatResponse($content, 'fake-model', 'fake', null, null, [], 'stop');
    }
}

/**
 * Scripted provider for checkpoint hardening tests.
 */
final class HardeningFakeProvider implements Provider
{
    /** @var list<ChatResponse|\Throwable> */
    private array $script;

    /** @var list<ChatRequest> */
    public array $requests = [];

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
            throw new \RuntimeException('HardeningFakeProvider script exhausted.');
        }
        $item = array_shift($this->script);
        if ($item instanceof \Throwable) {
            throw $item;
        }

        return $item;
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->chat($request);

        yield new StreamDelta($response->content, 'assistant', $response->finishReason ?? 'stop', $response->usage, 'fake');
    }
}

/**
 * Deterministic serial executor that can simulate a crash mid-turn by throwing
 * from the "boom" tool until the flag is cleared.
 */
final class HardeningExecutor implements ToolExecutor
{
    /** @var list<string> */
    public array $calls = [];

    public bool $failOnBoom = false;

    public function execute(string $name, array $arguments): string
    {
        $this->calls[] = $name;
        if ($name === 'boom') {
            if ($this->failOnBoom) {
                throw new \RuntimeException('boom');
            }

            return 'two';
        }

        return 'one';
    }
}

/**
 * ArrayCache wrapper that records every write so tests can inspect intermediate
 * checkpoint snapshots.
 */
final class RecordingArrayCache implements CacheStore
{
    private ArrayCache $inner;

    /** @var list<array{key: string, value: mixed}> */
    public array $writes = [];

    public function __construct()
    {
        $this->inner = new ArrayCache();
    }

    public function get(string $key)
    {
        return $this->inner->get($key);
    }

    public function set(string $key, $value, ?int $ttlSeconds = null): void
    {
        $this->writes[] = ['key' => $key, 'value' => $value];
        $this->inner->set($key, $value, $ttlSeconds);
    }

    public function delete(string $key): void
    {
        $this->inner->delete($key);
    }

    public function clear(): void
    {
        $this->inner->clear();
    }
}
