<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Exceptions\RelayException;

/**
 * Pure-PHP BM25 keyword index — the complementary half of hybrid retrieval.
 *
 * Vector search understands meaning but fumbles exact tokens: product codes,
 * numbers, IDs and rare proper nouns. BM25 is the opposite — it excels at
 * exact keyword matches. Running both and fusing with RRF (see
 * HybridRetriever) covers both failure modes with zero third-party deps.
 *
 * Input rows are the standard retrieval rows used across the RAG chain:
 *   {id: string, score: float, text: string, metadata: array}
 * Only `id`, `text` and `metadata` matter here; `score` is ignored and replaced
 * by the BM25 score on search. Feeding KnowledgeBase::documents() gives rows
 * whose ids match the vector store, so RRF can dedupe by id correctly.
 *
 * Tokenization needs no mbstring: strtolower() only touches ASCII (UTF-8
 * Chinese bytes are untouched), preg_match_all(.../u) splits Han characters
 * and ASCII words/numbers, so Chinese and English both work.
 *
 * Okapi BM25 with the classic k1/b defaults:
 *   idf  = ln(1 + (N - df + 0.5) / (df + 0.5))
 *   tf   = (f * (k1 + 1)) / (f + k1 * (1 - b + b * len / avgLen))
 *   score = Σ idf * tf
 */
final class BM25Index
{
    /** @var float */
    private float $k1;

    /** @var float */
    private float $b;

    /** @var array<string, array{id: string, text: string, metadata: array<string, mixed>, tokens: list<string>}> */
    private array $docs = [];

    /** @var array<string, int> token => document frequency */
    private array $df = [];

    private int $totalTokens = 0;

    /**
     * @param list<array{id: string, text: string, metadata: array<string, mixed>, score?: float}> $rows
     * @param array<string, mixed> $options k1 (default 1.5), b (default 0.75)
     */
    public function __construct(array $rows = [], array $options = [])
    {
        $this->k1 = isset($options['k1']) ? (float) $options['k1'] : 1.5;
        $this->b = isset($options['b']) ? max(0.0, min(1.0, (float) $options['b'])) : 0.75;

        foreach ($rows as $row) {
            $this->add($row);
        }
    }

    /**
     * Add/replace one document. Re-adding the same id replaces it so the index
     * stays consistent with an overwriting vector store.
     *
     * @param array{id: string, text: string, metadata: array<string, mixed>, score?: float} $row
     */
    public function add(array $row): void
    {
        $id = isset($row['id']) ? (string) $row['id'] : '';
        if ($id === '') {
            throw new RelayException('BM25Index: a row must have a non-empty "id".');
        }

        $text = isset($row['text']) && is_string($row['text']) ? $row['text'] : '';
        $metadata = isset($row['metadata']) && is_array($row['metadata']) ? $row['metadata'] : [];
        $tokens = self::tokens($text);

        if (isset($this->docs[$id])) {
            // Remove the old document's contribution from df/totals.
            foreach (array_count_values($this->docs[$id]['tokens']) as $token => $count) {
                if (isset($this->df[$token])) {
                    $this->df[$token]--;
                    if ($this->df[$token] <= 0) {
                        unset($this->df[$token]);
                    }
                }
            }
            $this->totalTokens -= count($this->docs[$id]['tokens']);
        }

        $this->docs[$id] = ['id' => $id, 'text' => $text, 'metadata' => $metadata, 'tokens' => $tokens];
        $this->totalTokens += count($tokens);

        foreach (array_keys(array_count_values($tokens)) as $token) {
            $this->df[$token] = ($this->df[$token] ?? 0) + 1;
        }
    }

    /**
     * @return list<array{id: string, score: float, text: string, metadata: array<string, mixed>}>
     */
    public function search(string $query, int $topK = 5): array
    {
        if ($this->docs === [] || $topK < 1) {
            return [];
        }

        $queryTokens = self::tokens($query);
        if ($queryTokens === []) {
            return [];
        }

        $n = count($this->docs);
        $avgLen = $this->totalTokens / $n;
        $queryTf = array_count_values($queryTokens);
        $scored = [];

        foreach ($this->docs as $doc) {
            $docLen = count($doc['tokens']);
            if ($docLen === 0) {
                continue;
            }
            $docTf = array_count_values($doc['tokens']);

            $score = 0.0;
            foreach ($queryTf as $token => $queryCount) {
                if (! isset($docTf[$token])) {
                    continue;
                }
                $df = $this->df[$token] ?? 0;
                $idf = log(1.0 + ($n - $df + 0.5) / ($df + 0.5));
                $f = (float) $docTf[$token];
                $tf = ($f * ($this->k1 + 1.0)) / ($f + $this->k1 * (1.0 - $this->b + $this->b * $docLen / $avgLen));
                $score += $idf * $tf * $queryCount;
            }

            if ($score <= 0.0) {
                continue;
            }

            $metadata = $doc['metadata'];
            $metadata['bm25_score'] = round($score, 6);

            $scored[] = [
                'id' => $doc['id'],
                'score' => round($score, 6),
                'text' => $doc['text'],
                'metadata' => $metadata,
            ];
        }

        usort($scored, static function (array $a, array $b): int {
            if ($a['score'] === $b['score']) {
                return strcmp($a['id'], $b['id']);
            }

            return $a['score'] > $b['score'] ? -1 : 1;
        });

        return array_slice($scored, 0, $topK);
    }

    public function count(): int
    {
        return count($this->docs);
    }

    /**
     * @return list<string>
     */
    private static function tokens(string $text): array
    {
        $lower = strtolower($text);
        if (preg_match_all('/[\p{Han}]|[a-z0-9]+/u', $lower, $matches) === false) {
            return [];
        }

        return array_values(array_filter($matches[0], static function (string $token): bool {
            return $token !== '';
        }));
    }
}
