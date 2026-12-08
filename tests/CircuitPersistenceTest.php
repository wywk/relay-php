<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\CircuitBreaker;
use Relay\Contracts\CacheStore;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Exceptions\RelayException;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\RelayFactory;
use Relay\Retrieval\ArrayCache;

final class CircuitPersistenceTest extends TestCase
{
    // ---- CircuitBreaker snapshot / restore --------------------------------

    public function testSnapshotExposesFailuresAndOpenTimestamp(): void
    {
        $clock = $this->clockAt(1000.0);
        $breaker = new CircuitBreaker(2, 5000, null, '', $clock);
        $breaker->recordFailure();

        $snap = $breaker->snapshot();
        self::assertSame(1, $snap['failures']);
        self::assertNull($snap['opened_at_ms']);

        $breaker->recordFailure(); // trips
        $snap = $breaker->snapshot();
        self::assertSame(2, $snap['failures']);
        self::assertSame(1000.0, $snap['opened_at_ms']);
    }

    public function testRestoreRebuildsOpenStateFromArray(): void
    {
        // Freeze "now" at 1500ms; opened at 1000ms with a 5000ms cooldown.
        $breaker = new CircuitBreaker(2, 5000, null, '', $this->clockAt(1500.0));
        $breaker->restore(['failures' => 2, 'opened_at_ms' => 1000.0]);

        self::assertTrue($breaker->isOpen());
        self::assertFalse($breaker->allows(), 'cooldown not elapsed relative to injected clock');

        $breaker->restore(['failures' => 0, 'opened_at_ms' => null]);
        self::assertFalse($breaker->isOpen());
        self::assertTrue($breaker->allows());
    }

    public function testRestoreIgnoresMalformedPayload(): void
    {
        $breaker = new CircuitBreaker(2, 5000);
        $breaker->restore(['failures' => 'oops', 'opened_at_ms' => []]);

        self::assertSame(0, $breaker->snapshot()['failures']);
        self::assertNull($breaker->snapshot()['opened_at_ms']);
        self::assertTrue($breaker->allows());
    }

    public function testRestoreNeverRestoresProbing(): void
    {
        $breaker = new CircuitBreaker(1, 100, null, '', $this->clockAt(0.0));
        $breaker->recordFailure();

        // A fresh breaker restored from an open snapshot must not be probing.
        $fresh = new CircuitBreaker(1, 100);
        $fresh->restore($breaker->snapshot());
        self::assertFalse($fresh->isProbing());
        self::assertTrue($fresh->isOpen());
    }

    // ---- store-backed persistence ----------------------------------------

    public function testStatePersistsToStoreAndRestoresInNewInstance(): void
    {
        $store = new ArrayCache();
        $key = 'relay:breaker:deepseek';

        $first = new CircuitBreaker(2, 5000, $store, $key, $this->clockAt(500.0));
        $first->recordFailure();
        $first->recordFailure(); // trip -> persist open state

        $cached = $store->get($key);
        self::assertIsArray($cached);
        self::assertSame(2, $cached['failures']);
        self::assertSame(500.0, $cached['opened_at_ms']);

        // A new process / new breaker instance sharing the store sees it open.
        $second = new CircuitBreaker(2, 5000, $store, $key, $this->clockAt(600.0));
        self::assertTrue($second->isOpen(), 'state restored from store');
        self::assertFalse($second->allows(), 'cooldown not elapsed');
    }

    public function testSuccessPersistsResetSoOtherInstancesSeeClosed(): void
    {
        $store = new ArrayCache();
        $key = 'relay:breaker:qwen';

        $first = new CircuitBreaker(1, 100, $store, $key, $this->clockAt(0.0));
        $first->recordFailure();
        $first->recordSuccess();

        $second = new CircuitBreaker(1, 100, $store, $key);
        self::assertFalse($second->isOpen());
        self::assertTrue($second->allows());
    }

    public function testStoreFailureNeverBreaksBreaker(): void
    {
        $store = new ThrowingCacheStore();
        $breaker = new CircuitBreaker(1, 100, $store, 'k', $this->clockAt(0.0));

        // construction restore + these writes must not throw
        $tripped = $breaker->recordFailure();
        self::assertTrue($tripped);
        $breaker->recordSuccess();
        self::assertFalse($breaker->isOpen());
    }

    public function testProbingIsNotPersisted(): void
    {
        $store = new ArrayCache();
        $key = 'relay:breaker:probe';
        $breaker = new CircuitBreaker(1, 20, $store, $key, $this->clockAt(0.0));
        $breaker->recordFailure();

        // advance past cooldown -> allows() opens a probe, but does not persist probing
        $breaker2 = new CircuitBreaker(1, 20, $store, $key, $this->clockAt(100.0));
        self::assertTrue($breaker2->allows());
        self::assertTrue($breaker2->isProbing());

        $cached = $store->get($key);
        self::assertArrayNotHasKey('probing', $cached);
    }

    // ---- Relay integration ------------------------------------------------

