<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\Agent\AgentRunner;
use Relay\Agent\ToolRegistry;
use Relay\DTO\AgentResult;
use Relay\DTO\Tool;
use Relay\Exceptions\AgentLoopException;
use Relay\Exceptions\RelayException;
use Relay\Relay;

final class AgentRunnerTest extends TestCase
{
    public function testToolCallThenFinalAnswer(): void
    {
        $history = new \ArrayObject();
        $mock = new MockHandler([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'get_weather', 'arguments' => '{"city":"北京"}']]),
            $this->chatResponse('北京今天晴，28°C。'),
        ]);
        $runner = $this->runner($mock, $history);
        $executed = [];
        $runner->register($this->weatherTool(), static function (array $args) use (&$executed): string {
            $executed[] = $args;

            return '晴, 28C';
        });

        $result = $runner->run('北京天气怎么样');

        self::assertTrue($result->reachedAnswer());
        self::assertSame('answer', $result->stopReason);
        self::assertSame('北京今天晴，28°C。', $result->answer);
        self::assertSame(2, $result->turns);
        self::assertCount(1, $result->toolCalls);
        self::assertSame('get_weather', $result->toolCalls[0]->name);
        self::assertSame(['晴, 28C'], $result->toolResults);
        self::assertSame([['city' => '北京']], $executed);
        self::assertCount(4, $result->messages); // user + assistant(tool) + tool result + final assistant
        self::assertSame('tool', $result->messages[2]->role);
        self::assertSame('c1', $result->messages[2]->toolCallId);
        self::assertSame('assistant', $result->messages[3]->role);

        // models saw the tool definition + tools were included in both requests
        $firstBody = $this->body($history[0]);
        self::assertSame('auto', $firstBody['tool_choice']);
        self::assertSame('get_weather', $firstBody['tools'][0]['function']['name']);
        $secondBody = $this->body($history[1]);
        self::assertSame('tool', $secondBody['messages'][2]['role']);
        self::assertSame('晴, 28C', $secondBody['messages'][2]['content']);
    }

    public function testMultipleToolCallsInOneTurn(): void
    {
        $mock = new MockHandler([
            $this->toolCallResponse([
                ['id' => 'c1', 'name' => 'get_weather', 'arguments' => '{"city":"北京"}'],
                ['id' => 'c2', 'name' => 'get_weather', 'arguments' => '{"city":"上海"}'],
            ]),
            $this->chatResponse('北京晴，上海雨。'),
        ]);
        $runner = $this->runner($mock);
        $runner->register($this->weatherTool(), static function (array $args): string {
            return $args['city'].':sunny';
        });

        $result = $runner->run('两地天气');

        self::assertTrue($result->reachedAnswer());
        self::assertCount(2, $result->toolCalls);
        self::assertSame(['北京:sunny', '上海:sunny'], $result->toolResults);
        self::assertSame(2, $result->turns);
    }

    public function testLoopDetectionStopsRepeatedIdenticalCalls(): void
    {
        $calls = [];
        for ($i = 0; $i < 6; $i++) {
            $calls[] = $this->toolCallResponse([['id' => 'c'.$i, 'name' => 'get_weather', 'arguments' => '{"city":"北京"}']]);
        }
        $runner = $this->runner(new MockHandler($calls), null, ['max_repeats' => 3]);
        $runner->register($this->weatherTool(), static function (array $args): string {
            return 'same';
        });

        $result = $runner->run('循环测试');

        self::assertSame('loop', $result->stopReason);
        self::assertSame('', $result->answer);
        self::assertSame(3, $result->turns);
        self::assertCount(3, $result->toolCalls);
    }

    public function testLoopDetectionIgnoresArgumentKeyOrder(): void
    {
        $calls = [
            $this->toolCallResponse([['id' => 'c1', 'name' => 'calc', 'arguments' => '{"a":1,"b":2}']]),
            $this->toolCallResponse([['id' => 'c2', 'name' => 'calc', 'arguments' => '{"b":2,"a":1}']]),
            $this->toolCallResponse([['id' => 'c3', 'name' => 'calc', 'arguments' => '{"a":1,"b":2}']]),
        ];
        $runner = $this->runner(new MockHandler($calls), null, ['max_repeats' => 3]);
        $tool = new Tool('calc', 'Add', ['type' => 'object', 'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'integer']]]);
        $runner->register($tool, static function (array $args): string {
            return (string) ((int) $args['a'] + (int) $args['b']);
        });

        $result = $runner->run('加法');

        // key order differs but canonical signature is identical -> detected
        self::assertSame('loop', $result->stopReason);
        self::assertSame(3, $result->turns);
    }

    public function testMaxTurnsGuard(): void
    {
        $responses = [];
        for ($i = 0; $i < 8; $i++) {
            $responses[] = $this->toolCallResponse([['id' => 'c'.$i, 'name' => 'get_weather', 'arguments' => '{"city":"北京"}']]);
        }
        $runner = $this->runner(new MockHandler($responses), null, ['max_turns' => 2, 'max_repeats' => 99]);
        $runner->register($this->weatherTool(), static function (array $args): string {
            return 'ok';
        });

        // max_repeats high so max_turns is the stopping condition
        $result = $runner->run('测试');

        self::assertSame('max_turns', $result->stopReason);
        self::assertSame(2, $result->turns);
        self::assertCount(2, $result->toolCalls);
    }

    public function testThrowOnStopCarriesPartialResult(): void
    {
        $runner = $this->runner(new MockHandler([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'get_weather', 'arguments' => '{"city":"北京"}']]),
        ]), null, ['max_turns' => 1, 'max_repeats' => 99, 'throw_on_stop' => true]);
        $runner->register($this->weatherTool(), static function (array $args): string {
            return 'ok';
        });

        try {
            $runner->run('测试');
            self::fail('Expected AgentLoopException');
        } catch (AgentLoopException $e) {
            self::assertSame('max_turns', $e->reason());
            $result = $e->result();
            self::assertInstanceOf(AgentResult::class, $result);
            self::assertSame(1, $result->turns);
            self::assertCount(1, $result->toolCalls);
        }
    }

    public function testToolExceptionIsFedBackAsError(): void
    {
        $history = new \ArrayObject();
        $mock = new MockHandler([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'flaky', 'arguments' => '{}']]),
            $this->chatResponse('工具出错了，我换个方式回答。'),
        ]);
        $runner = $this->runner($mock, $history);
        $runner->register(
            new Tool('flaky', 'Throws', ['type' => 'object', 'properties' => []]),
            static function (array $args): string {
                throw new \RuntimeException('boom');
            }
        );

        $result = $runner->run('测试');

        self::assertTrue($result->reachedAnswer());
        self::assertStringContainsString('boom', $result->toolResults[0]);
        self::assertStringContainsString('error', $result->toolResults[0]);
        $secondBody = $this->body($history[1]);
        self::assertStringContainsString('boom', $secondBody['messages'][2]['content']);
    }

    public function testUnknownToolIsFedBackAsError(): void
    {
        $mock = new MockHandler([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'missing_tool', 'arguments' => '{}']]),
            $this->chatResponse('抱歉，没有这个工具。'),
        ]);
        $runner = $this->runner($mock);
        $runner->register($this->weatherTool(), static function (array $args): string {
            return 'ok';
        });

        $result = $runner->run('测试');

        self::assertTrue($result->reachedAnswer());
        self::assertStringContainsString('Unknown tool', $result->toolResults[0]);
    }

    public function testUsageIsAccumulatedAcrossTurns(): void
    {
        $mock = new MockHandler([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'get_weather', 'arguments' => '{"city":"北京"}']], true),
            $this->chatResponse('晴。', true),
        ]);
        $runner = $this->runner($mock);
        $runner->register($this->weatherTool(), static function (array $args): string {
            return 'ok';
        });

        $result = $runner->run('测试');

        self::assertSame(20, $result->usage['prompt_tokens']);
        self::assertSame(10, $result->usage['completion_tokens']);
        self::assertSame(30, $result->usage['total_tokens']);
    }

    public function testOnTurnHookFires(): void
    {
        $mock = new MockHandler([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'get_weather', 'arguments' => '{"city":"北京"}']]),
            $this->chatResponse('晴。'),
        ]);
        $turns = [];
        $runner = $this->runner($mock, null, ['on_turn' => static function (int $turn, $response) use (&$turns): void {
            $turns[] = $turn;
        }]);
        $runner->register($this->weatherTool(), static function (array $args): string {
            return 'ok';
        });

        $runner->run('测试');

        self::assertSame([1, 2], $turns);
    }

    public function testSystemPromptAndHistoryArePreserved(): void
    {
        $history = new \ArrayObject();
        $mock = new MockHandler([$this->chatResponse('你好。')]);
        $runner = $this->runner($mock, $history, ['system' => '你是一个助手。']);

        $runner->run('你好', [\Relay\DTO\Message::assistant('历史回答')]);

        $body = $this->body($history[0]);
        self::assertSame('system', $body['messages'][0]['role']);
        self::assertSame('你是一个助手。', $body['messages'][0]['content']);
        self::assertSame('assistant', $body['messages'][1]['role']);
        self::assertSame('历史回答', $body['messages'][1]['content']);
        self::assertSame('user', $body['messages'][2]['role']);
    }

    public function testToolRegistryDirectDispatch(): void
    {
        $registry = new ToolRegistry();
        $registry->register($this->weatherTool(), static function (array $args): string {
            return $args['city'].':晴';
        });

        self::assertTrue($registry->has('get_weather'));
        self::assertCount(1, $registry->definitions());
        self::assertSame('北京:晴', $registry->execute('get_weather', ['city' => '北京']));
        self::assertStringContainsString('error', $registry->execute('nope', []));

        $registry->remove('get_weather');
        self::assertFalse($registry->has('get_weather'));
        self::assertSame(0, $registry->count());
    }

    public function testAgentRunnerRequiresNonEmptyChainAndModel(): void
    {
        $relay = new Relay(2, 300);

        try {
            new AgentRunner($relay, [], 'deepseek-chat');
            self::fail('Expected RelayException for empty chain');
        } catch (RelayException $e) {
            self::assertStringContainsString('non-empty provider chain', $e->getMessage());
        }

        try {
            new AgentRunner($relay, ['deepseek'], null);
            self::fail('Expected RelayException for missing model');
        } catch (RelayException $e) {
            self::assertStringContainsString('requires a model', $e->getMessage());
        }
    }

    private function weatherTool(): Tool
    {
        return new Tool('get_weather', 'Get weather for a city', [
            'type' => 'object',
            'properties' => ['city' => ['type' => 'string']],
            'required' => ['city'],
        ]);
    }

    /**
     * @param array<int, Response>         $responses
     * @param \ArrayObject<int, mixed>|null $history
     * @param array<string, mixed>         $options
     */
    private function runner(MockHandler $mock, ?\ArrayObject $history = null, array $options = []): AgentRunner
    {
        $stack = HandlerStack::create($mock);
        if ($history !== null) {
            $stack->push(Middleware::history($history));
        }
        $client = new Client(['handler' => $stack]);
        $relay = (new Relay(2, 300))->addProvider(
            new \Relay\Providers\OpenAICompatibleProvider('deepseek', 'sk-test', 'https://api.deepseek.com/v1', $client)
        );

        return new AgentRunner($relay, ['deepseek'], 'deepseek-chat', null, $options);
    }

    /**
     * @param array<int, array<string, string>> $calls
     */
    private function toolCallResponse(array $calls, bool $withUsage = false): Response
    {
        $data = [
            'id' => 'chatcmpl-agent',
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
                            'function' => ['name' => $call['name'], 'arguments' => $call['arguments']],
                        ];
                    }, $calls),
                ],
            ]],
        ];
        if ($withUsage) {
            $data['usage'] = ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15];
        }

        return new Response(200, [], json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function chatResponse(string $content, bool $withUsage = false): Response
    {
        $data = [
            'id' => 'chatcmpl-agent',
            'model' => 'deepseek-chat',
            'choices' => [[
                'index' => 0,
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => $content],
            ]],
        ];
        if ($withUsage) {
            $data['usage'] = ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15];
        }

        return new Response(200, [], json_encode($data, JSON_THROW_ON_ERROR));
    }

    /**
     * @param mixed $transaction
     * @return array<string, mixed>
     */
    private function body($transaction): array
    {
        $data = json_decode((string) $transaction['request']->getBody(), true);

        return is_array($data) ? $data : [];
    }
}
