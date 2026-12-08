<?php

declare(strict_types=1);

namespace Relay\Agent;

/**
 * Trims oversized tool results before they are fed back into the agent loop.
 *
 * A tool can legitimately return a huge payload (a full DB dump, an HTML page,
 * a long log). Pasting it verbatim into the next turn can blow the context
 * window and cost tokens on every subsequent round. This helper keeps the
 * result within a character budget while preserving as much structure as it
 * can: JSON is truncated value-by-value at the top level (with a marker), and
 * plain text is cut on a UTF-8 boundary.
 *
 * It never throws — an unencodable value simply falls back to a marker string —
 * so it is safe to use inline on the hot path.
 */
final class ResultCompressor
{
    /** @var string marker appended when a value was cut */
    private const MARKER = '…[truncated]';

    /**
     * Build a compressor callable: fn(string $toolName, string $output): string
     *
     * @return callable(string, string): string
     */
    public static function truncate(int $maxChars): callable
    {
        $maxChars = max(1, $maxChars);

        return static function (string $toolName, string $output) use ($maxChars): string {
            return self::compress($output, $maxChars);
        };
    }

    /**
     * Compress a single already-serialized tool result.
     */
    public static function compress(string $output, int $maxChars): string
    {
        $maxChars = max(1, $maxChars);
        if (self::length($output) <= $maxChars) {
            return $output;
        }

        $decoded = json_decode($output, true);
        if (is_array($decoded)) {
            $compressed = self::compressArray($decoded, $maxChars);
            $encoded = json_encode($compressed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $encoded === false ? self::cutText($output, $maxChars) : $encoded;
        }

        return self::cutText($output, $maxChars);
    }

    /**
     * @param array<mixed> $value
     * @return array<mixed>|string
     */
    private static function compressArray(array $value, int $maxChars): array
    {
        // Fast path: already fits once encoded.
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded !== false && self::length($encoded) <= $maxChars) {
            return $value;
        }

        $result = [];
        $budget = $maxChars;
        $truncated = false;

        foreach ($value as $key => $item) {
            $itemEncoded = json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $itemLength = $itemEncoded === false ? 0 : self::length($itemEncoded);

            // Rough per-entry overhead for keys/punctuation.
            if ($itemLength + 8 > $budget) {
                $truncated = true;
                $result[$key] = self::MARKER;
                $budget -= self::length(self::MARKER) + 8;
                if ($budget <= 0) {
                    break;
                }
                continue;
            }

            $result[$key] = $item;
            $budget -= $itemLength + 8;
        }

        if ($truncated) {
            $result['__truncated__'] = true;
        }

        return $result;
    }

    /**
     * Cut on a UTF-8 character boundary and append a marker.
     */
    private static function cutText(string $text, int $maxChars): string
    {
        $marker = self::MARKER;
        $markerLen = self::length($marker);

        // Budget too small to even fit the marker: hard-cut, no marker, so the
        // result never exceeds the caller's limit.
        if ($maxChars <= $markerLen) {
            return self::substr($text, 0, $maxChars);
        }

        $keep = $maxChars - $markerLen;
        // Avoid splitting a multibyte character: mb_substr is boundary-safe.
        return self::substr($text, 0, $keep).$marker;
    }

    private static function length(string $text): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($text, 'UTF-8');
        }

        // Fallback: count UTF-8 codepoints without mbstring.
        $count = preg_match_all('/./us', $text, $m);

        return $count === false ? strlen($text) : $count;
    }

    private static function substr(string $text, int $start, int $length): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($text, $start, $length, 'UTF-8');
        }

        // Fallback: split by codepoints, then re-join.
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            return substr($text, $start, $length);
        }

        return implode('', array_slice($chars, $start, $length));
    }
}
