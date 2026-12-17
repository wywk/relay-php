<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Agent\AgentPipeline;
use Relay\Agent\AgentRunner;
use Relay\Agent\AgentTeam;
use Relay\Agent\CancellationToken;
use Relay\Agent\SubAgentTool;
use Relay\Contracts\Provider;
use Relay\DTO\AgentResult;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;
use Relay\DTO\Usage;
use Relay\Exceptions\AgentLoopException;
use Relay\Exceptions\RelayException;
use Relay\Relay;

final class MultiAgentTest extends TestCase
{
    public function testCancellationTokenAndWithCancellationClone(): void
    {
        $token = new CancellationToken();
        self::assertFalse($token->isCancelled());
        self::assertNull($token->reason());
        $token->throwIfCancelled(); // no-op

        $token->cancel('user aborted');
        $token->cancel('second reason ignored');
        self::assertTrue($token->isCancelled());
        self::assertSame('user aborted', $token->reason());

        try {
            $token->throwIfCancelled();
            self::fail('expected cancellation to throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('user aborted', $e->getMessage());
        }

        $provider = new MultiFakeProvider([]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $runner = new AgentRunner($relay, ['fake'], 'fake-model');
        $clone = $runner->withCancellation($token);

        self::assertNull($runner->cancellation());
        self::assertSame($token, $clone->cancellation(), 'clone gets the token');
        self::assertSame($runner->executor(), $clone->executor(), 'clone shares the tool registry');
    }

    public function testRunnerStopsBeforeFirstTurnWhenCancelled(): void
    {
        $token = new CancellationToken();
        $token->cancel('shutdown');
        $provider = new MultiFakeProvider([]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, ['cancellation' => $token]);

        $result = $runner->run('hello');
        self::assertSame('cancelled', $result->stopReason);
        self::assertSame('', $result->answer);
        self::assertSame(0, $result->turns);
        self::assertCount(0, $provider->requests, 'no model call after cancellation');

        $throwing = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'cancellation' => $token,
            'throw_on_stop' => true,
        ]);
        try {
            $throwing->run('hello');
            self::fail('expected AgentLoopException');
        } catch (AgentLoopException $e) {
            self::assertSame('cancelled', $e->reason());
            self::assertInstanceOf(AgentResult::class, $e->result());
            self::assertSame('cancelled', $e->result()->stopReason);
        }
    }

