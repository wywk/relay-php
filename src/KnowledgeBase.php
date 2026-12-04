<?php

declare(strict_types=1);

namespace Relay;

use Relay\Contracts\EmbeddingProvider;
use Relay\Contracts\TextSplitter;
use Relay\Contracts\VectorStore;
use Relay\DTO\Document;
use Relay\Exceptions\RelayException;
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

    /**
     * Standard retrieval rows retained for BM25 / hybrid indexing. Ids match
     * the vector store ids so RRF can dedupe by id across both stages.
     *
     * @var list<array{id: string, score: float, text: string, metadata: array<string, mixed>}>
     */
    private array $documentRows = [];

    public function __construct(
        EmbeddingProvider $embedder,
        VectorStore $store,
        ?TextSplitter $splitter = null,
        string $index = 'default',
        int $topK = 5,
        float $minScore = 0.01
    ) {
        $this->embedder = $embedder;
        $this->store = $store;
        $this->splitter = $splitter ?? new CharacterTextSplitter();
        $this->index = $index;
        $this->topK = $topK;
        $this->minScore = $minScore;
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

        return count($chunks);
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
