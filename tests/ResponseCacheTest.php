<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as HttpResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Relay\Cache\ResponseCache;
use Relay\Contracts\CacheStore;
use Relay\Contracts\Guard;
use Relay\Contracts\Provider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;
use Relay\DTO\Usage;
use Relay\Observability\CallTrace;
use Relay\Relay;
use Relay\RelayFactory;
use Relay\Retrieval\ArrayCache;

final class ResponseCacheTest extends TestCase
{
    public function testSecondIdenticalRequestIsServedFromCacheWithAllFieldsPreserved(): void
    {
        $provider = new CacheRecordingProvider([$this->richResponse()]);
        $relay = (new Relay(0, 0))
            ->addProvider($provider)
            ->responseCache(new ResponseCache(new ArrayCache()));
        $request = new ChatRequest('m1', [Message::system('sys'), Message::user('hi')], 0.0);

        $first = $relay->chat(['primary'], $request);
        $second = $relay->chat(['primary'], $request);

        self::assertCount(1, $provider->requests, 'second call must not reach the provider');
        self::assertSame('cached answer', $first->content);
        self::assertSame('cached answer', $second->content);
        self::assertSame('m1', $second->model);
        self::assertSame('primary', $second->provider);
        self::assertSame('req-123', $second->requestId);
        self::assertSame('tool_calls', $second->finishReason);
        self::assertSame('deep thought', $second->reasoning);

        self::assertNotNull($second->usage);
        self::assertSame(10, $second->usage->promptTokens);
        self::assertSame(5, $second->usage->completionTokens);
        self::assertSame(15, $second->usage->totalTokens);
        self::assertSame(2, $second->usage->cachedTokens);
        self::assertSame(3, $second->usage->cacheWriteTokens);
        self::assertSame(4, $second->usage->reasoningTokens);

        self::assertCount(1, $second->toolCalls);
        self::assertSame('c1', $second->toolCalls[0]->id);
        self::assertSame('weather', $second->toolCalls[0]->name);
        self::assertSame('{"city":"北京"}', $second->toolCalls[0]->arguments);
    }

    public function testNonZeroAndNullTemperaturesBypassCacheByDefault(): void
    {
        $provider = new CacheRecordingProvider([
            new ChatResponse('a', 'm1', 'primary'),
            new ChatResponse('b', 'm1', 'primary'),
            new ChatResponse('c', 'm1', 'primary'),
            new ChatResponse('d', 'm1', 'primary'),
        ]);
        $relay = (new Relay(0, 0))
            ->addProvider($provider)
            ->responseCache(new ResponseCache(new ArrayCache()));

        $warm = new ChatRequest('m1', [Message::user('hi')], 0.7);
        self::assertSame('a', $relay->chat(['primary'], $warm)->content);
        self::assertSame('b', $relay->chat(['primary'], $warm)->content);

        $unset = new ChatRequest('m1', [Message::user('hi')]);
        self::assertSame('c', $relay->chat(['primary'], $unset)->content);
        self::assertSame('d', $relay->chat(['primary'], $unset)->content);

        self::assertCount(4, $provider->requests);
    }

    public function testAllowAnyTemperatureCachesRequestsWithoutExplicitTemperature(): void
    {
        $provider = new CacheRecordingProvider([new ChatResponse('cached', 'm1', 'primary')]);
        $cache = new ResponseCache(new ArrayCache(), ['allow_any_temperature' => true]);
        $relay = (new Relay(0, 0))->addProvider($provider)->responseCache($cache);
        $request = new ChatRequest('m1', [Message::user('hi')]);

        self::assertSame('cached', $relay->chat(['primary'], $request)->content);
        self::assertSame('cached', $relay->chat(['primary'], $request)->content);
        self::assertCount(1, $provider->requests);
    }

