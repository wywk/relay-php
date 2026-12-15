<?php

declare(strict_types=1);

namespace Relay\Mcp;

/**
 * One entry of a `resources/read` result: either inline text or base64 blob
 * content for a URI.
 */
final class McpResourceContent
{
    public string $uri;

    public ?string $mimeType;

    public ?string $text;

    public ?string $blob;

    public function __construct(string $uri, ?string $mimeType = null, ?string $text = null, ?string $blob = null)
    {
        $this->uri = $uri;
        $this->mimeType = $mimeType;
        $this->text = $text;
        $this->blob = $blob;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            isset($data['uri']) && is_string($data['uri']) ? $data['uri'] : '',
            isset($data['mimeType']) && is_string($data['mimeType']) ? $data['mimeType'] : null,
            isset($data['text']) && is_string($data['text']) ? $data['text'] : null,
            isset($data['blob']) && is_string($data['blob']) ? $data['blob'] : null
        );
    }

    public function isText(): bool
    {
        return $this->text !== null;
    }

    /**
     * Text when present, otherwise the base64 blob as-is (no decoding).
     */
    public function asString(): string
    {
        return $this->text ?? $this->blob ?? '';
    }
}
