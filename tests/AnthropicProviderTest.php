<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\DTO\ChatRequest;
use Relay\DTO\JsonSchema;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\Exceptions\ProviderException;
use Relay\Providers\AnthropicProvider;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

final class AnthropicProviderTest extends TestCase
{
    public function testChatBuildsAnthropicPayloadAndParsesResponse(): void
    {
        $requests = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'id' => 'msg_123',
                'model' => 'claude-3-5-haiku-20241022',
                'content' => [
                    ['type' => 'text', 'text' => 'Hello'],
                    ['type' => 'text', 'text' => ' world'],
                ],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($requests));

        $provider = new AnthropicProvider(
            'anthropic',
            'sk-ant-test',
            'https://api.anthropic.com/v1',
            new Client(['handler' => $stack])
        );

        $request = new ChatRequest('claude-3-5-haiku-20241022', [
            Message::system('Be concise.'),
            Message::user('hi'),
        ], 0.2);

        $response = $provider->chat($request);

        self::assertSame('Hello world', $response->content, 'text blocks are joined');
        self::assertSame('anthropic', $response->provider);
        self::assertSame('msg_123', $response->requestId);
        self::assertSame(10, $response->usage !== null ? $response->usage->promptTokens : null);
        self::assertSame(5, $response->usage !== null ? $response->usage->completionTokens : null);
        self::assertSame(15, $response->usage !== null ? $response->usage->totalTokens : null);

        $sent = $requests[0]['request'];
        self::assertSame('https://api.anthropic.com/v1/messages', (string) $sent->getUri());
        self::assertSame('sk-ant-test', $sent->getHeaderLine('x-api-key'));
        self::assertSame('2023-06-01', $sent->getHeaderLine('anthropic-version'));

