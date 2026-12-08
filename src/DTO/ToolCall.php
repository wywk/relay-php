<?php

declare(strict_types=1);

namespace Relay\DTO;

use Relay\Streaming\ToolCallAssembler;

/**
 * A tool invocation intent returned by the model.
 *
 * `arguments` is the raw JSON string exactly as the model produced it
 * (streaming providers may assemble it from fragments); use argumentsArray()
 * for the decoded form.
 */
final class ToolCall
{
    /** @var string */
    public string $id;

    /** @var string */
    public string $name;

    /** @var string */
    public string $arguments;

    public function __construct(string $id, string $name, string $arguments)
    {
        $this->id = $id;
        $this->name = $name;
        $this->arguments = $arguments;
    }

    /**
     * Decoded arguments; empty array when the JSON is invalid or empty.
     *
     * @return array<string, mixed>
     */
    public function argumentsArray(): array
    {
        if ($this->arguments === '') {
            return [];
        }

        $decoded = json_decode($this->arguments, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * OpenAI-compatible wire format (assistant message tool_calls entries).
     *
     * @return array<string, mixed>
     */
    public function toOpenAIArray(): array
    {
        return [
            'id' => $this->id,
            'type' => 'function',
            'function' => [
                'name' => $this->name,
                'arguments' => $this->arguments,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromOpenAIArray(array $data): self
    {
        $fn = isset($data['function']) && is_array($data['function']) ? $data['function'] : [];

        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($fn['name'] ?? ''),
            (string) ($fn['arguments'] ?? '')
        );
    }

    /**
     * Assemble finished ToolCall objects from streaming fragments.
     *
     * Fragments use the OpenAI delta shape: a list of entries each carrying
     * an "index" plus optional "id" / function "name" / "arguments" fragment.
     * Fragments sharing an index are merged in order.
     *
     * One-shot convenience for callers that already buffered the fragments;
     * for a live stream prefer {@see ToolCallAssembler}, which merges as
     * chunks arrive and holds O(number of calls) instead of O(chunks).
     *
     * @param list<array<string, mixed>> $deltas
     * @return list<ToolCall>
     */
    public static function accumulate(array $deltas): array
    {
        $assembler = new ToolCallAssembler();
        $assembler->push($deltas);

        return $assembler->calls();
    }
}
