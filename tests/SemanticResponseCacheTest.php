<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as HttpResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Relay\Cache\ResponseCache;
use Relay\Cache\SemanticResponseCache;
use Relay\Contracts\EmbeddingProvider;
use Relay\Contracts\Guard;
use Relay\Contracts\Provider;
use Relay\Contracts\VectorStore;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\EmbeddingResponse;
use Relay\DTO\ImagePart;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;
use Relay\DTO\Usage;
use Relay\Exceptions\RelayException;
use Relay\Observability\CallTrace;
use Relay\Relay;
use Relay\RelayFactory;
use Relay\Retrieval\ArrayCache;

final class SemanticResponseCacheTest extends TestCase
{
    /**
     * Fixed 3-D vectors:
     *  - "怎么退货？" and "如何申请退货？" are nearly identical (cosine 0.99)
     *  - "中等相似" has cosine 0.8 to the return vector
     *  - unrelated vectors are orthogonal.
     *
     * @return array<string, list<float>>
     */
    private function defaultVectors(): array
    {
        return [
            '怎么退货？' => [1.0, 0.0, 0.0],
            '如何申请退货？' => [0.99, 0.1410673598, 0.0],
            '运费怎么算？' => [0.0, 1.0, 0.0],
            '中等相似' => [0.8, 0.6, 0.0],
            '完全无关' => [0.0, 0.0, 1.0],
        ];
    }

    /**
     * @param array<string, list<float>> $vectors
     */
    private function makeCache(
        array $vectors,
        array $options = [],
        ?ResponseCache $exact = null,
        ?VectorStore $store = null,
        ?EmbeddingProvider $embedder = null,
        string $embedderName = 'sem-embed'
    ): SemanticResponseCache {
        $exact = $exact ?? new ResponseCache(new ArrayCache());
        $store = $store ?? new SemCacheArrayVectorStore();
        $embedder = $embedder ?? new SemCacheMapEmbedder($vectors, $embedderName);

        return new SemanticResponseCache($exact, $embedder, $store, $options);
    }

