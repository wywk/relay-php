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
 * - reasoningTokens: tokens spent on internal chain-of-thought by reasoning
 *   models. Sources: OpenAI o-series / compatible providers
 *   usage.completion_tokens_details.reasoning_tokens, DeepSeek
 *   usage.reasoning_tokens. Anthropic does not report a separate counter
 *   (thinking tokens are included in output_tokens), so it stays 0.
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

    /** @var int tokens spent on internal reasoning / chain-of-thought */
    public int $reasoningTokens;

    public function __construct(
        int $promptTokens,
        int $completionTokens,
        int $totalTokens,
        int $cachedTokens = 0,
        int $cacheWriteTokens = 0,
        int $reasoningTokens = 0
    ) {
        $this->promptTokens = $promptTokens;
        $this->completionTokens = $completionTokens;
        $this->totalTokens = $totalTokens;
        $this->cachedTokens = $cachedTokens;
        $this->cacheWriteTokens = $cacheWriteTokens;
        $this->reasoningTokens = $reasoningTokens;
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (int) ($data['prompt_tokens'] ?? 0),
            (int) ($data['completion_tokens'] ?? 0),
            (int) ($data['total_tokens'] ?? 0),
            self::cachedTokensFromArray($data),
            (int) ($data['cache_creation_input_tokens'] ?? 0),
            self::reasoningTokensFromArray($data)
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
     * True when the provider reported reasoning-token usage on this call.
     */
    public function hasReasoningMetrics(): bool
    {
        return $this->reasoningTokens > 0;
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

    /**
     * Unified reasoning-token count across provider shapes.
     *
     * @param array<string, mixed> $data
     */
    private static function reasoningTokensFromArray(array $data): int
    {
        if (isset($data['completion_tokens_details']['reasoning_tokens'])) {
            return (int) $data['completion_tokens_details']['reasoning_tokens'];
        }
        if (isset($data['reasoning_tokens'])) {
            return (int) $data['reasoning_tokens'];
        }

        return 0;
    }
}
