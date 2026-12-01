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
        self::assertSame(15, $response->usage !== null ? $response->usage->totalTokens : null);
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

        $relay = new Relay(1, 0);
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

        $relay = new Relay(2, 0);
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

        $relay = new Relay(1, 0);
        $relay->addProvider($this->provider('deepseek', $mock));

        $this->expectException(RelayException::class);

        $relay->chat(['deepseek'], new ChatRequest('deepseek-chat', [Message::user('hi')]));
    }

    public function testCircuitBreakerSkipsFailingProvider(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
            new Response(200, [], json_encode([
                'model' => 'deepseek-chat',
                'choices' => [['message' => ['content' => 'recovered']]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        // threshold 2: first chat() call burns two 500s (breaker stops further
        // retries the moment it trips), then trips open with a long cooldown.
        $relay = new Relay(2, 0, null, 2, 60000);
        $relay->addProvider($this->provider('deepseek', $mock));

        try {
            $relay->chat(['deepseek'], new ChatRequest('deepseek-chat', [Message::user('hi')]));
            self::fail('First call must fail with 500s.');
        } catch (RelayException $e) {
            self::assertSame('All providers failed.', $e->getMessage());
        }

        try {
            $relay->chat(['deepseek'], new ChatRequest('deepseek-chat', [Message::user('hi')]));
            self::fail('Second call must be skipped by the open breaker.');
        } catch (RelayException $e) {
            self::assertSame('All providers in the chain are currently circuit-broken.', $e->getMessage());
        }

        // The queued success response proves no request was made on the second call.
        self::assertSame(1, count($mock));
    }

    public function testCircuitBreakerRecoversViaProbe(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'down'),
            new Response(200, [], json_encode([
                'model' => 'deepseek-chat',
                'choices' => [['message' => ['content' => 'probe ok']]],
            ], JSON_THROW_ON_ERROR)),
            new Response(200, [], json_encode([
                'model' => 'deepseek-chat',
                'choices' => [['message' => ['content' => 'closed again']]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        // resetTimeoutMs 0: the breaker opens on the first failure and the very
        // next call is a half-open probe.
        $relay = new Relay(0, 0, null, 1, 0);
        $relay->addProvider($this->provider('deepseek', $mock));

        try {
            $relay->chat(['deepseek'], new ChatRequest('deepseek-chat', [Message::user('hi')]));
            self::fail('First call must fail.');
        } catch (RelayException $e) {
            self::assertSame('All providers failed.', $e->getMessage());
        }

        $probe = $relay->chat(['deepseek'], new ChatRequest('deepseek-chat', [Message::user('hi')]));
        self::assertSame('probe ok', $probe->content, 'probe request goes through');

        $normal = $relay->chat(['deepseek'], new ChatRequest('deepseek-chat', [Message::user('hi')]));
        self::assertSame('closed again', $normal->content, 'breaker closed again after a successful probe');

        self::assertSame(0, count($mock));
    }

    public function testCircuitBreakerDisabledByDefault(): void
    {
        // Default construction: no threshold -> breaker never engages, every
        // call retries exactly as before (regression guard).
        $mock = new MockHandler([
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
            new Response(200, [], json_encode([
                'model' => 'deepseek-chat',
                'choices' => [['message' => ['content' => 'ok']]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $relay = new Relay(2, 0);
        $relay->addProvider($this->provider('deepseek', $mock));

        $response = $relay->chat(['deepseek'], new ChatRequest('deepseek-chat', [Message::user('hi')]));

        self::assertSame('ok', $response->content);
        self::assertSame(0, count($mock));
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
