<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\Agent\AgentRunner;
use Relay\AI;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\DTO\Tool;
use Relay\Providers\AnthropicProvider;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\Streaming\ToolCallAssembler;

final class StreamToolCallsTest extends TestCase
{
    // ---- ToolCallAssembler ---------------------------------------------------

    public function testAssemblerMergesInterleavedCallsByIndex(): void
    {
        $assembler = new ToolCallAssembler();

        // Two calls open, then their argument fragments arrive out of order.
        $assembler->push([
            ['index' => 0, 'id' => 'call_a', 'function' => ['name' => 'get_weather', 'arguments' => '']],
            ['index' => 1, 'id' => 'call_b', 'function' => ['name' => 'get_time', 'arguments' => '']],
        ]);
        $assembler->push([['index' => 1, 'function' => ['arguments' => '{"city":"上海"}']]]);
        $assembler->push([['index' => 0, 'function' => ['arguments' => '{"city":"北京"}']]]);

        $calls = $assembler->calls();

        self::assertCount(2, $calls);
        self::assertSame('call_a', $calls[0]->id);
        self::assertSame('get_weather', $calls[0]->name);
        self::assertSame(['city' => '北京'], $calls[0]->argumentsArray());
        self::assertSame('call_b', $calls[1]->id);
        self::assertSame(['city' => '上海'], $calls[1]->argumentsArray());
        self::assertTrue($assembler->hasCalls());
        self::assertSame(2, $assembler->count());
    }

    public function testAssemblerSkipsRepeatedIdentityButKeepsFragments(): void
    {
        $assembler = new ToolCallAssembler();

        // Fragmented identity ("call_" + "1", "get_" + "weather") must be joined…
        $assembler->push([[
            'index' => 0,
            'id' => 'call_',
            'function' => ['name' => 'get_', 'arguments' => '{"a"'],
        ]]);
        $assembler->push([[
            'index' => 0,
            'id' => '1',
            'function' => ['name' => 'weather', 'arguments' => ':1}'],
        ]]);
        // …while a proxy resending the full identity must not duplicate it.
        $assembler->push([[
            'index' => 0,
            'id' => 'call_1',
            'function' => ['name' => 'get_weather', 'arguments' => ''],
        ]]);

        $calls = $assembler->calls();

        self::assertCount(1, $calls);
        self::assertSame('call_1', $calls[0]->id);
        self::assertSame('get_weather', $calls[0]->name);
        self::assertSame(['a' => 1], $calls[0]->argumentsArray());
    }

    public function testAssemblerAcceptsAnthropicFlatFragments(): void
    {
        $assembler = new ToolCallAssembler();
        $assembler->push([['index' => 0, 'id' => 'toolu_1', 'name' => 'get_weather', 'arguments' => '']]);
        $assembler->push([['index' => 0, 'arguments' => '{"city":']]);
        $assembler->push([['index' => 0, 'arguments' => '"Beijing"}']]);

        $calls = $assembler->calls();

        self::assertCount(1, $calls);
        self::assertSame('toolu_1', $calls[0]->id);
        self::assertSame('get_weather', $calls[0]->name);
        self::assertSame(['city' => 'Beijing'], $calls[0]->argumentsArray());
    }

    public function testAssemblerExposesPartialStateAndResets(): void
    {
        $assembler = new ToolCallAssembler();
        self::assertFalse($assembler->hasCalls());
        self::assertSame([], $assembler->calls());

        // Half a JSON document is still a call — the arguments just decode to [].
        $assembler->push([['index' => 0, 'id' => 'call_1', 'function' => ['name' => 't', 'arguments' => '{"city":']]]);
        self::assertTrue($assembler->hasCalls());
        self::assertSame([], $assembler->calls()[0]->argumentsArray());

        $assembler->reset();
        self::assertFalse($assembler->hasCalls());
        self::assertSame(0, $assembler->count());
    }

    public function testAssemblerIgnoresEmptyPush(): void
    {
        $assembler = new ToolCallAssembler();
        $assembler->push(null);
        $assembler->push([]);
        $assembler->push([['index' => 0]]);   // fragment with no fields yet

        self::assertCount(1, $assembler->calls());
        self::assertSame('', $assembler->calls()[0]->name);
    }