    public function testExactThenSemanticHitThroughRelayWithTraceLogAndGuardSkip(): void
    {
        $provider = new SemCacheScriptProvider([new ChatResponse(
            '退货流程：进入订单详情申请退货。',
            'm1',
            'primary',
            new Usage(10, 5, 15),
            'req-1',
            [],
            'stop'
        )]);
        $guard = new SemCacheCountingGuard();
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: mixed, context: array<string, mixed>}> */
            public array $records = [];

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };

        $cache = $this->makeCache($this->defaultVectors(), ['threshold' => 0.93]);
        $relay = (new Relay(0, 0, $logger))
            ->addProvider($provider)
            ->addGuard($guard)
            ->responseCache($cache);

        $base = new ChatRequest('m1', [
            Message::system('你是电商客服。'),
            Message::user('怎么退货？'),
        ], 0.0);
        $paraphrase = new ChatRequest('m1', [
            Message::system('你是电商客服。'),
            Message::user('如何申请退货？'),
        ], 0.0);

        // 1) First call: miss -> provider, guard runs.
        $trace1 = new CallTrace();
        $first = $relay->chat(['primary'], $base, $trace1);
        self::assertSame('退货流程：进入订单详情申请退货。', $first->content);
        self::assertFalse($trace1->wasCacheHit());
        self::assertSame('primary', $trace1->providerUsed);
        self::assertCount(1, $provider->requests);
        self::assertSame(1, $guard->before);
        self::assertSame(1, $guard->after);

        // 2) Identical request: exact cache hit (no provider, no guard).
        $trace2 = new CallTrace();
        $second = $relay->chat(['primary'], $base, $trace2);
        self::assertSame($first->content, $second->content);
        self::assertTrue($trace2->wasCacheHit());
        self::assertSame('cache', $trace2->providerUsed);
        self::assertNull($trace2->usage, 'cache hit spends no tokens');
        self::assertCount(1, $provider->requests);
        self::assertSame(1, $guard->before, 'guard must not run on an exact cache hit');
        $exactEvent = $this->cacheHitEvent($trace2);
        self::assertNotNull($exactEvent);
        self::assertSame('exact', $exactEvent['source'] ?? null);

        // 3) Paraphrased question: semantic hit via embedding similarity.
        $trace3 = new CallTrace();
        $third = $relay->chat(['primary'], $paraphrase, $trace3);
        self::assertSame($first->content, $third->content);
        self::assertSame('m1', $third->model);
        self::assertSame('primary', $third->provider);
        self::assertSame('req-1', $third->requestId);
        self::assertNotNull($third->usage);
        self::assertSame(15, $third->usage->totalTokens, 'cached response keeps original usage metadata');
        self::assertTrue($trace3->wasCacheHit());
        self::assertTrue($trace3->wasClean());
        self::assertSame('ok', $trace3->status);
        self::assertSame('cache', $trace3->providerUsed);
        self::assertNull($trace3->usage, 'semantic hit is free in trace accounting');
        self::assertCount(1, $provider->requests, 'semantic hit must not reach the provider');
        self::assertSame(1, $guard->before, 'guard must not run on a semantic cache hit');

        $semanticEvent = $this->cacheHitEvent($trace3);
        self::assertNotNull($semanticEvent);
        self::assertSame('semantic', $semanticEvent['source'] ?? null);
        self::assertIsFloat($semanticEvent['similarity'] ?? null);
        self::assertGreaterThan(0.98, $semanticEvent['similarity']);
        self::assertSame('primary', $semanticEvent['provider']);
        self::assertSame('m1', $semanticEvent['model']);

        $hitLogs = array_values(array_filter($logger->records, static function (array $record): bool {
            return $record['message'] === 'relay.cache.hit';
        }));
        self::assertCount(2, $hitLogs);
        self::assertSame('exact', $hitLogs[0]['context']['source'] ?? null);
        self::assertSame('semantic', $hitLogs[1]['context']['source'] ?? null);
        self::assertGreaterThan(0.98, $hitLogs[1]['context']['similarity'] ?? 0.0);

        self::assertSame([
            'hits' => 1,
            'exact_hits' => 1,
            'misses' => 1,
            'writes' => 1,
            'errors' => 0,
        ], $cache->stats());
    }

    public function testSemanticIsolationByChainModelParametersSystemHistoryNamespaceAndEmbedder(): void
    {
        $vectors = $this->defaultVectors();
        // Make the paraphrase identical to the base vector so only the scope
        // fingerprint decides whether it may hit.
        $vectors['如何申请退货？'] = [1.0, 0.0, 0.0];
        $exact = new ResponseCache(new ArrayCache(), ['allow_any_temperature' => true]);
        $store = new SemCacheArrayVectorStore();
        $cache = $this->makeCache($vectors, ['threshold' => 0.9], $exact, $store);

        $base = new ChatRequest(
            'm1',
            [Message::system('sys'), Message::user('怎么退货？')],
            0.0,
            100,
            ['tenant' => 'a']
        );
        $response = new ChatResponse('answer', 'm1', 'primary');
        $cache->put(['primary'], $base, $response);
        self::assertCount(1, $store->items);

        // Same scope, rewording -> semantic hit.
        $hit = $cache->get(['primary'], new ChatRequest(
            'm1',
            [Message::system('sys'), Message::user('如何申请退货？')],
            0.0,
            100,
            ['tenant' => 'a']
        ));
        self::assertNotNull($hit);
        self::assertSame('answer', $hit->content);
        self::assertSame('semantic', $cache->lastHitInfo()['source'] ?? null);

        // Each variant misses the exact cache (different key) and must fail the
        // semantic scope check too.
        $variants = [
            'chain order/name' => new ChatRequest('m1', [Message::system('sys'), Message::user('如何申请退货？')], 0.0, 100, ['tenant' => 'a']),
            'model' => new ChatRequest('m2', [Message::system('sys'), Message::user('如何申请退货？')], 0.0, 100, ['tenant' => 'a']),
            'temperature' => new ChatRequest('m1', [Message::system('sys'), Message::user('如何申请退货？')], 0.5, 100, ['tenant' => 'a']),
            'max_tokens' => new ChatRequest('m1', [Message::system('sys'), Message::user('如何申请退货？')], 0.0, 200, ['tenant' => 'a']),
            'extra' => new ChatRequest('m1', [Message::system('sys'), Message::user('如何申请退货？')], 0.0, 100, ['tenant' => 'b']),
            'system prompt' => new ChatRequest('m1', [Message::system('sys2'), Message::user('如何申请退货？')], 0.0, 100, ['tenant' => 'a']),
            'history' => new ChatRequest('m1', [
                Message::system('sys'),
                Message::user('旧问题'),
                Message::assistant('旧回答'),
                Message::user('如何申请退货？'),
            ], 0.0, 100, ['tenant' => 'a']),
            'tools' => new ChatRequest(
                'm1',
                [Message::system('sys'), Message::user('如何申请退货？')],
                0.0,
                100,
                ['tenant' => 'a'],
                null,
                [new Tool('weather', 'Weather', ['type' => 'object'])],
                'auto'
            ),
        ];
        foreach ($variants as $label => $request) {
            $chain = $label === 'chain order/name' ? ['backup'] : ['primary'];
            self::assertNull($cache->get($chain, $request), 'scope isolation failed for '.$label);
        }

        // Different namespace sharing the same vector store -> miss.
        $otherNamespace = $this->makeCache(
            $vectors,
            ['threshold' => 0.9, 'namespace' => 'tenant-b'],
            new ResponseCache(new ArrayCache(), ['allow_any_temperature' => true]),
            $store
        );
        self::assertNull($otherNamespace->get(['primary'], new ChatRequest(
            'm1',
            [Message::system('sys'), Message::user('如何申请退货？')],
            0.0,
            100,
            ['tenant' => 'a']
        )));

        // Different embedder identity -> miss even with an identical vector.
        $otherEmbedder = $this->makeCache(
            $vectors,
            ['threshold' => 0.9],
            new ResponseCache(new ArrayCache(), ['allow_any_temperature' => true]),
            $store,
            new SemCacheMapEmbedder($vectors, 'sem-embed-b')
        );
        self::assertNull($otherEmbedder->get(['primary'], new ChatRequest(
            'm1',
            [Message::system('sys'), Message::user('如何申请退货？')],
            0.0,
            100,
            ['tenant' => 'a']
        )));
    }

    public function testThresholdControlsHitsAndStatsCanBeReset(): void
    {
        $vectors = $this->defaultVectors();
        $exact = new ResponseCache(new ArrayCache());
        $store = new SemCacheArrayVectorStore();
        $embedder = new SemCacheMapEmbedder($vectors);
        $cache = $this->makeCache($vectors, ['threshold' => 0.9], $exact, $store, $embedder);

        $base = new ChatRequest('m1', [Message::user('怎么退货？')], 0.0);
        $cache->put(['primary'], $base, new ChatResponse('answer', 'm1', 'primary'));

        // Cosine 0.8 is below 0.9 -> miss.
        self::assertNull($cache->get(['primary'], new ChatRequest('m1', [Message::user('中等相似')], 0.0)));
        self::assertSame([], $cache->lastHitInfo());
        self::assertSame(1, $cache->stats()['misses']);
        self::assertSame(0, $cache->stats()['hits']);

        // Same store, lower threshold 0.75 -> hit with similarity 0.8.
        $lenient = $this->makeCache($vectors, ['threshold' => 0.75], $exact, $store, $embedder);
        $hit = $lenient->get(['primary'], new ChatRequest('m1', [Message::user('中等相似')], 0.0));
        self::assertNotNull($hit);
        self::assertSame('semantic', $lenient->lastHitInfo()['source'] ?? null);
        self::assertEqualsWithDelta(0.8, $lenient->lastHitInfo()['similarity'] ?? 0.0, 0.001);
        self::assertSame(1, $lenient->stats()['hits']);

        $lenient->resetStats();
        self::assertSame([
            'hits' => 0,
            'exact_hits' => 0,
            'misses' => 0,
            'writes' => 0,
            'errors' => 0,
        ], $lenient->stats());
    }

    public function testTtlExpiryAndForgetSemantics(): void
    {
        $vectors = $this->defaultVectors();
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = new SemCacheArrayVectorStore();
        $exact = new ResponseCache(new ArrayCache());
        $cache = $this->makeCache($vectors, ['threshold' => 0.9, 'ttl' => 10, 'clock' => $clock], $exact, $store);
        $base = new ChatRequest('m1', [Message::user('怎么退货？')], 0.0);
        $paraphrase = new ChatRequest('m1', [Message::user('如何申请退货？')], 0.0);

        $cache->put(['primary'], $base, new ChatResponse('answer', 'm1', 'primary'));
        self::assertNotNull($cache->get(['primary'], $paraphrase));
        self::assertCount(1, $store->items);
        self::assertSame(1010, $store->items[(string) array_key_first($store->items)]['payload']['expires_at']);

        // Expired entry is treated as a miss and cleaned up lazily.
        $now = 1011;
        self::assertNull($cache->get(['primary'], $paraphrase));
        self::assertCount(0, $store->items, 'expired vector entry is deleted on lookup');
        self::assertSame(1, $cache->stats()['hits']);
        self::assertSame(1, $cache->stats()['misses']);

        // forget() removes both the exact entry and the vector entry for the query.
        $now = 2000;
        $cache->put(['primary'], $base, new ChatResponse('answer', 'm1', 'primary'));
        self::assertCount(1, $store->items);
        $cache->forget(['primary'], $base);
        self::assertCount(0, $store->items);
        self::assertNull($cache->get(['primary'], $base));
        self::assertNull($cache->get(['primary'], $paraphrase));

        // ttl => null never expires.
        $forever = $this->makeCache($vectors, ['threshold' => 0.9, 'ttl' => null, 'clock' => $clock], new ResponseCache(new ArrayCache()), new SemCacheArrayVectorStore());
        $forever->put(['primary'], $base, new ChatResponse('forever', 'm1', 'primary'));
        $now = 999999;
        $foreverHit = $forever->get(['primary'], $paraphrase);
        self::assertNotNull($foreverHit);
        self::assertSame('forever', $foreverHit->content);

        // forgetAll() clears the semantic store only when explicitly enabled.
        $storeA = new SemCacheArrayVectorStore();
        $cacheA = $this->makeCache($vectors, ['threshold' => 0.9], new ResponseCache(new ArrayCache()), $storeA);
        $cacheA->put(['primary'], $base, new ChatResponse('a', 'm1', 'primary'));
        self::assertSame(1, $cacheA->forgetAll());
        self::assertCount(1, $storeA->items, 'shared vector store must not be wiped by default');

        $storeB = new SemCacheArrayVectorStore();
        $cacheB = $this->makeCache(
            $vectors,
            ['threshold' => 0.9, 'clear_semantic_on_forget_all' => true],
            new ResponseCache(new ArrayCache()),
            $storeB
        );
        $cacheB->put(['primary'], $base, new ChatResponse('b', 'm1', 'primary'));
        self::assertSame(1, $cacheB->forgetAll());
        self::assertCount(0, $storeB->items);

        $storeC = new SemCacheArrayVectorStore();
        $cacheC = $this->makeCache($vectors, ['threshold' => 0.9], new ResponseCache(new ArrayCache()), $storeC);
        $cacheC->put(['primary'], $base, new ChatResponse('c', 'm1', 'primary'));
        $cacheC->clearSemantic();
        self::assertCount(0, $storeC->items);
    }

    public function testFailOpenOnEmbedderVectorStoreAndCorruptPayload(): void
    {
        $vectors = $this->defaultVectors();
        $base = new ChatRequest('m1', [Message::user('怎么退货？')], 0.0);
        $paraphrase = new ChatRequest('m1', [Message::user('如何申请退货？')], 0.0);
        $response = new ChatResponse('answer', 'm1', 'primary');

        // Broken embedder: exact cache still works, semantic layer fails open.
        $store = new SemCacheArrayVectorStore();
        $errors = [];
        $exact = new ResponseCache(new ArrayCache());
        $brokenEmbedder = new SemCacheMapEmbedder($vectors, 'broken-embed', true);
        $cache = new SemanticResponseCache($exact, $brokenEmbedder, $store, [
            'threshold' => 0.9,
            'on_semantic_error' => static function (\Throwable $e, string $operation) use (&$errors): void {
                $errors[] = $operation.':'.$e->getMessage();
            },
        ]);
        $cache->put(['primary'], $base, $response);
        self::assertCount(0, $store->items);
        self::assertSame(1, $cache->stats()['errors']);
        self::assertNotNull($cache->get(['primary'], $base), 'exact cache still works when semantic write fails');
        self::assertNull($cache->get(['primary'], $paraphrase));
        self::assertSame(2, $cache->stats()['errors']);
        self::assertSame(['put:embedder down', 'get:embedder down'], $errors);

        // Broken vector store: same fail-open behaviour.
        $storeErrors = [];
        $throwingStore = new SemCacheThrowingVectorStore();
        $cache2 = new SemanticResponseCache(
            new ResponseCache(new ArrayCache()),
            new SemCacheMapEmbedder($vectors),
            $throwingStore,
            [
                'threshold' => 0.9,
                'on_semantic_error' => static function (\Throwable $e, string $operation) use (&$storeErrors): void {
                    $storeErrors[] = $operation.':'.$e->getMessage();
                },
            ]
        );
        $cache2->put(['primary'], $base, $response);
        self::assertSame(1, $cache2->stats()['errors']);
        self::assertNotNull($cache2->get(['primary'], $base));
        self::assertNull($cache2->get(['primary'], $paraphrase));
        self::assertSame(2, $cache2->stats()['errors']);
        self::assertSame(['put:vector store down', 'get:vector store down'], $storeErrors);

        // Corrupt cached payload: treated as a miss, no exception.
        $corruptStore = new SemCacheArrayVectorStore();
        $corruptErrors = [];
        $cache3 = new SemanticResponseCache(
            new ResponseCache(new ArrayCache()),
            new SemCacheMapEmbedder($vectors),
            $corruptStore,
            [
                'threshold' => 0.9,
                'on_semantic_error' => static function (\Throwable $e, string $operation) use (&$corruptErrors): void {
                    $corruptErrors[] = $operation;
                },
            ]
        );
        $cache3->put(['primary'], $base, $response);
        $id = (string) array_key_first($corruptStore->items);
        $corruptStore->items[$id]['payload']['response'] = ['broken' => true];
        self::assertNull($cache3->get(['primary'], $paraphrase));
        self::assertSame(['get'], $corruptErrors);
        self::assertSame(1, $cache3->stats()['errors']);
    }

    public function testSkipsToolsToolCallResponsesMultimodalNonUserAndEmptyQueries(): void
    {
        $vectors = $this->defaultVectors();
        $baseResponse = new ChatResponse('answer', 'm1', 'primary');
        $tool = new Tool('weather', 'Weather', ['type' => 'object']);

        $toolRequest = new ChatRequest(
            'm1',
            [Message::user('怎么退货？')],
            0.0,
            null,
            null,
            null,
            [$tool],
            'auto'
        );

        // Tools request: exact cache stores it, semantic layer skips it by default.
        $store = new SemCacheArrayVectorStore();
        $cache = $this->makeCache($vectors, ['threshold' => 0.9], new ResponseCache(new ArrayCache()), $store);
        $cache->put(['primary'], $toolRequest, $baseResponse);
        self::assertCount(0, $store->items);
        self::assertNotNull($cache->get(['primary'], $toolRequest), 'exact cache still handles tools');
        self::assertNull($cache->get(['primary'], new ChatRequest(
            'm1',
            [Message::user('如何申请退货？')],
            0.0,
            null,
            null,
            null,
            [$tool],
            'auto'
        )), 'tools requests must not use semantic lookup by default');

        // allow_tools => true opts into the semantic layer for tool requests.
        $allowStore = new SemCacheArrayVectorStore();
        $allowCache = $this->makeCache(
            $vectors,
            ['threshold' => 0.9, 'allow_tools' => true],
            new ResponseCache(new ArrayCache()),
            $allowStore
        );
        $allowCache->put(['primary'], $toolRequest, $baseResponse);
        self::assertCount(1, $allowStore->items);
        $allowHit = $allowCache->get(['primary'], new ChatRequest(
            'm1',
            [Message::user('如何申请退货？')],
            0.0,
            null,
            null,
            null,
            [$tool],
            'auto'
        ));
        self::assertNotNull($allowHit);
        self::assertSame('answer', $allowHit->content);

        // A response containing tool_calls is never stored semantically, even with allow_tools.
        $toolCallResponse = new ChatResponse(
            '',
            'm1',
            'primary',
            null,
            null,
            [new ToolCall('call_1', 'weather', '{"city":"北京"}')],
            'tool_calls'
        );
        $plain = new ChatRequest('m1', [Message::user('怎么退货？')], 0.0);
        $toolCallStore = new SemCacheArrayVectorStore();
        $toolCallCache = $this->makeCache(
            $vectors,
            ['threshold' => 0.9, 'allow_tools' => true],
            new ResponseCache(new ArrayCache()),
            $toolCallStore
        );
        $toolCallCache->put(['primary'], $toolRequest, $toolCallResponse);
        self::assertCount(0, $toolCallStore->items, 'tool_calls responses are never semantically cached');
        self::assertNotNull($toolCallCache->get(['primary'], $toolRequest), 'exact cache keeps it');

        // Multimodal, non-user ending and empty queries skip semantic storage.
        $multimodal = new ChatRequest('m1', [
            new Message('user', '看看这张图', null, null, false, [ImagePart::fromBase64('AAAA', 'image/png')]),
        ], 0.0);
        $assistantLast = new ChatRequest('m1', [Message::user('hi'), Message::assistant('hello')], 0.0);
        $empty = new ChatRequest('m1', [Message::user('   ')], 0.0);

        foreach (['multimodal' => $multimodal, 'assistant-last' => $assistantLast, 'empty' => $empty] as $label => $request) {
            $skipStore = new SemCacheArrayVectorStore();
            $skipCache = $this->makeCache($vectors, ['threshold' => 0.9], new ResponseCache(new ArrayCache()), $skipStore);
            $skipCache->put(['primary'], $request, $baseResponse);
            self::assertCount(0, $skipStore->items, 'semantic layer must skip '.$label);
            self::assertNotNull($skipCache->get(['primary'], $request), 'exact cache should still store '.$label);
        }
    }

    public function testStreamReplayUsesSemanticCacheAndChatJsonStaysExactOnly(): void
    {
        $provider = new SemCacheScriptProvider([
            new ChatResponse('stream answer', 'm1', 'primary', new Usage(8, 4, 12), null, [], 'stop'),
        ]);
        $exact = new ResponseCache(new ArrayCache(), ['stream' => true, 'chat_json' => true]);
        $store = new SemCacheArrayVectorStore();
        $cache = $this->makeCache($this->defaultVectors(), ['threshold' => 0.93], $exact, $store);
        $relay = (new Relay(0, 0))->addProvider($provider)->responseCache($cache);

        $base = new ChatRequest('m1', [Message::user('怎么退货？')], 0.0);
        $paraphrase = new ChatRequest('m1', [Message::user('如何申请退货？')], 0.0);

        // Warm through chat(); then stream the paraphrase -> semantic replay.
        self::assertSame('stream answer', $relay->chat(['primary'], $base)->content);
        $trace = new CallTrace();
        $text = '';
        foreach ($relay->stream(['primary'], $paraphrase, $trace) as $delta) {
            $text .= (string) $delta->content;
        }
        self::assertSame('stream answer', $text);
        self::assertCount(1, $provider->requests);
        self::assertTrue($trace->wasCacheHit());
        $event = $this->cacheHitEvent($trace);
        self::assertNotNull($event);
        self::assertSame('semantic', $event['source'] ?? null);

        // chatJson() stays exact-only: exact request hits, paraphrase misses.
        $jsonBase = new ChatRequest('m1', [Message::user('怎么退货？')], 0.0);
        $jsonParaphrase = new ChatRequest('m1', [Message::user('如何申请退货？')], 0.0);
        $exact2 = new ResponseCache(new ArrayCache(), ['chat_json' => true]);
        $cache2 = $this->makeCache($this->defaultVectors(), ['threshold' => 0.9], $exact2, new SemCacheArrayVectorStore());
        $cache2->putJson(['primary'], $jsonBase, ['ok' => true], new ChatResponse('{"ok":true}', 'm1', 'primary'));
        $hitJson = $cache2->getJson(['primary'], $jsonBase);
        self::assertNotNull($hitJson);
        self::assertSame(['ok' => true], $hitJson['data']);
        self::assertSame(['source' => 'exact'], $cache2->lastHitInfo());
        self::assertNull($cache2->getJson(['primary'], $jsonParaphrase));
        self::assertSame([], $cache2->lastHitInfo());
    }

    public function testFactoryWiresSemanticCacheAndValidatesConfig(): void
    {
        $embedder = new SemCacheMapEmbedder($this->defaultVectors());
        $store = new SemCacheArrayVectorStore();
        $http = $this->openAiHttpReply('factory answer');

        $relay = RelayFactory::fromArray([
            'providers' => [[
                'name' => 'primary',
                'api_key' => 'test-key',
                'base_uri' => 'https://api.example.test/v1',
                'client' => new Client(['handler' => HandlerStack::create(new MockHandler([$http]))]),
            ]],
            'chain' => ['primary'],
            'max_retries' => 0,
            'response_cache' => [
                'store' => 'array',
                'ttl' => 3600,
                'semantic' => [
                    'embedder' => $embedder,
                    'vector_store' => $store,
                    'threshold' => 0.9,
                ],
            ],
        ]);

        $base = new ChatRequest('m1', [Message::user('怎么退货？')], 0.0);
        $paraphrase = new ChatRequest('m1', [Message::user('如何申请退货？')], 0.0);
        $first = $relay->chat(['primary'], $base);
        self::assertSame('factory answer', $first->content);
        $trace = new CallTrace();
        $second = $relay->chat(['primary'], $paraphrase, $trace);
        self::assertSame('factory answer', $second->content);
        self::assertTrue($trace->wasCacheHit());
        $event = $this->cacheHitEvent($trace);
        self::assertNotNull($event);
        self::assertSame('semantic', $event['source'] ?? null);
        self::assertCount(1, $store->items);

        // Passing a SemanticResponseCache instance directly is accepted too.
        $instanceCache = $this->makeCache($this->defaultVectors(), ['threshold' => 0.9]);
        $relay2 = RelayFactory::fromArray([
            'providers' => [[
                'name' => 'primary',
                'api_key' => 'test-key',
                'base_uri' => 'https://api.example.test/v1',
                'client' => new Client(['handler' => HandlerStack::create(new MockHandler([$this->openAiHttpReply('instance answer')]))]),
            ]],
            'chain' => ['primary'],
            'max_retries' => 0,
            'response_cache' => $instanceCache,
        ]);
        self::assertSame('instance answer', $relay2->chat(['primary'], $base)->content);
        self::assertSame('instance answer', $relay2->chat(['primary'], $paraphrase)->content);
        self::assertSame(1, $instanceCache->stats()['hits']);

        // Missing embedder fails clearly at config time.
        try {
            RelayFactory::fromArray([
                'providers' => [[
                    'name' => 'primary',
                    'api_key' => 'test-key',
                    'base_uri' => 'https://api.example.test/v1',
                ]],
                'response_cache' => ['store' => 'array', 'semantic' => ['vector_store' => 'memory']],
            ]);
            self::fail('Expected RelayException for semantic config without embedder');
        } catch (RelayException $e) {
            self::assertStringContainsString('embedder', $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function cacheHitEvent(CallTrace $trace): ?array
    {
        foreach ($trace->events as $event) {
            if (($event['type'] ?? '') === 'cache_hit') {
                return $event;
            }
        }

        return null;
    }

    private function openAiHttpReply(string $content): HttpResponse
    {
        return new HttpResponse(200, [], json_encode([
            'id' => 'chatcmpl-test',
            'object' => 'chat.completion',
            'model' => 'm1',
            'choices' => [[
                'index' => 0,
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => $content],
            ]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
        ], JSON_UNESCAPED_UNICODE));
    }
}

/**
 * Deterministic embedder backed by a text => vector map (falls back to a zero
 * vector so unsupported text is simply unrelated).
 */
final class SemCacheMapEmbedder implements EmbeddingProvider
{
    /** @var array<string, list<float>> */
    private array $map;

    private string $embedderName;

    private bool $throw;

    public function __construct(array $map, string $name = 'sem-embed', bool $throw = false)
    {
        $this->map = $map;
        $this->embedderName = $name;
        $this->throw = $throw;
    }

    public function name(): string
    {
        return $this->embedderName;
    }

    public function embed(array $texts): EmbeddingResponse
    {
        if ($this->throw) {
            throw new \RuntimeException('embedder down');
        }
        $vectors = [];
        foreach ($texts as $text) {
            $vectors[] = $this->map[$text] ?? [0.0, 0.0, 0.0];
        }

        return new EmbeddingResponse($vectors, 'sem-model', $this->embedderName);
    }
}

/**
 * In-memory VectorStore with public items so tests can assert storage,
 * expiry payloads and simulate corrupted entries.
 */
final class SemCacheArrayVectorStore implements VectorStore
{
    /** @var array<string, array{vector: list<float>, payload: array<string, mixed>}> */
    public array $items = [];

    public int $searches = 0;

    public function upsert(string $id, array $vector, array $payload): void
    {
        $this->items[$id] = ['vector' => array_values($vector), 'payload' => $payload];
    }

    public function search(array $vector, int $topK, float $minScore): array
    {
        $this->searches++;
        $scored = [];
        foreach ($this->items as $id => $item) {
            $score = self::cosine($vector, $item['vector']);
            if ($score >= $minScore) {
                $scored[] = ['id' => $id, 'score' => $score, 'payload' => $item['payload']];
            }
        }
        usort($scored, static function (array $a, array $b): int {
            return $b['score'] <=> $a['score'];
        });

        return array_slice($scored, 0, max(0, $topK));
    }

    public function delete(string $id): void
    {
        unset($this->items[$id]);
    }

    public function clear(): void
    {
        $this->items = [];
    }

    /**
     * @param list<float> $a
     * @param list<float> $b
     */
    private static function cosine(array $a, array $b): float
    {
        $dot = $sumA = $sumB = 0.0;
        $length = min(count($a), count($b));
        for ($i = 0; $i < $length; $i++) {
            $dot += $a[$i] * $b[$i];
            $sumA += $a[$i] * $a[$i];
            $sumB += $b[$i] * $b[$i];
        }
        if ($sumA === 0.0 || $sumB === 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($sumA) * sqrt($sumB));
    }
}

final class SemCacheThrowingVectorStore implements VectorStore
{
    public function upsert(string $id, array $vector, array $payload): void
    {
        throw new \RuntimeException('vector store down');
    }

    public function search(array $vector, int $topK, float $minScore): array
    {
        throw new \RuntimeException('vector store down');
    }

    public function delete(string $id): void
    {
        throw new \RuntimeException('vector store down');
    }

    public function clear(): void
    {
        throw new \RuntimeException('vector store down');
    }
}

final class SemCacheScriptProvider implements Provider
{
    /** @var list<ChatResponse> */
    private array $script;

    /** @var list<ChatRequest> */
    public array $requests = [];

    /**
     * @param list<ChatResponse> $script
     */
    public function __construct(array $script)
    {
        $this->script = array_values($script);
    }

    public function name(): string
    {
        return 'primary';
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        $this->requests[] = $request;
        if ($this->script === []) {
            throw new \RuntimeException('SemCacheScriptProvider script exhausted.');
        }

        return array_shift($this->script);
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->chat($request);

        yield new StreamDelta($response->content, 'assistant', $response->finishReason ?? 'stop', $response->usage, 'primary');
    }
}

final class SemCacheCountingGuard implements Guard
{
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
}
