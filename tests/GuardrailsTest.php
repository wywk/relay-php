<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Relay\Agent\AgentRunner;
use Relay\Contracts\Guard;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\DTO\Tool;
use Relay\DTO\Usage;
use Relay\Exceptions\BudgetExceededException;
use Relay\Exceptions\GuardException;
use Relay\Exceptions\ThrottledException;
use Relay\Guard\BudgetGuard;
use Relay\Guard\RateLimitGuard;
use Relay\Observability\CallTrace;
use Relay\Observability\CostEstimator;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\RelayFactory;
use Relay\Retrieval\ArrayCache;

final class GuardrailsTest extends TestCase
{
    // ---- RateLimitGuard: token bucket arithmetic ------------------------------

    public function testBurstThenThrottle(): void
    {
        $now = 1_000_000.0;
        $guard = new RateLimitGuard(3, 1.0, null, 'rl:', false, function () use (&$now) {
            return $now;
        });

        $request = new ChatRequest('gpt-4o', [Message::user('hi')]);

        for ($i = 0; $i < 3; $i++) {
            $guard->beforeCall('mock', $request);
        }

        $this->expectException(ThrottledException::class);
        $guard->beforeCall('mock', $request);
    }

    public function testTokensRefillAtConfiguredRate(): void
    {
        $now = 1_000_000.0;
        $guard = new RateLimitGuard(2, 1.0, null, 'rl:', false, function () use (&$now) {
            return $now;
        });
        $request = new ChatRequest('gpt-4o', [Message::user('hi')]);

        $guard->beforeCall('mock', $request);
        $guard->beforeCall('mock', $request);
        self::assertLessThan(1.0, $guard->available('mock'));

        // Half a second at 1 token/sec → 0.5 tokens, still not enough.
        $now += 500.0;
        self::assertEqualsWithDelta(0.5, $guard->available('mock'), 0.001);

        // Another half second completes one token.
        $now += 500.0;
        $guard->beforeCall('mock', $request);
        self::assertLessThan(0.1, $guard->available('mock'));
    }

    public function testBucketNeverExceedsCapacityAfterIdleTime(): void
    {
        $now = 1_000_000.0;
        $guard = new RateLimitGuard(2, 10.0, null, 'rl:', false, function () use (&$now) {
            return $now;
        });

        $now += 60_000.0;   // a minute idle → would be 600 tokens if uncapped
        self::assertSame(2.0, $guard->available('mock'));
    }

    public function testThrottledExceptionCarriesWaitHint(): void
    {
        $now = 1_000_000.0;
        $guard = new RateLimitGuard(1, 1.0, null, 'rl:', false, function () use (&$now) {
            return $now;
        });
        $request = new ChatRequest('gpt-4o', [Message::user('hi')]);

        $guard->beforeCall('mock', $request);

        try {
            $guard->beforeCall('mock', $request);
            self::fail('expected ThrottledException');
        } catch (ThrottledException $e) {
            self::assertSame('mock', $e->provider);
            self::assertTrue($e->allowsFallback());
            // Empty bucket at 1 token/sec → roughly one second of waiting.
            self::assertGreaterThan(900, $e->retryAfterMs);
            self::assertLessThanOrEqual(1000, $e->retryAfterMs);
        }
    }

    public function testBucketsAreIsolatedPerProvider(): void
    {
        $guard = new RateLimitGuard(1, 0.001);
        $request = new ChatRequest('gpt-4o', [Message::user('hi')]);

        $guard->beforeCall('alpha', $request);

        // alpha is now empty, beta still has its own token.
        $guard->beforeCall('beta', $request);

        $this->expectException(ThrottledException::class);
        $guard->beforeCall('alpha', $request);
    }

    public function testPerModelKeysAreSeparated(): void
    {
        $guard = new RateLimitGuard(1, 0.001, null, 'rl:', true);

        $guard->beforeCall('mock', new ChatRequest('model-a', [Message::user('x')]));

        // Different model, same provider → different bucket → allowed.
        $guard->beforeCall('mock', new ChatRequest('model-b', [Message::user('x')]));

        $this->expectException(ThrottledException::class);
        $guard->beforeCall('mock', new ChatRequest('model-a', [Message::user('x')]));
    }

