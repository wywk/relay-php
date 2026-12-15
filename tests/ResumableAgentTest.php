<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Agent\AgentRunCheckpoint;
use Relay\Agent\AgentRunner;
use Relay\Agent\CheckpointStore;
use Relay\Agent\Session;
use Relay\Agent\SubAgentTool;
use Relay\Contracts\Provider;
use Relay\DTO\AgentResult;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;
use Relay\Exceptions\RelayException;
use Relay\Relay;
use Relay\Retrieval\ArrayCache;

final class ResumableAgentTest extends TestCase
{
    public function testCheckpointPauseAndResumeWithApprovalDecisions(): void
    {
        $provider = new ResumableFakeProvider([
            $this->toolCallResponse([
                ['id' => 'c1', 'name' => 'weather', 'arguments' => '{"city":"北京"}'],
                ['id' => 'c2', 'name' => 'delete_all', 'arguments' => '{}'],
            ]),
            $this->textResponse('完成：天气已查，删除被拒绝。'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore(new ArrayCache(), 3600);
        $called = [];

        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'system' => 'sys',
            'checkpoints' => $checkpoints,
            'defer_approvals' => true,
        ]);
        $runner->register(new Tool('weather', 'Weather', ['type' => 'object']), static function (array $args) use (&$called): string {
            $called[] = 'weather';

            return '北京: 晴 28C';
        });
        $runner->register(new Tool('delete_all', 'Delete', ['type' => 'object']), static function (array $args) use (&$called): string {
            $called[] = 'delete_all';

            return 'deleted';
        });

        $paused = $runner->runResumable('run-1', '北京天气怎么样？顺便删库');

        self::assertSame('awaiting_approval', $paused->stopReason);
        self::assertTrue($paused->awaitingApproval());
        self::assertSame('', $paused->answer);
        self::assertSame(1, $paused->turns);
        self::assertCount(2, $paused->pendingToolCalls);
        self::assertSame('c1', $paused->pendingToolCalls[0]->id);
        self::assertSame('c2', $paused->pendingToolCalls[1]->id);
        self::assertSame([], $called, 'tools must not run while awaiting approval');
        self::assertCount(1, $provider->requests);

        $saved = $checkpoints->load('run-1');
        self::assertNotNull($saved);
        self::assertTrue($saved->isAwaitingApproval());
        self::assertSame(1, $saved->completedTurns);
        self::assertSame(['system', 'user', 'assistant'], array_map(static function (Message $m): string {
            return $m->role;
        }, $saved->messages));

        $done = $runner->resumeRun('run-1', [
            'c1' => true,
            'c2' => 'dangerous tool',
        ]);

        self::assertSame('answer', $done->stopReason);
        self::assertSame('完成：天气已查，删除被拒绝。', $done->answer);
        self::assertSame(2, $done->turns);
        self::assertSame(['weather'], $called);
        self::assertCount(2, $done->toolCalls);
        self::assertSame('北京: 晴 28C', $done->toolResults[0]);
        self::assertStringContainsString('rejected by the approval policy: dangerous tool', $done->toolResults[1]);
        self::assertCount(2, $provider->requests);
        self::assertNull($checkpoints->load('run-1'), 'completed runs delete their checkpoint');

        $secondRequest = $provider->requests[1];
        self::assertSame(['system', 'user', 'assistant', 'tool', 'tool'], array_map(static function (Message $m): string {
            return $m->role;
        }, $secondRequest->messages));
    }

    public function testMissingApprovalDecisionDefaultsToReject(): void
    {
        $provider = new ResumableFakeProvider([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'danger', 'arguments' => '{}']]),
            $this->textResponse('ok'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore(new ArrayCache());
        $ran = false;
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'checkpoints' => $checkpoints,
            'defer_approvals' => true,
        ]);
        $runner->register(new Tool('danger', 'Danger', ['type' => 'object']), static function () use (&$ran): string {
            $ran = true;

            return 'boom';
        });

        $runner->runResumable('run-2', 'go');
        $done = $runner->resumeRun('run-2', []);

