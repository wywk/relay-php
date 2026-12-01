<?php

declare(strict_types=1);

namespace Relay\DTO;

/**
 * A single incremental chunk from a streaming chat completion (SSE).
 *
 * Typical OpenAI-compatible sequence: a first chunk carrying `role`,
 * many chunks carrying `content`, a chunk carrying `finishReason`,
 * and (with stream_options.include_usage) a final chunk carrying `usage`.
 */
final class StreamDelta
{
    public readonly ?string $content;

    public readonly ?string $role;

    public readonly ?string $finishReason;

    public readonly ?Usage $usage;

    public readonly ?string $provider;

    public function __construct(
        ?string $content = null,
        ?string $role = null,
        ?string $finishReason = null,
        ?Usage $usage = null,
        ?string $provider = null,
    ) {
        $this->content = $content;
        $this->role = $role;
        $this->finishReason = $finishReason;
        $this->usage = $usage;
        $this->provider = $provider;
    }

    public static function fromOpenAIChunk(array $chunk, string $provider): self
    {
        $choice = $chunk['choices'][0] ?? null;

        return new self(
            content: $choice['delta']['content'] ?? null,
            role: $choice['delta']['role'] ?? null,
            finishReason: $choice['finish_reason'] ?? null,
            usage: isset($chunk['usage']) && is_array($chunk['usage'])
                ? Usage::fromArray($chunk['usage'])
                : null,
            provider: $provider,
        );
    }
}
