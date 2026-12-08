<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\Retriever;
use Relay\Exceptions\RelayException;

/**
 * Retriever decorator that filters retrieved rows by metadata.
 *
 * Because filtering removes rows, it over-fetches from the inner retriever
 * first, applies the predicate, then truncates to top_k — so a restrictive
 * filter still returns as many rows as requested when the corpus allows it.
 *
 * The "where" filter is accepted both as a constructor default and as a
 * per-call option (per-call wins). Accepted shapes:
 *   - assoc array: ['category' => 'faq', 'lang' => 'zh']  (exact metadata match)
 *   - callable: fn(array $metadata, array $row): bool
 *
 * Pure PHP, zero dependency, works with ANY Retriever (vector, hybrid, rerank,
 * cached) since it filters the flat result rows they all return.
 */
final class MetadataFilterRetriever implements Retriever
{
    private Retriever $inner;
    /** @var array<string, mixed>|callable|null */
    private $where;
    private int $topK;
    private int $overFetch;

    /**
     * @param array<string, mixed> $options top_k (default 5), over_fetch
     *        (default 4), where (default filter)
     */
    public function __construct(Retriever $inner, array $options = [])
    {
        $topK = isset($options['top_k']) ? (int) $options['top_k'] : 5;
        if ($topK < 1) {
            throw new RelayException('MetadataFilterRetriever: top_k must be at least 1.');
        }
        $this->inner = $inner;
        $this->topK = $topK;
        $this->overFetch = isset($options['over_fetch']) ? max(0, (int) $options['over_fetch']) : 4;
        $this->where = isset($options['where']) && (is_array($options['where']) || is_callable($options['where']))
            ? $options['where']
            : null;
    }

    /**
     * @param array<string, mixed> $options top_k / where / where overrides
     * @return list<array<string, mixed>>
     */
    public function retrieve(string $query, array $options = []): array
    {
        $topK = isset($options['top_k']) ? max(1, (int) $options['top_k']) : $this->topK;
        $where = array_key_exists('where', $options) ? $options['where'] : $this->where;
        $innerOptions = $options;
        unset($innerOptions['where']);

        $fetchK = $this->overFetch > 1 ? max($topK, $topK * $this->overFetch) : $topK;
        $innerOptions['top_k'] = $fetchK;
        $rows = $this->inner->retrieve($query, $innerOptions);

        if ($where === null || (! is_array($where) && ! is_callable($where))) {
            return array_slice($rows, 0, $topK);
        }

        $kept = [];
        foreach ($rows as $row) {
            $metadata = isset($row['metadata']) && is_array($row['metadata']) ? $row['metadata'] : [];
            if (self::matches($where, $metadata, $row)) {
                $kept[] = $row;
                if (count($kept) >= $topK) {
                    break;
                }
            }
        }

        return $kept;
    }

    /**
     * @param array<string, mixed>|callable $where
     * @param array<string, mixed> $metadata
     * @param array<string, mixed> $row
     */
    private static function matches($where, array $metadata, array $row): bool
    {
        if (is_callable($where)) {
            return (bool) $where($metadata, $row);
        }
        foreach ($where as $key => $value) {
            if (! array_key_exists($key, $metadata) || $metadata[$key] !== $value) {
                return false;
            }
        }

        return true;
    }
}
