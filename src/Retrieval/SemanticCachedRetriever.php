<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\EmbeddingProvider;
use Relay\Contracts\Retriever;
use Relay\Contracts\VectorStore;
use Relay\Exceptions\RelayException;

/**
 * Semantic cache decorator: embeds the query, finds the nearest cached query
 * in a VectorStore and returns its retrieval results when similarity reaches
 * a threshold. On a miss (or any embedding/vector-store failure) it falls
 * through to the wrapped Retriever and writes back the vector + results.
 *
 * Two safeguards that matter in production:
 *  - Options isolation: options are fingerprinted into the payload. A hit is
 *    only accepted when the fingerprint matches, so top_k=5 results never
 *    leak into a top_k=10 request.
 *  - Graceful degradation: embedding / vector-store errors never fail the
 *    caller — they are reported via on_semantic_error and the request goes
 *    straight to the inner retriever.
 *
 * Cache id is sha1(index . '|' . raw_query . '|' . options_fingerprint), so a
 * re-embed of the same query overwrites rather than duplicates the entry.
 */
final class SemanticCachedRetriever implements Retriever
{
    private Retriever $inner;
    private EmbeddingProvider $embedder;
    private VectorStore $store;

    private string $index;
    private float $threshold;
    private int $topK;
    private int $ttl;
    private bool $cacheEmpty;

    /** @var ?callable(string $index, string $id, float $score, string $query, array $results): void */
    private $onSemanticHit;

    /** @var ?callable(string $index, string $query, array $options): void */
    private $onSemanticMiss;

    /** @var ?callable(\Throwable $e): void */
    private $onSemanticError;

    /** @var array{hits: int, misses: int, writes: int, errors: int} */
    private array $stats = ['hits' => 0, 'misses' => 0, 'writes' => 0, 'errors' => 0];

    /**
     * @param array<string, mixed> $options index, threshold (0..1, default 0.92),
     *        top_k (default 1), ttl (seconds, default 300, 0 = no expiry),
     *        cache_empty (default false), on_semantic_hit / on_semantic_miss /
     *        on_semantic_error callables.
     */
    public function __construct(
        Retriever $inner,
        EmbeddingProvider $embedder,
        $store,
        array $options = []
    ) {
        if (! $store instanceof VectorStore) {
            throw new RelayException(
                'SemanticCachedRetriever: "store" must implement Relay\Contracts\VectorStore.'
            );
        }

        $this->inner = $inner;
        $this->embedder = $embedder;
        $this->store = $store;
        $this->index = isset($options['index']) && is_string($options['index']) && $options['index'] !== ''
            ? $options['index']
            : 'default';
        $this->threshold = isset($options['threshold']) ? max(0.0, min(1.0, (float) $options['threshold'])) : 0.92;
        $this->topK = isset($options['top_k']) ? max(1, (int) $options['top_k']) : 1;
        $this->ttl = isset($options['ttl']) ? max(0, (int) $options['ttl']) : 300;
        $this->cacheEmpty = $options['cache_empty'] ?? false;
        $this->onSemanticHit = isset($options['on_semantic_hit']) && is_callable($options['on_semantic_hit'])
            ? $options['on_semantic_hit']
            : null;
        $this->onSemanticMiss = isset($options['on_semantic_miss']) && is_callable($options['on_semantic_miss'])
            ? $options['on_semantic_miss']
            : null;
        $this->onSemanticError = isset($options['on_semantic_error']) && is_callable($options['on_semantic_error'])
            ? $options['on_semantic_error']
            : null;
    }

    public function retrieve(string $query, array $options = []): array
    {
        $fingerprint = self::fingerprint($options);
        $id = sha1($this->index.'|'.$query.'|'.$fingerprint);

        try {
            $vector = $this->embedder->embed([$query])->first();
            if ($vector === null) {
                throw new RelayException('Embedding provider returned no vector.');
            }

            $matches = $this->store->search($vector, $this->topK, $this->threshold);
            foreach ($matches as $match) {
                $payload = isset($match['payload']) && is_array($match['payload']) ? $match['payload'] : [];
                if (($payload['options_fp'] ?? null) !== $fingerprint) {
                    continue;
                }
                if (! isset($payload['results']) || ! is_array($payload['results'])) {
                    continue;
                }
                if ($this->isExpired($payload)) {
                    $this->store->delete((string) ($match['id'] ?? ''));
                    continue;
                }

                $this->stats['hits']++;
                if ($this->onSemanticHit !== null) {
                    ($this->onSemanticHit)(
                        $this->index,
                        (string) ($match['id'] ?? ''),
                        (float) ($match['score'] ?? 0.0),
                        $query,
                        $payload['results']
                    );
                }

                return $payload['results'];
            }
        } catch (\Throwable $e) {
            // Embedding or vector-store failure must never break the answer.
            $this->stats['errors']++;
            if ($this->onSemanticError !== null) {
                try {
                    ($this->onSemanticError)($e);
                } catch (\Throwable $ignored) {
                    // A broken error hook must not mask the original failure.
                }
            }

            return $this->inner->retrieve($query, $options);
        }

        $this->stats['misses']++;
        if ($this->onSemanticMiss !== null) {
            ($this->onSemanticMiss)($this->index, $query, $options);
        }

        $results = $this->inner->retrieve($query, $options);

        if ($results !== [] || $this->cacheEmpty) {
            try {
                $this->store->upsert($id, $vector, [
                    'results' => $results,
                    'options_fp' => $fingerprint,
                    'query' => $query,
                    'written_at' => time(),
                ]);
                $this->stats['writes']++;
            } catch (\Throwable $e) {
                $this->stats['errors']++;
                if ($this->onSemanticError !== null) {
                    try {
                        ($this->onSemanticError)($e);
                    } catch (\Throwable $ignored) {
                    }
                }
            }
        }

        return $results;
    }

    /**
     * Drop cached vectors managed by this instance. With a VectorStore that
     * shares a backend (e.g. Milvus) this clears only what the store scopes.
     */
    public function invalidate(): void
    {
        $this->store->clear();
    }

    /**
     * @return array{hits: int, misses: int, writes: int, errors: int, hit_rate: float}
     */
    public function getStats(): array
    {
        $lookups = $this->stats['hits'] + $this->stats['misses'];

        return $this->stats + [
            'hit_rate' => $lookups === 0 ? 0.0 : round($this->stats['hits'] / $lookups, 4),
        ];
    }

    public function index(): string
    {
        return $this->index;
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function fingerprint(array $options): string
    {
        ksort($options);

        return sha1(json_encode($options));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function isExpired(array $payload): bool
    {
        if ($this->ttl === 0) {
            return false;
        }

        $writtenAt = isset($payload['written_at']) ? (int) $payload['written_at'] : 0;

        return $writtenAt === 0 || (time() - $writtenAt) > $this->ttl;
    }
}
