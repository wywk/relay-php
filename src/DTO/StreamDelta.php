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
    /** @var string|null */
    public ?string $content;

    /** @var string|null */
    public ?string $role;

    /** @var string|null */
    public ?string $finishReason;

    /** @var Usage|null */
    public ?Usage $usage;

    /** @var string|null */
    public ?string $provider;

    /**
     * Raw tool-call fragments; feed the collected list to ToolCall::accumulate().
     *
     * @var list<array<string, mixed>>|null
     */
    public ?array $toolCallDeltas;

    /**
     * @param list<array<string, mixed>>|null $toolCallDeltas
     */
    public function __construct(
        ?string $content = null,
        ?string $role = null,
        ?string $finishReason = null,
        ?Usage $usage = null,
        ?string $provider = null,
        ?array $toolCallDeltas = null
    ) {
        $this->content = $content;
        $this->role = $role;
        $this->finishReason = $finishReason;
        $this->usage = $usage;
        $this->provider = $provider;
        $this->toolCallDeltas = $toolCallDeltas;
    }

    /**
     * @param array<string, mixed> $chunk
     */
    public static function fromOpenAIChunk(array $chunk, string $provider): self
    {
        $choice = isset($chunk['choices'][0]) && is_array($chunk['choices'][0]) ? $chunk['choices'][0] : [];
        $delta = isset($choice['delta']) && is_array($choice['delta']) ? $choice['delta'] : [];

        return new self(
            $delta['content'] ?? null,
            $delta['role'] ?? null,
            $choice['finish_reason'] ?? null,
            isset($chunk['usage']) && is_array($chunk['usage']) ? Usage::fromArray($chunk['usage']) : null,
            $provider,
            isset($delta['tool_calls']) && is_array($delta['tool_calls']) ? $delta['tool_calls'] : null
        );
    }
}