    public function testBucketStateIsSharedThroughCacheStore(): void
    {
        $store = new ArrayCache();
        $request = new ChatRequest('gpt-4o', [Message::user('hi')]);

        $a = new RateLimitGuard(2, 0.001, $store);
        $a->beforeCall('mock', $request);
        $a->beforeCall('mock', $request);

        // A second worker sees the same depleted bucket.
        $b = new RateLimitGuard(2, 0.001, $store);

        $this->expectException(ThrottledException::class);
        $b->beforeCall('mock', $request);
    }

    public function testBrokenStoreDoesNotBreakTheGuard(): void
    {
        $store = new class implements \Relay\Contracts\CacheStore {
            public function get(string $key)
            {
                throw new \RuntimeException('store down');
            }

            public function set(string $key, $value, ?int $ttlSeconds = null): void
            {
                throw new \RuntimeException('store down');
            }

            public function delete(string $key): void {}

            public function clear(): void {}
        };

        $guard = new RateLimitGuard(5, 1.0, $store);
        $guard->beforeCall('mock', new ChatRequest('gpt-4o', [Message::user('hi')]));

        // Fail-open: the call was allowed, and no exception escaped.
        self::assertTrue(true);
    }

    public function testResetOnlyDeletesOwnKeys(): void
    {
        $store = new ArrayCache();
        $store->set('unrelated', 'keep me');

        $guard = new RateLimitGuard(1, 0.001, $store);
        $guard->beforeCall('mock', new ChatRequest('gpt-4o', [Message::user('hi')]));
        $guard->reset();

        self::assertSame('keep me', $store->get('unrelated'));
        self::assertNull($store->get('relay:ratelimit:mock'));
    }