    // ---- Relay::streamResponse() ---------------------------------------------

    public function testStreamResponseReturnsContentUsageAndToolCalls(): void
    {
        $relay = (new Relay(0, 0))->addProvider($this->openAIProvider('mock', new MockHandler([
            $this->sse([
                ['choices' => [['delta' => ['role' => 'assistant', 'content' => '']]]],
                ['choices' => [['delta' => ['content' => 'Let me check. ']]]],
                ['choices' => [['delta' => ['tool_calls' => [[
                    'index' => 0, 'id' => 'call_1', 'type' => 'function',
                    'function' => ['name' => 'get_weather', 'arguments' => ''],
                ]]]]]],
                ['choices' => [['delta' => ['tool_calls' => [[
                    'index' => 0, 'function' => ['arguments' => '{"city":"北京"}'],
                ]]]]]],
                ['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]],
                ['choices' => [], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15]],
            ]),
        ])));

        $generator = $relay->streamResponse(['mock'], new ChatRequest('gpt-4o', [Message::user('weather?')]));
        $content = '';
        foreach ($generator as $delta) {
            $content .= (string) $delta->content;
        }

        /** @var \Relay\DTO\ChatResponse $response */
        $response = $generator->getReturn();

        self::assertSame('Let me check. ', $content);
        self::assertSame('Let me check. ', $response->content);
        self::assertSame('tool_calls', $response->finishReason);
        self::assertSame('mock', $response->provider);
        self::assertSame(15, $response->usage->totalTokens);
        self::assertCount(1, $response->toolCalls);
        self::assertSame('call_1', $response->toolCalls[0]->id);
        self::assertSame('get_weather', $response->toolCalls[0]->name);
        self::assertSame(['city' => '北京'], $response->toolCalls[0]->argumentsArray());
    }

    public function testStreamResponseYieldsTheSameDeltasAsStream(): void
    {
        // A Response body is a consumed stream, so each mock needs its own.
        $makeBody = function (): Response {
            return $this->sse([
                ['choices' => [['delta' => ['role' => 'assistant', 'content' => '']]]],
                ['choices' => [['delta' => ['content' => 'hello']]]],
                ['choices' => [['delta' => [], 'finish_reason' => 'stop']]],
            ]);
        };

        $plain = (new Relay(0, 0))->addProvider($this->openAIProvider('mock', new MockHandler([$makeBody()])));
        $wrapped = (new Relay(0, 0))->addProvider($this->openAIProvider('mock', new MockHandler([$makeBody()])));

        $request = new ChatRequest('gpt-4o', [Message::user('hi')]);
        $a = iterator_to_array($plain->stream(['mock'], $request), false);
        $b = iterator_to_array($wrapped->streamResponse(['mock'], $request), false);

        self::assertCount(count($a), $b);
        foreach ($a as $i => $delta) {
            self::assertSame($delta->content, $b[$i]->content);
        }
    }

    public function testStreamResponseKeepsFallbackBehaviour(): void
    {
        $relay = (new Relay(0, 0))
            ->addProvider($this->openAIProvider('primary', new MockHandler([
                new Response(500, [], '{"error":{"message":"boom"}}'),
            ])))
            ->addProvider($this->openAIProvider('backup', new MockHandler([
                $this->sse([
                    ['choices' => [['delta' => ['role' => 'assistant', 'content' => '']]]],
                    ['choices' => [['delta' => ['content' => 'from backup']]]],
                    ['choices' => [['delta' => [], 'finish_reason' => 'stop']]],
                ]),
            ])));

        $generator = $relay->streamResponse(['primary', 'backup'], new ChatRequest('gpt-4o', [Message::user('hi')]));
        foreach ($generator as $delta) {
            // drain
        }

        $response = $generator->getReturn();
        self::assertSame('from backup', $response->content);
        self::assertSame('backup', $response->provider);
    }

