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

    /** @var string|null incremental reasoning / chain-of-thought text */
    public ?string $reasoning;

    /**
     * @param list<array<string, mixed>>|null $toolCallDeltas
     */
    public function __construct(
        ?string $content = null,
        ?string $role = null,
        ?string $finishReason = null,
        ?Usage $usage = null,
        ?string $provider = null,
        ?array $toolCallDeltas = null,
        ?string $reasoning = null
    ) {
        $this->content = $content;
        $this->role = $role;
        $this->finishReason = $finishReason;
        $this->usage = $usage;
        $this->provider = $provider;
        $this->toolCallDeltas = $toolCallDeltas;
        $this->reasoning = $reasoning;
    }

    /**
     * True when this chunk carries non-empty reasoning text.
     */
    public function isReasoning(): bool
    {
        return $this->reasoning !== null && $this->reasoning !== '';
    }

    /**
     * @param array<string, mixed> $chunk
     */
    public static function fromOpenAIChunk(array $chunk, string $provider): self
    {
        $choice = isset($chunk['choices'][0]) && is_array($chunk['choices'][0]) ? $chunk['choices'][0] : [];
        $delta = isset($choice['delta']) && is_array($choice['delta']) ? $choice['delta'] : [];

        $reasoning = null;
        if (isset($delta['reasoning_content']) && is_string($delta['reasoning_content'])) {
            $reasoning = $delta['reasoning_content'];
        } elseif (isset($delta['reasoning']) && is_string($delta['reasoning'])) {
            $reasoning = $delta['reasoning'];
        }

        return new self(
            $delta['content'] ?? null,
            $delta['role'] ?? null,
            $choice['finish_reason'] ?? null,
            isset($chunk['usage']) && is_array($chunk['usage']) ? Usage::fromArray($chunk['usage']) : null,
            $provider,
            isset($delta['tool_calls']) && is_array($delta['tool_calls']) ? $delta['tool_calls'] : null,
            $reasoning
        );
    }
}