    public function testInvalidConfigurationIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RateLimitGuard(0, 1.0);
    }

    public function testZeroRefillIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RateLimitGuard(1, 0.0);
    }

    // ---- BudgetGuard: accounting ---------------------------------------------

    public function testBudgetAccumulatesEstimatedCost(): void
    {
        $guard = new BudgetGuard(10.0);
        $request = new ChatRequest('gpt-4o', [Message::user('hi')]);

        $guard->beforeCall('mock', $request);
        // 1M input tokens on gpt-4o at $2.50/1M.
        $guard->afterCall('mock', 'gpt-4o', new Usage(1_000_000, 0, 1_000_000));

        self::assertEqualsWithDelta(2.5, $guard->spent(), 0.0001);
        self::assertEqualsWithDelta(7.5, $guard->remaining(), 0.0001);
    }

    public function testBudgetBlocksOnceLimitReached(): void
    {
        $guard = new BudgetGuard(1.0);
        $request = new ChatRequest('gpt-4o', [Message::user('hi')]);

        $guard->beforeCall('mock', $request);
        $guard->afterCall('mock', 'gpt-4o', new Usage(1_000_000, 0, 1_000_000));  // $2.50 spent

        try {
            $guard->beforeCall('mock', $request);
            self::fail('expected BudgetExceededException');
        } catch (BudgetExceededException $e) {
            self::assertSame('total', $e->period);
            self::assertFalse($e->allowsFallback());
            self::assertEqualsWithDelta(2.5, $e->spent, 0.0001);
            self::assertEqualsWithDelta(1.0, $e->limit, 0.0001);
            self::assertEqualsWithDelta(-1.5, $e->remaining(), 0.0001);
        }
    }

    public function testExactLimitIsAlreadyBlocking(): void
    {
        $guard = new BudgetGuard(1.0);
        $guard->addSpend(1.0);

        $this->expectException(BudgetExceededException::class);
        $guard->beforeCall('mock', new ChatRequest('gpt-4o', [Message::user('hi')]));
    }

    public function testNullUsageIsNotCharged(): void
    {
        $guard = new BudgetGuard(1.0);
        $guard->afterCall('mock', 'gpt-4o', null);

        self::assertSame(0.0, $guard->spent());
    }

    public function testUnknownModelLogsWarningAndChargesNothing(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string}> */
            public array $records = [];

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message];
            }
        };

        $guard = new BudgetGuard(1.0, new CostEstimator(), null, 'total', $logger);
        $guard->afterCall('mock', 'totally-unknown-model-xyz', new Usage(1000, 1000, 2000));

        self::assertSame(0.0, $guard->spent());
        self::assertCount(1, $logger->records);
        self::assertSame('relay.guard.budget.unknown_model', $logger->records[0]['message']);
    }

    public function testDailyPeriodRollsOverAtUtcBoundary(): void
    {
        $now = 1_700_000_000;   // 2023-11-14T22:13:20Z
        $guard = new BudgetGuard(1.0, new CostEstimator(), null, 'day', null, 'b:', function () use (&$now) {
            return $now;
        });

        $guard->addSpend(0.9);
        self::assertEqualsWithDelta(0.9, $guard->spent(), 0.0001);

        $now += 86400;   // next UTC day

        self::assertSame(0.0, $guard->spent(), 'counter must reset on a new day');
    }

    public function testMonthlyPeriodRollsOver(): void
    {
        $now = 1_700_000_000;   // November 2023
        $guard = new BudgetGuard(1.0, new CostEstimator(), null, 'month', null, 'b:', function () use (&$now) {
            return $now;
        });

        $guard->addSpend(5.0);
        self::assertGreaterThan(1.0, $guard->spent());

        $now += 31 * 86400;   // into December

        self::assertSame(0.0, $guard->spent());
    }

    public function testInvalidPeriodIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new BudgetGuard(1.0, null, null, 'weekly');
    }

    public function testNonPositiveLimitIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new BudgetGuard(0.0);
    }

    // ---- Relay integration ---------------------------------------------------

    public function testThrottledProviderFallsThroughToNext(): void
    {
        $relay = (new Relay(0, 0))
            ->addProvider($this->provider('primary', [$this->okResponse('from-primary')]))
            ->addProvider($this->provider('backup', [$this->okResponse('from-backup')]));

        $relay->addGuard(new class implements Guard {
            public function beforeCall(string $provider, ChatRequest $request): void
            {
                if ($provider === 'primary') {
                    throw new ThrottledException('primary', 500);
                }
            }

            public function afterCall(string $provider, string $model, ?Usage $usage): void {}
        });

        $response = $relay->chat(['primary', 'backup'], new ChatRequest('gpt-4o', [Message::user('hi')]));

        self::assertSame('from-backup', $response->content);
        self::assertSame('backup', $response->provider);
    }

    public function testBudgetExceededAbortsWithoutTryingFallback(): void
    {
        $touched = [];
        $mock = new MockHandler([
            $this->okResponse('from-primary'),
            $this->okResponse('from-backup'),
        ]);
        // history middleware records every request that actually leaves.
        $stack = HandlerStack::create($mock);
        $stack->push(\GuzzleHttp\Middleware::history($touched));

        $relay = (new Relay(0, 0))
            ->addProvider($this->providerWithStack('primary', $stack))
            ->addProvider($this->providerWithStack('backup', $stack));

        $guard = new BudgetGuard(1.0);
        $guard->addSpend(2.0);
        $relay->addGuard($guard);

        try {
            $relay->chat(['primary', 'backup'], new ChatRequest('gpt-4o', [Message::user('hi')]));
            self::fail('expected BudgetExceededException');
        } catch (BudgetExceededException $e) {
            self::assertStringContainsString('Budget exceeded', $e->getMessage());
        }

        self::assertCount(0, $touched, 'no HTTP request may leave when the budget is exhausted');
    }

    public function testGuardSeesRetryAttempts(): void
    {
        $calls = 0;
        $relay = (new Relay(2, 0))
            ->addProvider($this->provider('mock', [
                new Response(500, [], '{"error":{"message":"boom"}}'),
                new Response(500, [], '{"error":{"message":"boom"}}'),
                $this->okResponse('finally'),
            ]));

        $relay->addGuard(new class($calls) implements Guard {
            private int $calls;

            public function __construct(int &$calls)
            {
                $this->calls = &$calls;
            }

            public function beforeCall(string $provider, ChatRequest $request): void
            {
                $this->calls++;
            }

            public function afterCall(string $provider, string $model, ?Usage $usage): void {}
        });

        $response = $relay->chat(['mock'], new ChatRequest('gpt-4o', [Message::user('hi')]));

        self::assertSame('finally', $response->content);
        self::assertSame(3, $calls, 'a guard runs once per attempt, retries included');
    }

    public function testAfterCallReceivesUsageOnce(): void
    {
        $observed = [];
        $relay = (new Relay(0, 0))->addProvider($this->provider('mock', [$this->okResponse('ok')]));

        $relay->addGuard(new class($observed) implements Guard {
            /** @var array<int, array{provider: string, model: string, usage: mixed}> */
            public array $seen = [];

            public function __construct(array &$observed)
            {
                $this->seen = &$observed;
            }

            public function beforeCall(string $provider, ChatRequest $request): void {}

            public function afterCall(string $provider, string $model, ?Usage $usage): void
            {
                $this->seen[] = ['provider' => $provider, 'model' => $model, 'usage' => $usage];
            }
        });

        $relay->chat(['mock'], new ChatRequest('gpt-4o', [Message::user('hi')]));

        self::assertCount(1, $observed);
        self::assertSame('mock', $observed[0]['provider']);
        self::assertSame('gpt-4o', $observed[0]['model']);
        self::assertInstanceOf(Usage::class, $observed[0]['usage']);
    }

    public function testAfterCallExceptionDoesNotBreakTheResponse(): void
    {
        $relay = (new Relay(0, 0))->addProvider($this->provider('mock', [$this->okResponse('still ok')]));

        $relay->addGuard(new class implements Guard {
            public function beforeCall(string $provider, ChatRequest $request): void {}

            public function afterCall(string $provider, string $model, ?Usage $usage): void
            {
                throw new \RuntimeException('bookkeeping bug');
            }
        });

        $response = $relay->chat(['mock'], new ChatRequest('gpt-4o', [Message::user('hi')]));

        self::assertSame('still ok', $response->content);
    }

    public function testNonFallbackableGuardAbortsImmediately(): void
    {
        $relay = (new Relay(0, 0))
            ->addProvider($this->provider('primary', [$this->okResponse('nope')]))
            ->addProvider($this->provider('backup', [$this->okResponse('nope')]));

        $relay->addGuard(new class implements Guard {
            public function beforeCall(string $provider, ChatRequest $request): void
            {
                throw new class('blocked') extends GuardException {};
            }

            public function afterCall(string $provider, string $model, ?Usage $usage): void {}
        });

        $this->expectException(GuardException::class);
        $relay->chat(['primary', 'backup'], new ChatRequest('gpt-4o', [Message::user('hi')]));
    }

    public function testAllProvidersThrottledSurfacesThrottledException(): void
    {
        $relay = (new Relay(0, 0))
            ->addProvider($this->provider('a', [$this->okResponse('x')]))
            ->addProvider($this->provider('b', [$this->okResponse('x')]));

        $relay->addGuard(new RateLimitGuard(1, 0.001));
        $request = new ChatRequest('gpt-4o', [Message::user('hi')]);

        // Consume the only token of provider "a" so only "b" is left.
        $relay->chat(['a'], $request);

        // Now "a" is throttled; "b" still fresh. Chain succeeds via b.
        $response = $relay->chat(['a', 'b'], $request);
        self::assertSame('b', $response->provider);

        // Both empty now → the throttled exception is surfaced, not a generic one.
        $this->expectException(ThrottledException::class);
        $relay->chat(['a', 'b'], $request);
    }

    public function testGuardBlockIsRecordedInTrace(): void
    {
        $relay = (new Relay(0, 0))->addProvider($this->provider('mock', [$this->okResponse('no')]));
        $relay->addGuard(new RateLimitGuard(1, 0.001));

        $trace = new CallTrace();
        $request = new ChatRequest('gpt-4o', [Message::user('hi')]);
        $relay->chat(['mock'], $request);   // consumes the token

        try {
            $relay->chat(['mock'], $request, $trace);
            self::fail('expected ThrottledException');
        } catch (ThrottledException $e) {
            // expected
        }

        $types = array_column($trace->events, 'type');
        self::assertContains('guard_block', $types);

        $event = null;
        foreach ($trace->events as $candidate) {
            if ($candidate['type'] === 'guard_block') {
                $event = $candidate;
            }
        }
        self::assertNotNull($event);
        self::assertSame('mock', $event['provider']);
        self::assertTrue($event['fallback']);
        self::assertArrayHasKey('retry_after_ms', $event);
    }

    public function testStreamingIsGuardedToo(): void
    {
        $relay = (new Relay(0, 0))->addProvider($this->provider('mock', [
            $this->sseResponse([
                ['choices' => [['delta' => ['content' => 'hi']]]],
                ['choices' => [['delta' => [], 'finish_reason' => 'stop']]],
                ['choices' => [], 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 1, 'total_tokens' => 4]],
            ]),
        ]));

        $observed = [];
        $relay->addGuard(new class($observed) implements Guard {
            public array $seen = [];

            public function __construct(array &$observed)
            {
                $this->seen = &$observed;
            }

            public function beforeCall(string $provider, ChatRequest $request): void {}

            public function afterCall(string $provider, string $model, ?Usage $usage): void
            {
                $this->seen[] = $usage;
            }
        });

        $gen = $relay->streamResponse(['mock'], new ChatRequest('gpt-4o', [Message::user('hi')]));
        iterator_to_array($gen, false);

        self::assertCount(1, $observed);
        self::assertInstanceOf(Usage::class, $observed[0]);
        self::assertSame(4, $observed[0]->totalTokens);
    }

    public function testStreamGuardVetoFallsThrough(): void
    {
        $relay = (new Relay(0, 0))
            ->addProvider($this->provider('primary', [$this->okResponse('x')]))
            ->addProvider($this->provider('backup', [
                $this->sseResponse([
                    ['choices' => [['delta' => ['content' => 'backup-stream']]]],
                    ['choices' => [['delta' => [], 'finish_reason' => 'stop']]],
                ]),
            ]));

        $relay->addGuard(new class implements Guard {
            public function beforeCall(string $provider, ChatRequest $request): void
            {
                if ($provider === 'primary') {
                    throw new ThrottledException('primary', 100);
                }
            }

            public function afterCall(string $provider, string $model, ?Usage $usage): void {}
        });

        $gen = $relay->streamResponse(['primary', 'backup'], new ChatRequest('gpt-4o', [Message::user('hi')]));
        $deltas = iterator_to_array($gen, false);
        $response = $gen->getReturn();

        self::assertSame('backup-stream', $response->content);
        self::assertSame('backup', $response->provider);
        self::assertNotEmpty($deltas);
    }

    public function testAgentLoopIsBudgeted(): void
    {
        // Two turns: tool call, then a final answer.
        $relay = (new Relay(0, 0))->addProvider($this->provider('mock', [
            $this->toolCallResponse('get_weather', ['city' => '北京']),
            $this->okResponse('晴'),
        ]));

        $spent = [];
        $relay->addGuard(new class($spent) implements Guard {
            public array $log = [];

            public function __construct(array &$spent)
            {
                $this->log = &$spent;
            }

            public function beforeCall(string $provider, ChatRequest $request): void {}

            public function afterCall(string $provider, string $model, ?Usage $usage): void
            {
                $this->log[] = $usage;
            }
        });

        $runner = new AgentRunner($relay, ['mock'], 'gpt-4o');
        $runner->register(new Tool('get_weather', 'weather', [
            'type' => 'object',
            'properties' => ['city' => ['type' => 'string']],
            'required' => ['city'],
        ]), static function (array $args): array {
            return ['temp' => 22, 'city' => $args['city'] ?? ''];
        });

        $runner->run('天气如何？');

        self::assertCount(2, $spent, 'every agent turn must be accounted for');
    }

    public function testFactoryBuildsGuardsFromConfig(): void
    {
        $relay = RelayFactory::fromArray([
            'providers' => [
                ['name' => 'mock', 'api_key' => 'sk-test', 'base_uri' => 'https://api.example.com/v1', 'model' => 'gpt-4o'],
            ],
            'default' => ['mock'],
            'guards' => [
                ['type' => 'rate_limit', 'capacity' => 1, 'refill_per_second' => 0.001],
            ],
        ]);

        $guard = $this->readGuards($relay);
        self::assertCount(1, $guard);
        self::assertInstanceOf(RateLimitGuard::class, $guard[0]);
    }

    public function testFactoryBuildsBudgetGuard(): void
    {
        $relay = RelayFactory::fromArray([
            'providers' => [
                ['name' => 'mock', 'api_key' => 'sk-test', 'base_uri' => 'https://api.example.com/v1', 'model' => 'gpt-4o'],
            ],
            'default' => ['mock'],
            'guards' => [
                ['type' => 'budget', 'limit' => 2.5, 'period' => 'day'],
            ],
        ]);

        $guards = $this->readGuards($relay);
        self::assertInstanceOf(BudgetGuard::class, $guards[0]);
        self::assertSame(2.5, $guards[0]->limit());
    }

    public function testFactoryAcceptsGuardInstance(): void
    {
        $instance = new RateLimitGuard(5, 1.0);
        $relay = RelayFactory::fromArray([
            'providers' => [
                ['name' => 'mock', 'api_key' => 'sk-test', 'base_uri' => 'https://api.example.com/v1', 'model' => 'gpt-4o'],
            ],
            'default' => ['mock'],
            'guards' => [$instance],
        ]);

        self::assertSame([$instance], $this->readGuards($relay));
    }

    public function testFactoryIgnoresUnknownGuardType(): void
    {
        $relay = RelayFactory::fromArray([
            'providers' => [
                ['name' => 'mock', 'api_key' => 'sk-test', 'base_uri' => 'https://api.example.com/v1', 'model' => 'gpt-4o'],
            ],
            'default' => ['mock'],
            'guards' => [['type' => 'nonsense']],
        ]);

        self::assertSame([], $this->readGuards($relay));
    }

    // ---- helpers -------------------------------------------------------------

    /**
     * @return list<Guard>
     */
    private function readGuards(Relay $relay): array
    {
        $property = new \ReflectionProperty(Relay::class, 'guards');
        $property->setAccessible(true);

        /** @var list<Guard> $guards */
        $guards = $property->getValue($relay);

        return $guards;
    }

    /**
     * @param list<\GuzzleHttp\Psr7\Response> $responses
     */
    private function provider(string $name, array $responses): OpenAICompatibleProvider
    {
        return new OpenAICompatibleProvider(
            $name,
            'sk-test',
            'https://api.example.com/v1',
            new Client(['handler' => HandlerStack::create(new MockHandler($responses))])
        );
    }

    private function providerWithStack(string $name, HandlerStack $stack): OpenAICompatibleProvider
    {
        return new OpenAICompatibleProvider(
            $name,
            'sk-test',
            'https://api.example.com/v1',
            new Client(['handler' => $stack])
        );
    }

    private function okResponse(string $content): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'chatcmpl-1',
            'object' => 'chat.completion',
            'model' => 'gpt-4o',
            'choices' => [[
                'index' => 0,
                'message' => ['role' => 'assistant', 'content' => $content],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
        ], JSON_THROW_ON_ERROR));
    }

    private function toolCallResponse(string $name, array $args): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'chatcmpl-tool',
            'object' => 'chat.completion',
            'model' => 'gpt-4o',
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_1',
                        'type' => 'function',
                        'function' => ['name' => $name, 'arguments' => json_encode($args, JSON_THROW_ON_ERROR)],
                    ]],
                ],
                'finish_reason' => 'tool_calls',
            ]],
            'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 6, 'total_tokens' => 18],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<array<string, mixed>> $chunks
     */
    private function sseResponse(array $chunks): Response
    {
        $body = '';
        foreach ($chunks as $chunk) {
            $body .= 'data: '.json_encode($chunk, JSON_THROW_ON_ERROR)."\n\n";
        }
        $body .= "data: [DONE]\n\n";

        return new Response(200, ['Content-Type' => 'text/event-stream'], $body);
    }
}