        self::assertFalse($ran);
        self::assertSame('ok', $done->answer);
        self::assertStringContainsString('rejected by the approval policy', $done->toolResults[0]);
    }

    public function testResumeAfterProviderFailureContinuesFromLastCompletedTurn(): void
    {
        $provider = new ResumableFakeProvider([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'echo', 'arguments' => '{"text":"hi"}']]),
            new \RuntimeException('provider boom'),
            $this->textResponse('resumed fine'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore(new ArrayCache());
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, ['checkpoints' => $checkpoints]);
        $runner->register(new Tool('echo', 'Echo', ['type' => 'object']), static function (array $args): string {
            return (string) $args['text'];
        });

        try {
            $runner->runResumable('run-3', 'start');
            self::fail('Expected the provider failure to propagate.');
        } catch (RelayException $e) {
            self::assertStringContainsString('All providers failed', $e->getMessage());
        }

        self::assertCount(2, $provider->requests, 'turn 1 ok, turn 2 failed');
        $checkpoint = $checkpoints->load('run-3');
        self::assertNotNull($checkpoint);
        self::assertSame(AgentRunCheckpoint::STATUS_RUNNING, $checkpoint->status);
        self::assertSame(1, $checkpoint->completedTurns);

        $done = $runner->resumeRun('run-3');

        self::assertSame('resumed fine', $done->answer);
        self::assertSame(2, $done->turns);
        self::assertCount(3, $provider->requests);
        self::assertCount(count($provider->requests[1]->messages), $provider->requests[2]->messages);
        self::assertNull($checkpoints->load('run-3'));
    }

    public function testResumeErrorsOnMissingCheckpointAndDuplicateRunId(): void
    {
        $provider = new ResumableFakeProvider([$this->textResponse('unused')]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore(new ArrayCache());
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, ['checkpoints' => $checkpoints]);

        try {
            $runner->resumeRun('nope');
            self::fail('Expected RelayException.');
        } catch (RelayException $e) {
            self::assertStringContainsString('No checkpoint found', $e->getMessage());
        }

        $checkpoints->save('existing', new AgentRunCheckpoint([Message::user('hi')]));
        try {
            $runner->runResumable('existing', 'again');
            self::fail('Expected RelayException.');
        } catch (RelayException $e) {
            self::assertStringContainsString('already exists', $e->getMessage());
        }

        $noStore = new AgentRunner($relay, ['fake'], 'fake-model');
        $this->expectException(RelayException::class);
        $noStore->runResumable('x', 'y');
    }

    public function testMaxTurnsBudgetSpansPauseAndResume(): void
    {
        $provider = new ResumableFakeProvider([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'echo', 'arguments' => '{}']]),
            $this->toolCallResponse([['id' => 'c2', 'name' => 'echo', 'arguments' => '{}']]),
            $this->textResponse('never reached'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore(new ArrayCache());
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'checkpoints' => $checkpoints,
            'defer_approvals' => true,
            'max_turns' => 2,
        ]);
        $runner->register(new Tool('echo', 'Echo', ['type' => 'object']), static function (): string {
            return 'ok';
        });

        $paused1 = $runner->runResumable('run-4', 'loop');
        self::assertSame('awaiting_approval', $paused1->stopReason);
        self::assertSame(1, $paused1->turns);

        $paused2 = $runner->resumeRun('run-4', ['c1' => true]);
        self::assertSame('awaiting_approval', $paused2->stopReason);
        self::assertSame(2, $paused2->turns);
        self::assertSame('c2', $paused2->pendingToolCalls[0]->id);

        $final = $runner->resumeRun('run-4', ['c2' => true]);
        self::assertSame('max_turns', $final->stopReason);
        self::assertSame(2, $final->turns);
        self::assertCount(2, $final->toolResults);
        self::assertCount(2, $provider->requests, 'turn 3 must not be called after max_turns');
    }

    public function testLoopDetectionSpansPauseAndResume(): void
    {
        $provider = new ResumableFakeProvider([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'echo', 'arguments' => '{"x":1}']]),
            $this->toolCallResponse([['id' => 'c2', 'name' => 'echo', 'arguments' => '{"x":1}']]),
            $this->textResponse('never reached'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore(new ArrayCache());
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'checkpoints' => $checkpoints,
            'defer_approvals' => true,
            'max_repeats' => 2,
        ]);
        $runner->register(new Tool('echo', 'Echo', ['type' => 'object']), static function (): string {
            return 'ok';
        });

        $runner->runResumable('run-5', 'repeat');
        $runner->resumeRun('run-5', ['c1' => true]);
        $paused = $checkpoints->load('run-5');
        self::assertNotNull($paused);
        self::assertSame(AgentRunCheckpoint::STATUS_AWAITING_APPROVAL, $paused->status);
        self::assertTrue($paused->pendingRepeated);

        $final = $runner->resumeRun('run-5', ['c2' => true]);
        self::assertSame('loop', $final->stopReason);
        self::assertSame(2, $final->turns);
        self::assertCount(2, $final->toolResults);
        self::assertNull($checkpoints->load('run-5'));
    }

    public function testResumeRunStreamedStreamsFinalTurn(): void
    {
        $provider = new ResumableFakeProvider([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'echo', 'arguments' => '{}']]),
            $this->textResponse('streamed finish'),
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
        $runner->runResumable('run-6', 'go');

        $chunks = [];
        $result = $runner->resumeRunStreamed('run-6', ['c1' => true], static function (StreamDelta $delta) use (&$chunks): void {
            if ($delta->content !== null) {
                $chunks[] = $delta->content;
            }
        });

        self::assertSame('streamed finish', $result->answer);
        self::assertSame(['streamed finish'], $chunks);
        self::assertSame('answer', $result->stopReason);
    }

    public function testSessionIsPersistedOnlyWhenCheckpointRunCompletes(): void
    {
        $cache = new ArrayCache();
        $provider = new ResumableFakeProvider([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'echo', 'arguments' => '{}']]),
            $this->textResponse('done'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $checkpoints = new CheckpointStore($cache);
        $session = new Session($cache, 'chat:1');
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'checkpoints' => $checkpoints,
            'defer_approvals' => true,
            'session' => $session,
            'system' => 'sys',
        ]);
        $runner->register(new Tool('echo', 'Echo', ['type' => 'object']), static function (): string {
            return 'ok';
        });

        $runner->runResumable('run-7', 'hi');
        self::assertSame([], $session->messages(), 'paused runs do not write partial history into the session');
        self::assertNotNull($checkpoints->load('run-7'));

        $runner->resumeRun('run-7', ['c1' => true]);
        self::assertCount(5, $session->messages());
        self::assertSame('assistant', $session->messages()[4]->role);
    }

    public function testCheckpointStoreValidatesInputAndDetectsCorruption(): void
    {
        $store = new CheckpointStore(new ArrayCache());
        try {
            $store->key('   ');
            self::fail('Expected RelayException for blank run id.');
        } catch (RelayException $e) {
            self::assertStringContainsString('non-empty run id', $e->getMessage());
        }

        try {
            new CheckpointStore(new ArrayCache(), 0);
            self::fail('Expected RelayException for non-positive TTL.');
        } catch (RelayException $e) {
            self::assertStringContainsString('TTL', $e->getMessage());
        }

        $cache = new ArrayCache();
        $store = new CheckpointStore($cache);
        $cache->set($store->key('bad'), ['schema_version' => 1, 'messages' => 'nope']);
        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('corrupt');
        $store->load('bad');
    }

    public function testSubAgentToolDelegatesAndReturnsInnerAnswer(): void
    {
        $innerProvider = new ResumableFakeProvider([$this->textResponse('42 facts')]);
        $innerRelay = (new Relay(0, 0))->addProvider($innerProvider);
        $inner = new AgentRunner($innerRelay, ['fake'], 'fake-model', null, ['system' => 'researcher']);
        $seen = null;

        $outerProvider = new ResumableFakeProvider([
            $this->toolCallResponse([['id' => 's1', 'name' => 'research', 'arguments' => '{"prompt":"what is the answer?"}']]),
            $this->textResponse('final answer based on sub-agent'),
        ]);
        $outerRelay = (new Relay(0, 0))->addProvider($outerProvider);
        $outer = new AgentRunner($outerRelay, ['fake'], 'fake-model');

        $sub = new SubAgentTool($inner, 'research', 'Research facts', [
            'on_result' => static function (AgentResult $result) use (&$seen): void {
                $seen = $result;
            },
        ]);
        $sub->register($outer);

        $result = $outer->run('find out the truth');

        self::assertSame('final answer based on sub-agent', $result->answer);
        self::assertSame(['42 facts'], $result->toolResults);
        self::assertNotNull($seen);
        self::assertSame('42 facts', $seen->answer);
        self::assertCount(1, $innerProvider->requests);
        self::assertSame('what is the answer?', $innerProvider->requests[0]->messages[1]->content);
        self::assertSame('researcher', $innerProvider->requests[0]->messages[0]->content);

        $definition = $sub->tool();
        self::assertSame('research', $definition->name);
        self::assertSame(['prompt'], $definition->parameters['required']);
    }

    public function testSubAgentNonAnswerStopBecomesToolErrorForOuterModel(): void
    {
        $innerProvider = new ResumableFakeProvider([
            $this->toolCallResponse([['id' => 'i1', 'name' => 'noop', 'arguments' => '{}']]),
        ]);
        $innerRelay = (new Relay(0, 0))->addProvider($innerProvider);
        $inner = new AgentRunner($innerRelay, ['fake'], 'fake-model', null, ['max_turns' => 1]);
        $inner->register(new Tool('noop', 'Noop', ['type' => 'object']), static function (): string {
            return 'noop';
        });

        $outerProvider = new ResumableFakeProvider([
            $this->toolCallResponse([['id' => 's1', 'name' => 'research', 'arguments' => '{"prompt":"stuck"}']]),
            $this->textResponse('sub-agent failed, answering anyway'),
        ]);
        $outerRelay = (new Relay(0, 0))->addProvider($outerProvider);
        $outer = new AgentRunner($outerRelay, ['fake'], 'fake-model');
        (new SubAgentTool($inner, 'research'))->register($outer);

        $result = $outer->run('try it');

        self::assertSame('sub-agent failed, answering anyway', $result->answer);
        self::assertStringContainsString('stopped without an answer (max_turns', $result->toolResults[0]);
    }

    public function testSubAgentDepthGuardAndArgumentValidation(): void
    {
        // A sub-agent that calls itself through its own tool handler must hit
        // the depth guard instead of recursing forever.
        $innerProvider = new ResumableFakeProvider([
            $this->toolCallResponse([['id' => 'r1', 'name' => 'recurse', 'arguments' => '{"prompt":"again"}']]),
            $this->textResponse('inner recovered'),
        ]);
        $innerRelay = (new Relay(0, 0))->addProvider($innerProvider);
        $inner = new AgentRunner($innerRelay, ['fake'], 'fake-model');
        $sub = new SubAgentTool($inner, 'sub', 'Recursive sub-agent', ['max_depth' => 1]);
        $inner->register(new Tool('recurse', 'Recurse', ['type' => 'object']), static function (array $args) use ($sub): string {
            return (string) $sub->handler()($args);
        });

        $first = $sub->handler()(['prompt' => 'start']);
        self::assertSame('inner recovered', $first);
        self::assertStringContainsString('max_depth', $innerProvider->requests[1]->messages[2]->content);

        try {
            $sub->handler()(['prompt' => '']);
            self::fail('Expected RelayException for blank prompt.');
        } catch (RelayException $e) {
            self::assertStringContainsString('non-empty string argument', $e->getMessage());
        }

        try {
            (new SubAgentTool($inner, ' '));
            self::fail('Expected RelayException for blank name.');
        } catch (RelayException $e) {
            self::assertStringContainsString('non-empty tool name', $e->getMessage());
        }

        $this->expectException(RelayException::class);
        $sub->register(new \stdClass());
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
 * Scripted provider for resume/approval/sub-agent tests.
 */
final class ResumableFakeProvider implements Provider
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
            throw new \RuntimeException('ResumableFakeProvider script exhausted.');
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
