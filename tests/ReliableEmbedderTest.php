<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Async\PromiseInterface;
use Relay\Contracts\EmbeddingProvider;
use Relay\DTO\EmbeddingResponse;
use Relay\DTO\Usage;
use Relay\Exceptions\AuthenticationException;
use Relay\Exceptions\InvalidRequestException;
use Relay\Exceptions\RateLimitException;
use Relay\Exceptions\RelayException;
use Relay\Exceptions\ServerException;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\StreamingResponse;
use Relay\Http\Transport;
use Relay\Providers\ReliableEmbedder;
use Relay\RelayFactory;
use Relay\Retrieval\ArrayCache;

final class ReliableEmbedderTest extends TestCase
{
    public function testRetriesSameProviderThenSucceeds(): void
    {
        $ok = self::embedding('primary');
        $primary = new ScriptedEmbedder('primary', [
            new ServerException('boom', 500),
            $ok,
        ]);
        $retries = [];
        $sleeps = [];
        $embedder = new ReliableEmbedder([$primary], [
            'max_retries' => 2,
            'retry_delay_ms' => 25,
            'sleep' => static function (int $ms) use (&$sleeps): void {
                $sleeps[] = $ms;
            },
            'on_retry' => static function (string $provider, int $attempt, \Throwable $e, int $delayMs) use (&$retries): void {
                $retries[] = [$provider, $attempt, get_class($e), $delayMs];
            },
        ]);

        $result = $embedder->embed(['hello']);

        self::assertCount(2, $primary->calls);
        self::assertSame([0.1, 0.2], $result->first());
        self::assertSame('primary', $result->provider);
        self::assertSame([25], $sleeps);
        self::assertSame([['primary', 1, ServerException::class, 25]], $retries);
    }

    public function testFallsBackToNextProvider(): void
    {
        $primary = new ScriptedEmbedder('primary', [
            new ServerException('down', 500),
            new ServerException('down', 500),
        ]);
        $backup = new ScriptedEmbedder('backup', [self::embedding('backup')]);
        $fallbacks = [];
        $embedder = new ReliableEmbedder([$primary, $backup], [
            'max_retries' => 1,
            'retry_delay_ms' => 0,
            'on_fallback' => static function (string $from, ?string $to, \Throwable $e) use (&$fallbacks): void {
                $fallbacks[] = [$from, $to, get_class($e)];
            },
        ]);

        $result = $embedder->embed(['hello']);

        self::assertCount(2, $primary->calls);
        self::assertCount(1, $backup->calls);
        self::assertSame('backup', $result->provider);
        self::assertSame([['primary', 'backup', ServerException::class]], $fallbacks);
        self::assertSame('reliable:primary,backup', $embedder->name());
    }

    public function testRateLimitRetryAfterIsHonouredAndClamped(): void
    {
        $primary = new ScriptedEmbedder('primary', [
            new RateLimitException('slow down', 429, null, null, '', 500),
            self::embedding('primary'),
        ]);
        $sleeps = [];
        $embedder = new ReliableEmbedder([$primary], [
            'max_retries' => 1,
            'retry_delay_ms' => 1,
            'max_retry_after_ms' => 120,
            'sleep' => static function (int $ms) use (&$sleeps): void {
                $sleeps[] = $ms;
            },
        ]);

        $embedder->embed(['hello']);
        self::assertSame([120], $sleeps, 'server Retry-After wins over the strategy, clamped by max_retry_after_ms');

        $primary2 = new ScriptedEmbedder('primary', [
            new RateLimitException('slow down', 429, null, null, '', 30),
            self::embedding('primary'),
        ]);
        $sleeps2 = [];
        $embedder2 = new ReliableEmbedder([$primary2], [
            'max_retries' => 1,
            'max_retry_after_ms' => 120,
            'sleep' => static function (int $ms) use (&$sleeps2): void {
                $sleeps2[] = $ms;
            },
        ]);
        $embedder2->embed(['hello']);
        self::assertSame([30], $sleeps2);
    }