    public function testStreamResponseAssemblesAnthropicToolUse(): void
    {
        $body = $this->sse([
            ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 12]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => [
                'type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_weather',
            ]],
            ['type' => 'content_block_delta', 'index' => 0,
                'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"city":']],
            ['type' => 'content_block_delta', 'index' => 0,
                'delta' => ['type' => 'input_json_delta', 'partial_json' => '"Beijing"}']],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'],
                'usage' => ['output_tokens' => 7]],
            ['type' => 'message_stop'],
        ]);

        $client = new Client(['handler' => HandlerStack::create(new MockHandler([$body]))]);
        $relay = (new Relay(0, 0))->addProvider(
            new AnthropicProvider('anthropic', 'sk-ant-test', 'https://api.anthropic.com/v1', $client)
        );

        $generator = $relay->streamResponse(
            ['anthropic'],
            new ChatRequest('claude-3-5-haiku-20241022', [Message::user('weather?')])
        );
        foreach ($generator as $delta) {
            // drain
        }

        $response = $generator->getReturn();
        self::assertCount(1, $response->toolCalls);
        self::assertSame('toolu_1', $response->toolCalls[0]->id);
        self::assertSame(['city' => 'Beijing'], $response->toolCalls[0]->argumentsArray());
        self::assertSame('tool_calls', $response->finishReason);
    }

    // ---- AgentRunner::runStreamed() ------------------------------------------

    public function testRunStreamedForwardsTokensAndAssemblesToolCalls(): void
    {
        $runner = $this->runner(new MockHandler([
            $this->toolCallStream('call_1', 'get_weather', ['{"city":', '"北京"}']),
            $this->textStream('北京今天晴，28°C。'),
        ]));
        $executed = [];
        $runner->register($this->weatherTool(), static function (array $args) use (&$executed): string {
            $executed[] = $args;

            return '晴, 28C';
        });

        $tokens = [];
        $result = $runner->runStreamed('北京天气怎么样', [], static function (StreamDelta $delta, int $turn) use (&$tokens): void {
            if ($delta->content !== null && $delta->content !== '') {
                $tokens[] = [$turn, $delta->content];
            }
        });

        self::assertSame('answer', $result->stopReason);
        self::assertSame('北京今天晴，28°C。', $result->answer);
        self::assertSame(2, $result->turns);
        self::assertCount(1, $result->toolCalls);
        self::assertSame('get_weather', $result->toolCalls[0]->name);
        self::assertSame(['city' => '北京'], $result->toolCalls[0]->argumentsArray());
        self::assertSame([['city' => '北京']], $executed);
        self::assertSame([[2, '北京今天晴，28°C。']], $tokens);
    }

    public function testRunStreamedWithoutObserverStillRuns(): void
    {
        $runner = $this->runner(new MockHandler([$this->textStream('done')]));

        $result = $runner->runStreamed('hi');

        self::assertSame('done', $result->answer);
        self::assertSame(1, $result->turns);
    }

    public function testRunStreamedApprovalRejectionSkipsHandler(): void
    {
        $runner = $this->runner(
            new MockHandler([
                $this->toolCallStream('call_1', 'get_weather', ['{"city":"北京"}']),
                $this->textStream('已取消查询。'),
            ]),
            [],
            ['on_approval' => static function (Tool $tool, array $args): bool {
                return false;
            }]
        );
        $called = false;
        $runner->register($this->weatherTool(), static function (array $args) use (&$called): string {
            $called = true;

            return 'should not run';
        });

        $result = $runner->runStreamed('北京天气');

        self::assertFalse($called, 'rejected tool must not be dispatched');
        self::assertSame('已取消查询。', $result->answer);
        self::assertStringContainsString('rejected by the approval policy', $result->toolResults[0]);
    }

    public function testRunStreamedDetectsLoop(): void
    {
        // Identical call three times hits the default max_repeats=3 guard.
        $runner = $this->runner(new MockHandler([
            $this->toolCallStream('call_1', 'get_weather', ['{"city":"北京"}']),
            $this->toolCallStream('call_2', 'get_weather', ['{"city":"北京"}']),
            $this->toolCallStream('call_3', 'get_weather', ['{"city":"北京"}']),
            $this->textStream('unreachable'),
        ]));
        $runner->register($this->weatherTool(), static function (array $args): string {
            return '晴';
        });

        $result = $runner->runStreamed('北京天气');

        self::assertSame('loop', $result->stopReason);
        self::assertSame(3, $result->turns);
    }

    public function testRunStreamedStopsAtMaxTurns(): void
    {
        $runner = $this->runner(
            new MockHandler([$this->toolCallStream('call_1', 'get_weather', ['{"city":"北京"}'])]),
            [],
            ['max_turns' => 1]
        );
        $runner->register($this->weatherTool(), static function (array $args): string {
            return '晴';
        });

        $result = $runner->runStreamed('北京天气');

        self::assertSame('max_turns', $result->stopReason);
        self::assertSame(1, $result->turns);
    }

    // ---- AI::askStreamWithTools() --------------------------------------------

    public function testAskStreamWithToolsYieldsTokensAndReturnsToolCalls(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            $this->sse([
                ['choices' => [['delta' => ['role' => 'assistant', 'content' => '']]]],
                ['choices' => [['delta' => ['content' => 'checking…']]]],
                ['choices' => [['delta' => ['tool_calls' => [[
                    'index' => 0, 'id' => 'call_9', 'type' => 'function',
                    'function' => ['name' => 'get_weather', 'arguments' => '{"city":"上海"}'],
                ]]]]]],
                ['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]],
            ]),
        ]))]);

        $ai = AI::make([
            'providers' => [[
                'name' => 'mock',
                'api_key' => 'sk-x',
                'base_uri' => 'https://mock.example.com/v1',
                'client' => $client,
            ]],
            'chain' => ['mock'],
            'model' => 'gpt-4o-mini',
            'max_retries' => 0,
            'failure_threshold' => 0,
        ]);

        $generator = $ai->askStreamWithTools('上海天气');
        $tokens = [];
        foreach ($generator as $token) {
            $tokens[] = $token;
        }

        $response = $generator->getReturn();
        self::assertSame(['checking…'], $tokens);
        self::assertSame('checking…', $response->content);
        self::assertCount(1, $response->toolCalls);
        self::assertSame('call_9', $response->toolCalls[0]->id);
        self::assertSame(['city' => '上海'], $response->toolCalls[0]->argumentsArray());
    }

    // ---- helpers -------------------------------------------------------------

    /**
     * Build an SSE response from OpenAI-style chunk payloads.
     *
     * @param list<array<string, mixed>> $chunks
     */
    private function sse(array $chunks): Response
    {
        $body = '';
        foreach ($chunks as $chunk) {
            $body .= 'data: '.json_encode($chunk, JSON_THROW_ON_ERROR)."\n\n";
        }
        $body .= "data: [DONE]\n\n";

        return new Response(200, ['Content-Type' => 'text/event-stream'], $body);
    }

    private function textStream(string $text): Response
    {
        return $this->sse([
            ['choices' => [['delta' => ['role' => 'assistant', 'content' => '']]]],
            ['choices' => [['delta' => ['content' => $text]]]],
            ['choices' => [['delta' => [], 'finish_reason' => 'stop']]],
        ]);
    }

    /**
     * @param list<string> $argumentFragments
     */
    private function toolCallStream(string $id, string $name, array $argumentFragments): Response
    {
        $chunks = [
            ['choices' => [['delta' => ['role' => 'assistant', 'content' => '']]]],
            ['choices' => [['delta' => ['tool_calls' => [[
                'index' => 0,
                'id' => $id,
                'type' => 'function',
                'function' => ['name' => $name, 'arguments' => ''],
            ]]]]]],
        ];
        foreach ($argumentFragments as $fragment) {
            $chunks[] = ['choices' => [['delta' => ['tool_calls' => [[
                'index' => 0,
                'function' => ['arguments' => $fragment],
            ]]]]]];
        }
        $chunks[] = ['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]];

        return $this->sse($chunks);
    }

    private function openAIProvider(string $name, MockHandler $mock): OpenAICompatibleProvider
    {
        return new OpenAICompatibleProvider(
            $name,
            'sk-test',
            'https://api.example.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );
    }

    private function weatherTool(): Tool
    {
        return new Tool('get_weather', 'Look up the weather for a city', [
            'type' => 'object',
            'properties' => ['city' => ['type' => 'string']],
            'required' => ['city'],
        ]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runner(MockHandler $mock, array $history = [], array $options = []): AgentRunner
    {
        $relay = (new Relay(0, 0))->addProvider($this->openAIProvider('mock', $mock));

        return new AgentRunner($relay, ['mock'], 'gpt-4o-mini', null, $options);
    }
}
