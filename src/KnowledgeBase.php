<?php

declare(strict_types=1);

namespace Relay;

use Relay\Contracts\CacheStore;
use Relay\Contracts\EmbeddingProvider;
use Relay\Contracts\TextSplitter;
use Relay\Contracts\VectorStore;
use Relay\DTO\Document;
use Relay\DTO\IngestReport;
use Relay\Exceptions\RelayException;
use Relay\Retrieval\BM25Index;
use Relay\Retrieval\CharacterTextSplitter;
use Relay\Retrieval\VectorRetriever;

/**
 * The missing half of the RAG pipeline: documents → chunks → vectors → search.
 *
 * KnowledgeBase is deliberately small. It does not load PDFs or scrape web
 * pages — you feed it Document objects (or raw text), it chunks, embeds and
 * indexes them, then exposes a Retriever that plugs into every caching layer
 * Relay already has. AI::askWithContext() is the one-line reader.
 */
final class KnowledgeBase
{
    /** @var EmbeddingProvider */
    private EmbeddingProvider $embedder;

    /** @var VectorStore */
    private VectorStore $store;

    /** @var TextSplitter */
    private TextSplitter $splitter;

    /** @var string namespace, so multiple knowledge bases can share one store */
    private string $index;

    /** @var int */
    private int $topK;

    /** @var float */
    private float $minScore;

    /** @var ?CacheStore optional durable store for the keyword (BM25) index */
    private ?CacheStore $bm25Store;

    /** @var string cache key under which the serialized BM25 index is kept */
    private string $bm25Key;

    /** @var array<string, mixed> options forwarded to BM25Index (k1, b, tokenizer) */
    private array $bm25Options;

    /**
     * Standard retrieval rows retained for BM25 / hybrid indexing. Ids match
     * the vector store ids so RRF can dedupe by id across both stages.
     *
     * @var list<array{id: string, score: float, text: string, metadata: array<string, mixed>}>
     */
    private array $documentRows = [];

    /** @var ?BM25Index lazily-built keyword index (kept across calls in one process) */
    private ?BM25Index $bm25Index = null;

    /** @var ?CacheStore durable store for the incremental ingest manifest */
    private ?CacheStore $ingestStore;

    /** @var bool whether incremental ingestion is active */
    private bool $ingestEnabled;

    /** @var string cache key of the ingest manifest */
    private string $ingestManifestKey;

    /** @var int|null TTL for the manifest entry (null = no expiry) */
    private ?int $ingestManifestTtl;

    /** @var array<string, array<string, string>> in-memory manifest used when no store is configured */
    private array $memoryManifest = [];

    public function __construct(
        EmbeddingProvider $embedder,
        VectorStore $store,
        ?TextSplitter $splitter = null,
        string $index = 'default',
        int $topK = 5,
        float $minScore = 0.01,
        ?CacheStore $bm25Store = null,
        string $bm25Key = '',
        array $bm25Options = [],
        ?CacheStore $ingestStore = null,
        array $ingestOptions = []
    ) {
        $this->embedder = $embedder;
        $this->store = $store;
        $this->splitter = $splitter ?? new CharacterTextSplitter();
        $this->index = $index;
        $this->topK = $topK;
        $this->minScore = $minScore;
        $this->bm25Store = $bm25Store;
        $this->bm25Key = $bm25Key !== '' ? $bm25Key : 'relay:bm25:'.$index;
        $this->bm25Options = $bm25Options;

        // Incremental ingestion: an explicit ingest store wins, otherwise the
        // BM25 store doubles as the durable manifest store. Without any store
        // incrementality stays off unless explicitly requested (then the
        // manifest lives in this instance's memory only).
        $manifestKey = isset($ingestOptions['manifest_key']) && is_string($ingestOptions['manifest_key'])
            && $ingestOptions['manifest_key'] !== ''
            ? $ingestOptions['manifest_key']
            : 'relay:kb:ingest:'.$index;
        $manifestTtl = null;
        if (isset($ingestOptions['manifest_ttl']) && $ingestOptions['manifest_ttl'] !== null) {
            if (! is_numeric($ingestOptions['manifest_ttl']) || (int) $ingestOptions['manifest_ttl'] < 0) {
                throw new RelayException('KnowledgeBase: ingest option "manifest_ttl" must be a non-negative integer or null.');
            }
            $manifestTtl = (int) $ingestOptions['manifest_ttl'];
        }
        $incremental = $ingestOptions['incremental'] ?? null;
        if ($incremental !== null && ! is_bool($incremental)) {
            throw new RelayException('KnowledgeBase: ingest option "incremental" must be true, false or null.');
        }
        $resolvedStore = $ingestStore ?? $bm25Store;
        if ($incremental === false) {
            $this->ingestEnabled = false;
            $this->ingestStore = null;
        } elseif ($incremental === true) {
            $this->ingestEnabled = true;
            $this->ingestStore = $resolvedStore;
        } else {
            $this->ingestEnabled = $resolvedStore !== null;
            $this->ingestStore = $resolvedStore;
        }
        $this->ingestManifestKey = $manifestKey;
        $this->ingestManifestTtl = $manifestTtl;
    }

