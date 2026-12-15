<?php

declare(strict_types=1);

namespace Relay\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use Relay\Async\Promise;
use Relay\Async\PromiseInterface;
use Relay\Contracts\EmbeddingProvider;
use Relay\DTO\Document;
use Relay\DTO\EmbeddingResponse;
use Relay\Exceptions\ProviderException;
use Relay\Exceptions\RelayException;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\StreamingResponse;
use Relay\Http\Transport;
use Relay\Http\TransportException;
use Relay\RelayFactory;
use Relay\Retrieval\PgVectorStore;
use Relay\Retrieval\QdrantVectorStore;
use Relay\Retrieval\RecursiveTextSplitter;

final class RagProductionTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function jsonBody(HttpRequest $request): array
    {
        $decoded = json_decode((string) $request->body(), true);

        return is_array($decoded) ? $decoded : [];
    }

    public function testRecursiveSplitterKeepsParagraphsAndPreservesMetadata(): void
    {
        $document = new Document("第一段内容比较短。\n\n第二段内容也不长。\n\n第三段内容同样短。", [
            'source' => 'faq.md',
            'tag' => 'demo',
        ]);
        $chunks = (new RecursiveTextSplitter(20, 0))->split($document);

        self::assertCount(2, $chunks);
        self::assertStringEndsWith('。', $chunks[0]->content);
        self::assertStringEndsWith('。', $chunks[1]->content);
        foreach ($chunks as $i => $chunk) {
            self::assertLessThanOrEqual(20, mb_strlen($chunk->content, 'UTF-8'));
            self::assertSame('faq.md', $chunk->metadata['source']);
            self::assertSame('demo', $chunk->metadata['tag']);
            self::assertSame($i, $chunk->metadata['chunk_index']);
            self::assertTrue(strpos($chunk->content, "\n\n") !== false || $i === 0);
        }
    }

    public function testRecursiveSplitterAppliesOverlapAtBoundary(): void
    {
        $chunks = (new RecursiveTextSplitter(20, 6))->split(
            new Document('一二三四五六七八九十。甲乙丙丁戊己庚辛壬癸。', ['source' => 'sentences'])
        );

        self::assertCount(2, $chunks);
        self::assertSame('一二三四五六七八九十。', $chunks[0]->content);
        $overlap = mb_substr($chunks[0]->content, -6, null, 'UTF-8');
        self::assertStringStartsWith($overlap, $chunks[1]->content);
        self::assertStringEndsWith('甲乙丙丁戊己庚辛壬癸。', $chunks[1]->content);
        self::assertLessThanOrEqual(20, mb_strlen($chunks[1]->content, 'UTF-8'));
    }

    public function testRecursiveSplitterHardSplitsUnbrokenTextAndHandlesCustomLength(): void
    {
        $hard = (new RecursiveTextSplitter(5, 0))->split(new Document('abcdefghijklmno', ['source' => 'raw']));
        self::assertSame(['abcde', 'fghij', 'klmno'], array_map(static function (Document $d): string {
            return $d->content;
        }, $hard));

        // Custom length function counts UTF-8 bytes: one Chinese char is 3 bytes.
        $chunks = (new RecursiveTextSplitter(3, 0, [' '], static function (string $text): int {
            return strlen($text);
        }))->split(new Document('中文测试', ['source' => 'utf8']));
        self::assertSame(['中', '文', '测', '试'], array_map(static function (Document $d): string {
            return $d->content;
        }, $chunks));

        self::assertSame([], (new RecursiveTextSplitter(10, 0))->split(new Document('', ['source' => 'empty'])));
    }

    public function testRecursiveSplitterValidatesConfiguration(): void
    {
        try {
            new RecursiveTextSplitter(0);
            self::fail('Expected chunk_size validation.');
        } catch (RelayException $e) {
            self::assertStringContainsString('chunk_size', $e->getMessage());
        }

        try {
            new RecursiveTextSplitter(10, 10);
            self::fail('Expected chunk_overlap validation.');
        } catch (RelayException $e) {
            self::assertStringContainsString('chunk_overlap', $e->getMessage());
        }

        $this->expectException(RelayException::class);
        new RecursiveTextSplitter(10, 0, ['ok', 123]);
    }

    public function testQdrantUpsertSearchDeleteClear(): void
    {
        $uuid = QdrantVectorStore::pointId('chunk-abc');
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-a[0-9a-f]{3}-[0-9a-f]{12}$/',
            $uuid
        );
        self::assertSame($uuid, QdrantVectorStore::pointId('chunk-abc'));
        self::assertNotSame($uuid, QdrantVectorStore::pointId('chunk-other'));

        $transport = new QdrantFakeTransport([
            TransportException::fromStatus(404, [], '{"status":{"error":"Not found"}}'),
            new HttpResponse(200, [], '{"result":true,"status":"ok"}'),
            new HttpResponse(200, [], '{"status":"ok","result":{"operation_id":1,"status":"completed"}}'),
            new HttpResponse(200, [], json_encode([
                'status' => 'ok',
                'result' => [
                    ['id' => $uuid, 'score' => 0.83, 'payload' => ['source' => 'faq.md', 'chunk_index' => 0, '__relay_id' => 'chunk-abc']],
                    ['id' => 'low', 'score' => 0.2, 'payload' => ['__relay_id' => 'low']],
                ],
            ], JSON_UNESCAPED_UNICODE)),
            new HttpResponse(200, [], '{"status":"ok","result":{"operation_id":2,"status":"completed"}}'),
            new HttpResponse(200, [], '{"status":"ok","result":{"operation_id":3,"status":"completed"}}'),
        ]);

        $store = new QdrantVectorStore([
            'base_uri' => 'http://qdrant.test:6333/',
            'collection' => 'relay_chunks',
            'api_key' => 'secret-key',
            'vector_size' => 3,
            'timeout' => 12.0,
            'client' => $transport,
        ]);

        $store->upsert('chunk-abc', [0.1, 0.2, 0.3], ['source' => 'faq.md', 'chunk_index' => 0]);

        self::assertCount(3, $transport->requests);
        $get = $transport->requests[0];
        self::assertSame('GET', $get->method());
        self::assertSame('http://qdrant.test:6333/collections/relay_chunks', $get->uri());
        self::assertSame('secret-key', $get->header('api-key'));
        self::assertSame('application/json', $get->header('accept'));

        $put = $transport->requests[1];
        self::assertSame('PUT', $put->method());
        self::assertSame(['vectors' => ['size' => 3, 'distance' => 'Cosine']], $this->jsonBody($put));

        $upsert = $transport->requests[2];
        self::assertSame('POST', $upsert->method());
        self::assertStringEndsWith('/collections/relay_chunks/points?wait=true', $upsert->uri());
        $point = $this->jsonBody($upsert)['points'][0];
        self::assertSame($uuid, $point['id']);
        self::assertSame([0.1, 0.2, 0.3], $point['vector']);
        self::assertSame('chunk-abc', $point['payload']['__relay_id']);
        self::assertSame('faq.md', $point['payload']['source']);

        $results = $store->search([0.1, 0.2, 0.3], 5, 0.5);
        self::assertCount(1, $results);
        self::assertSame('chunk-abc', $results[0]['id']);
        self::assertSame(0.83, $results[0]['score']);
        self::assertSame(['source' => 'faq.md', 'chunk_index' => 0], $results[0]['payload']);
        self::assertArrayNotHasKey('__relay_id', $results[0]['payload']);

        $search = $transport->requests[3];
        self::assertStringEndsWith('/collections/relay_chunks/points/search', $search->uri());
        $searchBody = $this->jsonBody($search);
        self::assertSame([0.1, 0.2, 0.3], $searchBody['vector']);
        self::assertSame(5, $searchBody['limit']);
        self::assertTrue($searchBody['with_payload']);
        self::assertSame(0.5, $searchBody['score_threshold']);

        $store->delete('chunk-abc');
        $delete = $transport->requests[4];
        self::assertStringEndsWith('/collections/relay_chunks/points/delete?wait=true', $delete->uri());
        self::assertSame([$uuid], $this->jsonBody($delete)['points']);

        $store->clear();
        $clear = $transport->requests[5];
        self::assertStringEndsWith('/points/delete?wait=true', $clear->uri());
        self::assertStringContainsString('"filter":{}', $clear->body());
    }

    public function testQdrantValidationAndErrorHandling(): void
    {
        try {
            new QdrantVectorStore(['collection' => 'c']);
            self::fail('Expected base_uri validation.');
        } catch (RelayException $e) {
            self::assertStringContainsString('base_uri', $e->getMessage());
        }

        try {
            new QdrantVectorStore(['base_uri' => 'http://q']);
            self::fail('Expected collection validation.');
        } catch (RelayException $e) {
            self::assertStringContainsString('collection', $e->getMessage());
        }

        $transport = new QdrantFakeTransport([]);
        $store = new QdrantVectorStore([
            'base_uri' => 'http://q',
            'collection' => 'c',
            'vector_size' => 3,
            'client' => $transport,
        ]);
        try {
            $store->upsert('a', [0.1, 0.2], []);
            self::fail('Expected dimension mismatch.');
        } catch (RelayException $e) {
            self::assertStringContainsString('dimension', $e->getMessage());
        }
        self::assertSame([], $transport->requests, 'dimension validation happens before any HTTP call');

        // A 401 on collection lookup is wrapped as ProviderException (not 404-swallowed).
        $unauthorized = new QdrantFakeTransport([TransportException::fromStatus(401, [], 'unauthorized')]);
        $store = new QdrantVectorStore([
            'base_uri' => 'http://q',
            'collection' => 'c',
            'vector_size' => 3,
            'client' => $unauthorized,
        ]);
        try {
            $store->upsert('a', [0.1, 0.2, 0.3], []);
            self::fail('Expected ProviderException.');
        } catch (ProviderException $e) {
            self::assertStringContainsString('[qdrant]', $e->getMessage());
            self::assertStringContainsString('401', $e->getMessage());
        }

        // Invalid JSON response body is rejected.
        $badJson = new QdrantFakeTransport([
            new HttpResponse(200, [], '{"result":{}}'),
            new HttpResponse(200, [], 'not json'),
        ]);
        $store = new QdrantVectorStore([
            'base_uri' => 'http://q',
            'collection' => 'c',
            'client' => $badJson,
        ]);
        try {
            $store->search([0.1, 0.2, 0.3], 3, 0.0);
            self::fail('Expected ProviderException for invalid JSON.');
        } catch (ProviderException $e) {
            self::assertStringContainsString('invalid JSON', $e->getMessage());
        }
    }

    public function testPgVectorUpsertSearchDeleteClearSql(): void
    {
        $pdo = new PgVectorFakePdo();
        $store = new PgVectorStore($pdo, ['table' => 'relay_chunks', 'dimensions' => 3]);

        $store->upsert('chunk-1', [0.5, 0, 1], ['source' => 'dir/a.md', 'chunk_index' => 2]);

        self::assertCount(1, $pdo->execs);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "relay_chunks"', $pdo->execs[0]);
        self::assertStringContainsString('embedding vector(3) NOT NULL', $pdo->execs[0]);
        self::assertStringContainsString('payload JSONB', $pdo->execs[0]);
        self::assertCount(1, $pdo->prepared);
        self::assertStringContainsString('INSERT INTO "relay_chunks"', $pdo->prepared[0][0]);
        self::assertStringContainsString('CAST(:embedding AS vector)', $pdo->prepared[0][0]);
        self::assertStringContainsString('ON CONFLICT (id) DO UPDATE', $pdo->prepared[0][0]);
        self::assertSame(':id', array_key_first($pdo->prepared[0][1]));
        self::assertSame('chunk-1', $pdo->prepared[0][1][':id']);
        self::assertSame('[0.5,0,1]', $pdo->prepared[0][1][':embedding']);
        self::assertSame('{"source":"dir/a.md","chunk_index":2}', $pdo->prepared[0][1][':payload']);

        $pdo->nextRows = [
            ['id' => 'chunk-1', 'payload' => '{"source":"dir/a.md","chunk_index":2}', 'score' => 0.75],
            ['id' => 'low', 'payload' => '{}', 'score' => 0.1],
        ];
        $results = $store->search([1, 0, 0], 3, 0.4);

        self::assertCount(1, $results);
        self::assertSame('chunk-1', $results[0]['id']);
        self::assertSame(0.75, $results[0]['score']);
        self::assertSame(['source' => 'dir/a.md', 'chunk_index' => 2], $results[0]['payload']);
        self::assertCount(2, $pdo->prepared);
        $searchSql = $pdo->prepared[1][0];
        self::assertStringContainsString('1 - (embedding <=> CAST(:embedding AS vector))', $searchSql);
        self::assertStringContainsString('CAST(:min_score AS double precision)', $searchSql);
        self::assertStringContainsString('ORDER BY embedding <=> CAST(:embedding AS vector) ASC', $searchSql);
        self::assertStringContainsString('LIMIT 3', $searchSql);
        self::assertSame('[1,0,0]', $pdo->prepared[1][1][':embedding']);
        self::assertSame('0.400000000', $pdo->prepared[1][1][':min_score']);

        $store->delete('chunk-1');
        self::assertCount(3, $pdo->prepared);
        self::assertStringContainsString('DELETE FROM "relay_chunks" WHERE id = :id', $pdo->prepared[2][0]);
        self::assertSame('chunk-1', $pdo->prepared[2][1][':id']);

        $store->clear();
        self::assertContains('DELETE FROM "relay_chunks"', $pdo->execs);
    }

    public function testPgVectorValidationDefaultsAndFactoryWiring(): void
    {
        try {
            new PgVectorStore(new PgVectorFakePdo(), ['table' => 'bad-table']);
            self::fail('Expected table validation.');
        } catch (RelayException $e) {
            self::assertStringContainsString('table', $e->getMessage());
        }

        try {
            new PgVectorStore(new PgVectorFakePdo(), ['dimensions' => -1]);
            self::fail('Expected dimensions validation.');
        } catch (RelayException $e) {
            self::assertStringContainsString('dimensions', $e->getMessage());
        }

        $pdo = new PgVectorFakePdo();
        $store = new PgVectorStore($pdo, ['dimensions' => 2]);
        try {
            $store->upsert('a', [1, 2, 3], []);
            self::fail('Expected dimension mismatch.');
        } catch (RelayException $e) {
            self::assertStringContainsString('dimension', $e->getMessage());
        }
        self::assertSame([], $pdo->prepared);
        self::assertSame([], $pdo->execs);

        self::assertSame([], $store->search([1, 2], 0, 0.0));

        self::assertSame('[0.5,-0.25,1.25]', PgVectorStore::vectorLiteral([0.5, -0.25, 1.25]));
        self::assertSame('[0]', PgVectorStore::vectorLiteral([-0.0]));
        try {
            PgVectorStore::vectorLiteral(['abc']);
            self::fail('Expected non-numeric vector value to be rejected.');
        } catch (RelayException $e) {
            self::assertStringContainsString('numeric', $e->getMessage());
        }

        // Factory: pgvector inline PDO + recursive splitter + ingest/search.
        $pdo = new PgVectorFakePdo();
        $kb = RelayFactory::knowledgeBase([
            'embedder' => new ProductionThreeDimEmbedder(),
            'vector_store' => [
                'type' => 'pgvector',
                'pdo' => $pdo,
                'table' => 'kb_chunks',
                'dimensions' => 3,
            ],
            'splitter' => [
                'type' => 'recursive',
                'chunk_size' => 12,
                'chunk_overlap' => 0,
            ],
        ]);

        $kb->ingest([new Document("第一段内容。\n\n第二段内容。", ['source' => 'faq.md'])]);
        self::assertNotEmpty($pdo->execs);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "kb_chunks"', $pdo->execs[0]);
        self::assertGreaterThanOrEqual(2, count($pdo->prepared), 'recursive splitter should produce multiple chunks');

        $firstId = (string) ($pdo->prepared[0][1][':id'] ?? '');
        self::assertNotSame('', $firstId);
        $pdo->nextRows = [[
            'id' => $firstId,
            'payload' => json_encode([
                'index' => 'default',
                'text' => '第一段内容。',
                'metadata' => ['source' => 'faq.md', 'chunk_index' => 0],
            ], JSON_UNESCAPED_UNICODE),
            'score' => 0.9,
        ]];
        $hits = $kb->search('一段内容');
        self::assertCount(1, $hits);
        self::assertSame($firstId, $hits[0]['id']);
        self::assertSame('第一段内容。', $hits[0]['text']);

        $this->expectException(RelayException::class);
        RelayFactory::knowledgeBase([
            'embedder' => new ProductionThreeDimEmbedder(),
            'vector_store' => ['type' => 'pgvector'],
        ]);
    }

    public function testFactoryRejectsUnknownSplitterAndBuildsQdrantStore(): void
    {
        try {
            RelayFactory::knowledgeBase([
                'embedder' => new ProductionThreeDimEmbedder(),
                'vector_store' => 'memory',
                'splitter' => ['type' => 'bogus'],
            ]);
            self::fail('Expected unknown splitter error.');
        } catch (RelayException $e) {
            self::assertStringContainsString('recursive', $e->getMessage());
        }

        $uuid = QdrantVectorStore::pointId('kb-chunk-0');
        $transport = new QdrantFakeTransport([
            new HttpResponse(200, [], '{"result":{"status":"green"}}'),
            new HttpResponse(200, [], '{"status":"ok","result":{"operation_id":1,"status":"completed"}}'),
            new HttpResponse(200, [], json_encode([
                'status' => 'ok',
                'result' => [[
                    'id' => $uuid,
                    'score' => 0.9,
                    'payload' => [
                        '__relay_id' => 'kb-chunk-0',
                        'index' => 'default',
                        'text' => '退货流程说明',
                        'metadata' => ['source' => 'faq.md', 'chunk_index' => 0],
                    ],
                ]],
            ], JSON_UNESCAPED_UNICODE)),
        ]);

        $kb = RelayFactory::knowledgeBase([
            'embedder' => new ProductionThreeDimEmbedder(),
            'vector_store' => [
                'type' => 'qdrant',
                'base_uri' => 'http://qdrant.test:6333',
                'collection' => 'kb',
                'vector_size' => 3,
                'client' => $transport,
            ],
            'splitter' => ['type' => 'recursive', 'chunk_size' => 100, 'chunk_overlap' => 0],
        ]);
        $kb->ingest([new Document('退货流程说明', ['source' => 'faq.md'])]);
        $hits = $kb->search('退货');
        self::assertCount(1, $hits);
        self::assertSame('kb-chunk-0', $hits[0]['id']);
        self::assertSame('退货流程说明', $hits[0]['text']);
        self::assertCount(3, $transport->requests);
    }
}

