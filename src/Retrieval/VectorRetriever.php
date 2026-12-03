<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\EmbeddingProvider;
use Relay\Contracts\Retriever;
use Relay\Contracts\VectorStore;
use Relay\Exceptions\RelayException;

/**
 * A Retriever backed by an EmbeddingProvider + VectorStore.
 *
 * This is the "query side" of a knowledge base: embed the question, search
 * the vector store, and return flat result rows that Prompt/AI can assemble
 * into context. It deliberately implements the same Retriever contract as the
 * cache decorators, so you can stack caching around it:
 *
 *   RelayFactory::cachedRetriever(['inner' => $vectorRetriever, ...]);
 */
final class VectorRetriever implements Retriever
{
    /** @var EmbeddingProvider */
    private EmbeddingProvider $embedder;

    /** @var VectorStore */
    private VectorStore $store;

    /** @var int */
    private int $topK;

    /** @var float */
    private float $minScore;

    /** @var string */
    private string $index;

    public function __construct(
        EmbeddingProvider $embedder,
        VectorStore $store,
        int $topK = 5,
        float $minScore = 0.0,
        string $index = 'default'
    ) {
        if ($topK < 1) {
            throw new RelayException('VectorRetriever: top_k must be at least 1.');
        }

        $this->embedder = $embedder;
        $this->store = $store;
        $this->topK = $topK;
        $this->minScore = $minScore;
        $this->index = $index;
    }

    /**
     * @param array<string, mixed> $options top_k / min_score override the defaults
     * @return list<array{id: string, score: float, text: string, metadata: array<string, mixed>}>
     */
    public function retrieve(string $query, array $options = []): array
    {
        $topK = isset($options['top_k']) ? max(1, (int) $options['top_k']) : $this->topK;
        $minScore = isset($options['min_score']) ? (float) $options['min_score'] : $this->minScore;

        $vector = $this->embedder->embed([$query])->first();
        if ($vector === null || $vector === []) {
            return [];
        }

        // Over-fetch when index isolation is in play, so filtering still
        // leaves enough rows to fill top_k.
        $fetch = $this->index === '' ? $topK : min($topK * 4, 100);
        $hits = $this->store->search($vector, $fetch, $minScore);

        $results = [];
        foreach ($hits as $hit) {
            $payload = isset($hit['payload']) && is_array($hit['payload']) ? $hit['payload'] : [];

            if ($this->index !== '' && isset($payload['index']) && $payload['index'] !== $this->index) {
                continue;
            }

            $results[] = [
                'id' => isset($hit['id']) ? (string) $hit['id'] : '',
                'score' => isset($hit['score']) ? (float) $hit['score'] : 0.0,
                'text' => isset($payload['text']) && is_string($payload['text']) ? $payload['text'] : '',
                'metadata' => isset($payload['metadata']) && is_array($payload['metadata'])
                    ? $payload['metadata']
                    : [],
            ];

            if (count($results) >= $topK) {
                break;
            }
        }

        return $results;
    }
}
