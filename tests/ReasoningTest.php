<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\DTO\Usage;
use Relay\Providers\AnthropicProvider;
use Relay\Providers\OpenAICompatibleProvider;

final class ReasoningTest extends TestCase
{
    // ---- Usage reasoning-token normalization --------------------------------

    public function testUsageParsesOpenAiReasoningTokens(): void
    {
        $usage = Usage::fromArray([
            'prompt_tokens' => 10,
            'completion_tokens' => 30,
            'total_tokens' => 40,
            'completion_tokens_details' => ['reasoning_tokens' => 18],
        ]);

        self::assertSame(18, $usage->reasoningTokens);
        self::assertTrue($usage->hasReasoningMetrics());
    }

    public function testUsageParsesDeepSeekTopLevelReasoningTokens(): void
    {
        $usage = Usage::fromArray([
            'prompt_tokens' => 5,
            'completion_tokens' => 9,
            'total_tokens' => 14,
            'reasoning_tokens' => 4,
        ]);

        self::assertSame(4, $usage->reasoningTokens);
        self::assertTrue($usage->hasReasoningMetrics());
    }

    public function testUsageWithoutReasoningStaysZero(): void
    {
        $usage = Usage::fromArray([
            'prompt_tokens' => 5,
            'completion_tokens' => 9,
            'total_tokens' => 14,
        ]);

        self::assertSame(0, $usage->reasoningTokens);
        self::assertFalse($usage->hasReasoningMetrics());
    }

    public function testUsageConstructorFifthArgumentIsBackwardCompatible(): void
    {
        $usage = new Usage(1, 2, 3, 0, 0);
        self::assertSame(0, $usage->reasoningTokens);
    }

    // ---- ChatResponse reasoning text ----------------------------------------

