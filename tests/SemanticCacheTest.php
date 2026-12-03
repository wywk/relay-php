<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware as GuzzleMiddleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\Contracts\EmbeddingProvider;
use Relay\DTO\EmbeddingResponse;
use Relay\Exceptions\ProviderException;
use Relay\Exceptions\RelayException;
use Relay\RelayFactory;
use Relay\Retrieval\ClosureRetriever;
use Relay\Retrieval\InMemoryVectorStore;
use Relay\Retrieval\MilvusVectorStore;
use Relay\Retrieval\SemanticCachedRetriever;

final class SemanticCacheTest extends TestCase
{
    // ---------- InMemoryVectorStore ----------

    public function testInMemoryStoreRanksByCosineSimilarity(): void
    {
        $store = new InMemoryVectorStore();
        $store->upsert('near', [1.0, 0.0, 0.0], ['tag' => 'near']);
        $store->upsert('far', [0.0, 1.0, 0.0], ['tag' => 'far']);

        $hits = $store->search([1.0, 0.0, 0.0], 2, 0.0);
        self::assertCount(2, $hits);
        self::assertSame('near', $hits[0]['id']);
        self::assertEqualsWithDelta(1.0, $hits[0]['score'], 0.0001);
        self::assertSame('near', $hits[0]['payload']['tag']);
    }

    public function testInMemoryStoreRespectsThresholdAndTopK(): void
    {
        $store = new InMemoryVectorStore();
        $store->upsert('a', [1.0, 0.0], []);
        $store->upsert('b', [0.99, 0.01], []);

        self::assertCount(1, $store->search([1.0, 0.0], 2, 0.99999));
        self::assertCount(2, $store->search([1.0, 0.0], 2, 0.9));
        self::assertCount(1, $store->search([1.0, 0.0], 1, 0.9));
    }

    public function testInMemoryDeleteAndClear(): void
    {
        $store = new InMemoryVectorStore();
        $store->upsert('a', [1.0], []);
        $store->delete('a');
        self::assertSame([], $store->search([1.0], 5, 0.0));

        $store->upsert('b', [1.0], []);
        $store->clear();
        self::assertSame([], $store->search([1.0], 5, 0.0));
    }

    // ---------- SemanticCachedRetriever ----------

    public function testSemanticHitReturnsCachedResultsWithoutCallingInner(): void
    {
        $store = new InMemoryVectorStore();
        $store->upsert('seed', [1.0, 0.0], [
            'results' => [['text' => 'cached answer']],
            'options_fp' => sha1(json_encode([])),
            'query' => 'old query',
            'written_at' => time(),
        ]);

        $innerCalls = 0;
        $retriever = new SemanticCachedRetriever(
            $this->countingRetriever($innerCalls),
            $this->fixedEmbedder([1.0, 0.0]),
            $store
        );

        $result = $retriever->retrieve('new query');
        self::assertSame([['text' => 'cached answer']], $result);
        self::assertSame(0, $innerCalls);
        self::assertSame(1, $retriever->getStats()['hits']);
    }

    public function testMissFallsThroughToInnerAndWritesBack(): void
    {
        $store = new InMemoryVectorStore();
        $innerCalls = 0;
        $retriever = new SemanticCachedRetriever(
            $this->countingRetriever($innerCalls),
            $this->fixedEmbedder([1.0, 0.0]),
            $store
        );

        $first = $retriever->retrieve('怎么退款');
        self::assertSame([['text' => 'fresh']], $first);
        self::assertSame(1, $innerCalls);

        // Second, near-identical query hits the semantic cache.
        $second = $retriever->retrieve('怎么退款呀');
        self::assertSame([['text' => 'fresh']], $second);
        self::assertSame(1, $innerCalls);

        $stats = $retriever->getStats();
        self::assertSame(1, $stats['misses']);
        self::assertSame(1, $stats['hits']);
        self::assertSame(1, $stats['writes']);
    }

