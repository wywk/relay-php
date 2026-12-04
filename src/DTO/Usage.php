<?php

declare(strict_types=1);

namespace Relay\DTO;

/**
 * Protocol-neutral token usage reported by a provider.
 *
 * Beyond the three classic counters, Relay normalizes the provider-side
 * prompt-cache metrics so callers can observe and bill cache savings:
 *
 * - cachedTokens: prompt tokens billed at the cache-hit rate.
 *   Sources: OpenAI usage.prompt_tokens_details.cached_tokens,
 *            DeepSeek usage.prompt_cache_hit_tokens,
 *            Anthropic usage.cache_read_input_tokens.
 * - cacheWriteTokens: prompt tokens written to the provider cache
 *   (billed at the cache-write rate). Source: Anthropic
 *   cache_creation_input_tokens; auto-caching providers (OpenAI /
 *   DeepSeek) always report 0 — their cache writes are free.
 *
 * Billing note: OpenAI's promptTokens already INCLUDES cachedTokens,
 * while Anthropic's promptTokens (input_tokens) EXCLUDES both cache
 * counters. See docs/prompt-caching.md for the per-provider formulas.
 */
final class Usage
{
    /** @var int */
    public int $promptTokens;

    /** @var int */
    public int $completionTokens;

    /** @var int */
    public int $totalTokens;

    /** @var int prompt tokens served from the provider cache (cache hits) */
    public int $cachedTokens;

    /** @var int prompt tokens written to the provider cache (Anthropic only) */
    public int $cacheWriteTokens;

    public function __construct(
        int $promptTokens,
        int $completionTokens,
        int $totalTokens,
        int $cachedTokens = 0,
        int $cacheWriteTokens = 0
    ) {
        $this->promptTokens = $promptTokens;
        $this->completionTokens = $completionTokens;
        $this->totalTokens = $totalTokens;
        $this->cachedTokens = $cachedTokens;
        $this->cacheWriteTokens = $cacheWriteTokens;
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (int) ($data['prompt_tokens'] ?? 0),
            (int) ($data['completion_tokens'] ?? 0),
            (int) ($data['total_tokens'] ?? 0),
            self::cachedTokensFromArray($data),
            (int) ($data['cache_creation_input_tokens'] ?? 0)
        );
    }

    /**
     * True when the provider reported any prompt-cache metric on this call.
     */
    public function hasCacheMetrics(): bool
    {
        return $this->cachedTokens > 0 || $this->cacheWriteTokens > 0;
    }

    /**
     * Unified cache-hit tokens across the three protocol shapes.
     *
     * @param array<string, mixed> $data
     */
    private static function cachedTokensFromArray(array $data): int
    {
        if (isset($data['prompt_tokens_details']['cached_tokens'])) {
            return (int) $data['prompt_tokens_details']['cached_tokens'];
        }
        if (isset($data['prompt_cache_hit_tokens'])) {
            return (int) $data['prompt_cache_hit_tokens'];
        }
        if (isset($data['cache_read_input_tokens'])) {
            return (int) $data['cache_read_input_tokens'];
        }

        return 0;
    }
}
