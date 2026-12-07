<?php

declare(strict_types=1);

namespace Relay;

use Relay\Contracts\CacheStore;
use Relay\Contracts\EmbeddingProvider;
use Relay\Contracts\TextSplitter;
use Relay\Contracts\VectorStore;
use Relay\DTO\Document;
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

    public function __construct(
        EmbeddingProvider $embedder,
        VectorStore $store,
        ?TextSplitter $splitter = null,
        string $index = 'default',
        int $topK = 5,
        float $minScore = 0.01,
        ?CacheStore $bm25Store = null,
        string $bm25Key = '',
        array $bm25Options = []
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
    }

    /**
     * Chunk, embed and index a list of documents. Re-ingesting the same
     * document id + chunk index overwrites rather than duplicates, so this is
     * safe to re-run after content changes.
     *
     * @param list<Document> $documents
     * @return int number of chunks written
     */
    public function ingest(array $documents): int
    {
        $chunks = [];
        foreach ($documents as $document) {
            if (! $document instanceof Document) {
                throw new RelayException('KnowledgeBase::ingest() expects a list of Relay\\DTO\\Document objects.');
            }
            foreach ($this->splitter->split($document) as $chunk) {
                $chunks[] = $chunk;
            }
        }

        if ($chunks === []) {
            return 0;
        }

        $texts = [];
        foreach ($chunks as $chunk) {
            $texts[] = $chunk->content;
        }

        $vectors = $this->embedder->embed($texts)->vectors;
        if (count($vectors) !== count($chunks)) {
            throw new RelayException(sprintf(
                'Embedding provider returned %d vectors for %d chunks.',
                count($vectors),
                count($chunks)
            ));
        }

        foreach ($chunks as $i => $chunk) {
            $source = isset($chunk->metadata['source']) && is_string($chunk->metadata['source'])
                ? $chunk->metadata['source']
                : $chunk->id();
            $chunkIndex = isset($chunk->metadata['chunk_index'])
                ? (int) $chunk->metadata['chunk_index']
                : $i;

            $id = sha1($this->index.'|'.$source.'|'.$chunkIndex);
            $this->store->upsert(
                $id,
                $vectors[$i],
                [
                    'index' => $this->index,
                    'text' => $chunk->content,
                    'metadata' => $chunk->metadata,
                ]
            );

            // Retain a keyword-indexable row with the same id for hybrid search.
            $this->documentRows[$id] = [
                'id' => $id,
                'score' => 0.0,
                'text' => $chunk->content,
                'metadata' => $chunk->metadata,
            ];
        }

        // Keep the keyword index in sync. add() is idempotent by id, so
        // re-adding all retained rows is safe and covers updates to existing
        // documents. When a durable store is configured, materialize and
        // persist the index right after ingestion so a later process can
        // restore it. Persistence failures never break ingestion itself.
        if ($this->bm25Store !== null) {
            if ($this->bm25Index === null) {
                $this->bm25Index = BM25Index::fromArray(
                    is_array($this->bm25Store->get($this->bm25Key)) ? $this->bm25Store->get($this->bm25Key) : [],
                    $this->bm25Options
                );
            }
            foreach ($this->documentRows as $row) {
                $this->bm25Index->add($row);
            }
            $this->persistBm25();
        } elseif ($this->bm25Index !== null) {
            foreach ($this->documentRows as $row) {
                $this->bm25Index->add($row);
            }
        }

        return count($chunks);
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
}
