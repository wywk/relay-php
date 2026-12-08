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
        $expectedBySource = [];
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
            }
        }

        if ($chunks === []) {
            $this->removeStaleChunks($expectedBySource);
            if ($this->bm25Store !== null && $this->bm25Index !== null) {
                $this->persistBm25();
            }
            return 0;
        }

        $texts = [];
        foreach ($chunks as $entry) {
            $texts[] = $entry['document']->content;
        }

        $vectors = $this->embedder->embed($texts)->vectors;
        if (count($vectors) !== count($chunks)) {
            throw new RelayException(sprintf(
                'Embedding provider returned %d vectors for %d chunks.',
                count($vectors),
                count($chunks)
            ));
        }

        foreach ($chunks as $i => $entry) {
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

        // Re-ingesting a shorter document must remove chunks that no longer
        // exist. With a durable BM25 store this also works after a restart;
        // without one, cleanup is limited to rows seen by this process.
        $this->removeStaleChunks($expectedBySource);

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

        return count($chunks);
    }

    /**
     * @param array<string, array<string, true>> $expectedBySource
     */
    private function removeStaleChunks(array $expectedBySource): void
    {
        if ($expectedBySource === []) {
            return;
        }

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
            }
        }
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
}
