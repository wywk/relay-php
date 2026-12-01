<?php

declare(strict_types=1);

namespace Relay\DTO;

/**
 * JSON Schema definition for structured output.
 *
 * Serialized into the OpenAI-compatible `response_format` payload:
 * {"type": "json_schema", "json_schema": {"name": ..., "schema": ..., "strict": true}}
 *
 * Works with OpenAI structured outputs and most compatible runtimes
 * (DeepSeek, Qwen, vLLM, Ollama with structured-output support).
 */
final class JsonSchema
{
    /** @var string */
    public string $name;

    /** @var array<string, mixed> */
    public array $schema;

    /** @var bool */
    public bool $strict;

    /**
     * @param array<string, mixed> $schema raw JSON Schema (object form)
     */
    public function __construct(string $name, array $schema, bool $strict = true)
    {
        $this->name = $name;
        $this->schema = $schema;
        $this->strict = $strict;
    }

    /**
     * @return array<string, mixed>
     */
    public function toResponseFormat(): array
    {
        return [
            'type' => 'json_schema',
            'json_schema' => [
                'name' => $this->name,
                'schema' => $this->schema,
                'strict' => $this->strict,
            ],
        ];
    }
}
