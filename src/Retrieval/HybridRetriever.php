<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\Retriever;
use Relay\Exceptions\RelayException;

/**
 * Hybrid retriever: runs a semantic (vector) Retriever and a BM25 keyword
 * index in parallel, then fuses the two ranked lists with Reciprocal Rank
 * Fusion (RRF). Vector search handles meaning; BM25 handles exact tokens
 * (product codes, numbers, IDs, rare proper nouns). Neither alone covers both.
 *
 * RRF score(d) = Σ_over_lists  weight / (rrf_k + rank(d)),  rank starts at 1.
 * Rows are deduped by `id`: a document found by both lists accumulates both
 * contributions, which naturally promotes agreement. Fusion uses ranks, not
 * raw scores, so the two incomparable score scales never need normalization.
 *
 * Graceful degradation: if one stage throws, that list is dropped and the
 * other stage's results are returned unchanged — a broken embedder or an
 * empty keyword match never fails the whole retrieval. The error is reported
 * via on_hybrid_error. If both stages fail, an empty list is returned.
 *
 * Each returned row keeps the winning stage's id/text/metadata; `score` is the
 * RRF fusion score and the originals are exposed under
 * metadata['vector_score'] / metadata['bm25_score'] for debugging. Exact RRF
 * ties are broken by weighted min-max-normalised stage evidence, then by id.
 */
final class HybridRetriever implements Retriever
{
    private Retriever $vector;
    private BM25Index $bm25;

    private int $topK;
    private int $overFetch;
    private int $rrfK;
    private float $vectorWeight;
    private float $bm25Weight;

    /** @var ?callable(\Throwable $e, string $stage): void */
    private $onError;

    /** @var array{fusions: int, vector_only: int, bm25_only: int, empty: int} */
    private array $stats = ['fusions' => 0, 'vector_only' => 0, 'bm25_only' => 0, 'empty' => 0];

    /**
     * @param array<string, mixed> $options top_k (default 5), over_fetch
     *        (default 4), rrf_k (default 60), vector_weight / bm25_weight
     *        (default 1.0 each), on_hybrid_error callable.
     */
    public function __construct(Retriever $vector, BM25Index $bm25, array $options = [])
    {
        $topK = isset($options['top_k']) ? (int) $options['top_k'] : 5;
        if ($topK < 1) {
            throw new RelayException('HybridRetriever: top_k must be at least 1.');
        }

        $this->vector = $vector;
        $this->bm25 = $bm25;
        $this->topK = $topK;
        $this->overFetch = isset($options['over_fetch']) ? max(1, (int) $options['over_fetch']) : 4;
        $this->rrfK = isset($options['rrf_k']) ? max(1, (int) $options['rrf_k']) : 60;
        $this->vectorWeight = isset($options['vector_weight']) ? max(0.0, (float) $options['vector_weight']) : 1.0;
        $this->bm25Weight = isset($options['bm25_weight']) ? max(0.0, (float) $options['bm25_weight']) : 1.0;
        $this->onError = isset($options['on_hybrid_error']) && is_callable($options['on_hybrid_error'])
            ? $options['on_hybrid_error']
            : null;
    }

    /**
     * @param array<string, mixed> $options top_k overrides the default
     * @return list<array{id: string, score: float, text: string, metadata: array<string, mixed>}>
     */
    public function retrieve(string $query, array $options = []): array
    {
        $topK = isset($options['top_k']) ? max(1, (int) $options['top_k']) : $this->topK;
        $fetchK = $this->overFetch > 1 ? $topK * $this->overFetch : $topK;

        $vectorOptions = $options;
        $vectorOptions['top_k'] = $fetchK;

        $vectorRows = [];
        $vectorOk = true;
        try {
            $vectorRows = $this->vector->retrieve($query, $vectorOptions);
        } catch (\Throwable $e) {
            $vectorOk = false;
            $this->reportError($e, 'vector');
        }

        $bm25Rows = [];
        $bm25Ok = true;
        try {
            $bm25Rows = $this->bm25->search($query, $fetchK);
        } catch (\Throwable $e) {
            $bm25Ok = false;
            $this->reportError($e, 'bm25');
        }

        // Degradation: one stage down → return the healthy stage's top_k.
        if (! $vectorOk) {
            $this->stats['bm25_only']++;
            return array_slice($bm25Rows, 0, $topK);
        }
        if (! $bm25Ok) {
            $this->stats['vector_only']++;
            return array_slice($vectorRows, 0, $topK);
        }
        if ($vectorRows === [] && $bm25Rows === []) {
            $this->stats['empty']++;
            return [];
        }
        if ($vectorRows === []) {
            $this->stats['bm25_only']++;
            return array_slice($bm25Rows, 0, $topK);
        }
        if ($bm25Rows === []) {
            $this->stats['vector_only']++;
            return array_slice($vectorRows, 0, $topK);
        }

        $this->stats['fusions']++;

        return $this->fuse($vectorRows, $bm25Rows, $topK);
    }