        $payload = json_decode((string) $sent->getBody(), true);
        self::assertSame('claude-3-5-haiku-20241022', $payload['model']);
        self::assertSame('Be concise.', $payload['system'], 'system message hoisted to top level');
        self::assertSame([['role' => 'user', 'content' => 'hi']], $payload['messages']);
        self::assertSame(4096, $payload['max_tokens'], 'max_tokens defaults to 4096');
        self::assertSame(0.2, $payload['temperature']);
        self::assertArrayNotHasKey('stream', $payload);
    }

    public function testMaxTokensIsPassedThrough(): void
    {
        $requests = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'model' => 'claude-3-5-haiku',
                'content' => [['type' => 'text', 'text' => 'ok']],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($requests));

        $provider = new AnthropicProvider(
            'anthropic',
            'k',
            'https://api.anthropic.com/v1',
            new Client(['handler' => $stack])
        );
        $provider->chat(new ChatRequest('claude-3-5-haiku', [Message::user('hi')], null, 100));

        $payload = json_decode((string) $requests[0]['request']->getBody(), true);
        self::assertSame(100, $payload['max_tokens']);
    }

    public function testJsonSchemaAddsSystemInstruction(): void
    {
        $requests = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'model' => 'claude-3-5-haiku',
                'content' => [['type' => 'text', 'text' => '{"name": "Alice"}']],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($requests));

        $provider = new AnthropicProvider(
            'anthropic',
            'k',
            'https://api.anthropic.com/v1',
            new Client(['handler' => $stack])
        );
        $request = new ChatRequest(
            'claude-3-5-haiku',
            [Message::system('You are helpful.')],
            null,
            null,
            null,
            new JsonSchema('user_profile', ['type' => 'object', 'required' => ['name']])
        );

        $response = $provider->chat($request);
        self::assertSame('{"name": "Alice"}', $response->content);

        $payload = json_decode((string) $requests[0]['request']->getBody(), true);
        self::assertStringContainsString('You are helpful.', $payload['system']);
        self::assertStringContainsString('JSON schema', $payload['system']);
        self::assertStringContainsString('"required":["name"]', $payload['system']);
    }

    public function testChatThrowsOnHttpError(): void
    {
        $mock = new MockHandler([
            new Response(429, [], '{"type":"error","error":{"message":"rate limited"}}'),
        ]);

        $provider = new AnthropicProvider(
            'anthropic',
            'k',
            'https://api.anthropic.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );

        try {
            $provider->chat(new ChatRequest('claude-3-5-haiku', [Message::user('hi')]));
            self::fail('Expected ProviderException.');
        } catch (ProviderException $e) {
            self::assertStringContainsString('429', $e->getMessage());
        }
    }

    public function testStreamParsesAnthropicSseEvents(): void
    {
        $sse = ''
            ."event: message_start\n"
            ."data: {\"type\":\"message_start\",\"message\":{\"id\":\"msg_1\",\"model\":\"claude-3-5-haiku\",\"usage\":{\"input_tokens\":10}}}\n"
            ."\n"
            ."event: content_block_start\n"
            ."data: {\"type\":\"content_block_start\",\"index\":0,\"content_block\":{\"type\":\"text\",\"text\":\"\"}}\n"
            ."\n"
            ."event: ping\n"
            ."data: {\"type\":\"ping\"}\n"
            ."\n"
            ."event: content_block_delta\n"
            ."data: {\"type\":\"content_block_delta\",\"index\":0,\"delta\":{\"type\":\"text_delta\",\"text\":\"Hello\"}}\n"
            ."\n"
            ."event: content_block_delta\n"
            ."data: {\"type\":\"content_block_delta\",\"index\":0,\"delta\":{\"type\":\"text_delta\",\"text\":\" world\"}}\n"
            ."\n"
            ."event: content_block_stop\n"
            ."data: {\"type\":\"content_block_stop\",\"index\":0}\n"
            ."\n"
            ."event: message_delta\n"
            ."data: {\"type\":\"message_delta\",\"delta\":{\"stop_reason\":\"end_turn\"},\"usage\":{\"output_tokens\":12}}\n"
            ."\n"
            ."event: message_stop\n"
            ."data: {\"type\":\"message_stop\"}\n"
            ."\n";

        $mock = new MockHandler([
            new Response(200, [], $sse),
        ]);

        $provider = new AnthropicProvider(
            'anthropic',
            'k',
            'https://api.anthropic.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );

        $deltas = [];
        foreach ($provider->stream(new ChatRequest('claude-3-5-haiku', [Message::user('hi')])) as $delta) {
            $deltas[] = $delta;
        }

        self::assertCount(4, $deltas, 'ping / block start-stop / message_stop produce no deltas');

        self::assertSame('assistant', $deltas[0]->role);
        self::assertSame(10, $deltas[0]->usage !== null ? $deltas[0]->usage->promptTokens : null);

        self::assertSame('Hello', $deltas[1]->content);
        self::assertSame(' world', $deltas[2]->content);

        self::assertSame('end_turn', $deltas[3]->finishReason);
        self::assertSame(12, $deltas[3]->usage !== null ? $deltas[3]->usage->completionTokens : null);

        foreach ($deltas as $delta) {
            self::assertSame('anthropic', $delta->provider);
        }
    }

    public function testStreamThrowsOnHttpError(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'down'),
        ]);

        $provider = new AnthropicProvider(
            'anthropic',
            'k',
            'https://api.anthropic.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );

        try {
            foreach ($provider->stream(new ChatRequest('claude-3-5-haiku', [Message::user('hi')])) as $delta) {
                // drain
            }
            self::fail('Expected ProviderException.');
        } catch (ProviderException $e) {
            self::assertStringContainsString('500', $e->getMessage());
        }
    }

    /**
     * The core abstraction test: an Anthropic provider and an OpenAI-compatible
     * provider interoperate inside one Relay fallback chain.
     */
    public function testRelayFallsBackFromAnthropicToOpenAICompatibleProvider(): void
    {
        $anthropicMock = new MockHandler([
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
        ]);
        $openaiMock = new MockHandler([
            new Response(200, [], json_encode([
                'model' => 'deepseek-chat',
                'choices' => [['message' => ['content' => 'fallback ok']]],
                'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $relay = new Relay(1, 0);
        $relay->addProvider(new AnthropicProvider(
            'anthropic',
            'k',
            'https://api.anthropic.com/v1',
            new Client(['handler' => HandlerStack::create($anthropicMock)])
        ));
        $relay->addProvider(new OpenAICompatibleProvider(
            'deepseek',
            'k',
            'https://api.example.com/v1',
            new Client(['handler' => HandlerStack::create($openaiMock)])
        ));

        $response = $relay->chat(['anthropic', 'deepseek'], new ChatRequest('claude-3-5-haiku', [Message::user('hi')]));

        self::assertSame('fallback ok', $response->content);
        self::assertSame('deepseek', $response->provider);
        self::assertSame(5, $response->usage !== null ? $response->usage->totalTokens : null);
    }

    public function testStreamFallbackFromAnthropicToOpenAICompatibleProvider(): void
    {
        $anthropicMock = new MockHandler([
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
        ]);
        $openaiMock = new MockHandler([
            new Response(200, [], "data: {\"choices\":[{\"delta\":{\"role\":\"assistant\",\"content\":\"hi\"}}]}\n\ndata: [DONE]\n\n"),
        ]);

        $relay = new Relay(1, 0);
        $relay->addProvider(new AnthropicProvider(
            'anthropic',
            'k',
            'https://api.anthropic.com/v1',
            new Client(['handler' => HandlerStack::create($anthropicMock)])
        ));
        $relay->addProvider(new OpenAICompatibleProvider(
            'deepseek',
            'k',
            'https://api.example.com/v1',
            new Client(['handler' => HandlerStack::create($openaiMock)])
        ));

        $content = '';
        foreach ($relay->stream(['anthropic', 'deepseek'], new ChatRequest('claude-3-5-haiku', [Message::user('hi')])) as $delta) {
            $content .= $delta->content;
        }

        self::assertSame('hi', $content);
    }
}