    public function testOptionsAreIsolated(): void
    {
        $store = new InMemoryVectorStore();
        $retriever = new SemanticCachedRetriever(
            $this->countingRetriever($calls),
            $this->fixedEmbedder([1.0, 0.0]),
            $store
        );

        $retriever->retrieve('same query', ['top_k' => 5]);
        $retriever->retrieve('same query', ['top_k' => 10]);
        self::assertSame(2, $calls, 'different options must not share a semantic entry');
    }

    public function testEmbeddingFailureDegradesToInner(): void
    {
        $store = new InMemoryVectorStore();
        $errors = [];
        $innerCalls = 0;
        $retriever = new SemanticCachedRetriever(
            $this->countingRetriever($innerCalls),
            $this->throwingEmbedder(),
            $store,
            ['on_semantic_error' => function (\Throwable $e) use (&$errors): void {
                $errors[] = $e->getMessage();
            }]
        );

        $result = $retriever->retrieve('anything');
        self::assertSame([['text' => 'fresh']], $result);
        self::assertSame(1, $innerCalls);
        self::assertCount(1, $errors);
        self::assertSame(1, $retriever->getStats()['errors']);
    }

    public function testExpiredEntryIsNotReused(): void
    {
        $store = new InMemoryVectorStore();
        $store->upsert('old', [1.0], [
            'results' => [['text' => 'stale']],
            'options_fp' => sha1(json_encode([])),
            'written_at' => time() - 1000,
        ]);

        $retriever = new SemanticCachedRetriever(
            $this->countingRetriever($calls),
            $this->fixedEmbedder([1.0]),
            $store,
            ['ttl' => 5]
        );

        $retriever->retrieve('query');
        self::assertSame(1, $calls, 'expired entry must not be reused');
        $hits = $store->search([1.0], 5, 0.0);
        self::assertCount(1, $hits, 'a fresh entry is written back after expiry');
        self::assertSame([['text' => 'fresh']], $hits[0]['payload']['results']);
    }

    public function testThresholdIsConfigurableAndClamped(): void
    {
        $store = new InMemoryVectorStore();
        $retriever = new SemanticCachedRetriever(
            $this->countingRetriever($calls),
            $this->fixedEmbedder([1.0, 0.0]),
            $store,
            ['threshold' => 5.0, 'index' => 'faq'] // threshold clamped to 1.0
        );

        $property = new \ReflectionProperty($retriever, 'threshold');
        $property->setAccessible(true);
        self::assertSame(1.0, $property->getValue($retriever));
        self::assertSame('faq', $retriever->index());
    }

    public function testStoreMustImplementContract(): void
    {
        $this->expectException(RelayException::class);
        new SemanticCachedRetriever(
            $this->countingRetriever($calls),
            $this->fixedEmbedder([1.0]),
            new \stdClass()
        );
    }

    // ---------- Factory ----------

    public function testFactoryBuildsSemanticRetrieverWithMemoryStore(): void
    {
        $retriever = RelayFactory::semanticRetriever([
            'inner' => static function (string $q, array $o): array {
                return [['text' => 'ok']];
            },
            'embedder' => $this->fixedEmbedder([1.0]),
            'threshold' => 0.85,
        ]);

        self::assertInstanceOf(SemanticCachedRetriever::class, $retriever);
        self::assertSame([['text' => 'ok']], $retriever->retrieve('hi'));
    }

    public function testFactoryRequiresEmbedder(): void
    {
        $this->expectException(RelayException::class);
        RelayFactory::semanticRetriever([
            'inner' => static function (): array {
                return [];
            },
        ]);
    }

    // ---------- MilvusVectorStore ----------