/**
 * Three-dimensional deterministic embedder for factory wiring tests.
 */
final class ProductionThreeDimEmbedder implements EmbeddingProvider
{
    public function name(): string
    {
        return 'three-dim';
    }

    public function embed(array $texts): EmbeddingResponse
    {
        $vectors = [];
        foreach ($texts as $text) {
            $vectors[] = [1.0, (float) (strlen($text) % 5), 0.5];
        }

        return new EmbeddingResponse($vectors, 'three-dim-model', $this->name());
    }
}

/**
 * Scripted HTTP transport for Qdrant tests.
 */
final class QdrantFakeTransport implements Transport
{
    /** @var list<HttpRequest> */
    public array $requests = [];

    /** @var list<HttpResponse|\Throwable> */
    private array $responses;

    /**
     * @param list<HttpResponse|\Throwable> $responses
     */
    public function __construct(array $responses)
    {
        $this->responses = array_values($responses);
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;
        if ($this->responses === []) {
            throw new \RuntimeException('QdrantFakeTransport script exhausted for '.$request->method().' '.$request->uri());
        }
        $response = array_shift($this->responses);
        if ($response instanceof \Throwable) {
            throw $response;
        }

        return $response;
    }

    public function stream(HttpRequest $request): StreamingResponse
    {
        throw new \LogicException('QdrantFakeTransport does not support streaming.');
    }

