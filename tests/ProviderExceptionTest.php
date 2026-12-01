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
use Relay\Exceptions\AuthenticationException;
use Relay\Exceptions\InvalidRequestException;
use Relay\Exceptions\ProviderErrorMapper;
use Relay\Exceptions\ProviderException;
use Relay\Exceptions\RateLimitException;
use Relay\Exceptions\ServerException;
use Relay\Exceptions\TimeoutException;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

final class ProviderExceptionTest extends TestCase
{
    public function testItClassifiesHttpStatuses(): void
    {
        $cases = [
            [401, AuthenticationException::class],
            [403, AuthenticationException::class],
            [400, InvalidRequestException::class],
            [422, InvalidRequestException::class],
            [500, ServerException::class],
            [503, ServerException::class],
            [408, TimeoutException::class],
            [504, TimeoutException::class],
        ];

        foreach ($cases as $case) {
            try {
                $this->providerWith(new Response($case[0], [], 'err'))->chat($this->request());
                self::fail('Expected exception for status '.$case[0]);
            } catch (ProviderException $e) {
                self::assertInstanceOf(
                    $case[1],
                    $e,
                    sprintf('status %d should map to %s', $case[0], $case[1])
                );
                self::assertSame($case[0], $e->statusCode);
                self::assertStringContainsString((string) $case[0], $e->getMessage());
            }
        }
    }

    public function testRateLimitCarriesRetryAfterAndRequestId(): void
    {
        $response = new Response(429, [
            'Retry-After' => '2',
            'X-Request-Id' => 'req-abc',
        ], '{"error":{"message":"slow down"}}');

        try {
            $this->providerWith($response)->chat($this->request());
            self::fail('Expected RateLimitException.');
        } catch (RateLimitException $e) {
            self::assertSame(429, $e->statusCode);
            self::assertSame(2000, $e->retryAfterMs);
            self::assertSame('req-abc', $e->requestId);
            self::assertStringContainsString('slow down', $e->responseBody);
        }
    }

    public function testRequestIdIsExtractedFromJsonBody(): void
    {
        $response = new Response(400, [], '{"id":"body-id-123","error":{"message":"bad"}}');

        try {
            $this->providerWith($response)->chat($this->request());
            self::fail('Expected InvalidRequestException.');
        } catch (InvalidRequestException $e) {
            self::assertSame('body-id-123', $e->requestId);
        }
    }

    public function testAllSubtypesRemainCatchableAsProviderException(): void
    {
        // Backward compatibility: existing `catch (ProviderException)` still works.
        try {
            $this->providerWith(new Response(401, [], 'no key'))->chat($this->request());
            self::fail('Expected exception.');
        } catch (ProviderException $e) {
            self::assertInstanceOf(AuthenticationException::class, $e);
        }
    }

    public function testParseRetryAfterAcceptsDeltaSeconds(): void
    {
        self::assertSame(1500, ProviderErrorMapper::parseRetryAfter('1.5'));
        self::assertSame(0, ProviderErrorMapper::parseRetryAfter('0'));
        self::assertSame(0, ProviderErrorMapper::parseRetryAfter('-3'));
        self::assertNull(ProviderErrorMapper::parseRetryAfter(''));
        self::assertNull(ProviderErrorMapper::parseRetryAfter('not-a-date'));
    }

    public function testParseRetryAfterAcceptsHttpDate(): void
    {
        $future = gmdate('D, d M Y H:i:s \G\M\T', time() + 10);
        $parsed = ProviderErrorMapper::parseRetryAfter($future);

        self::assertNotNull($parsed);
        // Allow a couple seconds of clock skew while asserting roughly 10s.
        self::assertGreaterThanOrEqual(7000, $parsed);
        self::assertLessThanOrEqual(11000, $parsed);
    }

    public function testRelayUsesRetryAfterForRetryDelay(): void
    {
        $mock = new MockHandler([
            new Response(429, ['Retry-After' => '0.05'], 'limited'),
            new Response(200, [], json_encode([
                'model' => 'deepseek-chat',
                'choices' => [['message' => ['content' => 'ok']]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $delays = [];
        // Configured delay is 0 — the 50ms must come from Retry-After.
        $relay = new Relay(1, 0);
        $relay->onRetry(function (string $provider, int $attempt, \Throwable $e, int $delayMs) use (&$delays): void {
            $delays[] = $delayMs;
            self::assertInstanceOf(RateLimitException::class, $e);
        });
        $relay->addProvider($this->providerWith(null, $mock));

        $response = $relay->chat(['deepseek'], $this->request());

        self::assertSame('ok', $response->content);
        self::assertSame([50], $delays, 'Retry-After (0.05s) overrides the configured 0ms delay');
    }

    public function testRelayFallsBackAfterRateLimit(): void
    {
        $primary = new MockHandler([
            new Response(429, [], 'limited'),
            new Response(429, [], 'limited'),
        ]);
        $backup = new MockHandler([
            new Response(200, [], json_encode([
                'model' => 'gpt-4o-mini',
                'choices' => [['message' => ['content' => 'fallback ok']]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $relay = new Relay(1, 0);
        $relay->addProvider($this->providerWith(null, $primary, 'primary'));
        $relay->addProvider($this->providerWith(null, $backup, 'backup'));

        $response = $relay->chat(['primary', 'backup'], $this->request());

        self::assertSame('fallback ok', $response->content);
        self::assertSame('backup', $response->provider);
    }

    private function request(): ChatRequest
    {
        return new ChatRequest('deepseek-chat', [Message::user('hi')]);
    }

    /**
     * @param Response|null $response optional queued response; defaults to a 200 OK
     */
    private function providerWith(
        ?Response $response = null,
        ?MockHandler $mock = null,
        string $name = 'deepseek'
    ): OpenAICompatibleProvider {
        if ($mock === null) {
            $mock = new MockHandler([
                $response ?? new Response(200, [], json_encode([
                    'model' => 'deepseek-chat',
                    'choices' => [['message' => ['content' => 'ok']]],
                ], JSON_THROW_ON_ERROR)),
            ]);
        }

        return new OpenAICompatibleProvider(
            $name,
            'test-key',
            'https://api.example.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );
    }
}
