<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\Contracts\RetryStrategy;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Exceptions\RateLimitException;
use Relay\Exceptions\RelayException;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\RelayFactory;
use Relay\Retry\ExponentialRetryStrategy;
use Relay\Retry\LinearRetryStrategy;

final class RetryStrategyTest extends TestCase
{
    public function testLinearStrategyReturnsFixedDelay(): void
    {
        $strategy = new LinearRetryStrategy(250);

        self::assertSame(250, $strategy->delayMs(0));
        self::assertSame(250, $strategy->delayMs(1));
        self::assertSame(250, $strategy->delayMs(5));
    }

    public function testLinearStrategyClampsNegativeToZero(): void
    {
        self::assertSame(0, (new LinearRetryStrategy(-100))->delayMs(0));
    }

    public function testExponentialStrategyDoublesWithZeroJitter(): void
    {
        // jitter 0 => deterministic: base * multiplier^attempt
        $strategy = new ExponentialRetryStrategy(100, 2.0, 10000, 0.0);

        self::assertSame(100, $strategy->delayMs(0));
        self::assertSame(200, $strategy->delayMs(1));
        self::assertSame(400, $strategy->delayMs(2));
        self::assertSame(800, $strategy->delayMs(3));
    }

    public function testExponentialStrategyRespectsMaxDelay(): void
    {
        $strategy = new ExponentialRetryStrategy(100, 2.0, 500, 0.0);

        self::assertSame(100, $strategy->delayMs(0));
        self::assertSame(200, $strategy->delayMs(1));
        self::assertSame(400, $strategy->delayMs(2));
        self::assertSame(500, $strategy->delayMs(3), 'capped at maxDelayMs');
        self::assertSame(500, $strategy->delayMs(10));
    }

    public function testExponentialStrategyJitterStaysWithinRange(): void
    {
        // Inject a random function that always returns the upper bound.
        $strategy = new ExponentialRetryStrategy(100, 2.0, 10000, 0.5, static function (int $min, int $max): int {
            return $max;
        });

        // attempt 0: 100 +/- 50 => [50, 150], upper = 150
        self::assertSame(150, $strategy->delayMs(0));

        // Inject lower bound.
        $lower = new ExponentialRetryStrategy(100, 2.0, 10000, 0.5, static function (int $min, int $max): int {
            return $min;
        });
        self::assertSame(50, $lower->delayMs(0));
    }

    public function testExponentialStrategyClampsJitterToValidRange(): void
    {
        // jitterRatio > 1 is clamped to 1, so delay(0)=100 stays in [0, 200].
        $strategy = new ExponentialRetryStrategy(100, 2.0, 10000, 5.0, static function (int $min, int $max): int {
            return $min;
        });
        self::assertSame(0, $strategy->delayMs(0));
    }

    public function testRelayUsesInjectedStrategy(): void
    {
        // Fail twice then succeed; capture the delays via onRetry.
        $mock = new MockHandler([
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
            $this->okResponse('ok'),
        ]);

        $delays = [];
        $strategy = new ExponentialRetryStrategy(10, 2.0, 1000, 0.0);
        $relay = new Relay(2, 999, null, 0, 30000, $strategy);
        $relay->onRetry(function (string $provider, int $attempt, \Throwable $e, int $delayMs) use (&$delays): void {
            $delays[] = $delayMs;
        });
        // retry_delay_ms=999 is ignored because a strategy is injected.
        $relay->addProvider($this->provider($mock));

        $response = $relay->chat(['deepseek'], $this->request());

        self::assertSame('ok', $response->content);
        self::assertSame([10, 20], $delays, 'exponential strategy drives retry delays');
    }

