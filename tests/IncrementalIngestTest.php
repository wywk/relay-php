<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Relay\Contracts\CacheStore;
use Relay\Contracts\EmbeddingProvider;
use Relay\Contracts\TextSplitter;
use Relay\Contracts\VectorStore;
use Relay\DTO\Document;
use Relay\DTO\EmbeddingResponse;
use Relay\DTO\IngestReport;
use Relay\DTO\Usage;
use Relay\Exceptions\RelayException;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\Transport;
use Relay\Http\StreamingResponse;
use Relay\KnowledgeBase;
use Relay\Providers\CachedEmbedder;
use Relay\Providers\ReliableEmbedder;
use Relay\RelayFactory;
use Relay\Retrieval\ArrayCache;
use Relay\Retrieval\InMemoryVectorStore;

final class IncrementalIngestTest extends TestCase
{
    public function testCachedEmbedderServesRepeatedTextsFromCache(): void
    {
        $inner = new IncCountingEmbedder('counting', 'counting-1');
        $store = new ArrayCache();
        $cached = new CachedEmbedder($inner, $store);

        $first = $cached->embed(['alpha', 'beta', 'alpha']);
        self::assertCount(1, $inner->calls);
        self::assertSame(['alpha', 'beta'], $inner->calls[0], 'duplicates within a batch are embedded once');
        self::assertCount(3, $first->vectors);
        self::assertSame($first->vectors[0], $first->vectors[2], 'duplicate inputs get the same vector');
        self::assertSame('counting-1', $first->model);
        self::assertNotNull($first->usage);

        $second = $cached->embed(['beta', 'gamma']);
        self::assertCount(2, $inner->calls);
        self::assertSame(['gamma'], $inner->calls[1], 'only cache misses reach the inner embedder');
        self::assertSame($first->vectors[1], $second->vectors[0]);
        self::assertSame(IncCountingEmbedder::vec('gamma'), $second->vectors[1]);
        self::assertNotNull($second->usage);

        $third = $cached->embed(['alpha', 'beta', 'gamma']);
        self::assertCount(2, $inner->calls, 'all-hit batch makes no inner call');
        self::assertNull($third->usage, 'no upstream usage on a full cache hit');
        self::assertSame('counting-1', $third->model, 'model comes from the cached entry');
        self::assertCount(3, $third->vectors);
        self::assertSame('cached:counting', $cached->name());
    }

    public function testCachedEmbedderNamespacePrefixTtlAndValidation(): void
    {
        $inner = new IncCountingEmbedder('myprov', 'my-model');
        $store = new IncSpyCacheStore();
        $cached = new CachedEmbedder($inner, $store, [
            'prefix' => 'p:',
            'ttl' => 120,
            'namespace' => 'custom-ns',
        ]);

        self::assertSame('custom-ns', $cached->cacheNamespace());
        self::assertSame(120, $cached->ttl());
        self::assertSame('p:', $cached->prefix());
        self::assertSame('p:custom-ns:'.sha1('hello'), $cached->key('hello'));

        $cached->embed(['hello']);
        self::assertCount(1, $store->sets);
        self::assertSame('p:custom-ns:'.sha1('hello'), $store->sets[0]['key']);
        self::assertSame(120, $store->sets[0]['ttl']);

        // Default namespace prefers cacheNamespace() over name().
        $default = new CachedEmbedder($inner, $store);
        self::assertSame('counting:myprov:my-model', $default->cacheNamespace());

        $plain = new CachedEmbedder(new IncPlainNameEmbedder(), $store);
        self::assertSame('plain-name', $plain->cacheNamespace(), 'falls back to name()');

        foreach ([['ttl' => 'soon'], ['ttl' => -5]] as $bad) {
            try {
                new CachedEmbedder($inner, $store, $bad);
                self::fail('invalid ttl must throw');
            } catch (RelayException $e) {
                self::assertStringContainsString('ttl', $e->getMessage());
            }
        }
    }

