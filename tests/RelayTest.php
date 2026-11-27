<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Exceptions\RelayException;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

final class RelayTest extends TestCase
{
    public function testItReturnsParsedResponseAndUsage(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'id' => 'chatcmpl-123',
                'model' => 'deepseek-chat',
                'choices' => [['message' => ['role' => 'assistant', 'content' => '你好']]],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $relay = (new Relay())->addProvider($this->provider('deepseek', $mock));
        $response = $relay->chat(['deepseek'], new ChatRequest('deepseek-chat', [Message::user('hi')]));

        self::assertSame('你好', $response->content);
        self::assertSame('deepseek', $response->provider);
        self::assertSame(15, $response->usage?->totalTokens);
        self::assertSame('chatcmpl-123', $response->requestId);
    }

    public function testItRetriesThenSucceeds(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'server error'),
            new Response(200, [], json_encode([
                'model' => 'qwen-plus',
                'choices' => [['message' => ['content' => 'ok']]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $relay = new Relay(maxRetries: 1, retryDelayMs: 0);
        $relay->addProvider($this->provider('qwen', $mock));

        $response = $relay->chat(['qwen'], new ChatRequest('qwen-plus', [Message::user('hi')]));

        self::assertSame('ok', $response->content);
        self::assertCount(0, $mock);
    }

    public function testItFallsBackToSecondProvider(): void
    {
        $primary = new MockHandler([
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
        ]);
        $backup = new MockHandler([
            new Response(200, [], json_encode([
                'model' => 'gpt-4o-mini',
                'choices' => [['message' => ['content' => 'fallback ok']]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $relay = new Relay(maxRetries: 2, retryDelayMs: 0);
        $relay->addProvider($this->provider('primary', $primary));
        $relay->addProvider($this->provider('backup', $backup));

        $response = $relay->chat(['primary', 'backup'], new ChatRequest('gpt-4o-mini', [Message::user('hi')]));

        self::assertSame('fallback ok', $response->content);
        self::assertSame('backup', $response->provider);
    }

    public function testItThrowsWhenAllProvidersFail(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
        ]);

        $relay = new Relay(maxRetries: 1, retryDelayMs: 0);
        $relay->addProvider($this->provider('deepseek', $mock));

        $this->expectException(RelayException::class);

        $relay->chat(['deepseek'], new ChatRequest('deepseek-chat', [Message::user('hi')]));
    }

    private function provider(string $name, MockHandler $mock): OpenAICompatibleProvider
    {
        return new OpenAICompatibleProvider(
            $name,
            'test-key',
            'https://api.example.com/v1',
            new Client(['handler' => HandlerStack::create($mock)]),
        );
    }
}