    public function testCanonicalKeyIgnoresAssociativeOrderAndSeparatesDistinctRequests(): void
    {
        $cache = new ResponseCache(new ArrayCache());
        $base = new ChatRequest('m1', [Message::user('hi')], 0.0, 100, ['a' => 1, 'b' => ['x' => 1, 'y' => 2]]);
        $reordered = new ChatRequest('m1', [Message::user('hi')], 0.0, 100, ['b' => ['y' => 2, 'x' => 1], 'a' => 1]);

        $baseKey = $cache->key(['primary'], $base);
        self::assertSame($baseKey, $cache->key(['primary'], $reordered));
        self::assertStringStartsWith('relay.response.', $baseKey);
        self::assertSame($baseKey, (new ResponseCache(new ArrayCache()))->key(['primary'], $base), 'keys are stable across instances');

        self::assertNotSame($baseKey, $cache->key(['primary', 'backup'], $reordered), 'chain order is part of the key');
        self::assertNotSame($baseKey, $cache->key(['primary'], new ChatRequest('m2', [Message::user('hi')], 0.0, 100, ['a' => 1, 'b' => ['x' => 1, 'y' => 2]])), 'model');
        self::assertNotSame($baseKey, $cache->key(['primary'], new ChatRequest('m1', [Message::user('bye')], 0.0, 100, ['a' => 1, 'b' => ['x' => 1, 'y' => 2]])), 'messages');
        self::assertNotSame($baseKey, $cache->key(['primary'], new ChatRequest('m1', [Message::user('hi')], 0.0, 50, ['a' => 1, 'b' => ['x' => 1, 'y' => 2]])), 'max_tokens');
        self::assertNotSame($baseKey, $cache->key(['primary'], new ChatRequest('m1', [Message::user('hi')], 0.0, 100, ['a' => 2, 'b' => ['x' => 1, 'y' => 2]])), 'extra');

        $withTool = new ChatRequest('m1', [Message::user('hi')], 0.0, 100, null, null, [
            new Tool('weather', 'Weather', ['type' => 'object']),
        ], 'auto');
        self::assertNotSame($cache->key(['primary'], $base), $cache->key(['primary'], $withTool), 'tools');
    }

    public function testReorderedExtraKeysShareCacheEntryEndToEnd(): void
    {
        $provider = new CacheRecordingProvider([new ChatResponse('one', 'm1', 'primary')]);
        $relay = (new Relay(0, 0))
            ->addProvider($provider)
            ->responseCache(new ResponseCache(new ArrayCache()));

        $first = new ChatRequest('m1', [Message::user('hi')], 0.0, null, ['a' => 1, 'b' => 2]);
        $second = new ChatRequest('m1', [Message::user('hi')], 0.0, null, ['b' => 2, 'a' => 1]);

        self::assertSame('one', $relay->chat(['primary'], $first)->content);
        self::assertSame('one', $relay->chat(['primary'], $second)->content);
        self::assertCount(1, $provider->requests);
    }

    public function testTraceReportsCacheHitAndGuardsAreSkippedOnHit(): void
    {
        $provider = new CacheRecordingProvider([$this->richResponse()]);
        $guard = new class implements Guard {
            public int $before = 0;
            public int $after = 0;
            public function beforeCall(string $provider, ChatRequest $request): void
            {
                $this->before++;
            }
            public function afterCall(string $provider, string $model, ?Usage $usage): void
            {
                $this->after++;
            }
        };
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: mixed, context: array<string, mixed>}> */
            public array $records = [];
            public function log($level, $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };

        $relay = (new Relay(0, 0, $logger))
            ->addProvider($provider)
            ->addGuard($guard)
            ->responseCache(new ResponseCache(new ArrayCache()));
        $request = new ChatRequest('m1', [Message::user('hi')], 0.0);

        $firstTrace = new CallTrace();
        $relay->chat(['primary'], $request, $firstTrace);

        self::assertFalse($firstTrace->wasCacheHit());
        self::assertSame('primary', $firstTrace->providerUsed);
        self::assertSame(1, $guard->before);
        self::assertSame(1, $guard->after);

        $secondTrace = new CallTrace();
        $relay->chat(['primary'], $request, $secondTrace);

        self::assertTrue($secondTrace->wasCacheHit());
        self::assertTrue($secondTrace->wasClean());
        self::assertSame('ok', $secondTrace->status);
        self::assertSame('cache', $secondTrace->providerUsed);
        self::assertNull($secondTrace->usage, 'cache hit spends no tokens');
        self::assertSame(1, $guard->before, 'guard must not run on a cache hit');
        self::assertSame(1, $guard->after);

        $hitEvent = null;
        foreach ($secondTrace->events as $event) {
            if (($event['type'] ?? '') === 'cache_hit') {
                $hitEvent = $event;
            }
        }
        self::assertNotNull($hitEvent);
        self::assertSame('primary', $hitEvent['provider']);
        self::assertSame('m1', $hitEvent['model']);

