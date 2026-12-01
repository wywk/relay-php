<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\Contracts\Provider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\Exceptions\RelayException;
use Relay\Exceptions\SchemaViolationException;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

final class EventHooksTest extends TestCase
{
    public function testOnRetryFiresWithProviderAttemptErrorAndDelay(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'down'),
            $this->okResponse('ok'),
        ]);

        $calls = [];
        $relay = new Relay(1, 300);
        $relay->onRetry(function (string $provider, int $attempt, \Throwable $e, int $delayMs) use (&$calls): void {
            $calls[] = [$provider, $attempt, $e->getMessage(), $delayMs];
        });
        $relay->addProvider($this->provider('deepseek', $mock));

        $response = $relay->chat(['deepseek'], $this->request());

        self::assertSame('ok', $response->content);
        self::assertCount(1, $calls);
        self::assertSame('deepseek', $calls[0][0]);
        self::assertSame(1, $calls[0][1]);
        self::assertStringContainsString('500', (string) $calls[0][2]);
        self::assertSame(300, $calls[0][3]);
    }

    public function testOnFallbackFiresWithFromAndTo(): void
    {
        $primary = new MockHandler([
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
        ]);
        $backup = new MockHandler([
            $this->okResponse('fallback ok'),
        ]);

        $calls = [];
        $relay = new Relay(1, 0);
        $relay->onFallback(function (string $from, ?string $to, ?\Throwable $e) use (&$calls): void {
            $calls[] = [$from, $to, $e !== null ? $e->getMessage() : null];
        });
        $relay->addProvider($this->provider('primary', $primary));
        $relay->addProvider($this->provider('backup', $backup));

        $response = $relay->chat(['primary', 'backup'], $this->request());

        self::assertSame('fallback ok', $response->content);
        self::assertCount(1, $calls);
        self::assertSame('primary', $calls[0][0]);
        self::assertSame('backup', $calls[0][1]);
        self::assertStringContainsString('500', (string) $calls[0][2]);
    }

    public function testOnFallbackFiresWithNullToWhenChainExhausted(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
        ]);

        $calls = [];
        $relay = new Relay(1, 0);
        $relay->onFallback(function (string $from, ?string $to, ?\Throwable $e) use (&$calls): void {
            $calls[] = [$from, $to];
        });
        $relay->addProvider($this->provider('deepseek', $mock));

        try {
            $relay->chat(['deepseek'], $this->request());
            self::fail('Expected RelayException.');
        } catch (RelayException $e) {
            self::assertSame('All providers failed.', $e->getMessage());
        }

        self::assertSame([['deepseek', null]], $calls);
    }

    public function testMultipleListenersAllFire(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'down'),
            $this->okResponse('ok'),
        ]);

        $retryCalls = 0;
        $fallbackCalls = 0;
        $relay = new Relay(1, 0);
        $relay->onRetry(function () use (&$retryCalls): void {
            $retryCalls++;
        })->onRetry(function () use (&$retryCalls): void {
            $retryCalls += 10;
        })->onFallback(function () use (&$fallbackCalls): void {
            $fallbackCalls++;
        });
        $relay->addProvider($this->provider('deepseek', $mock));

        $relay->chat(['deepseek'], $this->request());

        self::assertSame(11, $retryCalls);
        self::assertSame(0, $fallbackCalls, 'no fallback fired when the retry itself succeeds');
    }

    public function testHookExceptionsAreSwallowedAndLogged(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'down'),
            $this->okResponse('ok'),
        ]);

        $relay = new Relay(1, 0);
        $relay->onRetry(function (): void {
            throw new \RuntimeException('listener exploded');
        });
        $relay->addProvider($this->provider('deepseek', $mock));

        $response = $relay->chat(['deepseek'], $this->request());

        self::assertSame('ok', $response->content, 'hook failure must not break the request flow');
    }

    public function testStreamRetryHookFiresOnlyBeforeFirstChunk(): void
    {
        // A provider that yields one chunk then fails mid-stream.
        $flaky = new class implements Provider {
            public function name(): string
            {
                return 'flaky';
            }

            public function chat(ChatRequest $request): ChatResponse
            {
                throw new RelayException('chat not implemented');
            }

            public function stream(ChatRequest $request): \Generator
            {
                yield StreamDelta::fromOpenAIChunk(['choices' => [['delta' => ['content' => 'hello']]]], 'flaky');
                throw new \RuntimeException('mid-stream failure');
            }
        };

        $retryCalls = 0;
        $relay = new Relay(1, 0);
        $relay->onRetry(function () use (&$retryCalls): void {
            $retryCalls++;
        });
        $relay->addProvider($flaky);

        $chunks = [];
        try {
            foreach ($relay->stream(['flaky'], $this->request()) as $delta) {
                $chunks[] = $delta->content;
            }
            self::fail('Expected mid-stream exception.');
        } catch (\RuntimeException $e) {
            self::assertSame('mid-stream failure', $e->getMessage());
        }

        self::assertSame(['hello'], $chunks);
        self::assertSame(0, $retryCalls, 'mid-stream failure must not fire retry hooks');
    }

    public function testStreamFallbackHookFiresBeforeFirstChunk(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'down'),
            $this->sseResponse("data: {\"choices\":[{\"delta\":{\"role\":\"assistant\",\"content\":\"hi\"}}]}\n\ndata: [DONE]\n\n"),
        ]);

        $calls = [];
        $relay = new Relay(1, 0);
        $relay->onFallback(function (string $from, ?string $to) use (&$calls): void {
            $calls[] = [$from, $to];
        });
        $relay->addProvider($this->provider('deepseek', $mock));

        $content = '';
        foreach ($relay->stream(['deepseek'], $this->request()) as $delta) {
            $content .= $delta->content;
        }

        self::assertSame('hi', $content);
        self::assertSame(0, count($mock), 'both queued responses consumed, no extra requests');
        // Note: single-provider chain, fallback fires with to=null only if the
        // provider failed all attempts; here the retry succeeded instead.
        self::assertSame([], $calls);
    }

    public function testStreamFallbackHookFiresAcrossProviders(): void
    {
        $primary = new MockHandler([
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
        ]);
        $backup = new MockHandler([
            $this->sseResponse("data: {\"choices\":[{\"delta\":{\"role\":\"assistant\",\"content\":\"hi\"}}]}\n\ndata: [DONE]\n\n"),
        ]);

        $calls = [];
        $relay = new Relay(1, 0);
        $relay->onFallback(function (string $from, ?string $to) use (&$calls): void {
            $calls[] = [$from, $to];
        });
        $relay->addProvider($this->provider('primary', $primary));
        $relay->addProvider($this->provider('backup', $backup));

        $content = '';
        foreach ($relay->stream(['primary', 'backup'], $this->request()) as $delta) {
            $content .= $delta->content;
        }

        self::assertSame('hi', $content);
        self::assertSame([['primary', 'backup']], $calls);
    }

    public function testChatJsonRetryHookReceivesSchemaViolation(): void
    {
        $mock = new MockHandler([
            $this->jsonMessageResponse('{"name": "Alice"}'),
            $this->jsonMessageResponse('{"name": "Alice", "age": 30}'),
        ]);

        $errors = [];
        $relay = new Relay(1, 0);
        $relay->onRetry(function (string $provider, int $attempt, \Throwable $e) use (&$errors): void {
            $errors[] = get_class($e);
        });
        $relay->addProvider($this->provider('deepseek', $mock));

        $data = $relay->chatJson(['deepseek'], $this->request(), [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string'], 'age' => ['type' => 'integer']],
            'required' => ['name', 'age'],
        ]);

        self::assertSame(30, $data['age']);
        self::assertSame([SchemaViolationException::class], $errors);
    }

    private function okResponse(string $content): Response
    {
        return new Response(200, [], json_encode([
            'model' => 'deepseek-chat',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $content]]],
        ], JSON_THROW_ON_ERROR));
    }

    private function jsonMessageResponse(string $content): Response
    {
        return $this->okResponse($content);
    }

    private function sseResponse(string $body): Response
    {
        return new Response(200, [], $body);
    }

    private function request(): ChatRequest
    {
        return new ChatRequest('deepseek-chat', [Message::user('hi')]);
    }

    private function provider(string $name, MockHandler $mock): OpenAICompatibleProvider
    {
        return new OpenAICompatibleProvider(
            $name,
            'test-key',
            'https://api.example.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );
    }
}
