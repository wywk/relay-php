<?php

declare(strict_types=1);

namespace Relay\DTO;

use Relay\Agent\SchemaGenerator;

/**
 * A function definition exposed to the model (OpenAI "tools" / Anthropic "tools").
 *
 * The model never executes tools — it only returns a ToolCall intent;
 * execution and result feedback stay in application code.
 */
final class Tool
{
    /** @var string */
    public string $name;

    /** @var string */
    public string $description;

    /** @var array<string, mixed> JSON Schema describing the parameters object */
    public array $parameters;

    /**
     * @param array<string, mixed> $parameters
     */
    public function __construct(string $name, string $description, array $parameters)
    {
        $this->name = $name;
        $this->description = $description;
        $this->parameters = $parameters;
    }

    /**
     * Build a Tool whose parameters schema is derived from a callable's
     * signature (PHP types + `@param` descriptions). An explicit `$parameters`
     * array, when given, overrides the generated schema entirely.
     *
     * @param array<string, mixed>|null $parameters
     */
    public static function fromCallable(
        string $name,
        string $description,
        callable $handler,
        ?array $parameters = null
    ): self {
        return new self(
            $name,
            $description,
            $parameters ?? SchemaGenerator::fromCallable($handler)
        );
    }

    /**
     * OpenAI-compatible wire format.
     *
     * @return array<string, mixed>
     */
    public function toOpenAIArray(): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $this->name,
                'description' => $this->description,
                'parameters' => $this->parameters,
            ],
        ];
    }

    /**
     * Anthropic wire format.
     *
     * @return array<string, mixed>
     */
    public function toAnthropicArray(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'input_schema' => $this->parameters,
        ];
    }
}