    public function testRetryAfterOverridesStrategy(): void
    {
        $mock = new MockHandler([
            new Response(429, ['Retry-After' => '0.03'], 'limited'),
            $this->okResponse('ok'),
        ]);

        $delays = [];
        $strategy = new ExponentialRetryStrategy(1000, 2.0, 10000, 0.0);
        $relay = new Relay(1, 0, null, 0, 30000, $strategy);
        $relay->onRetry(function (string $provider, int $attempt, \Throwable $e, int $delayMs) use (&$delays): void {
            self::assertInstanceOf(RateLimitException::class, $e);
            $delays[] = $delayMs;
        });
        $relay->addProvider($this->provider($mock));

        $relay->chat(['deepseek'], $this->request());

        self::assertSame([30], $delays, 'server Retry-After wins over the strategy');
    }

    public function testFactoryBuildsLinearStrategyByDefault(): void
    {
        $delays = $this->delaysFromFactory([
            'retry_delay_ms' => 7,
        ]);

        self::assertSame([7, 7], $delays, 'default factory config keeps fixed delay');
    }

    public function testFactoryBuildsExponentialFromString(): void
    {
        $delays = $this->delaysFromFactory([
            'retry_delay_ms' => 100,
            'retry_strategy' => 'exponential',
        ]);

        // String form uses default jitter 0.2: attempt0 ∈ [80,120], attempt1 ∈ [160,240].
        self::assertCount(2, $delays);
        self::assertGreaterThanOrEqual(80, $delays[0]);
        self::assertLessThanOrEqual(120, $delays[0]);
        self::assertGreaterThanOrEqual(160, $delays[1]);
        self::assertLessThanOrEqual(240, $delays[1]);
        self::assertGreaterThan($delays[0], $delays[1], 'backoff grows across attempts even with jitter');
    }

    public function testFactoryBuildsExponentialFromArray(): void
    {
        $delays = $this->delaysFromFactory([
            'retry_strategy' => [
                'type' => 'exponential',
                'base_delay_ms' => 5,
                'multiplier' => 3.0,
                'jitter_ratio' => 0.0,
            ],
        ]);

        self::assertSame([5, 15], $delays);
    }

    public function testFactoryAcceptsStrategyInstance(): void
    {
        $delays = $this->delaysFromFactory([
            'retry_strategy' => new LinearRetryStrategy(42),
        ]);

        self::assertSame([42, 42], $delays);
    }

    public function testFactoryRejectsUnknownStrategy(): void
    {
        $config = [
            'providers' => [
                ['name' => 'deepseek', 'api_key' => 'k', 'base_uri' => 'https://a.example.com/v1'],
            ],
            'retry_strategy' => 'random',
        ];

        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('unknown retry_strategy');

        RelayFactory::fromArray($config);
    }

    /**
     * Build a relay from config with two failing responses then a success,
     * returning the delays observed on onRetry.
     *
     * @param array<string, mixed> $extraConfig
     * @return list<int>
     */
    private function delaysFromFactory(array $extraConfig): array
    {
        $mock = new MockHandler([
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
            $this->okResponse('ok'),
        ]);

        $config = array_merge([
            'providers' => [
                ['name' => 'deepseek', 'api_key' => 'k', 'base_uri' => 'https://a.example.com/v1', 'client' => new Client(['handler' => HandlerStack::create($mock)])],
            ],
            'max_retries' => 2,
        ], $extraConfig);

        $delays = [];
        $relay = RelayFactory::fromArray($config);
        $relay->onRetry(function (string $provider, int $attempt, \Throwable $e, int $delayMs) use (&$delays): void {
            $delays[] = $delayMs;
        });

        $relay->chat(['deepseek'], $this->request());

        return $delays;
    }

    private function request(): ChatRequest
    {
        return new ChatRequest('deepseek-chat', [Message::user('hi')]);
    }

    private function okResponse(string $content): Response
    {
        return new Response(200, [], json_encode([
            'model' => 'deepseek-chat',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $content]]],
        ], JSON_THROW_ON_ERROR));
    }

    private function provider(MockHandler $mock): OpenAICompatibleProvider
    {
        return new OpenAICompatibleProvider(
            'deepseek',
            'k',
            'https://a.example.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );
    }
}
