<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\Retriever;

/**
 * Retriever decorator that rewrites the query before delegating to an inner
 * retriever. Consumes a "history" option (list of {role, content} turns) to
 * make follow-up questions standalone. Graceful degradation: if the rewriter
 * throws (LLM down, timeout, empty output), the ORIGINAL query is used and the
 * error is reported via on_rewrite_error — rewriting must never break search.
 *
 * The rewritten query is exposed via lastQuery() for logging/debugging.
 */
final class RewritingRetriever implements Retriever
{
    private Retriever $inner;
    private QueryRewriter $rewriter;
    /** @var ?callable(\Throwable): void */
    private $onError;

    private ?string $lastQuery = null;
    private bool $lastRewritten = false;

    /** @var array{rewrites: int, degraded: int} */
    private array $stats = ['rewrites' => 0, 'degraded' => 0];

    /**
     * @param array<string, mixed> $options on_rewrite_error callable
     */
    public function __construct(Retriever $inner, QueryRewriter $rewriter, array $options = [])
    {
        $this->inner = $inner;
        $this->rewriter = $rewriter;
        $this->onError = isset($options['on_rewrite_error']) && is_callable($options['on_rewrite_error'])
            ? $options['on_rewrite_error']
            : null;
    }

    /**
     * Options: "history" (conversation turns), forwarded to inner otherwise.
     * @return list<array<string, mixed>>
     */
    public function retrieve(string $query, array $options = []): array
    {
        $history = isset($options['history']) && is_array($options['history']) ? $options['history'] : [];
        $innerOptions = $options;
        unset($innerOptions['history']);

        $this->lastRewritten = false;
        $effectiveQuery = $query;
        if ($history !== []) {
            try {
                $effectiveQuery = $this->rewriter->rewrite($query, $history);
                $this->lastRewritten = true;
                $this->stats['rewrites']++;
            } catch (\Throwable $e) {
                $this->stats['degraded']++;
                $this->reportError($e);
                $effectiveQuery = $query;
            }
        }

        $this->lastQuery = $effectiveQuery;

        return $this->inner->retrieve($effectiveQuery, $innerOptions);
    }

    /** The query actually sent to the inner retriever on the last call. */
    public function lastQuery(): ?string
    {
        return $this->lastQuery;
    }

    public function wasRewritten(): bool
    {
        return $this->lastRewritten;
    }

    /** @return array{rewrites: int, degraded: int} */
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
            // A broken error hook must not mask the degradation.
        }
    }
}