    /**
     * Chunk, embed and index a list of documents. Re-ingesting the same
     * document id + chunk index overwrites rather than duplicates, so this is
     * safe to re-run after content changes.
     *
     * When incremental ingestion is active (see the constructor options) only
     * new or changed chunks are embedded and upserted; unchanged chunks are
     * skipped. The return value is the number of chunks actually written in
     * this call — use ingestWithReport() for the full breakdown.
     *
     * @param list<Document> $documents
     * @return int number of chunks written
     */
    public function ingest(array $documents): int
    {
        return $this->ingestWithReport($documents)->written;
    }

    /**
     * Same as ingest(), returning a detailed IngestReport (total / written /
     * skipped / removed).
     *
     * @param list<Document> $documents
     */
    public function ingestWithReport(array $documents): IngestReport
    {
        $chunks = [];
        $expectedBySource = [];
        $currentBySource = [];
        foreach ($documents as $document) {
            if (! $document instanceof Document) {
                throw new RelayException('KnowledgeBase::ingest() expects a list of Relay\\DTO\\Document objects.');
            }
            $ordinal = 0;
            foreach ($this->splitter->split($document) as $chunk) {
                $source = $this->sourceOf($chunk);
                $chunkIndex = isset($chunk->metadata['chunk_index'])
                    ? (int) $chunk->metadata['chunk_index']
                    : $ordinal;
                $chunk->metadata['source'] = $source;
                $chunk->metadata['chunk_index'] = $chunkIndex;
                $id = sha1($this->index.'|'.$source.'|'.$chunkIndex);
                $chunks[] = ['document' => $chunk, 'id' => $id, 'source' => $source];
                $expectedBySource[$source][$id] = true;
                $currentBySource[$source][$id] = $this->fingerprint($chunk->content, $chunk->metadata);
                $ordinal++;
            }
            // An emptied document still needs cleanup when the splitter
            // produces no chunks; record its source explicitly.
            if ($ordinal === 0) {
                $source = isset($document->metadata['source']) && is_string($document->metadata['source'])
                    && $document->metadata['source'] !== ''
                    ? $document->metadata['source']
                    : $document->id();
                $expectedBySource[$source] = [];
                $currentBySource[$source] = [];
            }
        }

        $manifest = $this->loadManifest();

        if ($chunks === []) {
            $removed = $this->removeStaleChunks($expectedBySource);
            $this->saveManifest($this->mergeManifest($manifest, $currentBySource));
            if ($this->bm25Store !== null && $this->bm25Index !== null) {
                $this->persistBm25();
            }

            return new IngestReport(0, 0, 0, $removed);
        }

        // Split into unchanged (skip) and new/changed (embed + upsert).
        /** @var list<array{document: Document, id: string, source: string}> $toWrite */
        $toWrite = [];
        $skipped = 0;
        $previousSources = $manifest['sources'];
        foreach ($chunks as $entry) {
            $previous = $previousSources[$entry['source']][$entry['id']] ?? null;
            $fingerprint = $currentBySource[$entry['source']][$entry['id']];
            if ($this->ingestEnabled && $previous === $fingerprint) {
                $skipped++;
                continue;
            }
            $toWrite[] = $entry;
        }

        if ($toWrite !== []) {
            $texts = [];
            foreach ($toWrite as $entry) {
                $texts[] = $entry['document']->content;
            }

            $vectors = $this->embedder->embed($texts)->vectors;
            if (count($vectors) !== count($toWrite)) {
                throw new RelayException(sprintf(
                    'Embedding provider returned %d vectors for %d chunks.',
                    count($vectors),
                    count($toWrite)
                ));
            }

            foreach ($toWrite as $i => $entry) {
                /** @var Document $chunk */
                $chunk = $entry['document'];
                $this->store->upsert(
                    $entry['id'],
                    $vectors[$i],
                    [
                        'index' => $this->index,
                        'text' => $chunk->content,
                        'metadata' => $chunk->metadata,
                    ]
                );
            }
        }

        // Re-ingesting a shorter document must remove chunks that no longer
        // exist. With a durable BM25 store this also works after a restart;
        // without one, cleanup is limited to rows seen by this process.
        $removed = $this->removeStaleChunks($expectedBySource);

        // Every current chunk — written or skipped — feeds the in-process rows
        // and BM25 index, so a fresh process doing an incremental run still
        // exposes the whole corpus to keyword / hybrid retrieval.
        foreach ($chunks as $entry) {
            /** @var Document $chunk */
            $chunk = $entry['document'];
            $row = [
                'id' => $entry['id'],
                'score' => 0.0,
                'text' => $chunk->content,
                'metadata' => $chunk->metadata,
            ];
            $this->documentRows[$entry['id']] = $row;
            if ($this->bm25Index !== null) {
                $this->bm25Index->add($row);
            }
        }

        if ($this->bm25Store !== null) {
            // Materialise the index before the first persist so a later
            // process can restore both new and retained documents.
            if ($this->bm25Index === null) {
                $this->bm25Index();
            }
            $this->persistBm25();
        }

        $this->saveManifest($this->mergeManifest($manifest, $currentBySource));

        return new IngestReport(count($chunks), count($toWrite), $skipped, $removed);
    }

