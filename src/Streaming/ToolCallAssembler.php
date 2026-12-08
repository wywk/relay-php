<?php

declare(strict_types=1);

namespace Relay\Streaming;

use Relay\DTO\ToolCall;

/**
 * Collects the tool-call fragments scattered across an SSE stream and
 * assembles them into finished {@see ToolCall} objects.
 *
 * Streaming providers never send a complete tool call: the id and name arrive
 * once, then the arguments dribble in as JSON fragments over many chunks (and
 * several calls can interleave, distinguished only by their "index"). Feeding
 * every chunk to an assembler keeps that state in one place instead of asking
 * callers to buffer raw fragments and hand them to ToolCall::accumulate().
 *
 * Memory is O(number of calls), not O(chunks).
 */
final class ToolCallAssembler
{
    /** @var array<int, array{id: string, name: string, arguments: string}> */
    private array $byIndex = [];

    /**
     * Feed one chunk's fragments. Null / empty is a no-op, so callers can pass
     * `$delta->toolCallDeltas` straight through without a null check.
     *
     * @param list<array<string, mixed>>|null $deltas
     */
    public function push(?array $deltas): void
    {
        if ($deltas === null || $deltas === []) {
            return;
        }

        foreach ($deltas as $delta) {
            if (! is_array($delta)) {
                continue;
            }

            $index = isset($delta['index']) ? (int) $delta['index'] : 0;
            if (! isset($this->byIndex[$index])) {
                $this->byIndex[$index] = ['id' => '', 'name' => '', 'arguments' => ''];
            }

            $entry = $this->byIndex[$index];

            if (isset($delta['id'])) {
                $entry['id'] = self::mergeIdentity($entry['id'], (string) $delta['id']);
            }

            // OpenAI nests name/arguments under "function"; Anthropic's mapped
            // fragments are flat. Accept both.
            $fn = isset($delta['function']) && is_array($delta['function']) ? $delta['function'] : [];
            if (isset($fn['name'])) {
                $entry['name'] = self::mergeIdentity($entry['name'], (string) $fn['name']);
            }
            if (isset($fn['arguments'])) {
                $entry['arguments'] .= (string) $fn['arguments'];
            }
            if (isset($delta['name']) && is_string($delta['name'])) {
                $entry['name'] = self::mergeIdentity($entry['name'], $delta['name']);
            }
            if (isset($delta['arguments']) && is_string($delta['arguments'])) {
                $entry['arguments'] .= $delta['arguments'];
            }

            $this->byIndex[$index] = $entry;
        }
    }

    /**
     * The calls assembled so far, ordered by stream index.
     *
     * Safe to call mid-stream: it returns a snapshot without consuming state,
     * so it can be used for progress reporting.
     *
     * @return list<ToolCall>
     */
    public function calls(): array
    {
        if ($this->byIndex === []) {
            return [];
        }

        $rows = $this->byIndex;
        ksort($rows);

        $calls = [];
        foreach ($rows as $row) {
            $calls[] = new ToolCall($row['id'], $row['name'], $row['arguments']);
        }

        return $calls;
    }

    public function hasCalls(): bool
    {
        return $this->byIndex !== [];
    }

    /**
     * Number of distinct calls seen so far.
     */
    public function count(): int
    {
        return count($this->byIndex);
    }

    public function reset(): void
    {
        $this->byIndex = [];
    }

    /**
     * Append an id/name fragment, skipping a redundant repeat.
     *
     * Two shapes exist in the wild: providers that fragment the identity
     * ("get_" + "weather") and proxies that resend the whole identity on every
     * chunk ("get_weather" many times). Plain concatenation breaks the second
     * kind into "get_weatherget_weather"; an exact repeat is therefore ignored.
     * Arguments are never deduped — repeated JSON punctuation is legitimate.
     */
    private static function mergeIdentity(string $current, string $fragment): string
    {
        if ($fragment === '') {
            return $current;
        }
        if ($fragment === $current) {
            return $current;
        }

        return $current.$fragment;
    }
}