    /**
     * @return array{fusions: int, vector_only: int, bm25_only: int, empty: int}
     */
    public function getStats(): array
    {
        return $this->stats;
    }

    /**
     * @param list<array<string, mixed>> $vectorRows
     * @param list<array<string, mixed>> $bm25Rows
     * @return list<array<string, mixed>>
     */
    private function fuse(array $vectorRows, array $bm25Rows, int $topK): array
    {
        $fused = []; // id => ['score' => float, 'row' => array, 'vector_score' => ?, 'bm25_score' => ?, 'tie_break' => float]
        $vectorEvidence = $this->normalizedEvidence($vectorRows);
        $bm25Evidence = $this->normalizedEvidence($bm25Rows);

        foreach ($vectorRows as $rank => $row) {
            $id = isset($row['id']) ? (string) $row['id'] : '';
            if ($id === '') {
                continue;
            }
            $contribution = $this->vectorWeight / ($this->rrfK + $rank + 1);
            if (! isset($fused[$id])) {
                $fused[$id] = [
                    'score' => 0.0,
                    'row' => $row,
                    'vector_score' => isset($row['score']) ? $row['score'] : 0.0,
                    'bm25_score' => isset($row['metadata']['bm25_score']) ? $row['metadata']['bm25_score'] : null,
                    'tie_break' => 0.0,
                ];
            }
            $fused[$id]['score'] += $contribution;
            $fused[$id]['tie_break'] += $this->vectorWeight * ($vectorEvidence[$id] ?? 0.0);
        }

        foreach ($bm25Rows as $rank => $row) {
            $id = isset($row['id']) ? (string) $row['id'] : '';
            if ($id === '') {
                continue;
            }
            $contribution = $this->bm25Weight / ($this->rrfK + $rank + 1);
            if (! isset($fused[$id])) {
                $fused[$id] = [
                    'score' => 0.0,
                    'row' => $row,
                    'vector_score' => isset($row['metadata']['vector_score']) ? $row['metadata']['vector_score'] : null,
                    'bm25_score' => isset($row['score']) ? $row['score'] : 0.0,
                    'tie_break' => 0.0,
                ];
            }
            $fused[$id]['score'] += $contribution;
            $fused[$id]['tie_break'] += $this->bm25Weight * ($bm25Evidence[$id] ?? 0.0);
            if ($fused[$id]['bm25_score'] === null && isset($row['score'])) {
                $fused[$id]['bm25_score'] = $row['score'];
            }
        }

        $list = array_values($fused);
        usort($list, static function (array $a, array $b): int {
            if (abs($a['score'] - $b['score']) < 1e-12) {
                if ($a['tie_break'] !== $b['tie_break']) {
                    return $a['tie_break'] > $b['tie_break'] ? -1 : 1;
                }
                return strcmp((string) ($a['row']['id'] ?? ''), (string) ($b['row']['id'] ?? ''));
            }

            return $a['score'] > $b['score'] ? -1 : 1;
        });

        $out = [];
        foreach (array_slice($list, 0, $topK) as $entry) {
            $row = $entry['row'];
            $metadata = isset($row['metadata']) && is_array($row['metadata']) ? $row['metadata'] : [];
            if ($entry['vector_score'] !== null) {
                $metadata['vector_score'] = $entry['vector_score'];
            }
            if ($entry['bm25_score'] !== null) {
                $metadata['bm25_score'] = $entry['bm25_score'];
            }
            $row['metadata'] = $metadata;
            $row['score'] = round($entry['score'], 8); // RRF fusion score
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Normalise one stage's raw scores to 0..1 for tie-breaking only. RRF
     * remains the primary score because vector and BM25 scales are not
     * comparable; this evidence merely avoids arbitrary id ordering when two
     * documents receive exactly the same fused rank contribution.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, float>
     */
    private function normalizedEvidence(array $rows): array
    {
        $scores = [];
        $min = null;
        $max = null;
        foreach ($rows as $row) {
            $id = isset($row['id']) ? (string) $row['id'] : '';
            $score = isset($row['score']) ? (float) $row['score'] : 0.0;
            if ($id === '') {
                continue;
            }
            $scores[$id] = $score;
            $min = $min === null ? $score : min($min, $score);
            $max = $max === null ? $score : max($max, $score);
        }

        if ($scores === [] || $min === null || $max === null) {
            return [];
        }
        if ($max <= $min) {
            return array_map(static function (): float { return 1.0; }, $scores);
        }

        $range = $max - $min;
        foreach ($scores as $id => $score) {
            $scores[$id] = ($score - $min) / $range;
        }

        return $scores;
    }

    private function reportError(\Throwable $e, string $stage): void
    {
        if ($this->onError === null) {
            return;
        }
        try {
            ($this->onError)($e, $stage);
        } catch (\Throwable $ignored) {
            // A broken error hook must not mask the original failure.
        }
    }
}
