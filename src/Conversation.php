<?php

declare(strict_types=1);

namespace Relay;

use Relay\DTO\ChatRequest;
use Relay\DTO\Message;

/**
 * Fluent builder for multi-turn conversations.
 *
 * ```
 * $request = Conversation::create('你是一名翻译助手')
 *     ->user('hello')
 *     ->assistant('你好')
 *     ->user('goodbye')
 *     ->request('deepseek-chat');
 * ```
 *
 * The builder mutates itself and returns $this for chaining; toMessages() /
 * request() read out the accumulated history. Existing histories can be
 * continued via fromMessages().
 */
final class Conversation
{
    /** @var list<Message> */
    private array $messages = [];

    public function __construct(?string $system = null)
    {
        if ($system !== null) {
            $this->system($system);
        }
    }

    /**
     * Start a new conversation with an optional system prompt.
     */
    public static function create(?string $system = null): self
    {
        return new self($system);
    }

    /**
     * Continue an existing message history (e.g. after appending tool results).
     *
     * @param list<Message> $messages
     */
    public static function fromMessages(array $messages): self
    {
        $builder = new self();
        $builder->messages = array_values($messages);

        return $builder;
    }

    public function system(string $content): self
    {
        $this->messages[] = Message::system($content);

        return $this;
    }

    public function user(string $content): self
    {
        $this->messages[] = Message::user($content);

        return $this;
    }

    public function assistant(string $content): self
    {
        $this->messages[] = Message::assistant($content);

        return $this;
    }

    /**
     * Append pre-built messages (e.g. tool calls / tool results).
     *
     * @param list<Message> $messages
     */
    public function append(array $messages): self
    {
        foreach ($messages as $message) {
            $this->messages[] = $message;
        }

        return $this;
    }

    /**
     * @return list<Message>
     */
    public function toMessages(): array
    {
        return $this->messages;
    }

    /**
     * Wrap the accumulated history into a ChatRequest.
     *
     * @param array<string, mixed>|null $extra
     */
    public function request(
        string $model,
        ?float $temperature = null,
        ?int $maxTokens = null,
        ?array $extra = null
    ): ChatRequest {
        return new ChatRequest($model, $this->messages, $temperature, $maxTokens, $extra);
    }
}