    public function testChatResponseParsesDeepSeekReasoningContent(): void
    {
        $response = ChatResponse::fromOpenAIArray([
            'id' => 'chatcmpl-1',
            'model' => 'deepseek-reasoner',
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => '答案是 42',
                    'reasoning_content' => '先算 6×7...',
                ],
                'finish_reason' => 'stop',
            ]],
            'usage' => [
                'prompt_tokens' => 8,
                'completion_tokens' => 20,
                'total_tokens' => 28,
                'completion_tokens_details' => ['reasoning_tokens' => 12],
            ],
        ], 'deepseek');

        self::assertSame('答案是 42', $response->content);
        self::assertSame('先算 6×7...', $response->reasoning);
        self::assertTrue($response->hasReasoning());
        self::assertSame(12, $response->usage !== null ? $response->usage->reasoningTokens : null);
    }

    public function testChatResponseParsesGenericReasoningField(): void
    {
        $response = ChatResponse::fromOpenAIArray([
            'model' => 'o-compatible',
            'choices' => [[
                'message' => ['content' => 'done', 'reasoning' => 'internal'],
            ]],
        ], 'compat');

        self::assertSame('internal', $response->reasoning);
        self::assertTrue($response->hasReasoning());
    }

    public function testChatResponseReasoningContentWinsOverReasoning(): void
    {
        $response = ChatResponse::fromOpenAIArray([
            'model' => 'm',
            'choices' => [[
                'message' => ['content' => 'x', 'reasoning' => 'generic', 'reasoning_content' => 'specific'],
            ]],
        ], 'p');

        self::assertSame('specific', $response->reasoning);
    }

    public function testChatResponseWithoutReasoningHasFalseFlag(): void
    {
        $response = ChatResponse::fromOpenAIArray([
            'model' => 'm',
            'choices' => [[
                'message' => ['content' => 'plain'],
            ]],
        ], 'p');

        self::assertNull($response->reasoning);
        self::assertFalse($response->hasReasoning());
        self::assertSame('plain', $response->content);
    }

    public function testChatResponseEmptyReasoningStringIsNotReasoning(): void
    {
        $response = new ChatResponse('x', 'm', null, null, null, [], null, '');
        self::assertFalse($response->hasReasoning());
    }

    // ---- StreamDelta reasoning ----------------------------------------------

    public function testStreamDeltaParsesReasoningContent(): void
    {
        $delta = StreamDelta::fromOpenAIChunk([
            'choices' => [[
                'delta' => ['reasoning_content' => 'thinking...'],
            ]],
        ], 'deepseek');

        self::assertSame('thinking...', $delta->reasoning);
        self::assertTrue($delta->isReasoning());
        self::assertNull($delta->content);
    }

    public function testStreamDeltaWithoutReasoning(): void
    {
        $delta = StreamDelta::fromOpenAIChunk([
            'choices' => [[
                'delta' => ['content' => 'hello'],
            ]],
        ], 'p');

        self::assertNull($delta->reasoning);
        self::assertFalse($delta->isReasoning());
        self::assertSame('hello', $delta->content);
    }

    public function testStreamDeltaReasoningConstructorBackwardCompatible(): void
    {
        $delta = new StreamDelta('hi');
        self::assertNull($delta->reasoning);
        self::assertFalse($delta->isReasoning());
    }

    // ---- OpenAI-compatible provider end-to-end ------------------------------

    public function testOpenAiCompatibleProviderParsesReasoning(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'id' => 'c-1',
                'model' => 'deepseek-reasoner',
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => 'final', 'reasoning_content' => 'chain'],
                    'finish_reason' => 'stop',
                ]],
                'usage' => [
                    'prompt_tokens' => 2,
                    'completion_tokens' => 6,
                    'total_tokens' => 8,
                    'completion_tokens_details' => ['reasoning_tokens' => 5],
                ],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $provider = new OpenAICompatibleProvider(
            'deepseek', 'sk-test', 'https://api.deepseek.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );

        $response = $provider->chat(new ChatRequest('deepseek-reasoner', [Message::user('q')]));

        self::assertSame('final', $response->content);
        self::assertSame('chain', $response->reasoning);
        self::assertTrue($response->hasReasoning());
        self::assertSame(5, $response->usage !== null ? $response->usage->reasoningTokens : null);
    }

    public function testOpenAiCompatibleProviderStreamsReasoning(): void
    {
        $sse = "data: {\"choices\":[{\"delta\":{\"reasoning_content\":\"let me think\"}}]}\n\n"
            ."data: {\"choices\":[{\"delta\":{\"content\":\"answer\"}}]}\n\n"
            ."data: [DONE]\n\n";
        $mock = new MockHandler([new Response(200, [], $sse)]);
        $provider = new OpenAICompatibleProvider(
            'deepseek', 'sk-test', 'https://api.deepseek.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );

        $deltas = [];
        foreach ($provider->stream(new ChatRequest('r1', [Message::user('q')])) as $delta) {
            $deltas[] = $delta;
        }

        self::assertCount(2, $deltas);
        self::assertTrue($deltas[0]->isReasoning());
        self::assertSame('let me think', $deltas[0]->reasoning);
        self::assertSame('answer', $deltas[1]->content);
        self::assertFalse($deltas[1]->isReasoning());
    }

    // ---- Anthropic provider end-to-end --------------------------------------

    public function testAnthropicProviderParsesThinkingBlocks(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'id' => 'msg_1',
                'model' => 'claude-3-7-sonnet',
                'content' => [
                    ['type' => 'thinking', 'thinking' => 'step one'],
                    ['type' => 'thinking', 'thinking' => 'step two'],
                    ['type' => 'text', 'text' => 'the answer'],
                ],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 20, 'reasoning_tokens' => 15],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $provider = new AnthropicProvider(
            'anthropic', 'sk-ant', 'https://api.anthropic.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );

        $response = $provider->chat(new ChatRequest('claude-3-7-sonnet', [Message::user('q')]));

        self::assertSame('the answer', $response->content);
        self::assertSame('step onestep two', $response->reasoning);
        self::assertTrue($response->hasReasoning());
        self::assertSame(15, $response->usage !== null ? $response->usage->reasoningTokens : null);
    }

    public function testAnthropicProviderWithoutThinkingHasNoReasoning(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'model' => 'claude',
                'content' => [['type' => 'text', 'text' => 'hi']],
                'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $provider = new AnthropicProvider(
            'anthropic', 'sk-ant', 'https://api.anthropic.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );

        $response = $provider->chat(new ChatRequest('claude', [Message::user('q')]));
        self::assertNull($response->reasoning);
        self::assertFalse($response->hasReasoning());
    }

    public function testAnthropicProviderStreamsThinkingDelta(): void
    {
        $sse = "data: {\"type\":\"content_block_start\",\"index\":0,\"content_block\":{\"type\":\"thinking\",\"thinking\":\"\"}}\n"
            ."data: {\"type\":\"content_block_delta\",\"index\":0,\"delta\":{\"type\":\"thinking_delta\",\"thinking\":\"reasoning part\"}}\n"
            ."data: {\"type\":\"content_block_stop\",\"index\":0}\n"
            ."data: {\"type\":\"content_block_delta\",\"index\":1,\"delta\":{\"type\":\"text_delta\",\"text\":\"real answer\"}}\n"
            ."data: {\"type\":\"message_stop\"}\n";
        $mock = new MockHandler([new Response(200, [], $sse)]);
        $provider = new AnthropicProvider(
            'anthropic', 'sk-ant', 'https://api.anthropic.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );

        $deltas = [];
        foreach ($provider->stream(new ChatRequest('claude', [Message::user('q')])) as $delta) {
            $deltas[] = $delta;
        }

        self::assertCount(2, $deltas);
        self::assertTrue($deltas[0]->isReasoning());
        self::assertSame('reasoning part', $deltas[0]->reasoning);
        self::assertSame('real answer', $deltas[1]->content);
        self::assertFalse($deltas[1]->isReasoning());
    }
}
