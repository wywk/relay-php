<?php

declare(strict_types=1);

namespace Relay\Evaluation;

use Relay\Exceptions\RelayException;

/**
 * The aggregate result of running an EvalSuite: per-case outcomes, summary
 * metrics (pass rate, per-check rates, cost, latency percentiles, token totals,
 * trace counters), a Markdown rendering and a baseline comparison.
 *
 * Reports serialize to plain JSON so a CI job can store today's run and pass
 * it back next time via `compare()`.
 */
final class EvalReport
{
    /** @var string */
    public string $suite;

    /** @var list<EvalCaseResult> */
    public array $results;

    /** @var string ISO-8601 UTC timestamp */
    public string $generatedAt;

    /**
     * @param list<EvalCaseResult> $results
     */
    public function __construct(string $suite, array $results = [], ?string $generatedAt = null)
    {
        $validated = [];
        foreach (array_values($results) as $i => $result) {
            if (! $result instanceof EvalCaseResult) {
                throw new RelayException(sprintf('EvalReport result #%d must be an EvalCaseResult instance.', $i));
            }
            $validated[] = $result;
        }

        $this->suite = $suite;
        $this->results = $validated;
        $this->generatedAt = $generatedAt ?? gmdate('c');
    }

    public function find(string $caseId): ?EvalCaseResult
    {
        foreach ($this->results as $result) {
            if ($result->id === $caseId) {
                return $result;
            }
        }

        return null;
    }

    public function total(): int
    {
        return count($this->results);
    }

    public function passed(): int
    {
        $n = 0;
        foreach ($this->results as $result) {
            if ($result->passed) {
                $n++;
            }
        }

        return $n;
    }

    public function failed(): int
    {
        return $this->total() - $this->passed();
    }

    public function errors(): int
    {
        $n = 0;
        foreach ($this->results as $result) {
            if ($result->error !== null) {
                $n++;
            }
        }

        return $n;
    }

    public function passRate(): float
    {
        $total = $this->total();

        return $total > 0 ? $this->passed() / $total : 0.0;
    }

    public function scoreAvg(): float
    {
        $total = $this->total();
        if ($total === 0) {
            return 0.0;
        }
        $sum = 0.0;
        foreach ($this->results as $result) {
            $sum += $result->score;
        }

        return $sum / $total;
    }

    /**
     * Aggregate metrics as documented in docs/evaluation.md.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $total = $this->total();
        $latencies = [];
        $latencySum = 0.0;
        $cost = 0.0;
        $promptTokens = 0;
        $completionTokens = 0;
        $totalTokens = 0;
        $retries = 0;
        $fallbacks = 0;
        $cacheHits = 0;
        $trims = 0;
        $circuitSkips = 0;
        /** @var array<string, array{passed: int, total: int}> $checks */
        $checks = [];
        /** @var array<string, array{passed: int, total: int}> $tags */
        $tags = [];

        foreach ($this->results as $result) {
            $latencies[] = $result->latencyMs;
            $latencySum += $result->latencyMs;
            $cost += $result->costUsd;

            if ($result->usage !== null) {
                $promptTokens += $result->usage['prompt_tokens'];
                $completionTokens += $result->usage['completion_tokens'];
                $totalTokens += $result->usage['total_tokens'];
            }

            $retries += (int) ($result->trace['retries'] ?? 0);
            $fallbacks += (int) ($result->trace['fallbacks'] ?? 0);
            if (! empty($result->trace['cache_hit'])) {
                $cacheHits++;
            }
            $trims += (int) ($result->trace['context_trims'] ?? 0);
            $circuitSkips += (int) ($result->trace['circuit_skips'] ?? 0);

            foreach ($result->checks as $check) {
                $name = $check['name'];
                if (! isset($checks[$name])) {
                    $checks[$name] = ['passed' => 0, 'total' => 0];
                }
                $checks[$name]['total']++;
                if ($check['passed']) {
                    $checks[$name]['passed']++;
                }
            }

            foreach ($result->tags as $tag) {
                if (! isset($tags[$tag])) {
                    $tags[$tag] = ['passed' => 0, 'total' => 0];
                }
                $tags[$tag]['total']++;
                if ($result->passed) {
                    $tags[$tag]['passed']++;
                }
            }
        }

