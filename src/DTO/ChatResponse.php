<?php

declare(strict_types=1);

namespace Relay\DTO;

final class ChatResponse
{
    /** @var string */
    public string $content;

    /** @var string */
    public string $model;

    /** @var string|null */
    public ?string $provider;

    /** @var Usage|null */
    public ?Usage $usage;

    /** @var string|null */
    public ?string $requestId;

    /** @var list<ToolCall> */
    public array $toolCalls;

    /** @var string|null "stop" / "tool_calls" / "length" / ... */
    public ?string $finishReason;

    /** @var string|null internal reasoning / chain-of-thought text, when the model exposes it */
    public ?string $reasoning;

    /**
     * @param list<ToolCall> $toolCalls
     */
    public function __construct(
        string $content,
        string $model,
        ?string $provider = null,
        ?Usage $usage = null,
        ?string $requestId = null,
        array $toolCalls = [],
        ?string $finishReason = null,
        ?string $reasoning = null
    ) {
        $this->content = $content;
        $this->model = $model;
        $this->provider = $provider;
        $this->usage = $usage;
        $this->requestId = $requestId;
        $this->toolCalls = $toolCalls;
        $this->finishReason = $finishReason;
        $this->reasoning = $reasoning;
    }

    /**
     * True when the provider returned non-empty reasoning text on this call.
     */
    public function hasReasoning(): bool
    {
        return $this->reasoning !== null && $this->reasoning !== '';
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromOpenAIArray(array $data, string $provider): self
    {
        $choice = isset($data['choices'][0]) && is_array($data['choices'][0]) ? $data['choices'][0] : [];
        $message = isset($choice['message']) && is_array($choice['message']) ? $choice['message'] : [];

        $calls = [];
        if (isset($message['tool_calls']) && is_array($message['tool_calls'])) {
            foreach ($message['tool_calls'] as $call) {
                if (is_array($call)) {
                    $calls[] = ToolCall::fromOpenAIArray($call);
                }
            }
        }

        // Reasoning text: DeepSeek uses reasoning_content, some OpenAI-compatible
        // endpoints use reasoning. Prefer the former when both are present.
        $reasoning = null;
        if (isset($message['reasoning_content']) && is_string($message['reasoning_content'])) {
            $reasoning = $message['reasoning_content'];
        } elseif (isset($message['reasoning']) && is_string($message['reasoning'])) {
            $reasoning = $message['reasoning'];
        }

        return new self(
            (string) ($message['content'] ?? ''),
            (string) ($data['model'] ?? ''),
            $provider,
            isset($data['usage']) && is_array($data['usage']) ? Usage::fromArray($data['usage']) : null,
            isset($data['id']) ? (string) $data['id'] : null,
            $calls,
            isset($choice['finish_reason']) ? (string) $choice['finish_reason'] : null,
            $reasoning
        );
    }
}
