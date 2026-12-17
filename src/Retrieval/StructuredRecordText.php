<?php

declare(strict_types=1);

namespace Relay\Retrieval;

/**
 * Shared record-to-text renderer for JsonLoader and CsvLoader so both produce
 * identical Document bodies: one "key: value" line per non-empty field.
 *
 * Nested values are rendered as compact JSON (UTF-8, unescaped unicode and
 * slashes); empty strings and null are skipped.
 */
final class StructuredRecordText
{
    /**
     * @param array<string, mixed> $record
     */
    public static function render(array $record): string
    {
        $lines = [];
        foreach ($record as $key => $value) {
            $formatted = self::formatValue($value);
            if ($formatted === '') {
                continue;
            }
            $lines[] = $key.': '.$formatted;
        }

        return implode("\n", $lines);
    }

    /**
     * @param mixed $value
     */
    public static function formatValue($value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_array($value) || is_object($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $encoded === false ? '' : $encoded;
        }

        return '';
    }

    /**
     * PHP 7.4-compatible array_is_list().
     *
     * @param array<mixed> $value
     */
    public static function isList(array $value): bool
    {
        $expected = 0;
        foreach ($value as $key => $ignored) {
            if ($key !== $expected) {
                return false;
            }
            $expected++;
        }

        return true;
    }
}
