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
final readonly class StreamDelta
{
    public function __construct(
        public ?string $content = null,
        public ?string $role = null,
        public ?string $finishReason = null,
        public ?Usage $usage = null,
        public ?string $provider = null,
    ) {}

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
