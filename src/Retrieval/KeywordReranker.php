<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\Reranker;

/**
 * Zero-dependency local reranker: scores each candidate by how well its text
 * covers the query's keywords. Useful as a fallback when no hosted /rerank
 * endpoint is available, for offline testing, and for languages where a
 * cross-encoder is not deployed.
 *
 * Scoring is deliberately simple and deterministic:
 *   score = keyword coverage (0..1) + a small frequency bonus (0..0.1)
 * Coverage is the fraction of unique query tokens present in the text; the
 * bonus rewards repeated mentions but is capped so it cannot dominate.
 *
 * Tokenization needs no mbstring: strtolower() only touches ASCII (UTF-8
 * Chinese bytes are untouched), preg_match_all(.../u) splits Han characters
 * and ASCII words, and substr_count() counts byte sequences correctly for
 * both single Han characters and ASCII words.
 *
 * As with every Reranker, rows keep all fields; the original vector score is
 * moved to metadata['vector_score'] and `score` is replaced by the new score.
 */
final class KeywordReranker implements Reranker
{
    public function rerank(string $query, array $results): array
    {
        if ($results === []) {
            return [];
        }

        $tokens = self::tokens($query);
        if ($tokens === []) {
            return $results;
        }

        $scored = [];
        foreach ($results as $position => $row) {
            $text = isset($row['text']) && is_string($row['text']) ? strtolower($row['text']) : '';

            $hits = 0;
            $total = 0;
            foreach ($tokens as $token) {
                $count = substr_count($text, $token);
                if ($count > 0) {
                    $hits++;
                }
                $total += $count;
            }

            $coverage = $hits / count($tokens);
            $frequencyBonus = min($total, 20) / 20 * 0.1;
            $score = round($coverage + $frequencyBonus, 6);

            $original = isset($row['score']) ? $row['score'] : 0.0;
            $metadata = isset($row['metadata']) && is_array($row['metadata']) ? $row['metadata'] : [];
            $metadata['vector_score'] = $original;

            $row['score'] = $score;
            $row['metadata'] = $metadata;

            // Keep the original position for a stable tie-break.
            $scored[] = ['position' => $position, 'row' => $row, 'score' => $score];
        }

        usort($scored, static function (array $a, array $b): int {
            if ($a['score'] === $b['score']) {
                return $a['position'] <=> $b['position'];
            }

            return $a['score'] > $b['score'] ? -1 : 1;
        });

        return array_map(static function (array $entry): array {
            return $entry['row'];
        }, $scored);
    }

    /**
     * Unique, lower-cased query tokens: individual Han characters and ASCII
     * words/numbers. Empty when the query has no usable keywords.
     *
     * @return list<string>
     */
    private static function tokens(string $query): array
    {
        $lower = strtolower($query);
        if (preg_match_all('/[\p{Han}]|[a-z0-9]+/u', $lower, $matches) === false) {
            return [];
        }

        $unique = array_values(array_unique($matches[0]));

        return array_values(array_filter($unique, static function (string $token): bool {
            return $token !== '';
        }));
    }
}
