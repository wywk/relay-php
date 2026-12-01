<?php

declare(strict_types=1);

namespace Relay\DTO;

final class Message
{
    /** @var string */
    public string $role;

    /** @var string */
    public string $content;

    /** @var string|null tool call id this message answers (role "tool") */
    public ?string $toolCallId;

    /** @var list<ToolCall>|null tool call intents carried by an assistant message */
    public ?array $toolCalls;

    /**
     * @param list<ToolCall>|null $toolCalls
     */
    public function __construct(string $role, string $content, ?string $toolCallId = null, ?array $toolCalls = null)
    {
        $this->role = $role;
        $this->content = $content;
        $this->toolCallId = $toolCallId;
        $this->toolCalls = $toolCalls;
    }

    public static function system(string $content): self
    {
        return new self('system', $content);
    }

    public static function user(string $content): self
    {
        return new self('user', $content);
    }

    public static function assistant(string $content): self
    {
        return new self('assistant', $content);
    }

    /**
     * Assistant message that requests tool execution (chat completions "tool_calls").
     *
     * @param list<ToolCall> $toolCalls
     */
    public static function assistantWithToolCalls(array $toolCalls, string $content = ''): self
    {
        return new self('assistant', $content, null, $toolCalls);
    }

    /**
     * Tool execution result fed back to the model (role "tool").
     */
    public static function toolResult(string $toolCallId, string $content): self
    {
        return new self('tool', $content, $toolCallId);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if ($this->role === 'tool') {
            return [
                'role' => 'tool',
                'tool_call_id' => (string) $this->toolCallId,
                'content' => $this->content,
            ];
        }

        if ($this->toolCalls !== null && $this->toolCalls !== []) {
            $payload = ['role' => 'assistant', 'content' => $this->content];

            $calls = [];
            foreach ($this->toolCalls as $call) {
                $calls[] = $call->toOpenAIArray();
            }
            $payload['tool_calls'] = $calls;

            return $payload;
        }

        return ['role' => $this->role, 'content' => $this->content];
    }
}
