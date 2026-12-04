<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\Retriever;
use Relay\Contracts\Reranker;
use Relay\Exceptions\RelayException;

/**
 * Reranking decorator: over-fetches candidates from the inner Retriever,
 * re-scores them with a Reranker, and returns the best `top_k` in relevance
 * order. Vector search is a fast first-stage recall; this is the accurate
 * second stage that lifts the chunks actually fed into the prompt.
 *
 * Designed to stack cleanly with the cache decorators. Because it implements
 * the same Retriever contract, the recommended chain is:
 *
 *   RelayFactory::rerankingRetriever([...])  // accurate ranking
 *   -> wrapped by RelayFactory::cachedRetriever([...]) // cache the ranked result
 *
 * Putting the cache on the outside means a cache hit returns already-reranked
 * results and never pays for a per-call hosted rerank endpoint again.
 *
 * Graceful degradation: if the reranker throws, times out, or returns an
 * empty list, the original vector ranking (first top_k candidates) is
 * returned and the error is reported via on_rerank_error — a broken reranker
 * must never take down question answering.
 */
final class RerankingRetriever implements Retriever
{
    private Retriever $inner;
    private Reranker $reranker;

    private int $topK;
    private int $overFetch;

    /** @var ?callable(\Throwable $e): void */
    private $onError;

    /** @var array{reranks: int, degraded: int} */
    private array $stats = ['reranks' => 0, 'degraded' => 0];

    /**
     * @param array<string, mixed> $options top_k (default 5), over_fetch
     *        (default 4, 0/1 disables over-fetching), on_rerank_error callable.
     */
    public function __construct(Retriever $inner, Reranker $reranker, array $options = [])
    {
        $topK = isset($options['top_k']) ? (int) $options['top_k'] : 5;
        if ($topK < 1) {
            throw new RelayException('RerankingRetriever: top_k must be at least 1.');
        }

        $this->inner = $inner;
        $this->reranker = $reranker;
        $this->topK = $topK;
        $this->overFetch = isset($options['over_fetch']) ? max(0, (int) $options['over_fetch']) : 4;
        $this->onError = isset($options['on_rerank_error']) && is_callable($options['on_rerank_error'])
            ? $options['on_rerank_error']
            : null;
    }

    /**
     * @param array<string, mixed> $options top_k overrides the default
     * @return list<array{id: string, score: float, text: string, metadata: array<string, mixed>}>
     */
    public function retrieve(string $query, array $options = []): array
    {
        $topK = isset($options['top_k']) ? max(1, (int) $options['top_k']) : $this->topK;
        $fetchK = $this->overFetch > 1 ? max($topK, $topK * $this->overFetch) : $topK;

        $innerOptions = $options;
        $innerOptions['top_k'] = $fetchK;
        $candidates = $this->inner->retrieve($query, $innerOptions);

        if ($candidates === []) {
            return [];
        }

        try {
            $ranked = $this->reranker->rerank($query, $candidates);
            if ($ranked === []) {
                throw new RelayException('Reranker returned an empty result set.');
            }

            $this->stats['reranks']++;

            return array_slice($ranked, 0, $topK);
        } catch (\Throwable $e) {
            $this->stats['degraded']++;
            $this->reportError($e);

            return array_slice($candidates, 0, $topK);
        }
    }

    /**
     * @return array{reranks: int, degraded: int}
     */
    public function getStats(): array
    {
        return $this->stats;
    }

    private function reportError(\Throwable $e): void
    {
        if ($this->onError === null) {
            return;
        }
        try {
            ($this->onError)($e);
        } catch (\Throwable $ignored) {
            // A broken error hook must not mask the original degradation.
        }
    }
}
