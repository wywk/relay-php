<?php

declare(strict_types=1);

namespace Relay\Mcp;

/**
 * One message of a rendered MCP prompt (`prompts/get` result).
 */
final class McpPromptMessage
{
    public string $role;

    /** @var list<array<string, mixed>> normalised content blocks */
    public array $content;

    /**
     * @param array<string, mixed>|list<array<string, mixed>> $content
     */
    public function __construct(string $role, array $content = [])
    {
        $this->role = $role;

        // The protocol sends a single content block object; tolerate a list too.
        if ($content !== [] && array_keys($content) === range(0, count($content) - 1) && is_array($content[0])) {
            $blocks = [];
            foreach ($content as $block) {
                if (is_array($block)) {
                    $blocks[] = $block;
                }
            }
            $this->content = $blocks;
        } else {
            $this->content = $content === [] ? [] : [$content];
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $role = isset($data['role']) && is_string($data['role']) ? $data['role'] : 'user';
        $content = isset($data['content']) && is_array($data['content']) ? $data['content'] : [];

        return new self($role, $content);
    }

    public function text(): string
    {
        return McpToolResult::flattenContent($this->content);
    }
}