    public function testExponentialAndCallableRetryStrategies(): void
    {
        $sleeps = [];
        $primary = new ScriptedEmbedder('primary', [
            new ServerException('a', 500),
            new ServerException('b', 500),
            self::embedding('primary'),
        ]);
        $embedder = new ReliableEmbedder([$primary], [
            'max_retries' => 3,
            'retry_strategy' => [
                'type' => 'exponential',
                'base_delay_ms' => 10,
                'multiplier' => 2,
                'max_delay_ms' => 1000,
                'jitter_ratio' => 0,
            ],
            'sleep' => static function (int $ms) use (&$sleeps): void {
                $sleeps[] = $ms;
            },
        ]);
        $embedder->embed(['hello']);
        self::assertSame([10, 20], $sleeps);

        $sleepsCallable = [];
        $primary2 = new ScriptedEmbedder('primary', [
            new ServerException('a', 500),
            self::embedding('primary'),
        ]);
        $embedder2 = new ReliableEmbedder([$primary2], [
            'max_retries' => 1,
            'retry_strategy' => static function (int $attempt, ?\Throwable $e): int {
                return 7 + $attempt;
            },
            'sleep' => static function (int $ms) use (&$sleepsCallable): void {
                $sleepsCallable[] = $ms;
            },
        ]);
        $embedder2->embed(['hello']);
        self::assertSame([7], $sleepsCallable);
    }

    public function testNonRetryableErrorsSkipSameProviderRetries(): void
    {
        foreach ([
            new AuthenticationException('bad key', 401),
            new InvalidRequestException('bad input', 400),
        ] as $error) {
            $primary = new ScriptedEmbedder('primary', [$error, self::embedding('primary')]);
            $backup = new ScriptedEmbedder('backup', [self::embedding('backup')]);
            $fallbacks = [];
            $embedder = new ReliableEmbedder([$primary, $backup], [
                'max_retries' => 3,
                'retry_delay_ms' => 0,
                'on_fallback' => static function (string $from, ?string $to, \Throwable $e) use (&$fallbacks): void {
                    $fallbacks[] = $from.'->'.$to;
                },
            ]);

            $result = $embedder->embed(['hello']);
            self::assertCount(1, $primary->calls, get_class($error).' must not be retried on the same provider');
            self::assertCount(1, $backup->calls);
            self::assertSame('backup', $result->provider);
            self::assertSame(['primary->backup'], $fallbacks);
        }
    }

    public function testCircuitBreakerOpensSkipsAndRecoversAfterProbe(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $primary = new ScriptedEmbedder('primary', [
            new ServerException('1', 500),
            new ServerException('2', 500),
            self::embedding('primary'),
            self::embedding('primary'),
        ]);
        $backup = new ScriptedEmbedder('backup', [
            self::embedding('backup'),
            self::embedding('backup'),
            self::embedding('backup'),
        ]);
        $embedder = new ReliableEmbedder([$primary, $backup], [
            'max_retries' => 0,
            'failure_threshold' => 2,
            'reset_timeout_ms' => 1000,
            'clock' => $clock,
        ]);

        // 1st failure -> breaker still closed, falls back.
        self::assertSame('backup', $embedder->embed(['a'])->provider);
        self::assertCount(1, $primary->calls);

        // 2nd failure -> breaker opens.
        self::assertSame('backup', $embedder->embed(['a'])->provider);
        self::assertCount(2, $primary->calls);

        // Open: primary is skipped without a call.
        self::assertSame('backup', $embedder->embed(['a'])->provider);
        self::assertCount(2, $primary->calls, 'open breaker must skip the provider');

        // Cooldown elapses -> one probe passes, succeeds and closes the breaker.
        $now = 2500.0;
        self::assertSame('primary', $embedder->embed(['a'])->provider);
        self::assertCount(3, $primary->calls);

        // Closed again: primary is used directly.
        self::assertSame('primary', $embedder->embed(['a'])->provider);
        self::assertCount(4, $primary->calls);
    }