    public function testCachedEmbedderFailOpenOnStoreErrorsAndCorruptEntries(): void
    {
        $inner = new IncCountingEmbedder();
        $logger = new IncEmbedCacheLogger();
        $cached = new CachedEmbedder($inner, new IncThrowingCacheStore(), ['logger' => $logger]);

        $response = $cached->embed(['alpha']);
        self::assertSame(IncCountingEmbedder::vec('alpha'), $response->vectors[0], 'store failures never break embedding');
        self::assertCount(1, $inner->calls);
        self::assertCount(2, $logger->messages, 'get and set failures are both logged');
        self::assertSame('warning', $logger->messages[0]['level']);
        self::assertSame('relay.embedding_cache.error', $logger->messages[0]['message']);
        self::assertSame('get', $logger->messages[0]['context']['op']);
        self::assertSame('set', $logger->messages[1]['context']['op']);

        // Corrupt entries are treated as a miss and repaired on write.
        $store = new ArrayCache();
        $cached2 = new CachedEmbedder($inner, $store);
        $store->set($cached2->key('alpha'), ['vector' => ['not-a-number']]);
        $store->set($cached2->key('beta'), 'garbage');
        $before = count($inner->calls);
        $out = $cached2->embed(['alpha', 'beta']);
        self::assertCount($before + 1, $inner->calls);
        self::assertSame([IncCountingEmbedder::vec('alpha'), IncCountingEmbedder::vec('beta')], $out->vectors);
        $repaired = $store->get($cached2->key('alpha'));
        self::assertIsArray($repaired);
        self::assertSame(['vector', 'model', 'ts'], array_keys($repaired));
    }

    public function testCachedEmbedderEmptyInputAndNonString(): void
    {
        $inner = new IncCountingEmbedder();
        $cached = new CachedEmbedder($inner, new ArrayCache());

        $empty = $cached->embed([]);
        self::assertSame([], $empty->vectors);
        self::assertSame([[]], $inner->calls, 'empty input delegates to the inner embedder (local no-op)');

        $this->expectException(RelayException::class);
        $cached->embed(['ok', 123]);
    }

    public function testCachedEmbedderComposesWithReliableEmbedderPerLeaf(): void
    {
        $store = new ArrayCache();
        $primary = new IncCountingEmbedder('primary', 'm1');
        $backup = new IncCountingEmbedder('backup', 'm2');
        $cachedPrimary = new CachedEmbedder($primary, $store);
        $cachedBackup = new CachedEmbedder($backup, $store);
        self::assertNotSame($cachedPrimary->key('t'), $cachedBackup->key('t'), 'leaf namespaces differ per model');
        self::assertSame('counting:primary:m1', $cachedPrimary->cacheNamespace());
        self::assertSame('counting:backup:m2', $cachedBackup->cacheNamespace());

        $failing = new IncFailingEmbedder();
        $reliable = new ReliableEmbedder(
            [new CachedEmbedder($failing, $store), $cachedBackup],
            ['max_retries' => 0]
        );

        $first = $reliable->embed(['t']);
        self::assertSame(1, $failing->calls);
        self::assertCount(1, $backup->calls);
        self::assertSame(IncCountingEmbedder::vec('t'), $first->vectors[0]);

        $second = $reliable->embed(['t']);
        self::assertSame(2, $failing->calls, 'primary is still attempted first');
        self::assertCount(1, $backup->calls, 'backup answer is served from its own cache');

        // Factory wraps each leaf provider of a reliable embedder.
        $factoryReliable = RelayFactory::embedder([
            'type' => 'reliable',
            'cache' => ['store' => $store],
            'providers' => [
                ['name' => 'a', 'api_key' => 'k', 'base_uri' => 'https://example.test/v1', 'model' => 'm1'],
                ['name' => 'b', 'api_key' => 'k', 'base_uri' => 'https://example.test/v1', 'model' => 'm2'],
            ],
        ]);
        self::assertInstanceOf(ReliableEmbedder::class, $factoryReliable);
        $property = new \ReflectionProperty(ReliableEmbedder::class, 'providers');
        $property->setAccessible(true);
        $providers = $property->getValue($factoryReliable);
        self::assertCount(2, $providers);
        self::assertInstanceOf(CachedEmbedder::class, $providers[0]);
        self::assertInstanceOf(CachedEmbedder::class, $providers[1]);
        self::assertSame('openai:a:m1:native', $providers[0]->cacheNamespace());
        self::assertSame('openai:b:m2:native', $providers[1]->cacheNamespace());
    }

