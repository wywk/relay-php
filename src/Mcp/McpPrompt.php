<?php

declare(strict_types=1);

namespace Relay\Mcp;

/**
 * A prompt template advertised by an MCP server (`prompts/list`).
 */
final class McpPrompt
{
    public string $name;

    public ?string $description;

    /** @var list<array{name: string, description: ?string, required: bool}> */
    public array $arguments;

    /**
     * @param list<array{name: string, description: ?string, required: bool}> $arguments
     */
    public function __construct(string $name, ?string $description = null, array $arguments = [])
    {
        $this->name = $name;
        $this->description = $description;
        $this->arguments = $arguments;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $name = isset($data['name']) && is_string($data['name']) ? $data['name'] : '';
        if ($name === '') {
            throw new McpException('MCP server returned a prompt without a name.');
        }

        $arguments = [];
        if (isset($data['arguments']) && is_array($data['arguments'])) {
            foreach ($data['arguments'] as $argument) {
                if (! is_array($argument) || ! isset($argument['name']) || ! is_string($argument['name'])) {
                    continue;
                }
                $arguments[] = [
                    'name' => $argument['name'],
                    'description' => isset($argument['description']) && is_string($argument['description'])
                        ? $argument['description']
                        : null,
                    'required' => (bool) ($argument['required'] ?? false),
                ];
            }
        }

        return new self(
            $name,
            isset($data['description']) && is_string($data['description']) ? $data['description'] : null,
            $arguments
        );
    }
}