    public function sendAsync(HttpRequest $request): PromiseInterface
    {
        return Promise::error(new \LogicException('QdrantFakeTransport does not support async.'));
    }
}

/**
 * In-memory PDO stub: records exec/prepare calls and returns canned rows.
 * Subclassing PDO without calling its constructor works on PHP 7.4 and 8.x.
 */
final class PgVectorFakePdo extends PDO
{
    /** @var list<string> */
    public array $execs = [];

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public array $prepared = [];

    /** @var list<array<string, mixed>> */
    public array $nextRows = [];

    public function __construct()
    {
    }

    #[\ReturnTypeWillChange]
    public function exec($statement)
    {
        $this->execs[] = (string) $statement;

        return 0;
    }

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        $this->prepared[] = [(string) $query, []];

        return new PgVectorFakeStatement($this, count($this->prepared) - 1);
    }
}

final class PgVectorFakeStatement
{
    private PgVectorFakePdo $pdo;

    private int $index;

    public function __construct(PgVectorFakePdo $pdo, int $index)
    {
        $this->pdo = $pdo;
        $this->index = $index;
    }

    /**
     * @param array<string, mixed>|null $params
     */
    public function execute($params = null): bool
    {
        $this->pdo->prepared[$this->index][1] = is_array($params) ? $params : [];

        return true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchAll($mode = null): array
    {
        return $this->pdo->nextRows;
    }
}