    public function testCancellationMidLoopSkipsRemainingToolsAndStops(): void
    {
        $token = new CancellationToken();
        $provider = new MultiFakeProvider([
            $this->toolCallResponse([
                ['id' => 'c1', 'name' => 'work', 'arguments' => '{}'],
                ['id' => 'c2', 'name' => 'work', 'arguments' => '{}'],
            ]),
            $this->textResponse('never reached'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $calls = 0;
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'cancellation' => $token,
            'parallel_tools' => false,
        ]);
        $runner->register(new Tool('work', 'Work', ['type' => 'object']), static function () use (&$calls, $token): string {
            $calls++;
            $token->cancel('operator stop');

            return 'first done';
        });

        $result = $runner->run('do work');

        self::assertSame('cancelled', $result->stopReason);
        self::assertSame(1, $calls, 'second tool must not run after cancellation');
        self::assertCount(1, $provider->requests, 'no next model turn after cancellation');
        self::assertSame(1, $result->turns);
        self::assertCount(2, $result->toolCalls);
        self::assertSame('first done', $result->toolResults[0]);
        self::assertStringContainsString('cancelled', $result->toolResults[1]);
        self::assertSame('tool', end($result->messages)->role);
        self::assertStringContainsString('operator stop', end($result->messages)->content);
    }

    public function testSubAgentInheritsParentCancellationToken(): void
    {
        $token = new CancellationToken();
        $innerProvider = new MultiFakeProvider([
            $this->toolCallResponse([['id' => 'p1', 'name' => 'ping', 'arguments' => '{}']]),
            $this->textResponse('inner should not continue'),
        ]);
        $innerRelay = (new Relay(0, 0))->addProvider($innerProvider);
        $inner = new AgentRunner($innerRelay, ['fake'], 'inner-model');
        $pingCalls = 0;
        $inner->register(new Tool('ping', 'Ping', ['type' => 'object']), static function () use (&$pingCalls, $token): string {
            $pingCalls++;
            $token->cancel('inner abort');

            return 'pong';
        });

        $outerProvider = new MultiFakeProvider([
            $this->toolCallResponse([['id' => 'o1', 'name' => 'research', 'arguments' => '{"prompt":"find x"}']]),
            $this->textResponse('outer should not continue'),
        ]);
        $outerRelay = (new Relay(0, 0))->addProvider($outerProvider);
        $outer = new AgentRunner($outerRelay, ['fake'], 'outer-model', null, ['cancellation' => $token]);
        $captured = null;
        (new SubAgentTool($inner, 'research', 'Research', [
            'on_result' => static function (AgentResult $result) use (&$captured): void {
                $captured = $result;
            },
        ]))->register($outer);

        $result = $outer->run('delegate');

        self::assertSame('cancelled', $result->stopReason);
        self::assertCount(1, $outerProvider->requests);
        self::assertCount(1, $innerProvider->requests, 'inner loop also stops before another model call');
        self::assertSame(1, $pingCalls);
        self::assertInstanceOf(AgentResult::class, $captured);
        self::assertSame('cancelled', $captured->stopReason);
        self::assertStringContainsString('stopped without an answer (cancelled', $result->toolResults[0]);
    }

    public function testAgentPipelinePassesPromptsAndAggregatesUsage(): void
    {
        $researchProvider = new MultiFakeProvider([$this->textResponse('facts A', 10, 5)]);
        $writeProvider = new MultiFakeProvider([$this->textResponse('draft B', 20, 7)]);
        $reviewProvider = new MultiFakeProvider([$this->textResponse('review C', 30, 3)]);

        $research = $this->runner($researchProvider);
        $write = $this->runner($writeProvider);
        $review = $this->runner($reviewProvider);

        $stageEvents = [];
        $pipeline = new AgentPipeline([
            'research' => ['runner' => $research, 'input' => 'Research: {{input}}'],
            'write' => ['runner' => $write],
            'review' => [
                'runner' => $review,
                'input' => "Draft:\n{{previous}}\nFacts: {{outputs.research}}",
            ],
        ], [
            'on_stage' => static function (string $name, AgentResult $result, array $outputs) use (&$stageEvents): void {
                $stageEvents[] = [$name, $result->answer, array_keys($outputs)];
            },
        ]);

        $result = $pipeline->run('topic X', [Message::system('hist')]);

        self::assertTrue($result->reachedAnswer());
        self::assertSame('review C', $result->answer);
        self::assertSame(['research', 'write', 'review'], array_keys($result->stages));
        self::assertSame('facts A', $result->output('research'));
        self::assertSame('draft B', $result->output('write'));
        self::assertNull($result->output('missing'));
        self::assertSame(['prompt_tokens' => 60, 'completion_tokens' => 15, 'total_tokens' => 75], $result->usage);
        self::assertNull($result->stoppedAt);
        self::assertSame([
            ['research', 'facts A', ['research']],
            ['write', 'draft B', ['research', 'write']],
            ['review', 'review C', ['research', 'write', 'review']],
        ], $stageEvents);

        $researchMessages = $researchProvider->requests[0]->messages;
        self::assertSame('system', $researchMessages[0]->role);
        self::assertSame('hist', $researchMessages[0]->content);
        self::assertSame('Research: topic X', $researchMessages[1]->content);

        $writeMessages = $writeProvider->requests[0]->messages;
        self::assertCount(1, $writeMessages, 'history is passed only to the first stage');
        self::assertSame('facts A', $writeMessages[0]->content);

        $reviewMessages = $reviewProvider->requests[0]->messages;
        self::assertSame("Draft:\ndraft B\nFacts: facts A", $reviewMessages[0]->content);
    }

    public function testAgentPipelineCallableInputAndElapsedStage(): void
    {
        $p1 = new MultiFakeProvider([$this->textResponse('one')]);
        $p2 = new MultiFakeProvider([$this->textResponse('two')]);
        $runner1 = $this->runner($p1);
        $runner2 = $this->runner($p2);

        $pipeline = new AgentPipeline([
            'a' => $runner1,
            'b' => [
                'runner' => $runner2,
                'input' => static function (string $input, string $previous, array $outputs): string {
                    return $input.'|'.$previous.'|'.$outputs['a'];
                },
            ],
        ]);
        $result = $pipeline->run('orig');
        self::assertSame('two', $result->answer);
        self::assertSame('orig|one|one', $p2->requests[0]->messages[0]->content);

        // Failing stage stops the pipeline and reports where it stopped.
        $failing = new MultiFakeProvider([
            $this->toolCallResponse([['id' => 't1', 'name' => 'echo', 'arguments' => '{}']]),
        ]);
        $runnerFailing = $this->runner($failing, ['max_turns' => 1]);
        $runnerFailing->register(new Tool('echo', 'Echo', ['type' => 'object']), static function (): string {
            return 'ok';
        });
        $after = new MultiFakeProvider([]);
        $pipeline2 = new AgentPipeline([
            'first' => $runnerFailing,
            'second' => $this->runner($after),
        ]);
        $stopped = $pipeline2->run('go');
        self::assertFalse($stopped->reachedAnswer());
        self::assertSame('max_turns', $stopped->stopReason);
        self::assertSame('first', $stopped->stoppedAt);
        self::assertSame(['first'], array_keys($stopped->stages));
        self::assertCount(0, $after->requests);
    }

    public function testAgentPipelineCancellationStopsBetweenStages(): void
    {
        $token = new CancellationToken();
        $p1 = new MultiFakeProvider([$this->textResponse('stage one done')]);
        $p2 = new MultiFakeProvider([]);
        $pipeline = new AgentPipeline([
            'first' => $this->runner($p1),
            'second' => $this->runner($p2),
        ], [
            'cancellation' => $token,
            'on_stage' => static function (string $name, AgentResult $result) use ($token): void {
                if ($name === 'first') {
                    $token->cancel('stop after first');
                }
            },
        ]);

        $result = $pipeline->run('go');

        self::assertSame('cancelled', $result->stopReason);
        self::assertSame('second', $result->stoppedAt);
        self::assertSame('stage one done', $result->answer);
        self::assertSame(['first'], array_keys($result->stages));
        self::assertCount(0, $p2->requests);
    }

    public function testAgentTeamRegistersWorkersAndSupervisorDelegates(): void
    {
        $researcherProvider = new MultiFakeProvider([$this->textResponse('facts: 42')]);
        $writerProvider = new MultiFakeProvider([$this->textResponse('draft')]);
        $supervisorProvider = new MultiFakeProvider([
            $this->toolCallResponse([
                ['id' => 'tc1', 'name' => 'delegate_researcher', 'arguments' => '{"prompt":"find facts"}'],
            ]),
            $this->textResponse('final answer'),
        ]);

        $supervisor = $this->runner($supervisorProvider, ['max_turns' => 4]);
        $researcher = $this->runner($researcherProvider);
        $writer = $this->runner($writerProvider);

        $team = new AgentTeam($supervisor, [
            'researcher' => $researcher,
            'writer' => ['runner' => $writer, 'description' => 'Turns notes into prose'],
        ], ['prefix' => 'delegate_']);

        self::assertSame(['researcher', 'writer'], $team->workerNames());
        self::assertSame('delegate_researcher', $team->tools()['researcher']->name);
        self::assertSame('Turns notes into prose', $team->tools()['writer']->description);
        self::assertSame($team, $team->register());

        $result = $team->run('write a brief');

        self::assertSame('final answer', $result->answer);
        self::assertCount(2, $supervisorProvider->requests);
        $secondRequest = $supervisorProvider->requests[1];
        $lastMessage = end($secondRequest->messages);
        self::assertSame('tool', $lastMessage->role);
        self::assertSame('facts: 42', $lastMessage->content);

        self::assertCount(1, $researcherProvider->requests);
        self::assertCount(0, $writerProvider->requests, 'writer was never delegated to');
        self::assertNotNull($team->result('researcher'));
        self::assertSame('facts: 42', $team->result('researcher')->answer);
        self::assertNull($team->result('writer'));
        self::assertSame(['researcher'], array_keys($team->results()));

        $team->reset();
        self::assertSame([], $team->results());
    }

    public function testAgentTeamCancelStopsSupervisorAndWorkers(): void
    {
        $supervisorProvider = new MultiFakeProvider([]);
        $workerProvider = new MultiFakeProvider([]);
        $supervisor = $this->runner($supervisorProvider);
        $worker = $this->runner($workerProvider);
        $team = new AgentTeam($supervisor, ['worker' => $worker]);

        self::assertSame($team->cancellation(), $team->workers()['worker']->cancellation());
        $team->cancel('shutdown');
        self::assertTrue($team->cancellation()->isCancelled());
        self::assertSame('shutdown', $team->cancellation()->reason());

        $result = $team->run('do something');
        self::assertSame('cancelled', $result->stopReason);
        self::assertCount(0, $supervisorProvider->requests);
        self::assertCount(0, $workerProvider->requests);
    }

    private function runner(MultiFakeProvider $provider, array $options = []): AgentRunner
    {
        $relay = (new Relay(0, 0))->addProvider($provider);

        return new AgentRunner($relay, ['fake'], 'fake-model', null, $options);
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

    private function textResponse(string $text, int $prompt = 1, int $completion = 1): ChatResponse
    {
        return new ChatResponse($text, 'fake-model', 'fake', new Usage($prompt, $completion, $prompt + $completion), null, [], 'stop');
    }
}

final class MultiFakeProvider implements Provider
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
            throw new \RuntimeException('MultiFakeProvider script exhausted.');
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
