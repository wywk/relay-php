<?php

declare(strict_types=1);

namespace Relay\Contracts;

/**
 * Vector storage contract for semantic caching and similarity search.
 *
 * Implementations must return results ordered by DESCENDING similarity
 * (1.0 = identical), so a single threshold semantics works across backends:
 * Milvus COSINE distances are converted to similarity, in-memory stores
 * return cosine similarity directly.
 */
interface VectorStore
{
    /**
     * Insert or replace a vector together with its payload.
     *
     * @param string $id stable identifier of the entry
     * @param list<float> $vector
     * @param array<string, mixed> $payload arbitrary data returned on a hit
     */
    public function upsert(string $id, array $vector, array $payload): void;

    /**
     * Find at most $topK entries whose similarity to $vector is >= $minScore,
     * ordered by descending similarity.
     *
     * @param list<float> $vector
     * @return list<array{id: string, score: float, payload: array<string, mixed>}>
     */
    public function search(array $vector, int $topK, float $minScore): array;

    public function delete(string $id): void;

    /**
     * Remove every vector managed by this store. Implementations sharing a
     * backend with other systems must scope this to their own namespace.
     */
    public function clear(): void;
}
