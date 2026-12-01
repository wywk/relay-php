<?php

declare(strict_types=1);

namespace Relay\Context;

use Relay\DTO\Message;

/**
 * Trims chat history to fit a context window, without breaking tool call/result
 * sequences.
 *
 * All strategies keep every `system` message, then operate on "units": a
 * plain message is its own unit, while an assistant message carrying tool
 * calls is grouped with the immediately following tool-result messages into
 * one indivisible unit. This matches the provider APIs' requirement that a
 * tool result always follows the assistant message that requested it.
 *
 * Requests are treated as immutable — copy the result back into a new
 * ChatRequest via `ChatRequest::withMessages()`.
 */
final class MessageWindow
{
    /**
     * Keep every system message and the most recent $limit non-system units.
     *
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    public static function keepLast(array $messages, int $limit): array
    {
        if ($limit < 0) {
            $limit = 0;
        }

        $units = self::units($messages);
        $keep = array_fill(0, count($units), false);

        $nonSystem = [];
        foreach ($units as $index => $unit) {
            if ($unit['system']) {
                $keep[$index] = true;
            } else {
                $nonSystem[] = $index;
            }
        }

        // array_slice($a, -0) means "from offset 0", i.e. the whole array —
        // so handle the zero limit explicitly.
        $recent = $limit === 0 ? [] : array_slice($nonSystem, -$limit);
        foreach ($recent as $index) {
            $keep[$index] = true;
        }

        return self::rebuild($units, $keep);
    }

    /**
     * Keep as many recent units as fit into a character budget.
     * System messages are always kept and their length counts toward the budget.
     *
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    public static function fitChars(array $messages, int $maxChars): array
    {
        return self::fit($messages, $maxChars, false);
    }

    /**
     * Keep as many recent units as fit into an (approximate) token budget.
     *
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    public static function fitTokens(array $messages, int $maxTokens): array
    {
        return self::fit($messages, $maxTokens, true);
    }

    /**
     * Rough token estimate: non-ASCII characters (CJK, emoji) count as one
     * token each, ASCII text as one token per four characters. Good enough
     * for budgeting; providers' own tokenizers remain authoritative for billing.
     */
    public static function estimateTokens(string $text): int
    {
        $length = self::charLength($text);
        if ($length === 0) {
            return 0;
        }

        $nonAscii = preg_match_all('/[^\x00-\x7F]/u', $text);
        $nonAscii = $nonAscii === false ? $length : $nonAscii;
        $ascii = $length - $nonAscii;

        return $nonAscii + (int) ceil($ascii / 4);
    }

    /**
     * @param  list<Message>  $messages
     */
    private static function fit(array $messages, int $budget, bool $byTokens): array
    {
        if ($budget <= 0) {
            $budget = 0;
        }

        $units = self::units($messages);
        $costs = [];
        $keep = array_fill(0, count($units), false);

        foreach ($units as $index => $unit) {
            $costs[$index] = $byTokens ? self::unitTokens($unit) : self::unitChars($unit);
            if ($unit['system']) {
                $keep[$index] = true;
                $budget -= $costs[$index];
            }
        }

        // Walk newest to oldest; a unit is kept whole or dropped whole.
        for ($index = count($units) - 1; $index >= 0; $index--) {
            if ($keep[$index]) {
                continue;
            }
            if ($costs[$index] <= $budget) {
                $keep[$index] = true;
                $budget -= $costs[$index];
            }
        }

        return self::rebuild($units, $keep);
    }

    /**
     * Split messages into units. A unit is ['system' => bool, 'messages' => list<Message>].
     *
     * @param  list<Message>  $messages
     * @return list<array{system: bool, messages: list<Message>}>
     */
    private static function units(array $messages): array
    {
        $units = [];
        $count = count($messages);

        for ($index = 0; $index < $count; $index++) {
            $message = $messages[$index];

            if ($message->role === 'system') {
                $units[] = ['system' => true, 'messages' => [$message]];

                continue;
            }

            $group = [$message];
            if ($message->role === 'assistant' && $message->toolCalls !== null && $message->toolCalls !== []) {
                // Absorb the consecutive tool-result messages that answer this call.
                $next = $index + 1;
                while ($next < $count && $messages[$next]->role === 'tool') {
                    $group[] = $messages[$next];
                    $next++;
                }
                $index = $next - 1;
            }

            $units[] = ['system' => false, 'messages' => $group];
        }

        return $units;
    }

    /**
     * @param  list<array{system: bool, messages: list<Message>}>  $units
     * @param  list<bool>  $keep
     * @return list<Message>
     */
    private static function rebuild(array $units, array $keep): array
    {
        $result = [];
        foreach ($units as $index => $unit) {
            if (! isset($keep[$index]) || ! $keep[$index]) {
                continue;
            }
            foreach ($unit['messages'] as $message) {
                $result[] = $message;
            }
        }

        return $result;
    }

    /**
     * @param  array{system: bool, messages: list<Message>}  $unit
     */
    private static function unitChars(array $unit): int
    {
        $chars = 0;
        foreach ($unit['messages'] as $message) {
            $chars += self::charLength($message->content);
            if ($message->toolCalls !== null) {
                foreach ($message->toolCalls as $call) {
                    $chars += self::charLength($call->name);
                    $chars += self::charLength($call->arguments);
                }
            }
        }

        return $chars;
    }

    /**
     * @param  array{system: bool, messages: list<Message>}  $unit
     */
    private static function unitTokens(array $unit): int
    {
        $tokens = 0;
        foreach ($unit['messages'] as $message) {
            $tokens += self::estimateTokens($message->content);
            if ($message->toolCalls !== null) {
                foreach ($message->toolCalls as $call) {
                    $tokens += self::estimateTokens($call->name);
                    $tokens += self::estimateTokens($call->arguments);
                }
            }
        }

        return $tokens;
    }

    private static function charLength(string $text): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($text, 'UTF-8');
        }

        $count = preg_match_all('/./us', $text);

        return $count === false ? strlen($text) : $count;
    }
}
