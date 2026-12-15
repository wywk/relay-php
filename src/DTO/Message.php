<?php

declare(strict_types=1);

namespace Relay\DTO;

use Relay\Exceptions\RelayException;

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
     * Mark this message as a prompt-cache breakpoint. Only honored by
     * providers with explicit caching (Anthropic emits
     * cache_control: {"type": "ephemeral"} on the merged system prompt);
     * auto-caching providers (OpenAI, DeepSeek) ignore it — their caches
     * key off a byte-stable prompt prefix instead.
     */
    public bool $cacheable;

    /**
     * Optional multimodal content blocks (currently images). When non-empty,
     * toArray() renders content as a provider-native multi-part array instead
     * of a plain string. Empty/null keeps the original string behaviour.
     *
     * @var list<ImagePart>|null
     */
    public ?array $parts;

    /**
     * @param list<ToolCall>|null $toolCalls
     * @param list<ImagePart>|null $parts
     */
    public function __construct(
        string $role,
        string $content,
        ?string $toolCallId = null,
        ?array $toolCalls = null,
        bool $cacheable = false,
        ?array $parts = null
    ) {
        $this->role = $role;
        $this->content = $content;
        $this->toolCallId = $toolCallId;
        $this->toolCalls = $toolCalls;
        $this->cacheable = $cacheable;
        $this->parts = $parts;
    }

    public static function system(string $content): self
    {
        return new self('system', $content);
    }

    /**
     * System prompt marked as a prompt-cache breakpoint. On Anthropic this
     * turns into cache_control on the system prompt so its tokens are cached
     * across calls (long system prompts + RAG context is the typical win);
     * on auto-caching providers it behaves exactly like Message::system().
     */
    public static function cachedSystem(string $content): self
    {
        return new self('system', $content, null, null, true);
    }

    public static function user(string $content): self
    {
        return new self('user', $content);
    }

    /**
     * A user message mixing text and one or more images.
     *
     * @param list<ImagePart> $parts
     */
    public static function withImages(string $content, array $parts): self
    {
        return new self('user', $content, null, null, false, $parts);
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

        // Multimodal: OpenAI-compatible content is an ordered list of blocks.
        if ($this->parts !== null && $this->parts !== []) {
            $blocks = [];
            if ($this->content !== '') {
                $blocks[] = ['type' => 'text', 'text' => $this->content];
            }
            foreach ($this->parts as $part) {
                $blocks[] = $part->toOpenAIArray();
            }

            return ['role' => $this->role, 'content' => $blocks];
        }

        return ['role' => $this->role, 'content' => $this->content];
    }

    /**
     * Lossless, storage-oriented payload for session persistence
     * (Relay\Agent\Session). Unlike toArray(), which renders provider wire
     * format, this keeps every constructor field so a persisted history
     * rebuilds into an identical Message: tool call intent, tool result id,
     * multimodal parts and the prompt-cache marker all survive a round trip.
     *
     * @return array<string, mixed>
     */
    public function toStorageArray(): array
    {
        $toolCalls = null;
        if ($this->toolCalls !== null) {
            $toolCalls = [];
            foreach ($this->toolCalls as $call) {
                $toolCalls[] = [
                    'id' => $call->id,
                    'name' => $call->name,
                    'arguments' => $call->arguments,
                ];
            }
        }

        $parts = null;
        if ($this->parts !== null) {
            $parts = [];
            foreach ($this->parts as $part) {
                $parts[] = $part->toStorageArray();
            }
        }

        return [
            'role' => $this->role,
            'content' => $this->content,
            'tool_call_id' => $this->toolCallId,
            'tool_calls' => $toolCalls,
            'cacheable' => $this->cacheable,
            'parts' => $parts,
        ];
    }

    /**
     * Rebuild a message from {@see toStorageArray()} output.
     *
     * @param array<string, mixed> $data
     */
    public static function fromStorageArray(array $data): self
    {
        $role = isset($data['role']) && is_string($data['role']) ? $data['role'] : '';
        if ($role === '') {
            throw new RelayException('Message::fromStorageArray(): missing role.');
        }

        $content = isset($data['content']) && is_string($data['content']) ? $data['content'] : '';
        $toolCallId = isset($data['tool_call_id']) && is_string($data['tool_call_id'])
            ? $data['tool_call_id']
            : null;

        $toolCalls = null;
        if (isset($data['tool_calls']) && is_array($data['tool_calls'])) {
            $toolCalls = [];
            foreach ($data['tool_calls'] as $call) {
                if (! is_array($call)) {
                    continue;
                }
                $toolCalls[] = new ToolCall(
                    (string) ($call['id'] ?? ''),
                    (string) ($call['name'] ?? ''),
                    (string) ($call['arguments'] ?? '')
                );
            }
        }

        $parts = null;
        if (isset($data['parts']) && is_array($data['parts'])) {
            $parts = [];
            foreach ($data['parts'] as $part) {
                if (is_array($part)) {
                    $parts[] = ImagePart::fromStorageArray($part);
                }
            }
        }

        return new self($role, $content, $toolCallId, $toolCalls, (bool) ($data['cacheable'] ?? false), $parts);
    }
}