        $messages = array_map(static function (array $record) {
            return $record['message'];
        }, $logger->records);
        self::assertContains('relay.chat.ok', $messages);
        self::assertContains('relay.cache.hit', $messages);
    }

    public function testTtlAndPrefixArePassedToStore(): void
    {
        $request = new ChatRequest('m1', [Message::user('hi')], 0.0);
        $response = new ChatResponse('stored', 'm1', 'primary');

        $spy = new CacheSpyStore();
        $cache = new ResponseCache($spy, ['ttl' => 120, 'prefix' => 'custom.prefix.']);
        $cache->put(['primary'], $request, $response);

        $mainSets = array_values(array_filter($spy->sets, static function (array $set) {
            return strpos($set['key'], '__index') === false;
        }));
        self::assertCount(1, $mainSets);
        self::assertSame(120, $mainSets[0]['ttl']);
        self::assertStringStartsWith('custom.prefix.', $mainSets[0]['key']);
        self::assertNotNull($cache->get(['primary'], $request));
        self::assertSame('stored', $cache->get(['primary'], $request)->content);

        $defaultSpy = new CacheSpyStore();
        (new ResponseCache($defaultSpy))->put(['primary'], $request, $response);
        self::assertSame(3600, $defaultSpy->sets[0]['ttl']);
        self::assertStringStartsWith('relay.response.', $defaultSpy->sets[0]['key']);

        $noExpirySpy = new CacheSpyStore();
        (new ResponseCache($noExpirySpy, ['ttl' => null]))->put(['primary'], $request, $response);
        self::assertNull($noExpirySpy->sets[0]['ttl']);
    }

    public function testCorruptCacheEntryIsTreatedAsMissAndOverwritten(): void
    {
        $store = new ArrayCache();
        $cache = new ResponseCache($store);
        $request = new ChatRequest('m1', [Message::user('hi')], 0.0);
        $store->set($cache->key(['primary'], $request), ['garbage' => true]);

        $provider = new CacheRecordingProvider([new ChatResponse('fresh', 'm1', 'primary')]);
        $relay = (new Relay(0, 0))->addProvider($provider)->responseCache($cache);

        self::assertSame('fresh', $relay->chat(['primary'], $request)->content);
        self::assertSame('fresh', $relay->chat(['primary'], $request)->content);
        self::assertCount(1, $provider->requests);
    }

    public function testStoreFailuresAreFailOpenAndLogged(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: mixed, context: array<string, mixed>}> */
            public array $records = [];
            public function log($level, $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };
        $provider = new CacheRecordingProvider([
            new ChatResponse('ok1', 'm1', 'primary'),
            new ChatResponse('ok2', 'm1', 'primary'),
        ]);
        $relay = (new Relay(0, 0, $logger))
            ->addProvider($provider)
            ->responseCache(new ResponseCache(new CacheThrowingStore()));
        $request = new ChatRequest('m1', [Message::user('hi')], 0.0);

        self::assertSame('ok1', $relay->chat(['primary'], $request)->content);
        self::assertSame('ok2', $relay->chat(['primary'], $request)->content);
        self::assertCount(2, $provider->requests, 'store outage must not break requests');

        $errors = [];
        foreach ($logger->records as $record) {
            if ($record['message'] === 'relay.cache.error') {
                $errors[] = $record['context']['op'] ?? '';
            }
        }
        self::assertContains('get', $errors);
        self::assertContains('put', $errors);
    }

    public function testTwoRelaysSharingStoreShareCachedAnswers(): void
    {
        $store = new ArrayCache();
        $providerA = new CacheRecordingProvider([new ChatResponse('shared', 'm1', 'primary')], 'primary');
        $providerB = new CacheRecordingProvider([], 'primary');

        $relayA = (new Relay(0, 0))->addProvider($providerA)->responseCache(new ResponseCache($store));
        $relayB = (new Relay(0, 0))->addProvider($providerB)->responseCache(new ResponseCache($store));
        $request = new ChatRequest('m1', [Message::user('hi')], 0.0);

        self::assertSame('shared', $relayA->chat(['primary'], $request)->content);
        self::assertSame('shared', $relayB->chat(['primary'], $request)->content);
        self::assertCount(1, $providerA->requests);
        self::assertCount(0, $providerB->requests);
    }

    public function testForgetRemovesAnEntry(): void
    {
        $provider = new CacheRecordingProvider([
            new ChatResponse('first', 'm1', 'primary'),
            new ChatResponse('second', 'm1', 'primary'),
        ]);
        $cache = new ResponseCache(new ArrayCache());
        $relay = (new Relay(0, 0))->addProvider($provider)->responseCache($cache);
        $request = new ChatRequest('m1', [Message::user('hi')], 0.0);

        self::assertSame('first', $relay->chat(['primary'], $request)->content);
        $cache->forget(['primary'], $request);
        self::assertSame('second', $relay->chat(['primary'], $request)->content);
        self::assertCount(2, $provider->requests);
    }

    public function testStreamAndChatJsonAreNotServedFromTheResponseCache(): void
    {
        $provider = new CacheRecordingProvider([
            new ChatResponse('chat answer', 'm1', 'primary'),
            new ChatResponse('stream answer', 'm1', 'primary'),
            new ChatResponse('{"ok":true}', 'm1', 'primary'),
        ]);
        $relay = (new Relay(0, 0))
            ->addProvider($provider)
            ->responseCache(new ResponseCache(new ArrayCache()));
        $request = new ChatRequest('m1', [Message::user('hi')], 0.0);

        // Warm the cache through chat().
        self::assertSame('chat answer', $relay->chat(['primary'], $request)->content);

        // stream() bypasses the cache (needs real deltas / partial output).
        $text = '';
        foreach ($relay->stream(['primary'], $request) as $delta) {
            $text .= (string) $delta->content;
        }
        self::assertSame('stream answer', $text);

        // chatJson() bypasses the cache (repair + validation state).
        $data = $relay->chatJson(['primary'], $request, [
            'type' => 'object',
            'properties' => ['ok' => ['type' => 'boolean']],
            'required' => ['ok'],
        ]);
        self::assertSame(['ok' => true], $data);
        self::assertCount(3, $provider->requests);
    }

    public function testRelayFactoryWiresResponseCacheFromConfig(): void
    {
        $history = new \ArrayObject();
        $mock = new MockHandler([
            new HttpResponse(200, [], json_encode([
                'model' => 'deepseek-chat',
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'factory cached']]],
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 2, 'total_tokens' => 3],
            ])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $relay = RelayFactory::fromArray([
            'providers' => [[
                'name' => 'deepseek',
                'api_key' => 'sk-test',
                'base_uri' => 'https://api.deepseek.com/v1',
                'client' => new Client(['handler' => $stack]),
            ]],
            'response_cache' => [
                'store' => 'array',
                'ttl' => 60,
            ],
        ]);
        $request = new ChatRequest('deepseek-chat', [Message::user('hi')], 0.0);

        self::assertSame('factory cached', $relay->chat(['deepseek'], $request)->content);
        self::assertSame('factory cached', $relay->chat(['deepseek'], $request)->content);
        self::assertCount(1, $history);
    }

    private function richResponse(): ChatResponse
    {
        return new ChatResponse(
            'cached answer',
            'm1',
            'primary',
            new Usage(10, 5, 15, 2, 3, 4),
            'req-123',
            [new ToolCall('c1', 'weather', '{"city":"北京"}')],
            'tool_calls',
            'deep thought'
        );
    }
}

