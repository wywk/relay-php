<?php

declare(strict_types=1);

namespace Relay\Mcp;

/**
 * Result of an MCP `prompts/get` call: optional description plus the rendered
 * conversation messages.
 */
final class McpPromptResult
{
    public ?string $description;

    /** @var list<McpPromptMessage> */
    public array $messages;

    /**
     * @param list<McpPromptMessage> $messages
     */
    public function __construct(?string $description = null, array $messages = [])
    {
        $this->description = $description;
        $this->messages = array_values($messages);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $messages = [];
        if (isset($data['messages']) && is_array($data['messages'])) {
            foreach ($data['messages'] as $message) {
                if (is_array($message)) {
                    $messages[] = McpPromptMessage::fromArray($message);
                }
            }
        }

        return new self(
            isset($data['description']) && is_string($data['description']) ? $data['description'] : null,
            $messages
        );
    }

    /**
     * Flatten all messages as "role: text" lines (handy for debugging or
     * adapting into a system/user prompt).
     */
    public function text(): string
    {
        $lines = [];
        foreach ($this->messages as $message) {
            $lines[] = $message->role.': '.$message->text();
        }

        return implode("\n", $lines);
    }
}
