<?php

declare(strict_types=1);

namespace Relay\Mcp;

/**
 * A resource advertised by an MCP server (one entry of `resources/list`).
 */
final class McpResource
{
    public string $uri;

    public string $name;

    public ?string $description;

    public ?string $mimeType;

    public function __construct(string $uri, string $name = '', ?string $description = null, ?string $mimeType = null)
    {
        $this->uri = $uri;
        $this->name = $name;
        $this->description = $description;
        $this->mimeType = $mimeType;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $uri = isset($data['uri']) && is_string($data['uri']) ? $data['uri'] : '';
        if ($uri === '') {
            throw new McpException('MCP server returned a resource without a uri.');
        }

        return new self(
            $uri,
            isset($data['name']) && is_string($data['name']) ? $data['name'] : $uri,
            isset($data['description']) && is_string($data['description']) ? $data['description'] : null,
            isset($data['mimeType']) && is_string($data['mimeType']) ? $data['mimeType'] : null
        );
    }
}
