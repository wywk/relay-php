<?php

declare(strict_types=1);

namespace Relay\Mcp;

/**
 * Result of an MCP `tools/call`.
 *
 * The protocol returns a list of content blocks (text / image / resource /
 * resource_link) plus an optional `isError` flag and structuredContent. The
 * agent loop needs a plain string, so text() flattens the blocks: text is
 * joined with newlines, while binary blocks become short placeholders instead
 * of dumping base64 into the prompt.
 */
final class McpToolResult
{
    /** @var list<array<string, mixed>> */
    public array $content;

    /** @var bool true when the tool execution itself failed (protocol-level tool error) */
    public bool $isError;

    /** @var mixed optional structured result object */
    public $structuredContent;

    /**
     * @param list<array<string, mixed>> $content
     * @param mixed                      $structuredContent
     */
    public function __construct(array $content = [], bool $isError = false, $structuredContent = null)
    {
        $blocks = [];
        foreach ($content as $block) {
            if (is_array($block)) {
                $blocks[] = $block;
            }
        }
        $this->content = $blocks;
        $this->isError = $isError;
        $this->structuredContent = $structuredContent;
    }

    /**
     * @param array<string, mixed> $data result object of `tools/call`
     */
    public static function fromArray(array $data): self
    {
        $content = isset($data['content']) && is_array($data['content']) ? $data['content'] : [];

        return new self(
            $content,
            (bool) ($data['isError'] ?? false),
            $data['structuredContent'] ?? null
        );
    }

    /**
     * Wire representation for an MCP `tools/call` result (used by McpServer).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = ['content' => $this->content];
        if ($this->isError) {
            $out['isError'] = true;
        }
        if ($this->structuredContent !== null) {
            $out['structuredContent'] = $this->structuredContent;
        }

        return $out;
    }

    /**
     * Flatten the content blocks into the string fed back to the model.
     */
    public function text(): string
    {
        $text = self::flattenContent($this->content);
        if ($text === '' && $this->structuredContent !== null) {
            $encoded = json_encode($this->structuredContent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded !== false) {
                return $encoded;
            }
        }

        return $text;
    }

    /**
     * Flatten MCP content blocks (text / image / audio / resource /
     * resource_link) into readable text. Shared with prompt messages.
     *
     * @param list<array<string, mixed>> $content
     */
    public static function flattenContent(array $content): string
    {
        $parts = [];
        foreach ($content as $block) {
            if (! is_array($block)) {
                continue;
            }
            $type = isset($block['type']) && is_string($block['type']) ? $block['type'] : '';

            if ($type === 'text' && isset($block['text']) && is_string($block['text'])) {
                $parts[] = $block['text'];
                continue;
            }

            if ($type === 'image' || $type === 'audio') {
                $mime = isset($block['mimeType']) && is_string($block['mimeType']) ? ' '.$block['mimeType'] : '';
                $parts[] = '['.$type.$mime.']';
                continue;
            }

            if ($type === 'resource') {
                $resource = isset($block['resource']) && is_array($block['resource']) ? $block['resource'] : [];
                if (isset($resource['text']) && is_string($resource['text'])) {
                    $parts[] = $resource['text'];
                } elseif (isset($resource['uri']) && is_string($resource['uri'])) {
                    $parts[] = '[resource '.$resource['uri'].']';
                } else {
                    $parts[] = '[resource]';
                }
                continue;
            }

            if ($type === 'resource_link' && isset($block['uri']) && is_string($block['uri'])) {
                $name = isset($block['name']) && is_string($block['name']) && $block['name'] !== ''
                    ? ' '.$block['name']
                    : '';
                $parts[] = '[resource_link'.$name.' '.$block['uri'].']';
                continue;
            }

            $encoded = json_encode($block, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded !== false) {
                $parts[] = $encoded;
            }
        }

        return implode("\n", $parts);
    }
}