    public function testAllProvidersCircuitBrokenThrowsRelayException(): void
    {
        $now = 1000.0;
        $primary = new ScriptedEmbedder('primary', [
            new ServerException('down', 500),
            self::embedding('primary'),
        ]);
        $embedder = new ReliableEmbedder([$primary], [
            'max_retries' => 0,
            'failure_threshold' => 1,
            'reset_timeout_ms' => 30000,
            'clock' => static function () use (&$now): float {
                return $now;
            },
        ]);

        try {
            $embedder->embed(['a']);
            self::fail('expected the first call to throw the provider error');
        } catch (ServerException $e) {
            self::assertSame('down', $e->getMessage());
        }

        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('circuit-broken');
        $embedder->embed(['a']);
    }

    public function testCircuitStatePersistsAcrossInstances(): void
    {
        $store = new ArrayCache();
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };

        $primary1 = new ScriptedEmbedder('primary', [new ServerException('down', 500)]);
        $backup1 = new ScriptedEmbedder('backup', [self::embedding('backup')]);
        $first = new ReliableEmbedder([$primary1, $backup1], [
            'max_retries' => 0,
            'failure_threshold' => 1,
            'reset_timeout_ms' => 30000,
            'circuit_store' => $store,
            'clock' => $clock,
        ]);
        self::assertSame('backup', $first->embed(['a'])->provider);

