<?php

declare(strict_types=1);

namespace Relay\DTO;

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
     * @param list<array<string, mixed>> $deltas
     * @return list<ToolCall>
     */
    public static function accumulate(array $deltas): array
    {
        $byIndex = [];

        foreach ($deltas as $delta) {
            if (! is_array($delta)) {
                continue;
            }

            $index = isset($delta['index']) ? (int) $delta['index'] : 0;
            if (! isset($byIndex[$index])) {
                $byIndex[$index] = ['id' => '', 'name' => '', 'arguments' => ''];
            }

            if (isset($delta['id'])) {
                $byIndex[$index]['id'] .= (string) $delta['id'];
            }

            $fn = isset($delta['function']) && is_array($delta['function']) ? $delta['function'] : [];
            if (isset($fn['name'])) {
                $byIndex[$index]['name'] .= (string) $fn['name'];
            }
            if (isset($fn['arguments'])) {
                $byIndex[$index]['arguments'] .= (string) $fn['arguments'];
            }
            // Anthropic-style flat fragment (no nested "function" object).
            if (isset($delta['arguments']) && is_string($delta['arguments'])) {
                $byIndex[$index]['arguments'] .= $delta['arguments'];
            }
            if (isset($delta['name']) && is_string($delta['name'])) {
                $byIndex[$index]['name'] .= $delta['name'];
            }
        }

        ksort($byIndex);

        $calls = [];
        foreach ($byIndex as $entry) {
            $calls[] = new self($entry['id'], $entry['name'], $entry['arguments']);
        }

        return $calls;
    }
}