    public function testFactoryWrapsSimpleEmbedderAndValidatesCacheConfig(): void
    {
        $store = new ArrayCache();
        $cached = RelayFactory::embedder([
            'type' => 'openai',
            'name' => 'sf',
            'api_key' => 'k',
            'base_uri' => 'https://example.test/v1',
            'model' => 'BAAI/bge-m3',
            'cache' => ['store' => $store, 'ttl' => 60, 'prefix' => 'p:'],
        ]);
        self::assertInstanceOf(CachedEmbedder::class, $cached);
        self::assertSame(60, $cached->ttl());
        self::assertSame('p:', $cached->prefix());
        self::assertSame('openai:sf:BAAI/bge-m3:native', $cached->cacheNamespace());

        $withInstance = RelayFactory::embedder([
            'type' => 'openai',
            'name' => 'sf',
            'api_key' => 'k',
            'base_uri' => 'https://example.test/v1',
            'model' => 'm',
            'cache' => $store,
        ]);
        self::assertInstanceOf(CachedEmbedder::class, $withInstance);
        self::assertNull($withInstance->ttl());

        try {
            RelayFactory::embedder([
                'type' => 'openai',
                'name' => 'sf',
                'api_key' => 'k',
                'base_uri' => 'https://example.test/v1',
                'model' => 'm',
                'cache' => 123,
            ]);
            self::fail('invalid cache config must throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('"cache"', $e->getMessage());
        }
    }

    public function testIncrementalIngestSkipsUnchangedChunks(): void
    {
        $embedder = new IncCountingEmbedder();
        $vectors = new IncSpyVectorStore();
        $manifest = new ArrayCache();
        $kb = new KnowledgeBase(
            $embedder,
            $vectors,
            new IncPipeSplitter(),
            'kb',
            5,
            0.01,
            null,
            '',
            [],
            $manifest
        );
        self::assertTrue($kb->incrementalIngestEnabled(), 'auto-enabled when ingest store is present');

        $doc = new Document('A|B|C', ['source' => 'faq.md', 'title' => 'FAQ']);
        $first = $kb->ingestWithReport([$doc]);
        self::assertSame(['total' => 3, 'written' => 3, 'skipped' => 0, 'removed' => 0], $first->toArray());
        self::assertCount(1, $embedder->calls);
        self::assertCount(3, $vectors->upserts);
        self::assertCount(3, $kb->documents());

        $second = $kb->ingestWithReport([new Document('A|B|C', ['source' => 'faq.md', 'title' => 'FAQ'])]);
        self::assertSame(['total' => 3, 'written' => 0, 'skipped' => 3, 'removed' => 0], $second->toArray());
        self::assertSame(0, $kb->ingest([new Document('A|B|C', ['source' => 'faq.md', 'title' => 'FAQ'])]));
        self::assertCount(1, $embedder->calls, 'unchanged re-ingest makes no embedding call at all');
        self::assertCount(3, $vectors->upserts, 'unchanged re-ingest makes no vector upsert');
        self::assertCount(3, $kb->documents());
        self::assertCount(3, $kb->bm25Index()->rows());
        self::assertNotEmpty($kb->search('A'));
        self::assertInstanceOf(IngestReport::class, $second);
    }

    public function testIncrementalIngestWritesOnlyChangedChunks(): void
    {
        $embedder = new IncCountingEmbedder();
        $vectors = new IncSpyVectorStore();
        $kb = new KnowledgeBase($embedder, $vectors, new IncPipeSplitter(), 'kb', 5, 0.01, null, '', [], new ArrayCache());

        $kb->ingest([new Document('A|B|C', ['source' => 'faq.md'])]);
        self::assertCount(1, $embedder->calls);
        self::assertSame(['A', 'B', 'C'], $embedder->calls[0]);

        $report = $kb->ingestWithReport([new Document('A|B2|C', ['source' => 'faq.md'])]);
        self::assertSame(['total' => 3, 'written' => 1, 'skipped' => 2, 'removed' => 0], $report->toArray());
        self::assertCount(2, $embedder->calls);
        self::assertSame(['B2'], $embedder->calls[1], 'only the changed chunk is embedded');
        self::assertCount(4, $vectors->upserts);
        self::assertCount(3, $kb->documents());
        self::assertSame('B2', $vectors->payloads[end($vectors->upserts)]['text']);

        $texts = array_map(static function (array $row): string {
            return $row['text'];
        }, $kb->documents());
        self::assertContains('B2', $texts);
        self::assertNotContains('B', $texts);
    }

    public function testIncrementalIngestRemovesStaleChunksAndManifestEntries(): void
    {
        $embedder = new IncCountingEmbedder();
        $vectors = new IncSpyVectorStore();
        $manifest = new ArrayCache();
        $kb = new KnowledgeBase($embedder, $vectors, new IncPipeSplitter(), 'kb', 5, 0.01, null, '', [], $manifest);

        $kb->ingest([new Document('A|B|C|D', ['source' => 'faq.md'])]);
        $manifestData = $manifest->get($kb->ingestManifestKey());
        self::assertIsArray($manifestData);
        self::assertCount(4, $manifestData['sources']['faq.md']);

        $report = $kb->ingestWithReport([new Document('A|B', ['source' => 'faq.md'])]);
        self::assertSame(['total' => 2, 'written' => 0, 'skipped' => 2, 'removed' => 2], $report->toArray());
        self::assertCount(2, $vectors->deletes, 'chunks C and D are deleted from the vector store');
        self::assertCount(2, $kb->documents());
        $manifestData = $manifest->get($kb->ingestManifestKey());
        self::assertCount(2, $manifestData['sources']['faq.md'], 'manifest drops removed chunk fingerprints');

        // Emptying the source removes the remaining chunks and its manifest entry.
        $empty = $kb->ingestWithReport([new Document('', ['source' => 'faq.md'])]);
        self::assertSame(['total' => 0, 'written' => 0, 'skipped' => 0, 'removed' => 2], $empty->toArray());
        self::assertSame([], $kb->documents());
        self::assertNull($manifest->get($kb->ingestManifestKey()), 'manifest key is deleted when no sources remain');
    }

    public function testMetadataChangeRewritesPayloadAndReusesCachedEmbedding(): void
    {
        $inner = new IncCountingEmbedder();
        $cache = new ArrayCache();
        $cached = new CachedEmbedder($inner, $cache);
        $vectors = new IncSpyVectorStore();
        $kb = new KnowledgeBase($cached, $vectors, new IncPipeSplitter(), 'kb', 5, 0.01, null, '', [], $cache);

        $kb->ingest([new Document('A|B', ['source' => 'faq.md', 'tag' => 'v1'])]);
        self::assertCount(1, $inner->calls);
        self::assertSame(['A', 'B'], $inner->calls[0]);

        $report = $kb->ingestWithReport([new Document('A|B', ['source' => 'faq.md', 'tag' => 'v2'])]);
        self::assertSame(['total' => 2, 'written' => 2, 'skipped' => 0, 'removed' => 0], $report->toArray());
        self::assertCount(1, $inner->calls, 'metadata-only change reuses the cached text vectors');
        self::assertCount(4, $vectors->upserts, 'payload is rewritten with the new metadata');
        $last = $vectors->payloads[end($vectors->upserts)];
        self::assertSame('v2', $last['metadata']['tag']);
    }

    public function testManifestPersistsAcrossInstancesAndCanBeReset(): void
    {
        $embedder = new IncCountingEmbedder();
        $vectors = new IncSpyVectorStore();
        $manifest = new ArrayCache();

        $first = new KnowledgeBase($embedder, $vectors, new IncPipeSplitter(), 'kb', 5, 0.01, null, '', [], $manifest);
        $first->ingest([new Document('A|B', ['source' => 'faq.md'])]);
        self::assertCount(1, $embedder->calls);

        // Fresh instance: same manifest store -> unchanged chunks skipped,
        // yet documents()/BM25 still expose the whole corpus in memory.
        $second = new KnowledgeBase($embedder, $vectors, new IncPipeSplitter(), 'kb', 5, 0.01, null, '', [], $manifest);
        $report = $second->ingestWithReport([new Document('A|B', ['source' => 'faq.md'])]);
        self::assertSame(['total' => 2, 'written' => 0, 'skipped' => 2, 'removed' => 0], $report->toArray());
        self::assertCount(1, $embedder->calls, 'new instance makes no embedding call for unchanged chunks');
        self::assertCount(2, $second->documents(), 'skipped chunks still populate in-process rows');
        self::assertCount(2, $second->bm25Index()->rows(), 'BM25 sees skipped chunks too');

        self::assertSame(2, $second->resetIngestState());
        self::assertSame(0, $second->resetIngestState(), 'second reset has nothing left to remove');
        $third = $second->ingestWithReport([new Document('A|B', ['source' => 'faq.md'])]);
        self::assertSame(2, $third->written);
        self::assertSame(0, $third->skipped);
        self::assertCount(2, $embedder->calls);

        self::assertSame(2, $second->resetIngestState('faq.md'));
        self::assertSame(0, $second->resetIngestState('unknown.md'));
    }

    public function testCorruptManifestFallsBackToFullIngest(): void
    {
        $embedder = new IncCountingEmbedder();
        $vectors = new IncSpyVectorStore();
        $manifest = new ArrayCache();
        $kb = new KnowledgeBase($embedder, $vectors, new IncPipeSplitter(), 'kb', 5, 0.01, null, '', [], $manifest);

        $manifest->set($kb->ingestManifestKey(), 'not-an-array');
        $report = $kb->ingestWithReport([new Document('A|B', ['source' => 'faq.md'])]);
        self::assertSame(['total' => 2, 'written' => 2, 'skipped' => 0, 'removed' => 0], $report->toArray());

        $manifest->set($kb->ingestManifestKey(), ['version' => 1, 'sources' => ['faq.md' => 'bad']]);
        $again = $kb->ingestWithReport([new Document('A|B', ['source' => 'faq.md'])]);
        self::assertSame(2, $again->written);

        // Repaired manifest now works normally.
        $clean = new KnowledgeBase($embedder, $vectors, new IncPipeSplitter(), 'kb', 5, 0.01, null, '', [], $manifest);
        self::assertSame(0, $clean->ingestWithReport([new Document('A|B', ['source' => 'faq.md'])])->written);
    }

    public function testIncrementalEnableRulesAndOptionValidation(): void
    {
        $embedder = new IncCountingEmbedder();
        $vectors = new InMemoryVectorStore();

        // bm25_store doubles as the durable manifest store.
        $bm25Store = new ArrayCache();
        $withBm25 = new KnowledgeBase($embedder, $vectors, new IncPipeSplitter(), 'kb', 5, 0.01, $bm25Store);
        self::assertTrue($withBm25->incrementalIngestEnabled());
        $withBm25->ingest([new Document('A|B', ['source' => 'faq.md'])]);
        $calls = count($embedder->calls);
        self::assertSame(0, $withBm25->ingest([new Document('A|B', ['source' => 'faq.md'])]));
        self::assertCount($calls, $embedder->calls);

        // Explicit false disables even with a store.
        $disabled = new KnowledgeBase($embedder, $vectors, new IncPipeSplitter(), 'kb2', 5, 0.01, null, '', [], new ArrayCache(), ['incremental' => false]);
        self::assertFalse($disabled->incrementalIngestEnabled());
        $disabled->ingest([new Document('A|B', ['source' => 'faq.md'])]);
        $afterFirst = count($embedder->calls);
        self::assertSame(2, $disabled->ingest([new Document('A|B', ['source' => 'faq.md'])]));
        self::assertCount($afterFirst + 1, $embedder->calls);

        // No store + explicit true -> in-memory manifest for this instance.
        $memory = new KnowledgeBase($embedder, $vectors, new IncPipeSplitter(), 'kb3', 5, 0.01, null, '', [], null, ['incremental' => true]);
        self::assertTrue($memory->incrementalIngestEnabled());
        $memory->ingest([new Document('A|B', ['source' => 'faq.md'])]);
        $memCalls = count($embedder->calls);
        self::assertSame(0, $memory->ingest([new Document('A|B', ['source' => 'faq.md'])]));
        self::assertCount($memCalls, $embedder->calls);
        self::assertSame(2, $memory->resetIngestState());
        self::assertSame(2, $memory->ingest([new Document('A|B', ['source' => 'faq.md'])]));

        // No store and default -> legacy full ingest.
        $legacy = new KnowledgeBase($embedder, $vectors, new IncPipeSplitter(), 'kb4');
        self::assertFalse($legacy->incrementalIngestEnabled());
        $legacy->ingest([new Document('A|B', ['source' => 'faq.md'])]);
        $legacyCalls = count($embedder->calls);
        self::assertSame(2, $legacy->ingest([new Document('A|B', ['source' => 'faq.md'])]));
        self::assertCount($legacyCalls + 1, $embedder->calls);

        try {
            new KnowledgeBase($embedder, $vectors, null, 'kb5', 5, 0.01, null, '', [], null, ['incremental' => 'yes']);
            self::fail('non-bool incremental must throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('incremental', $e->getMessage());
        }

        try {
            new KnowledgeBase($embedder, $vectors, null, 'kb6', 5, 0.01, null, '', [], null, ['manifest_ttl' => -1]);
            self::fail('negative manifest_ttl must throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('manifest_ttl', $e->getMessage());
        }
    }

    public function testFactoryPassesIngestStoreAndOptions(): void
    {
        $cache = new ArrayCache();
        $transport = new IncEmbedFakeTransport();
        $kb = RelayFactory::knowledgeBase([
            'embedder' => [
                'type' => 'openai',
                'name' => 'sf',
                'api_key' => 'k',
                'base_uri' => 'https://example.test/v1',
                'model' => 'BAAI/bge-m3',
                'client' => $transport,
                'cache' => ['store' => $cache, 'ttl' => 30],
            ],
            'vector_store' => 'memory',
            'splitter' => ['type' => 'character', 'chunk_size' => 800, 'chunk_overlap' => 0],
            'ingest_store' => $cache,
            'ingest_options' => ['incremental' => true, 'manifest_key' => 'custom:manifest', 'manifest_ttl' => 600],
        ]);
        self::assertTrue($kb->incrementalIngestEnabled());
        self::assertSame('custom:manifest', $kb->ingestManifestKey());

        // With a CachedEmbedder configured through the factory, re-ingest skips
        // both the HTTP embedder and the vector store.
        $kb->ingest([new Document('A B', ['source' => 'faq.md'])]);
        self::assertSame(1, $transport->calls);
        $report = $kb->ingestWithReport([new Document('A B', ['source' => 'faq.md'])]);
        self::assertSame(0, $report->written);
        self::assertSame(1, $report->skipped);
        self::assertSame(1, $transport->calls, 'cached + incremental re-ingest makes no HTTP call');
        self::assertNotNull($cache->get('custom:manifest'));

        try {
            RelayFactory::knowledgeBase([
                'embedder' => ['type' => 'openai', 'name' => 'sf', 'api_key' => 'k', 'base_uri' => 'https://e.test/v1', 'model' => 'm'],
                'ingest_options' => 'nope',
            ]);
            self::fail('non-array ingest_options must throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('ingest_options', $e->getMessage());
        }
    }
}

final class IncCountingEmbedder implements EmbeddingProvider
{
    /** @var list<list<string>> */
    public array $calls = [];

    /** @var string */
    private string $providerName;

    /** @var string */
    private string $modelName;

    public function __construct(string $providerName = 'counting', string $modelName = 'counting-1')
    {
        $this->providerName = $providerName;
        $this->modelName = $modelName;
    }

    public function name(): string
    {
        return $this->providerName;
    }

    public function cacheNamespace(): string
    {
        return 'counting:'.$this->providerName.':'.$this->modelName;
    }

    public function embed(array $texts): EmbeddingResponse
    {
        $this->calls[] = array_values($texts);
        $vectors = [];
        foreach ($texts as $text) {
            $vectors[] = self::vec($text);
        }

        return new EmbeddingResponse($vectors, $this->modelName, $this->providerName, new Usage(10, 0, 10));
    }

    /**
     * @return list<float>
     */
    public static function vec(string $text): array
    {
        $head = $text === '' ? 1 : ord($text[0]) % 13 + 1;
        $len = strlen($text) % 11 + 1;

        return [(float) $head, (float) $len, 1.0];
    }
}

final class IncPlainNameEmbedder implements EmbeddingProvider
{
    public function name(): string
    {
        return 'plain-name';
    }

    public function embed(array $texts): EmbeddingResponse
    {
        return new EmbeddingResponse(array_fill(0, count($texts), [1.0]), 'plain-model', 'plain-name');
    }
}

final class IncFailingEmbedder implements EmbeddingProvider
{
    /** @var int */
    public int $calls = 0;

    public function name(): string
    {
        return 'failing';
    }

    public function embed(array $texts): EmbeddingResponse
    {
        $this->calls++;

        throw new \RuntimeException('primary embedder down');
    }
}

final class IncPipeSplitter implements TextSplitter
{
    public function split(Document $document): array
    {
        if ($document->content === '') {
            return [];
        }
        $chunks = [];
        foreach (explode('|', $document->content) as $index => $piece) {
            $metadata = $document->metadata;
            $metadata['chunk_index'] = $index;
            $chunks[] = new Document($piece, $metadata);
        }

        return $chunks;
    }
}

final class IncSpyVectorStore implements VectorStore
{
    /** @var InMemoryVectorStore */
    private InMemoryVectorStore $inner;

    /** @var list<string> */
    public array $upserts = [];

    /** @var list<string> */
    public array $deletes = [];

    /** @var array<string, array<string, mixed>> */
    public array $payloads = [];

    public function __construct()
    {
        $this->inner = new InMemoryVectorStore();
    }

    public function upsert(string $id, array $vector, array $payload): void
    {
        $this->upserts[] = $id;
        $this->payloads[$id] = $payload;
        $this->inner->upsert($id, $vector, $payload);
    }

    public function search(array $vector, int $topK, float $minScore): array
    {
        return $this->inner->search($vector, $topK, $minScore);
    }

    public function delete(string $id): void
    {
        $this->deletes[] = $id;
        $this->inner->delete($id);
    }

    public function clear(): void
    {
        $this->inner->clear();
    }
}

final class IncSpyCacheStore implements CacheStore
{
    /** @var ArrayCache */
    private ArrayCache $inner;

    /** @var list<array{key: string, ttl: int|null}> */
    public array $sets = [];

    public function __construct()
    {
        $this->inner = new ArrayCache();
    }

    public function get(string $key)
    {
        return $this->inner->get($key);
    }

    public function set(string $key, $value, ?int $ttlSeconds = null): void
    {
        $this->sets[] = ['key' => $key, 'ttl' => $ttlSeconds];
        $this->inner->set($key, $value, $ttlSeconds);
    }

    public function delete(string $key): void
    {
        $this->inner->delete($key);
    }

    public function clear(): void
    {
        $this->inner->clear();
    }
}

final class IncThrowingCacheStore implements CacheStore
{
    public function get(string $key)
    {
        throw new \RuntimeException('cache get failed');
    }

    public function set(string $key, $value, ?int $ttlSeconds = null): void
    {
        throw new \RuntimeException('cache set failed');
    }

    public function delete(string $key): void
    {
        throw new \RuntimeException('cache delete failed');
    }

    public function clear(): void
    {
        // no-op
    }
}

final class IncEmbedCacheLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array<string, mixed>}> */
    public array $messages = [];

    public function log($level, $message, array $context = []): void
    {
        $this->messages[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }
}

final class IncEmbedFakeTransport implements Transport
{
    /** @var int */
    public int $calls = 0;

    public function send(HttpRequest $request): HttpResponse
    {
        $this->calls++;
        $payload = json_decode((string) $request->body(), true);
        $inputs = isset($payload['input']) && is_array($payload['input']) ? $payload['input'] : [];
        $data = [];
        foreach (array_values($inputs) as $i => $text) {
            $data[] = ['index' => $i, 'embedding' => [1.0, 2.0, 3.0]];
        }
        $body = json_encode([
            'data' => $data,
            'model' => isset($payload['model']) ? $payload['model'] : 'embed-model',
            'usage' => ['prompt_tokens' => 5, 'total_tokens' => 5],
        ]);

        return new HttpResponse(200, ['content-type' => 'application/json'], (string) $body);
    }

    public function stream(HttpRequest $request): StreamingResponse
    {
        throw new \RuntimeException('stream not supported');
    }

    public function sendAsync(HttpRequest $request): \Relay\Async\PromiseInterface
    {
        throw new \RuntimeException('sendAsync not supported');
    }
}