        $primary2 = new ScriptedEmbedder('primary', [self::embedding('primary')]);
        $backup2 = new ScriptedEmbedder('backup', [self::embedding('backup')]);
        $second = new ReliableEmbedder([$primary2, $backup2], [
            'max_retries' => 0,
            'failure_threshold' => 1,
            'reset_timeout_ms' => 30000,
            'circuit_store' => $store,
            'clock' => $clock,
        ]);
        self::assertSame('backup', $second->embed(['a'])->provider);
        self::assertCount(0, $primary2->calls, 'breaker state from the shared store must skip primary');
    }

    public function testAllProvidersFailThrowsLastOriginalException(): void
    {
        $primary = new ScriptedEmbedder('primary', [new AuthenticationException('bad key', 401)]);
        $backup = new ScriptedEmbedder('backup', [new ServerException('last failure', 503)]);
        $embedder = new ReliableEmbedder([$primary, $backup], [
            'max_retries' => 0,
            'retry_delay_ms' => 0,
        ]);

        try {
            $embedder->embed(['a']);
            self::fail('expected an exception');
        } catch (ServerException $e) {
            self::assertSame('last failure', $e->getMessage());
        }
    }

    public function testValidationAndEmptyInput(): void
    {
        try {
            new ReliableEmbedder([]);
            self::fail('expected empty providers to throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('at least one', $e->getMessage());
        }

        try {
            new ReliableEmbedder([new ScriptedEmbedder('a', []), new ScriptedEmbedder('a', [])]);
            self::fail('expected duplicate names to throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('unique', $e->getMessage());
        }

        try {
            new ReliableEmbedder([new ScriptedEmbedder('a', [])], ['circuit_store' => 'redis']);
            self::fail('expected invalid circuit_store to throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('circuit_store', $e->getMessage());
        }

        try {
            new ReliableEmbedder([new ScriptedEmbedder('a', [])], ['retry_strategy' => 'nope']);
            self::fail('expected invalid retry_strategy to throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('retry_strategy', $e->getMessage());
        }

        $provider = new ScriptedEmbedder('a', [self::embedding('a')]);
        $embedder = new ReliableEmbedder([$provider]);
        $empty = $embedder->embed([]);
        self::assertSame([], $empty->vectors);
        self::assertSame('reliable:a', $empty->provider);
        self::assertCount(0, $provider->calls);

        $this->expectException(RelayException::class);
        $embedder->embed([123]);
    }

    public function testHookExceptionsAreSwallowed(): void
    {
        $primary = new ScriptedEmbedder('primary', [
            new ServerException('a', 500),
            self::embedding('primary'),
        ]);
        $embedder = new ReliableEmbedder([$primary], [
            'max_retries' => 1,
            'retry_delay_ms' => 0,
            'on_retry' => static function (): void {
                throw new \RuntimeException('hook boom');
            },
            'on_fallback' => static function (): void {
                throw new \RuntimeException('hook boom');
            },
        ]);

        self::assertSame('primary', $embedder->embed(['a'])->provider);
    }

    public function testFactoryBuildsReliableEmbedderFromConfig(): void
    {
        $t1 = new ExtEmbedTransport([
            new HttpResponse(500, [], '{"error":"down"}'),
        ]);
        $t2 = new ExtEmbedTransport([
            new HttpResponse(200, [], json_encode([
                'data' => [['embedding' => [0.5, 0.6], 'index' => 0]],
                'model' => 'm2',
                'usage' => ['prompt_tokens' => 2, 'total_tokens' => 2],
            ])),
        ]);

        $embedder = RelayFactory::embedder([
            'type' => 'reliable',
            'providers' => [
                [
                    'name' => 'p1',
                    'api_key' => 'k1',
                    'base_uri' => 'https://p1.example/v1',
                    'model' => 'm1',
                    'client' => $t1,
                ],
                [
                    'name' => 'p2',
                    'api_key' => 'k2',
                    'base_uri' => 'https://p2.example/v1',
                    'model' => 'm2',
                    'client' => $t2,
                ],
            ],
            'max_retries' => 0,
            'retry_delay_ms' => 0,
        ]);

        self::assertInstanceOf(ReliableEmbedder::class, $embedder);
        self::assertSame('reliable:p1,p2', $embedder->name());

        $result = $embedder->embed(['你好']);
        self::assertSame([0.5, 0.6], $result->first());
        self::assertSame('p2', $result->provider);
        self::assertSame('m2', $result->model);
        self::assertCount(1, $t1->requests);
        self::assertCount(1, $t2->requests);

        $this->expectException(RelayException::class);
        RelayFactory::embedder(['type' => 'reliable', 'providers' => []]);
    }

    private static function embedding(string $provider): EmbeddingResponse
    {
        return new EmbeddingResponse([[0.1, 0.2]], 'model-x', $provider, new Usage(1, 0, 1));
    }
}

final class ScriptedEmbedder implements EmbeddingProvider
{
    /** @var list<list<string>> */
    public array $calls = [];

    /** @var list<EmbeddingResponse|\Throwable> */
    private array $script;

    private string $providerName;

    /**
     * @param list<EmbeddingResponse|\Throwable> $script
     */
    public function __construct(string $name, array $script)
    {
        $this->providerName = $name;
        $this->script = array_values($script);
    }

    public function name(): string
    {
        return $this->providerName;
    }

    public function embed(array $texts): EmbeddingResponse
    {
        $this->calls[] = array_values($texts);
        if ($this->script === []) {
            throw new \RuntimeException($this->providerName.' script exhausted.');
        }
        $next = array_shift($this->script);
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }
}

final class ExtEmbedTransport implements Transport
{
    /** @var list<HttpRequest> */
    public array $requests = [];

    /** @var list<HttpResponse|\Throwable> */
    private array $queue;

    /**
     * @param list<HttpResponse|\Throwable> $queue
     */
    public function __construct(array $queue = [])
    {
        $this->queue = array_values($queue);
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;
        if ($this->queue === []) {
            throw new \RuntimeException('ExtEmbedTransport queue exhausted.');
        }
        $next = array_shift($this->queue);
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    public function stream(HttpRequest $request): StreamingResponse
    {
        throw new \LogicException('not used');
    }

    public function sendAsync(HttpRequest $request): PromiseInterface
    {
        throw new \LogicException('not used');
    }
}