    /**
     * @param array<string, array<string, true>> $expectedBySource
     */
    /**
     * @param array<string, array<string, true>> $expectedBySource
     */
    private function removeStaleChunks(array $expectedBySource): int
    {
        if ($expectedBySource === []) {
            return 0;
        }
        $removed = 0;

        if ($this->bm25Store !== null && $this->bm25Index === null) {
            $this->bm25Index();
        }

        $existing = $this->documentRows;
        if ($this->bm25Index !== null) {
            foreach ($this->bm25Index->rows() as $row) {
                if (! isset($existing[$row['id']])) {
                    $existing[$row['id']] = $row;
                }
            }
        }

        foreach ($expectedBySource as $source => $expectedIds) {
            foreach ($existing as $id => $row) {
                $rowSource = isset($row['metadata']['source']) && is_string($row['metadata']['source'])
                    ? $row['metadata']['source']
                    : null;
                if ($rowSource !== $source || isset($expectedIds[$id])) {
                    continue;
                }
                $this->store->delete($id);
                if ($this->bm25Index !== null) {
                    $this->bm25Index->delete($id);
                }
                unset($this->documentRows[$id], $existing[$id]);
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Content + metadata fingerprint used to decide whether a chunk changed.
     * Associative metadata keys are sorted so key order never causes a
     * spurious re-embed; list order is preserved.
     *
     * @param array<string, mixed> $metadata
     */
    private function fingerprint(string $text, array $metadata): string
    {
        $canonical = $this->canonicalize($metadata);
        $encoded = json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            $encoded = serialize($canonical);
        }

        return sha1($text."\0".$encoded);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function canonicalize($value)
    {
        if (! is_array($value)) {
            return $value;
        }
        if ($value === []) {
            return [];
        }
        if (array_keys($value) === range(0, count($value) - 1)) {
            return array_map([$this, 'canonicalize'], $value);
        }
        ksort($value);
        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalize($item);
        }

        return $value;
    }

    /**
     * @return array{version: int, sources: array<string, array<string, string>>}
     */
    private function loadManifest(): array
    {
        if (! $this->ingestEnabled) {
            return ['version' => 1, 'sources' => []];
        }

        $data = null;
        if ($this->ingestStore !== null) {
            try {
                $data = $this->ingestStore->get($this->ingestManifestKey);
            } catch (\Throwable $e) {
                $data = null;
            }
            if (! is_array($data) || ! isset($data['sources']) || ! is_array($data['sources'])) {
                return ['version' => 1, 'sources' => []];
            }
            $raw = $data['sources'];
        } else {
            $raw = $this->memoryManifest;
        }

        $sources = [];
        foreach ($raw as $source => $map) {
            if (! is_array($map)) {
                continue;
            }
            $clean = [];
            foreach ($map as $id => $fingerprint) {
                if (is_string($fingerprint) && $fingerprint !== '') {
                    $clean[(string) $id] = $fingerprint;
                }
            }
            $sources[(string) $source] = $clean;
        }

        return ['version' => 1, 'sources' => $sources];
    }

    /**
     * @param array{version: int, sources: array<string, array<string, string>>} $manifest
     * @param array<string, array<string, string>> $currentBySource
     * @return array{version: int, sources: array<string, array<string, string>>}
     */
    private function mergeManifest(array $manifest, array $currentBySource): array
    {
        $sources = $manifest['sources'];
        foreach ($currentBySource as $source => $map) {
            if ($map === []) {
                unset($sources[$source]);
            } else {
                $sources[$source] = $map;
            }
        }

        return ['version' => 1, 'sources' => $sources];
    }

    /**
     * @param array{version: int, sources: array<string, array<string, string>>} $manifest
     */
    private function saveManifest(array $manifest): void
    {
        if (! $this->ingestEnabled) {
            return;
        }

        $sources = $manifest['sources'];
        if ($this->ingestStore !== null) {
            try {
                if ($sources === []) {
                    $this->ingestStore->delete($this->ingestManifestKey);
                } else {
                    $this->ingestStore->set(
                        $this->ingestManifestKey,
                        ['version' => 1, 'updated_at' => time(), 'sources' => $sources],
                        $this->ingestManifestTtl
                    );
                }
            } catch (\Throwable $e) {
                // Best effort: a lost manifest only causes a full re-ingest later.
            }

            return;
        }

        $this->memoryManifest = $sources;
    }

    private function sourceOf(Document $chunk): string
    {
        return isset($chunk->metadata['source']) && is_string($chunk->metadata['source'])
            && $chunk->metadata['source'] !== ''
            ? $chunk->metadata['source']
            : $chunk->id();
    }

    /**
     * Return the keyword index, restoring it from the durable store when
     * available. This is what makes hybrid retrieval survive a process
     * restart: the vector side lives in the VectorStore, the keyword side in
     * the CacheStore, both keyed by the same chunk ids.
     */
    public function bm25Index(): BM25Index
    {
        if ($this->bm25Index === null) {
            $data = $this->bm25Store !== null ? $this->bm25Store->get($this->bm25Key) : null;
            if (is_array($data)) {
                try {
                    $this->bm25Index = BM25Index::fromArray($data, $this->bm25Options);
                } catch (\Throwable $e) {
                    $this->bm25Index = null;
                }
            }
            if ($this->bm25Index === null) {
                $this->bm25Index = new BM25Index($this->documentRows, $this->bm25Options);
                $this->persistBm25();
            }
        }

        return $this->bm25Index;
    }

    /**
     * Write the serialized keyword index to the durable store (if configured).
     * Silent on failure — caching is an optimization, not a correctness gate.
     */
    private function persistBm25(): void
    {
        if ($this->bm25Store === null || $this->bm25Index === null) {
            return;
        }
        try {
            $this->bm25Store->set($this->bm25Key, $this->bm25Index->toArray(), null);
        } catch (\Throwable $e) {
            // Intentionally ignored: retrieval still works in-process.
        }
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function ingestText(string $text, array $metadata = []): int
    {
        return $this->ingest([new Document($text, $metadata)]);
    }

    /**
     * @param array<string, mixed> $options top_k / min_score
     * @return list<array{id: string, score: float, text: string, metadata: array<string, mixed>}>
     */
    public function search(string $query, array $options = []): array
    {
        return $this->retriever($options)->retrieve($query, $options);
    }

    /**
     * @param array<string, mixed> $options top_k / min_score defaults
     */
    public function retriever(array $options = []): VectorRetriever
    {
        return new VectorRetriever(
            $this->embedder,
            $this->store,
            isset($options['top_k']) ? (int) $options['top_k'] : $this->topK,
            isset($options['min_score']) ? (float) $options['min_score'] : $this->minScore,
            $this->index
        );
    }

    /**
     * Standard retrieval rows for every chunk ingested so far, keyed by the
     * same id used in the vector store. Feed these to BM25Index (directly or
     * via RelayFactory::hybridRetriever()) to build the keyword stage of a
     * hybrid retriever. Rows use score 0.0 because BM25 recomputes it.
     *
     * @return list<array{id: string, score: float, text: string, metadata: array<string, mixed>}>
     */
    public function documents(): array
    {
        return array_values($this->documentRows);
    }

    public function index(): string
    {
        return $this->index;
    }

    /**
     * Cache key of the incremental ingest manifest.
     */
    public function ingestManifestKey(): string
    {
        return $this->ingestManifestKey;
    }

    public function incrementalIngestEnabled(): bool
    {
        return $this->ingestEnabled;
    }

    /**
     * Forget recorded chunk fingerprints so the next ingest re-embeds and
     * re-upserts everything (or just one source). Call this after clearing or
     * rebuilding the vector store outside KnowledgeBase — the manifest cannot
     * observe external store changes on its own.
     *
     * @return int number of chunk fingerprints removed
     */
    public function resetIngestState(?string $source = null): int
    {
        if (! $this->ingestEnabled) {
            return 0;
        }

        $manifest = $this->loadManifest();
        $sources = $manifest['sources'];
        $removed = 0;

        if ($source !== null) {
            if (isset($sources[$source])) {
                $removed = count($sources[$source]);
                unset($sources[$source]);
            }
        } else {
            foreach ($sources as $map) {
                $removed += count($map);
            }
            $sources = [];
        }

        if ($removed === 0) {
            return 0;
        }

        if ($sources === []) {
            if ($this->ingestStore !== null) {
                try {
                    $this->ingestStore->delete($this->ingestManifestKey);
                } catch (\Throwable $e) {
                    // ignore: best effort
                }
            } else {
                $this->memoryManifest = [];
            }
        } else {
            $this->saveManifest(['version' => 1, 'sources' => $sources]);
        }

        return $removed;
    }
}
