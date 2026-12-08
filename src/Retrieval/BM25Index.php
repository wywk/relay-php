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
    private const SERIAL_VERSION = 2;

    /** @var float */
    private float $k1;

    /** @var float */
    private float $b;

    /** @var float bonus for an exact normalized phrase occurrence (0 disables it) */
    private float $phraseBoost;

    /** @var ?callable(string): list<string> */
    private $tokenizer;

    /** @var array<string, array{id: string, text: string, metadata: array<string, mixed>, tokens: list<string>}> */
    private array $docs = [];

    /** @var array<string, int> token => document frequency */
    private array $df = [];

    private int $totalTokens = 0;

    /**
     * @param list<array{id: string, text: string, metadata: array<string, mixed>, score?: float}> $rows
     * @param array<string, mixed> $options k1 (default 1.5), b (default 0.75),
     *        phrase_boost (default 0.15), tokenizer (optional
     *        callable(string): list<string>, default is Han unigrams +
     *        adjacent Han bigrams + ASCII words/numbers/identifiers)
     */
    public function __construct(array $rows = [], array $options = [])
    {
        $this->k1 = isset($options['k1']) ? (float) $options['k1'] : 1.5;
        $this->b = isset($options['b']) ? max(0.0, min(1.0, (float) $options['b'])) : 0.75;
        $this->phraseBoost = isset($options['phrase_boost'])
            ? max(0.0, (float) $options['phrase_boost'])
            : 0.15;
        $this->tokenizer = isset($options['tokenizer']) && is_callable($options['tokenizer'])
            ? $options['tokenizer']
            : null;

        foreach ($rows as $row) {
            $this->add($row);
        }
    }

    /**
     * Serialize the whole index so it can survive a process restart (e.g. in
     * a CacheStore). The tokenizer closure is NOT serializable and is omitted
     * — a restored index keeps the token arrays computed at build time, so an
     * identical tokenizer must be supplied when re-indexing new documents.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version' => self::SERIAL_VERSION,
            'k1' => $this->k1,
            'b' => $this->b,
            'phrase_boost' => $this->phraseBoost,
            'docs' => $this->docs,
            'df' => $this->df,
            'total_tokens' => $this->totalTokens,
        ];
    }

    /**
     * Rebuild from a previously serialized index. Future-compatible: an
     * unknown version falls back to a permissive best-effort restore rather
     * than throwing, so a version bump never breaks a running knowledge base.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options k1 / b / tokenizer overrides
     */
    public static function fromArray(array $data, array $options = []): self
    {
        $index = new self([], $options);

        if (isset($data['k1']) && is_numeric($data['k1'])) {
            $index->k1 = (float) $data['k1'];
        }
        if (isset($data['b']) && is_numeric($data['b'])) {
            $index->b = max(0.0, min(1.0, (float) $data['b']));
        }
        if (isset($data['phrase_boost']) && is_numeric($data['phrase_boost'])) {
            $index->phraseBoost = max(0.0, (float) $data['phrase_boost']);
        }

        $docs = isset($data['docs']) && is_array($data['docs']) ? $data['docs'] : [];
        foreach ($docs as $id => $doc) {
            if (! is_array($doc) || ! isset($doc['tokens']) || ! is_array($doc['tokens'])) {
                continue;
            }
            $index->docs[(string) $id] = [
                'id' => isset($doc['id']) ? (string) $doc['id'] : (string) $id,
                'text' => isset($doc['text']) && is_string($doc['text']) ? $doc['text'] : '',
                'metadata' => isset($doc['metadata']) && is_array($doc['metadata']) ? $doc['metadata'] : [],
                'tokens' => array_values(array_filter($doc['tokens'], 'is_string')),
            ];
        }

        $df = isset($data['df']) && is_array($data['df']) ? $data['df'] : [];
        foreach ($df as $token => $count) {
            if (is_int($count) || is_float($count)) {
                $index->df[(string) $token] = max(0, (int) $count);
            }
        }

        $index->totalTokens = isset($data['total_tokens']) && is_numeric($data['total_tokens'])
            ? max(0, (int) $data['total_tokens'])
            : 0;

        return $index;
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
        $tokens = $this->tokenize($text);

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
     * Remove one document and update document frequencies / length totals.
     * Returns false when the id did not exist.
     */
    public function delete(string $id): bool
    {
        if (! isset($this->docs[$id])) {
            return false;
        }

        foreach (array_count_values($this->docs[$id]['tokens']) as $token => $count) {
            if (isset($this->df[$token])) {
                $this->df[$token]--;
                if ($this->df[$token] <= 0) {
                    unset($this->df[$token]);
                }
            }
        }
        $this->totalTokens -= count($this->docs[$id]['tokens']);
        unset($this->docs[$id]);

        return true;
    }

    /**
     * Return standard retrieval rows for the indexed documents. Scores are
     * zero because BM25 scores are query-dependent.
     *
     * @return list<array{id: string, score: float, text: string, metadata: array<string, mixed>}>
     */
    public function rows(): array
    {
        $rows = [];
        foreach ($this->docs as $doc) {
            $rows[] = [
                'id' => $doc['id'],
                'score' => 0.0,
                'text' => $doc['text'],
                'metadata' => $doc['metadata'],
            ];
        }

        return $rows;
    }

    /**
     * @return list<array{id: string, score: float, text: string, metadata: array<string, mixed>}>
     */
    public function search(string $query, int $topK = 5): array
    {
        if ($this->docs === [] || $topK < 1) {
            return [];
        }

        $queryTokens = $this->tokenize($query);
        if ($queryTokens === []) {
            return [];
        }
        $queryPhrase = self::normalizePhrase($query);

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
            if ($this->phraseBoost > 0.0 && $queryPhrase !== ''
                && strpos(self::normalizePhrase($doc['text']), $queryPhrase) !== false) {
                $score += $this->phraseBoost;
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
    private function tokenize(string $text): array
    {
        if ($this->tokenizer !== null) {
            $tokens = ($this->tokenizer)($text);
            return array_values(array_filter(
                is_array($tokens) ? $tokens : [],
                static function ($token): bool { return is_string($token) && $token !== ''; }
            ));
        }

        return self::defaultTokens($text);
    }

    /**
     * @return list<string>
     */
    private static function defaultTokens(string $text): array
    {
        $lower = strtolower($text);
        $tokens = [];

        // Keep a hyphen/underscore identifier as one rare token (improves
        // exact order/model lookups), while also indexing its components so
        // partial queries such as "8891" still match.
        if (preg_match_all('/[a-z0-9]+(?:[-_][a-z0-9]+)*/u', $lower, $asciiMatches)) {
            foreach ($asciiMatches[0] as $term) {
                $tokens[] = $term;
                if (strpos($term, '-') !== false || strpos($term, '_') !== false) {
                    foreach (preg_split('/[-_]+/', $term, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                        $tokens[] = $part;
                    }
                }
            }
        }

        // Han unigrams preserve the historical recall; adjacent bigrams add
        // word-boundary signal without requiring jieba/mbstring.
        if (preg_match_all('/\p{Han}+/u', $lower, $hanMatches)) {
            foreach ($hanMatches[0] as $run) {
                $chars = preg_split('//u', $run, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                foreach ($chars as $char) {
                    $tokens[] = $char;
                }
                for ($i = 0, $n = count($chars) - 1; $i < $n; $i++) {
                    $tokens[] = $chars[$i].$chars[$i + 1];
                }
            }
        }

        return $tokens;
    }

    /**
     * Compact phrase form used only for the exact-occurrence bonus. Removing
     * punctuation/case makes "ORD-2024-8891" and "ord 2024 8891" comparable,
     * while strpos() remains byte-safe for exact UTF-8 substrings.
     */
    private static function normalizePhrase(string $text): string
    {
        $lower = strtolower($text);
        $normalized = preg_replace('/[^\p{Han}a-z0-9]+/u', '', $lower);

        return $normalized === false ? '' : $normalized;
    }
}