        $checkStats = [];
        foreach ($checks as $name => $counts) {
            $checkStats[$name] = [
                'passed' => $counts['passed'],
                'total' => $counts['total'],
                'rate' => $counts['total'] > 0 ? (float) $counts['passed'] / $counts['total'] : 0.0,
            ];
        }
        $tagStats = [];
        foreach ($tags as $tag => $counts) {
            $tagStats[$tag] = [
                'total' => $counts['total'],
                'passed' => $counts['passed'],
                'pass_rate' => $counts['total'] > 0 ? (float) $counts['passed'] / $counts['total'] : 0.0,
            ];
        }

        return [
            'total' => $total,
            'passed' => $this->passed(),
            'failed' => $this->failed(),
            'errors' => $this->errors(),
            'pass_rate' => $this->passRate(),
            'score_avg' => $this->scoreAvg(),
            'latency' => [
                'avg' => $total > 0 ? $latencySum / $total : 0.0,
                'p50' => self::percentile($latencies, 50.0),
                'p95' => self::percentile($latencies, 95.0),
                'total_ms' => $latencySum,
            ],
            'cost' => [
                'total' => $cost,
                'avg' => $total > 0 ? $cost / $total : 0.0,
                'currency' => 'USD',
            ],
            'tokens' => [
                'prompt' => $promptTokens,
                'completion' => $completionTokens,
                'total' => $totalTokens,
            ],
            'trace' => [
                'retries' => $retries,
                'fallbacks' => $fallbacks,
                'cache_hits' => $cacheHits,
                'context_trims' => $trims,
                'circuit_skips' => $circuitSkips,
            ],
            'checks' => $checkStats,
            'tags' => $tagStats,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'suite' => $this->suite,
            'generated_at' => $this->generatedAt,
            'summary' => $this->summary(),
            'results' => array_map(static function (EvalCaseResult $result): array {
                return $result->toArray();
            }, $this->results),
        ];
    }

    public function toJson(): string
    {
        $encoded = json_encode(
            $this->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        );

        return $encoded === false ? '{}' : $encoded;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $results = [];
        if (isset($data['results']) && is_array($data['results'])) {
            foreach ($data['results'] as $row) {
                if (is_array($row)) {
                    $results[] = EvalCaseResult::fromArray($row);
                }
            }
        }

        return new self(
            isset($data['suite']) && is_string($data['suite']) ? $data['suite'] : 'unknown',
            $results,
            isset($data['generated_at']) && is_string($data['generated_at']) ? $data['generated_at'] : null
        );
    }

    public static function fromJson(string $json): self
    {
        $decoded = json_decode($json, true);
        if (! is_array($decoded)) {
            throw new RelayException('Invalid eval report JSON: '.json_last_error_msg());
        }

        return self::fromArray($decoded);
    }

    /**
     * Compare this report against a baseline. Deltas (pass rate, average score,
     * average cost per case, p95 latency) are computed over the cases present
     * in BOTH reports so adding or removing cases cannot masquerade as a
     * regression; added and removed cases are listed separately.
     *
     * @return array{
     *   pass_rate_delta: float,
     *   score_avg_delta: float,
     *   cost_delta: float,
     *   p95_latency_delta: float,
     *   regressions: list<string>,
     *   improvements: list<string>,
     *   unchanged: list<string>,
     *   new_cases: list<string>,
     *   removed_cases: list<string>,
     *   regressed_checks: list<array{case: string, check: string, detail: string|null}>,
     *   fixed_checks: list<array{case: string, check: string}>,
     *   has_regressions: bool
     * }
     */
    public function compare(EvalReport $baseline): array
    {
        $currentById = [];
        foreach ($this->results as $result) {
            $currentById[$result->id] = $result;
        }
        $baselineById = [];
        foreach ($baseline->results as $result) {
            $baselineById[$result->id] = $result;
        }

        $regressions = [];
        $improvements = [];
        $unchanged = [];
        $newCases = [];
        $removedCases = [];
        $regressedChecks = [];
        $fixedChecks = [];

        $commonLatencyCur = [];
        $commonLatencyBase = [];
        $commonCostCur = 0.0;
        $commonCostBase = 0.0;
        $commonPassCur = 0;
        $commonPassBase = 0;
        $commonScoreCur = 0.0;
        $commonScoreBase = 0.0;

        foreach ($currentById as $id => $result) {
            if (! isset($baselineById[$id])) {
                $newCases[] = $id;
                continue;
            }
            $base = $baselineById[$id];

            $commonLatencyCur[] = $result->latencyMs;
            $commonLatencyBase[] = $base->latencyMs;
            $commonCostCur += $result->costUsd;
            $commonCostBase += $base->costUsd;
            if ($result->passed) {
                $commonPassCur++;
            }
            if ($base->passed) {
                $commonPassBase++;
            }
            $commonScoreCur += $result->score;
            $commonScoreBase += $base->score;

            if ($base->passed && ! $result->passed) {
                $regressions[] = $id;
            } elseif (! $base->passed && $result->passed) {
                $improvements[] = $id;
            } else {
                $unchanged[] = $id;
            }

            $baseChecks = [];
            foreach ($base->checks as $check) {
                $baseChecks[$check['name']] = $check['passed'];
            }
            foreach ($result->checks as $check) {
                $name = $check['name'];
                if (! array_key_exists($name, $baseChecks)) {
                    continue;
                }
                if ($baseChecks[$name] && ! $check['passed']) {
                    $regressedChecks[] = [
                        'case' => $id,
                        'check' => $name,
                        'detail' => $check['detail'],
                    ];
                } elseif (! $baseChecks[$name] && $check['passed']) {
                    $fixedChecks[] = ['case' => $id, 'check' => $name];
                }
            }
        }

        foreach ($baselineById as $id => $unused) {
            if (! isset($currentById[$id])) {
                $removedCases[] = $id;
            }
        }

        $common = count($commonLatencyCur);
        $passRateDelta = $common > 0 ? ($commonPassCur - $commonPassBase) / $common : 0.0;
        $scoreDelta = $common > 0 ? ($commonScoreCur - $commonScoreBase) / $common : 0.0;
        $costDelta = $common > 0 ? ($commonCostCur - $commonCostBase) / $common : 0.0;
        $p95Delta = self::percentile($commonLatencyCur, 95.0) - self::percentile($commonLatencyBase, 95.0);

        return [
            'pass_rate_delta' => $passRateDelta,
            'score_avg_delta' => $scoreDelta,
            'cost_delta' => $costDelta,
            'p95_latency_delta' => $p95Delta,
            'regressions' => $regressions,
            'improvements' => $improvements,
            'unchanged' => $unchanged,
            'new_cases' => $newCases,
            'removed_cases' => $removedCases,
            'regressed_checks' => $regressedChecks,
            'fixed_checks' => $fixedChecks,
            'has_regressions' => $regressions !== [] || $regressedChecks !== [],
        ];
    }

    /**
     * Markdown rendering: summary table, per-check table, per-case table,
     * tag table (when tags exist) and details for failures/errors.
     */
    public function toMarkdown(): string
    {
        $summary = $this->summary();
        $lines = [];
        $lines[] = '# Eval report: '.$this->suite;
        $lines[] = '';
        $lines[] = 'Generated: '.$this->generatedAt;
        $lines[] = '';
        $lines[] = '| Metric | Value |';
        $lines[] = '|---|---|';
        $lines[] = sprintf('| Cases | %d |', $summary['total']);
        $lines[] = sprintf(
            '| Passed | %d (%s) |',
            $summary['passed'],
            self::pct($summary['pass_rate'])
        );
        $lines[] = sprintf('| Failed | %d |', $summary['failed']);
        $lines[] = sprintf('| Errors | %d |', $summary['errors']);
        $lines[] = sprintf('| Avg score | %s |', number_format($summary['score_avg'], 2));
        $lines[] = sprintf('| Cost (USD) | %s |', self::money($summary['cost']['total']));
        $lines[] = sprintf(
            '| Latency p50 / p95 / avg | %s / %s / %s |',
            self::ms($summary['latency']['p50']),
            self::ms($summary['latency']['p95']),
            self::ms($summary['latency']['avg'])
        );
        $lines[] = sprintf(
            '| Tokens (prompt / completion / total) | %d / %d / %d |',
            $summary['tokens']['prompt'],
            $summary['tokens']['completion'],
            $summary['tokens']['total']
        );
        $lines[] = sprintf(
            '| Retries / fallbacks / cache hits / trims | %d / %d / %d / %d |',
            $summary['trace']['retries'],
            $summary['trace']['fallbacks'],
            $summary['trace']['cache_hits'],
            $summary['trace']['context_trims']
        );
        $lines[] = '';

        if ($summary['checks'] !== []) {
            $lines[] = '## Checks';
            $lines[] = '';
            $lines[] = '| Check | Passed | Total | Rate |';
            $lines[] = '|---|---|---|---|';
            foreach ($summary['checks'] as $name => $stat) {
                $lines[] = sprintf(
                    '| %s | %d | %d | %s |',
                    self::cell((string) $name),
                    $stat['passed'],
                    $stat['total'],
                    self::pct($stat['rate'])
                );
            }
            $lines[] = '';
        }

        if ($summary['tags'] !== []) {
            $lines[] = '## Tags';
            $lines[] = '';
            $lines[] = '| Tag | Passed | Total | Pass rate |';
            $lines[] = '|---|---|---|---|';
            foreach ($summary['tags'] as $tag => $stat) {
                $lines[] = sprintf(
                    '| %s | %d | %d | %s |',
                    self::cell((string) $tag),
                    $stat['passed'],
                    $stat['total'],
                    self::pct($stat['pass_rate'])
                );
            }
            $lines[] = '';
        }

        $lines[] = '## Cases';
        $lines[] = '';
        $lines[] = '| Case | Result | Score | Latency | Cost (USD) | Failed checks |';
        $lines[] = '|---|---|---|---|---|---|';
        foreach ($this->results as $result) {
            $failed = [];
            foreach ($result->checks as $check) {
                if (! $check['passed']) {
                    $failed[] = $check['name'];
                }
            }
            if ($result->error !== null) {
                $failed[] = 'error: '.$result->error;
            }
            $lines[] = sprintf(
                '| %s | %s | %s | %s | %s | %s |',
                self::cell($result->id),
                $result->passed ? 'pass' : 'fail',
                number_format($result->score, 2),
                self::ms($result->latencyMs),
                self::money($result->costUsd),
                self::cell($failed === [] ? '-' : implode('; ', $failed))
            );
        }
        $lines[] = '';

        $details = [];
        foreach ($this->results as $result) {
            if ($result->passed) {
                continue;
            }
            $details[] = '### '.$result->id.($result->error !== null ? ' (error)' : ' (failed)');
            if ($result->error !== null) {
                $details[] = '';
                $details[] = 'Error: '.$result->error;
            }
            foreach ($result->checks as $check) {
                if (! $check['passed']) {
                    $details[] = '';
                    $details[] = '- `'.$check['name'].'`: '.($check['detail'] ?? 'failed');
                }
            }
            $details[] = '';
        }
        if ($details !== []) {
            $lines[] = '## Failures';
            $lines[] = '';
            foreach ($details as $line) {
                $lines[] = $line;
            }
        }

        return rtrim(implode("\n", $lines))."\n";
    }

    /**
     * Nearest-rank percentile over unsorted values (0 when empty).
     *
     * @param list<float> $values
     */
    public static function percentile(array $values, float $p): float
    {
        if ($values === []) {
            return 0.0;
        }
        sort($values, SORT_NUMERIC);
        $count = count($values);
        $p = max(0.0, min(100.0, $p));
        $index = (int) ceil($p / 100.0 * $count) - 1;
        $index = max(0, min($count - 1, $index));

        return (float) $values[$index];
    }

    private static function pct(float $rate): string
    {
        return number_format($rate * 100.0, 1).'%';
    }

    private static function money(float $amount): string
    {
        return number_format($amount, 6, '.', '');
    }

    private static function ms(float $value): string
    {
        return number_format($value, 0).' ms';
    }

    private static function cell(string $value): string
    {
        return str_replace(['|', "\r", "\n"], ['\\|', ' ', ' '], $value);
    }
}
