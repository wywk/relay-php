<?php

declare(strict_types=1);

namespace Relay\Mcp;

use Relay\DTO\Tool;

/**
 * A tool advertised by an MCP server (one entry of `tools/list`).
 *
 * Keeps the server's original name and JSON Schema; toTool() converts it to
 * Relay's provider-neutral Tool definition, optionally under a different
 * exposed name (McpToolBridge uses sanitised / prefixed names).
 */
final class McpTool
{
    /** @var string original name used in `tools/call` */
    public string $name;

    /** @var string */
    public string $description;

    /** @var array<string, mixed> JSON Schema for the arguments object */
    public array $inputSchema;

    /**
     * @param array<string, mixed> $inputSchema
     */
    public function __construct(string $name, string $description = '', array $inputSchema = [])
    {
        $this->name = $name;
        $this->description = $description;
        $this->inputSchema = $inputSchema;
    }

    /**
     * @param array<string, mixed> $data one entry of the `tools/list` result
     */
    public static function fromArray(array $data): self
    {
        $name = isset($data['name']) && is_string($data['name']) ? $data['name'] : '';
        if ($name === '') {
            throw new McpException('MCP server returned a tool without a name.');
        }

        $description = isset($data['description']) && is_string($data['description']) ? $data['description'] : '';
        $schema = isset($data['inputSchema']) && is_array($data['inputSchema']) ? $data['inputSchema'] : [];

        return new self($name, $description, $schema);
    }

    /**
     * Convert to a Relay tool definition the model can see.
     *
     * @param string|null $name exposed name override; null keeps the MCP name
     */
    public function toTool(?string $name = null): Tool
    {
        $exposed = $name !== null && $name !== '' ? $name : $this->name;
        $parameters = $this->inputSchema !== []
            ? $this->inputSchema
            : ['type' => 'object', 'properties' => []];

        return new Tool(
            $exposed,
            $this->description !== '' ? $this->description : $exposed,
            $parameters
        );
    }
}
