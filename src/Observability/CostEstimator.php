<?php

declare(strict_types=1);

namespace Relay\Observability;

use Relay\DTO\Usage;

/**
 * Estimate the USD cost of a call from a normalized Usage snapshot.
 *
 * Pricing is data, not logic: pass your own table to the constructor (or add
 * entries) so a vendor price change never requires a library upgrade. Prices
 * are USD per 1,000,000 tokens. The built-in defaults are ILLUSTRATIVE only —
 * always verify against the provider's pricing page before billing.
 *
 * Entry shape (all rates per 1M tokens):
 *   [
 *     'input'        => 0.15,   // non-cached input
 *     'output'       => 0.60,   // output (includes reasoning tokens on most providers)
 *     'cached_input' => 0.015,  // cache-hit input (defaults to input/10 when omitted)
 *     'cache_write'  => 0.1875, // cache-write input (Anthropic; defaults to input*1.25)
 *     'protocol'     => 'openai', // 'openai' (prompt INCLUDES cached) | 'anthropic' (prompt EXCLUDES cache)
 *   ]
 *
 * Model matching: exact model name first, then longest registered prefix.
 * A provider key can be used as a broad fallback (e.g. 'deepseek').
 */
final class CostEstimator
{
    /** @var array<string, array<string, mixed>> */
    private array $prices;

    private ?string $matchedKey = null;

    public function __construct(?array $prices = null)
    {
        $this->prices = $prices ?? self::defaultPrices();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function defaultPrices(): array
    {
        // ILLUSTRATIVE values per 1M tokens (USD). Override in production.
        return [
            'gpt-4o-mini' => ['input' => 0.15, 'output' => 0.60, 'protocol' => 'openai'],
            'gpt-4o' => ['input' => 2.50, 'output' => 10.00, 'protocol' => 'openai'],
            'o1' => ['input' => 15.00, 'output' => 60.00, 'protocol' => 'openai'],
            'o3-mini' => ['input' => 1.10, 'output' => 4.40, 'protocol' => 'openai'],
            'deepseek-chat' => ['input' => 0.27, 'output' => 1.10, 'protocol' => 'openai'],
            'deepseek-reasoner' => ['input' => 0.55, 'output' => 2.19, 'protocol' => 'openai'],
            'qwen' => ['input' => 0.40, 'output' => 1.20, 'protocol' => 'openai'],
            'claude' => ['input' => 3.00, 'output' => 15.00, 'protocol' => 'anthropic'],
            'moonshot' => ['input' => 2.00, 'output' => 6.00, 'protocol' => 'openai'],
            'glm' => ['input' => 0.60, 'output' => 2.50, 'protocol' => 'openai'],
        ];
    }

    /**
     * Estimate cost for one call.
     *
     * @return array{
     *   model: string, matched: string|null, protocol: string, currency: string,
     *   input_tokens: int, output_tokens: int, cached_tokens: int,
     *   cache_write_tokens: int, reasoning_tokens: int,
     *   input_cost: float, output_cost: float, cache_cost: float,
     *   cache_savings: float, total: float
     * }
     */
    public function estimate(string $model, Usage $usage, ?string $provider = null): array
    {
        $entry = $this->match($model, $provider);

        $currency = 'USD';
        if ($entry === null) {
            return [
                'model' => $model, 'matched' => null, 'protocol' => 'unknown', 'currency' => $currency,
                'input_tokens' => $usage->promptTokens, 'output_tokens' => $usage->completionTokens,
                'cached_tokens' => $usage->cachedTokens, 'cache_write_tokens' => $usage->cacheWriteTokens,
                'reasoning_tokens' => $usage->reasoningTokens,
                'input_cost' => 0.0, 'output_cost' => 0.0, 'cache_cost' => 0.0,
                'cache_savings' => 0.0, 'total' => 0.0,
            ];
        }

        $inputRate = (float) ($entry['input'] ?? 0.0);
        $outputRate = (float) ($entry['output'] ?? 0.0);
        $cachedRate = isset($entry['cached_input'])
            ? (float) $entry['cached_input']
            : $inputRate / 10.0;
        $writeRate = isset($entry['cache_write'])
            ? (float) $entry['cache_write']
            : $inputRate * 1.25;
        $protocol = isset($entry['protocol']) && strtolower((string) $entry['protocol']) === 'anthropic'
            ? 'anthropic'
            : 'openai';

        $cached = $usage->cachedTokens;
        $write = $usage->cacheWriteTokens;

        if ($protocol === 'anthropic') {
            // promptTokens EXCLUDES cache reads/writes.
            $billableInput = $usage->promptTokens;
            $inputCost = $billableInput / 1e6 * $inputRate;
        } else {
            // promptTokens INCLUDES cachedTokens → subtract to avoid double billing.
            $billableInput = max(0, $usage->promptTokens - $cached);
            $inputCost = $billableInput / 1e6 * $inputRate;
            $write = 0; // auto-caching providers write for free
        }

        $outputCost = $usage->completionTokens / 1e6 * $outputRate;
        $cacheCost = $cached / 1e6 * $cachedRate + $write / 1e6 * $writeRate;

        // What cache hits saved vs. paying full input price for those tokens.
        $cacheSavings = $cached / 1e6 * max(0.0, $inputRate - $cachedRate);

        return [
            'model' => $model,
            'matched' => $this->matchedKey,
            'protocol' => $protocol,
            'currency' => $currency,
            'input_tokens' => $billableInput,
            'output_tokens' => $usage->completionTokens,
            'cached_tokens' => $cached,
            'cache_write_tokens' => $write,
            'reasoning_tokens' => $usage->reasoningTokens,
            'input_cost' => $inputCost,
            'output_cost' => $outputCost,
            'cache_cost' => $cacheCost,
            'cache_savings' => $cacheSavings,
            'total' => $inputCost + $outputCost + $cacheCost,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function match(string $model, ?string $provider): ?array
    {
        $keys = array_keys($this->prices);

        if (isset($this->prices[$model])) {
            $this->matchedKey = $model;

            return $this->prices[$model];
        }

        // Longest matching prefix wins (e.g. "gpt-4o" before "gpt", "claude"
        // before generic provider keys).
        $best = null;
        $bestLen = -1;
        foreach ($keys as $key) {
            if (! is_string($key)) {
                continue;
            }
            if (strpos($model, $key) === 0 && strlen($key) > $bestLen) {
                $best = $key;
                $bestLen = strlen($key);
            }
        }

        if ($best !== null) {
            $this->matchedKey = $best;

            return $this->prices[$best];
        }

        if ($provider !== null && isset($this->prices[$provider])) {
            $this->matchedKey = $provider;

            return $this->prices[$provider];
        }

        $this->matchedKey = null;

        return null;
    }
}
