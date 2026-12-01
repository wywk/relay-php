<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;
use Relay\Providers\AnthropicProvider;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

final class ToolsTest extends TestCase
{
    private function tool(): Tool
    {
        return new Tool('get_weather', 'Get the current weather', [
            'type' => 'object',
            'properties' => ['city' => ['type' => 'string']],
            'required' => ['city'],
        ]);
    }

    public function testToolSerializesToBothWireFormats(): void
    {
        $tool = $this->tool();

        self::assertSame([
            'type' => 'function',
            'function' => [
                'name' => 'get_weather',
                'description' => 'Get the current weather',
                'parameters' => [
                    'type' => 'object',
                    'properties' => ['city' => ['type' => 'string']],
                    'required' => ['city'],
                ],
            ],
        ], $tool->toOpenAIArray());

        self::assertSame([
            'name' => 'get_weather',
            'description' => 'Get the current weather',
            'input_schema' => [
                'type' => 'object',
                'properties' => ['city' => ['type' => 'string']],
                'required' => ['city'],
            ],
        ], $tool->toAnthropicArray());
    }

    public function testToolCallParsesAndAccumulatesFragments(): void
    {
        $call = ToolCall::fromOpenAIArray([
            'id' => 'call_1',
            'type' => 'function',
            'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Beijing"}'],
        ]);

        self::assertSame('call_1', $call->id);
        self::assertSame('get_weather', $call->name);
        self::assertSame(['city' => 'Beijing'], $call->argumentsArray());

        $calls = ToolCall::accumulate([
            ['index' => 0, 'id' => 'call_1', 'function' => ['name' => 'get_', 'arguments' => '{"city":']],
            ['index' => 0, 'function' => ['name' => 'weather', 'arguments' => '"Beijing"}']],
        ]);