    public function testMilvusAutoCreatesCollectionAndUsesBareTokenHeader(): void
    {
        $history = new \ArrayObject();
        $responses = [
            new Response(200, [], '{"code":0,"data":{"has":false}}'),
            new Response(200, [], '{"code":0,"data":{}}'),
            new Response(200, [], '{"code":0,"data":{}}'),
            new Response(200, [], '{"code":0,"data":{"upsertCount":1}}'),
        ];
        $store = new MilvusVectorStore([
            'base_uri' => 'http://milvus:19530',
            'token' => 'root:Milvus',
            'collection' => 'relay_cache',
            'dimension' => 3,
            'client' => $this->clientWith($responses, $history),
        ]);

        $store->upsert('id1', [0.1, 0.2, 0.3], ['results' => [['text' => 'x']]]);

        self::assertCount(4, $history);
        $paths = [];
        foreach ($history as $transaction) {
            $request = $transaction['request'];
            $paths[] = $request->getUri()->getPath();
            self::assertSame('root:Milvus', $request->getHeaderLine('Authorization'));
        }
        self::assertSame([
            '/v2/vectordb/collections/has',
            '/v2/vectordb/collections/create',
            '/v2/vectordb/collections/load',
            '/v2/vectordb/entities/upsert',
        ], $paths);
    }

    public function testMilvusSearchConvertsDistanceToSimilarity(): void
    {
        $history = new \ArrayObject();
        $responses = [
            new Response(200, [], '{"code":0,"data":{"has":true}}'),
            new Response(200, [], '{"code":0,"data":{}}'),
            new Response(200, [], '{"code":0,"data":[
                {"id":"a","distance":0.05,"relay_payload":"{\\"results\\":[{\\"text\\":\\"x\\"}],\\"options_fp\\":\\"fp\\"}"},
                {"id":"b","distance":0.4,"relay_payload":"{}"}
            ]}'),
        ];
        $store = new MilvusVectorStore([
            'base_uri' => 'http://milvus:19530',
            'token' => 't',
            'collection' => 'c',
            'dimension' => 3,
            'client' => $this->clientWith($responses, $history),
        ]);

        $hits = $store->search([1.0, 0.0, 0.0], 5, 0.9);
        self::assertCount(1, $hits);
        self::assertEqualsWithDelta(0.95, $hits[0]['score'], 0.0001);
        self::assertSame('a', $hits[0]['id']);
        self::assertSame([['text' => 'x']], $hits[0]['payload']['results']);
    }

    public function testMilvusDetectsBusinessErrorIn200Response(): void
    {
        $history = new \ArrayObject();
        $store = new MilvusVectorStore([
            'base_uri' => 'http://milvus:19530',
            'token' => 't',
            'collection' => 'c',
            'dimension' => 3,
            'auto_create' => false,
            'client' => $this->clientWith([new Response(200, [], '{"code":1100,"message":"boom"}')], $history),
        ]);

        $this->expectException(ProviderException::class);
        $store->upsert('id', [1.0, 0.0, 0.0], []);
    }

    // ---------- helpers ----------

    /**
     * @param int $calls by-reference call counter
     */
    private function countingRetriever(&$calls): ClosureRetriever
    {
        return new ClosureRetriever(static function (string $q, array $o) use (&$calls): array {
            $calls++;

            return [['text' => 'fresh']];
        });
    }

    private function fixedEmbedder(array $vector): EmbeddingProvider
    {
        return new class($vector) implements EmbeddingProvider {
            private array $vector;

            public function __construct(array $vector)
            {
                $this->vector = $vector;
            }

            public function name(): string
            {
                return 'fake';
            }

            public function embed(array $texts): EmbeddingResponse
            {
                $vectors = [];
                foreach ($texts as $_) {
                    $vectors[] = $this->vector;
                }

                return new EmbeddingResponse($vectors, 'fake-model', 'fake');
            }
        };
    }

    private function throwingEmbedder(): EmbeddingProvider
    {
        return new class implements EmbeddingProvider {
            public function name(): string
            {
                return 'broken';
            }

            public function embed(array $texts): EmbeddingResponse
            {
                throw new \RuntimeException('embed down');
            }
        };
    }

    /**
     * @param list<Response> $responses
     * @param \ArrayObject $history
     */
    private function clientWith(array $responses, \ArrayObject $history): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleMiddleware::history($history));

        return new Client(['handler' => $stack]);
    }
}
