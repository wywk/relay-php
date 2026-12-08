<?php

declare(strict_types=1);

namespace Relay\Observability;

use Relay\Contracts\CacheStore;
use Relay\Contracts\TraceSink;
use Relay\Retrieval\ArrayCache;

/**
 * Aggregates finished CallTraces into rolling metrics held in a CacheStore.
 * Implements TraceSink so it can be registered directly via onTrace().
 *
 * Per provider/model key it tracks: calls, failures, fallbacks, cache hits,
 * token totals, cache-hit tokens, reasoning tokens and a bounded latency
 * sample for p50/p95. All math is integer/float only — zero dependencies.
 * Reads and writes are a plain get → mutate → set, so on a shared backend
 * (Redis) concurrent workers may lose a few increments; acceptable for
 * observability, not for billing (use CostEstimator + a real ledger there).
 */
final class UsageMeter implements TraceSink
{
    private CacheStore $store;
    private string $key;
    private int $sampleSize;

    public function __construct(?CacheStore $store = null, string $key = 'relay:metrics', int $sampleSize = 200)
    {
        $this->store = $store ?? new ArrayCache();
        $this->key = $key;
        $this->sampleSize = max(1, $sampleSize);
    }

    public function write(CallTrace $trace): void
    {
        // Only completed calls produce meaningful metrics.
        if ($trace->status !== 'ok' && $trace->status !== 'failed') {
            return;
        }

        $data = $this->store->get($this->key);
        if (! is_array($data)) {
            $data = [];
        }

        $provider = $trace->providerUsed ?? 'unknown';
        $model = $trace->model ?? 'unknown';
        $group = $provider.'|'.$model;

        if (! isset($data[$group]) || ! is_array($data[$group])) {
            $data[$group] = $this->emptyGroup();
        }

        $row = &$data[$group];
        $row['calls']++;
        if ($trace->status === 'failed') {
            $row['failures']++;
        }
        if ($trace->fellBack()) {
            $row['fallbacks']++;
        }
        $row['retries'] += $trace->failureCount();
        if ($trace->circuitSkipCount() > 0) {
            $row['circuit_skips'] += $trace->circuitSkipCount();
        }

        $usage = $trace->usage;
        if ($usage !== null) {
            $row['prompt_tokens'] += $usage->promptTokens;
            $row['completion_tokens'] += $usage->completionTokens;
            $row['total_tokens'] += $usage->totalTokens;
            $row['cached_tokens'] += $usage->cachedTokens;
            $row['cache_write_tokens'] += $usage->cacheWriteTokens;
            $row['reasoning_tokens'] += $usage->reasoningTokens;
            if ($usage->hasCacheMetrics()) {
                $row['cache_hit_calls']++;
            }
        }

        $elapsed = $trace->totalMs();
        $row['latency_ms_sum'] += $elapsed;
        $row['latency_samples'][] = $elapsed;
        if (count($row['latency_samples']) > $this->sampleSize) {
            $row['latency_samples'] = array_slice($row['latency_samples'], -$this->sampleSize);
        }
        unset($row);

        $this->store->set($this->key, $data);
    }

    /**
     * Snapshot of all groups with derived averages / percentiles.
     *
     * @return array<string, array<string, mixed>>
     */
    public function snapshot(): array
    {
        $data = $this->store->get($this->key);
        if (! is_array($data)) {
            return [];
        }

        $out = [];
        foreach ($data as $group => $row) {
            if (! is_array($row)) {
                continue;
            }
            $calls = (int) ($row['calls'] ?? 0);
            $samples = isset($row['latency_samples']) && is_array($row['latency_samples'])
                ? $row['latency_samples']
                : [];
            sort($samples);
            $out[$group] = [
                'calls' => $calls,
                'failures' => (int) ($row['failures'] ?? 0),
                'fallbacks' => (int) ($row['fallbacks'] ?? 0),
                'retries' => (int) ($row['retries'] ?? 0),
                'circuit_skips' => (int) ($row['circuit_skips'] ?? 0),
                'cache_hit_calls' => (int) ($row['cache_hit_calls'] ?? 0),
                'prompt_tokens' => (int) ($row['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($row['completion_tokens'] ?? 0),
                'total_tokens' => (int) ($row['total_tokens'] ?? 0),
                'cached_tokens' => (int) ($row['cached_tokens'] ?? 0),
                'cache_write_tokens' => (int) ($row['cache_write_tokens'] ?? 0),
                'reasoning_tokens' => (int) ($row['reasoning_tokens'] ?? 0),
                'avg_latency_ms' => $calls > 0 ? round($row['latency_ms_sum'] / $calls, 2) : 0.0,
                'p50_latency_ms' => $this->percentile($samples, 0.50),
                'p95_latency_ms' => $this->percentile($samples, 0.95),
            ];
        }

        return $out;
    }

    public function reset(): void
    {
        $this->store->delete($this->key);
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyGroup(): array
    {
        return [
            'calls' => 0, 'failures' => 0, 'fallbacks' => 0, 'retries' => 0,
            'circuit_skips' => 0, 'cache_hit_calls' => 0,
            'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0,
            'cached_tokens' => 0, 'cache_write_tokens' => 0, 'reasoning_tokens' => 0,
            'latency_ms_sum' => 0, 'latency_samples' => [],
        ];
    }

    /**
     * @param list<int> $sorted
     */
    private function percentile(array $sorted, float $p): int
    {
        if ($sorted === []) {
            return 0;
        }
        $idx = (int) ceil($p * count($sorted)) - 1;
        $idx = max(0, min(count($sorted) - 1, $idx));

        return (int) $sorted[$idx];
    }
}
