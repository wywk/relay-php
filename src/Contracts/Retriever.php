<?php

declare(strict_types=1);

namespace Relay\Contracts;

/**
 * A retrieval source (knowledge base search, vector store, database lookup,
 * any RAG upstream). CachedRetriever wraps any Retriever to add normalization
 * and result caching, so repeated or near-duplicate queries never hit the
 * upstream twice.
 *
 * Implementations must be deterministic for cacheability: the same query
 * and options should return the same results within the cache TTL.
 */
interface Retriever
{
    /**
     * @param  string  $query   the raw user query
     * @param  array<string, mixed>  $options  backend-specific options
     *         (e.g. 'filters', 'top_k', 'index'). They participate in the
     *         cache key, so changing them changes the cache entry.
     * @return list<array<string, mixed>>  retrieval results (chunks/hits)
     */
    public function retrieve(string $query, array $options = []): array;
}
