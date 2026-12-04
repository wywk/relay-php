<?php

declare(strict_types=1);

namespace Relay\Contracts;

/**
 * A reranker (cross-encoder / second-stage scorer) for retrieval results.
 *
 * Vector search is a fast first-stage recall; a reranker scores each candidate
 * jointly with the query and produces a more accurate ordering. Implementations
 * may call a hosted /rerank endpoint (Cohere, SiliconFlow bge-reranker, Baidu,
 * any OpenAI-compatible rerank API) or score locally with zero dependencies.
 *
 * The input and output are the standard flat result rows used across the RAG
 * chain: list<array{id: string, score: float, text: string, metadata: array}>.
 * A reranker must NOT drop or rename fields — it only reorders and rewrites
 * `score` (the new relevance), leaving the original vector score available to
 * the caller under metadata['vector_score'].
 */
interface Reranker
{
    /**
     * @param  list<array{id: string, score: float, text: string, metadata: array<string, mixed>}>  $results
     * @return list<array{id: string, score: float, text: string, metadata: array<string, mixed>}>
     */
    public function rerank(string $query, array $results): array;
}