/**
 * Scripted provider recording every chat()/stream() call.
 */
final class CacheRecordingProvider implements Provider
{
    /** @var list<ChatResponse> */
    private array $script;

    /** @var list<ChatRequest> */
    public array $requests = [];

    private string $providerName;

    /**
     * @param list<ChatResponse> $script
     */
    public function __construct(array $script, string $name = 'primary')
    {
        $this->script = array_values($script);
        $this->providerName = $name;
    }

    public function name(): string
    {
        return $this->providerName;
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        $this->requests[] = $request;
        if ($this->script === []) {
            throw new \RuntimeException('CacheRecordingProvider script exhausted.');
        }

        return array_shift($this->script);
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->chat($request);

        yield new StreamDelta($response->content, 'assistant', $response->finishReason ?? 'stop', $response->usage, $this->providerName);
    }
}

/**
 * CacheStore recording set() calls (key, value, ttl).
 */
final class CacheSpyStore implements CacheStore
{
    /** @var array<string, mixed> */
    public array $data = [];

    /** @var list<array{key: string, value: mixed, ttl: int|null}> */
    public array $sets = [];

    public function get(string $key)
    {
        return $this->data[$key] ?? null;
    }

    public function set(string $key, $value, ?int $ttlSeconds = null): void
    {
        $this->data[$key] = $value;
        $this->sets[] = ['key' => $key, 'value' => $value, 'ttl' => $ttlSeconds];
    }

    public function delete(string $key): void
    {
        unset($this->data[$key]);
    }

    public function clear(): void
    {
        $this->data = [];
    }
}

/**
 * CacheStore whose every operation throws (fail-open test).
 */
final class CacheThrowingStore implements CacheStore
{
    public function get(string $key)
    {
        throw new \RuntimeException('store down (get)');
    }

    public function set(string $key, $value, ?int $ttlSeconds = null): void
    {
        throw new \RuntimeException('store down (set)');
    }

    public function delete(string $key): void
    {
        throw new \RuntimeException('store down (delete)');
    }

    public function clear(): void
    {
        throw new \RuntimeException('store down (clear)');
    }
}