        self::assertCount(1, $calls);
        self::assertSame('call_1', $calls[0]->id);
        self::assertSame('get_weather', $calls[0]->name);
        self::assertSame(['city' => 'Beijing'], $calls[0]->argumentsArray());
    }

    public function testChatRequestSerializesToolsAndToolResultMessages(): void
    {
        $request = new ChatRequest(
            'gpt-4o',
            [
                Message::user('weather?'),
                Message::assistantWithToolCalls([new ToolCall('call_1', 'get_weather', '{"city":"Beijing"}')]),
                Message::toolResult('call_1', 'sunny, 28C'),
            ],
            null, null, null, null,
            [$this->tool()],
            'auto'
        );

        $payload = $request->toArray();

        self::assertSame('function', $payload['tools'][0]['type']);
        self::assertSame('get_weather', $payload['tools'][0]['function']['name']);
        self::assertSame('auto', $payload['tool_choice']);
        self::assertSame([
            'role' => 'tool',
            'tool_call_id' => 'call_1',
            'content' => 'sunny, 28C',
        ], $payload['messages'][2]);
        self::assertSame('call_1', $payload['messages'][1]['tool_calls'][0]['id']);
    }

    public function testOpenAIChatParsesToolCallsAndFinishReason(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'id' => 'chatcmpl-1',
                'model' => 'gpt-4o',
                'choices' => [[
                    'index' => 0,
                    'finish_reason' => 'tool_calls',
                    'message' => [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => 'call_1',
                            'type' => 'function',
                            'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Beijing"}'],
                        ]],
                    ],
                ]],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $relay = (new Relay())->addProvider($this->openAIProvider('deepseek', $mock));
        $response = $relay->chat(['deepseek'], new ChatRequest('gpt-4o', [Message::user('weather?')]));

        self::assertSame('tool_calls', $response->finishReason);
        self::assertCount(1, $response->toolCalls);
        self::assertSame('get_weather', $response->toolCalls[0]->name);
        self::assertSame(['city' => 'Beijing'], $response->toolCalls[0]->argumentsArray());
    }

    public function testOpenAIStreamAssemblesToolCallFragments(): void
    {
        $sse = "data: ".json_encode(['choices' => [['delta' => [
            'role' => 'assistant',
            'tool_calls' => [[
                'index' => 0,
                'id' => 'call_1',
                'function' => ['name' => 'get_', 'arguments' => '{"city":'],
            ]],
        ]]]])."\n\n"
            ."data: ".json_encode(['choices' => [['delta' => [
                'tool_calls' => [[
                    'index' => 0,
                    'function' => ['name' => 'weather', 'arguments' => '"Beijing"}'],
                ]],
            ]]]])."\n\n"
            ."data: ".json_encode(['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]])."\n\n"
            ."data: [DONE]\n\n";

        $relay = (new Relay())->addProvider(
            $this->openAIProvider('deepseek', new MockHandler([$this->sseResponse($sse)]))
        );

        $deltas = iterator_to_array($relay->stream(
            ['deepseek'],
            new ChatRequest('gpt-4o', [Message::user('weather?')], null, null, null, null, [$this->tool()])
        ), false);

        $fragments = [];
        foreach ($deltas as $delta) {
            if ($delta->toolCallDeltas !== null) {
                $fragments = array_merge($fragments, $delta->toolCallDeltas);
            }
        }
        self::assertNotSame([], $fragments, 'tool call fragments are present in the stream');

        $calls = ToolCall::accumulate($fragments);
        self::assertCount(1, $calls);
        self::assertSame('call_1', $calls[0]->id);
        self::assertSame('get_weather', $calls[0]->name);
        self::assertSame(['city' => 'Beijing'], $calls[0]->argumentsArray());
    }

    public function testAnthropicChatBuildsToolPayloadAndParsesToolUse(): void
    {
        $requests = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'id' => 'msg_1',
                'model' => 'claude-3-5-haiku-20241022',
                'content' => [
                    ['type' => 'text', 'text' => 'Let me check.'],
                    ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_weather', 'input' => ['city' => 'Beijing']],
                ],
                'stop_reason' => 'tool_use',
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($requests));

        $provider = new AnthropicProvider('anthropic', 'sk-ant-test', 'https://api.anthropic.com/v1', new Client(['handler' => $stack]));
        $response = $provider->chat(new ChatRequest(
            'claude-3-5-haiku-20241022',
            [Message::user('weather?')],
            null, null, null, null,
            [$this->tool()],
            'required'
        ));

        self::assertSame('Let me check.', $response->content);
        self::assertSame('tool_calls', $response->finishReason);
        self::assertCount(1, $response->toolCalls);
        self::assertSame('toolu_1', $response->toolCalls[0]->id);
        self::assertSame('get_weather', $response->toolCalls[0]->name);
        self::assertSame(['city' => 'Beijing'], $response->toolCalls[0]->argumentsArray());

        $payload = json_decode((string) $requests[0]['request']->getBody(), true);
        self::assertSame([
            'name' => 'get_weather',
            'description' => 'Get the current weather',
            'input_schema' => $this->tool()->parameters,
        ], $payload['tools'][0]);
        self::assertSame(['type' => 'any'], $payload['tool_choice']);
    }

    public function testAnthropicMapsAssistantToolUseAndToolResultMessages(): void
    {
        $requests = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'model' => 'claude-3-5-haiku-20241022',
                'content' => [['type' => 'text', 'text' => 'Done']],
                'stop_reason' => 'end_turn',
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($requests));

        $provider = new AnthropicProvider('anthropic', 'sk-ant-test', 'https://api.anthropic.com/v1', new Client(['handler' => $stack]));
        $provider->chat(new ChatRequest('claude-3-5-haiku-20241022', [
            Message::user('weather?'),
            Message::assistantWithToolCalls([new ToolCall('toolu_1', 'get_weather', '{"city":"Beijing"}')]),
            Message::toolResult('toolu_1', 'sunny'),
        ], null, null, null, null, null, null));

        $payload = json_decode((string) $requests[0]['request']->getBody(), true);
        self::assertSame([
            'type' => 'tool_use',
            'id' => 'toolu_1',
            'name' => 'get_weather',
            'input' => ['city' => 'Beijing'],
        ], $payload['messages'][1]['content'][0]);
        self::assertSame('user', $payload['messages'][2]['role']);
        self::assertSame([
            'type' => 'tool_result',
            'tool_use_id' => 'toolu_1',
            'content' => 'sunny',
        ], $payload['messages'][2]['content'][0]);
    }

    public function testAnthropicStreamAssemblesToolUseFragments(): void
    {
        $sse = "data: ".json_encode([
            'type' => 'content_block_start', 'index' => 0,
            'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_weather', 'input' => []],
        ])."\n\n"
            ."data: ".json_encode([
                'type' => 'content_block_delta', 'index' => 0,
                'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"city":'],
            ])."\n\n"
            ."data: ".json_encode([
                'type' => 'content_block_delta', 'index' => 0,
                'delta' => ['type' => 'input_json_delta', 'partial_json' => '"Beijing"}'],
            ])."\n\n"
            ."data: ".json_encode([
                'type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'],
                'usage' => ['output_tokens' => 5],
            ])."\n\n"
            ."data: ".json_encode(['type' => 'message_stop'])."\n\n";

        $relay = (new Relay())->addProvider(new AnthropicProvider(
            'anthropic', 'sk-ant-test', 'https://api.anthropic.com/v1',
            new Client(['handler' => new MockHandler([$this->sseResponse($sse)])])
        ));

        $deltas = iterator_to_array($relay->stream(
            ['anthropic'],
            new ChatRequest('claude-3-5-haiku-20241022', [Message::user('weather?')], null, null, null, null, [$this->tool()])
        ), false);

        $fragments = [];
        $finish = null;
        foreach ($deltas as $delta) {
            if ($delta->toolCallDeltas !== null) {
                $fragments = array_merge($fragments, $delta->toolCallDeltas);
            }
            if ($delta->finishReason !== null) {
                $finish = $delta->finishReason;
            }
        }

        self::assertSame('tool_calls', $finish);
        $calls = ToolCall::accumulate($fragments);
        self::assertCount(1, $calls);
        self::assertSame('toolu_1', $calls[0]->id);
        self::assertSame('get_weather', $calls[0]->name);
        self::assertSame(['city' => 'Beijing'], $calls[0]->argumentsArray());
    }

    public function testCrossProtocolFallbackWithToolCalls(): void
    {
        $relay = (new Relay(1, 0))
            ->addProvider(new AnthropicProvider(
                'anthropic', 'sk-ant-test', 'https://api.anthropic.com/v1',
                new Client(['handler' => new MockHandler([
                    new Response(500, [], 'down'),
                    new Response(500, [], 'down'),
                ])])
            ))
            ->addProvider($this->openAIProvider('deepseek', new MockHandler([
                new Response(200, [], json_encode([
                    'model' => 'deepseek-chat',
                    'choices' => [[
                        'finish_reason' => 'tool_calls',
                        'message' => [
                            'tool_calls' => [[
                                'id' => 'call_2',
                                'function' => ['name' => 'get_weather', 'arguments' => '{"city":"Shanghai"}'],
                            ]],
                        ],
                    ]],
                ], JSON_THROW_ON_ERROR)),
            ])));

        $response = $relay->chat(
            ['anthropic', 'deepseek'],
            new ChatRequest('deepseek-chat', [Message::user('weather?')], null, null, null, null, [$this->tool()])
        );

        self::assertSame('deepseek', $response->provider);
        self::assertCount(1, $response->toolCalls);
        self::assertSame(['city' => 'Shanghai'], $response->toolCalls[0]->argumentsArray());
    }

    private function openAIProvider(string $name, MockHandler $mock): OpenAICompatibleProvider
    {
        return new OpenAICompatibleProvider(
            $name,
            'test-key',
            'https://api.example.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );
    }

    private function sseResponse(string $body): Response
    {
        return new Response(200, ['Content-Type' => 'text/event-stream'], Utils::streamFor($body));
    }
}
