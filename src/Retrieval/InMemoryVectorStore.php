<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\VectorStore;

/**
 * Dependency-free brute-force cosine vector store. Data lives in the current
 * PHP process only. Intended for offline tests, CLI scripts and single-process
 * / Swoole-resident workloads with a modest number of entries; for shared,
 * large-scale use prefer MilvusVectorStore.
 */
final class InMemoryVectorStore implements VectorStore
{
    /** @var array<string, array{vector: list<float>, payload: array<string, mixed>}> */
    private array $items = [];

    public function upsert(string $id, array $vector, array $payload): void
    {
        $this->items[$id] = ['vector' => array_values($vector), 'payload' => $payload];
    }

    public function search(array $vector, int $topK, float $minScore): array
    {
        $scored = [];
        foreach ($this->items as $id => $item) {
            $score = self::cosine($vector, $item['vector']);
            if ($score >= $minScore) {
                $scored[] = ['id' => $id, 'score' => $score, 'payload' => $item['payload']];
            }
        }

        usort($scored, static function (array $a, array $b): int {
            return $b['score'] <=> $a['score'];
        });

        return array_slice($scored, 0, max(0, $topK));
    }

    public function delete(string $id): void
    {
        unset($this->items[$id]);
    }

    public function clear(): void
    {
        $this->items = [];
    }

    /**
     * @param list<float> $a
     * @param list<float> $b
     */
    private static function cosine(array $a, array $b): float
    {
        $dot = $sumA = $sumB = 0.0;
        $length = min(count($a), count($b));
        for ($i = 0; $i < $length; $i++) {
            $dot += $a[$i] * $b[$i];
            $sumA += $a[$i] * $a[$i];
            $sumB += $b[$i] * $b[$i];
        }

        if ($sumA === 0.0 || $sumB === 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($sumA) * sqrt($sumB));
    }
}