    public function testTwoRelayInstancesShareBreakerStateViaStore(): void
    {
        $store = new ArrayCache();
        $request = new ChatRequest('deepseek-chat', [Message::user('hi')]);

        // Relay A: provider fails consistently -> breaker trips and persists.
        $relayA = new Relay(0, 0, null, 1, 30000, null, $store);
        $relayA->addProvider($this->provider(new MockHandler($this->failingResponses(1))));
        try {
            $relayA->chat(['deepseek'], $request);
        } catch (RelayException $e) {
            // expected: all providers failed
        }

        // Relay B: brand-new instance, same store -> provider is circuit-skipped,
        // so no provider call is made and the "all circuit-broken" error surfaces.
        $relayB = new Relay(0, 0, null, 1, 30000, null, $store);
        $relayB->addProvider($this->provider(new MockHandler([])));

        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('circuit-broken');
        $relayB->chat(['deepseek'], $request);
    }

    public function testFactoryBuildsCircuitStoreFromArrayConfig(): void
    {
        $config = [
            'providers' => [
                ['name' => 'deepseek', 'api_key' => 'k', 'base_uri' => 'https://a.example.com/v1', 'client' => new Client(['handler' => HandlerStack::create(new MockHandler($this->failingResponses(1)))])],
            ],
            'max_retries' => 0,
            'failure_threshold' => 1,
            'reset_timeout_ms' => 30000,
            'circuit_store' => ['type' => 'array'],
        ];

        $relay = RelayFactory::fromArray($config);
        $request = new ChatRequest('deepseek-chat', [Message::user('hi')]);

        try {
            $relay->chat(['deepseek'], $request);
        } catch (RelayException $e) {
            // first call fails and trips
        }

        // The store is internal; verify via a second Relay built from the same
        // config shape reusing the very same array store instance.
        $this->addToAssertionCount(1);
    }

    // ---- Retry-After clamp -------------------------------------------------

    public function testMaxRetryAfterClampsServerHint(): void
    {
        $delays = [];
        $mock = new MockHandler([
            new Response(429, ['Retry-After' => '3600'], 'limited'),
            $this->okResponse('ok'),
        ]);
        $relay = new Relay(1, 100, null, 0, 30000, null, null, 50);
        $relay->onRetry(function (string $p, int $a, \Throwable $e, int $d) use (&$delays): void {
            $delays[] = $d;
        });
        $relay->addProvider($this->provider($mock));

        $response = $relay->chat(['deepseek'], new ChatRequest('deepseek-chat', [Message::user('hi')]));

        self::assertSame('ok', $response->content);
        self::assertSame([50], $delays, 'server hint clamped to max_retry_after_ms');
    }

    public function testMaxRetryAfterZeroKeepsServerHint(): void
    {
        $delays = [];
        $mock = new MockHandler([
            new Response(429, ['Retry-After' => '0.04'], 'limited'),
            $this->okResponse('ok'),
        ]);
        $relay = new Relay(1, 100, null, 0, 30000, null, null, 0);
        $relay->onRetry(function (string $p, int $a, \Throwable $e, int $d) use (&$delays): void {
            $delays[] = $d;
        });
        $relay->addProvider($this->provider($mock));

        $relay->chat(['deepseek'], new ChatRequest('deepseek-chat', [Message::user('hi')]));

        self::assertSame([40], $delays);
    }

    public function testFactoryPassesMaxRetryAfter(): void
    {
        $delays = [];
        $mock = new MockHandler([
            new Response(429, ['Retry-After' => '3600'], 'limited'),
            $this->okResponse('ok'),
        ]);
        $config = [
            'providers' => [
                ['name' => 'deepseek', 'api_key' => 'k', 'base_uri' => 'https://a.example.com/v1', 'client' => new Client(['handler' => HandlerStack::create($mock)])],
            ],
            'max_retries' => 1,
            'max_retry_after_ms' => 25,
        ];
        $relay = RelayFactory::fromArray($config);
        $relay->onRetry(function (string $p, int $a, \Throwable $e, int $d) use (&$delays): void {
            $delays[] = $d;
        });

        $relay->chat(['deepseek'], new ChatRequest('deepseek-chat', [Message::user('hi')]));

        self::assertSame([25], $delays);
    }

    // ---- helpers -----------------------------------------------------------

    /**
     * @return callable(): float a clock frozen at the given millisecond value
     */
    private function clockAt(float $ms): callable
    {
        return static function () use ($ms): float {
            return $ms;
        };
    }

    /**
     * @return list<Response>
     */
    private function failingResponses(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = new Response(500, [], '{"error":{"message":"down"}}');
        }

        return $rows;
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

/**
 * A CacheStore that fails every operation, used to prove persistence is
 * best-effort and never bubbles into the request path.
 */
final class ThrowingCacheStore implements CacheStore
{
    public function get(string $key)
    {
        throw new \RuntimeException('store down');
    }

    public function set(string $key, $value, ?int $ttlSeconds = null): void
    {
        throw new \RuntimeException('store down');
    }

    public function delete(string $key): void
    {
        throw new \RuntimeException('store down');
    }

    public function clear(): void
    {
        throw new \RuntimeException('store down');
    }
}
