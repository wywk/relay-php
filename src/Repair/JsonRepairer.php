<?php

declare(strict_types=1);

namespace Relay\Repair;

/**
 * Best-effort, dependency-free repair of LLM-emitted JSON.
 *
 * Models frequently wrap JSON in markdown fences, sprinkle a trailing comma,
 * or prepend/append prose ("Here is your result: {...} hope this helps").
 * This class performs purely textual cleanup so such output can be retried
 * without spending another model call; when that is not enough, it builds a
 * repair prompt that feeds the validation error back to the model.
 *
 * Cleanup never guesses values: it only removes characters that are certainly
 * not part of valid JSON (fences, prose outside the outermost object/array,
 * trailing commas outside string literals). A malformed payload that cannot be
 * salvaged is returned unchanged and the normal retry/fallback path applies.
 */
final class JsonRepairer
{
    /**
     * Normalize a json_repair spec (bool | options array | null) into a
     * concrete options array, or null when repair is disabled.
     *
     * @param mixed $spec
     * @return array<string, mixed>|null
     */
    public static function normalize($spec): ?array
    {
        if ($spec === null || $spec === false) {
            return null;
        }
        if ($spec === true) {
            $spec = [];
        }
        if (! is_array($spec)) {
            return null;
        }

        return [
            'strip_markdown' => (bool) ($spec['strip_markdown'] ?? true),
            'trailing_commas' => (bool) ($spec['trailing_commas'] ?? true),
            'strip_comments' => (bool) ($spec['strip_comments'] ?? false),
            'repair_prompt' => (bool) ($spec['repair_prompt'] ?? true),
            'max_repair_attempts' => max(0, (int) ($spec['max_repair_attempts'] ?? 1)),
        ];
    }

    /**
     * Textually clean a model response into (hopefully) valid JSON.
     *
     * @param array<string, mixed> $options normalized options from normalize()
     */
    public static function clean(string $content, array $options = []): string
    {
        $text = trim($content);

        if (($options['strip_markdown'] ?? true) && strpos($text, '```') === 0) {
            $text = preg_replace('/^```[a-zA-Z]*\s*/', '', $text) ?? $text;
            $text = preg_replace('/\s*```$/', '', trim($text)) ?? $text;
            $text = trim($text);
        }

        // Discard prose before/after the outermost JSON value.
        $text = self::extractOutermost($text);

        if (($options['strip_comments'] ?? false)) {
            $text = self::stripComments($text);
        }
        if (($options['trailing_commas'] ?? true)) {
            $text = self::stripTrailingCommas($text);
        }

        return trim($text);
    }

    /**
     * Build a self-correction prompt from the failed output, the validation
     * error and the required schema.
     *
     * @param array<string, mixed> $schema
     */
    public static function repairPrompt(string $original, string $error, array $schema): string
    {
        $schemaJson = json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($schemaJson === false) {
            $schemaJson = '{}';
        }

        return "Your previous response was not valid JSON matching the required schema.\n"
            ."Validation error: {$error}\n"
            ."Required schema: {$schemaJson}\n"
            ."Return ONLY a single valid JSON object matching the schema — no markdown fences, no comments, no explanatory text.\n"
            ."Previous response:\n{$original}";
    }

    /**
     * Return the substring from the first opening brace/bracket to the last
     * matching closer, dropping surrounding prose. Uses the outermost pair so
     * a preamble like "Result: {...}" is trimmed correctly.
     */
    private static function extractOutermost(string $text): string
    {
        $firstBrace = strpos($text, '{');
        $firstBracket = strpos($text, '[');

        $start = false;
        if ($firstBrace !== false && $firstBracket !== false) {
            $start = min($firstBrace, $firstBracket);
        } elseif ($firstBrace !== false) {
            $start = $firstBrace;
        } elseif ($firstBracket !== false) {
            $start = $firstBracket;
        }
        if ($start === false) {
            return $text;
        }

        $lastBrace = strrpos($text, '}');
        $lastBracket = strrpos($text, ']');
        $end = max($lastBrace === false ? -1 : $lastBrace, $lastBracket === false ? -1 : $lastBracket);

        if ($end > $start) {
            return substr($text, $start, $end - $start + 1);
        }

        return $text;
    }

    /**
     * Remove // and /* ... *\/ comments, respecting string literals.
     */
    private static function stripComments(string $text): string
    {
        $out = '';
        $len = strlen($text);
        $inString = false;
        $escaped = false;

        for ($i = 0; $i < $len; $i++) {
            $c = $text[$i];

            if ($inString) {
                $out .= $c;
                if ($escaped) {
                    $escaped = false;
                } elseif ($c === '\\') {
                    $escaped = true;
                } elseif ($c === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($c === '"') {
                $inString = true;
                $out .= $c;
                continue;
            }

            if ($c === '/' && $i + 1 < $len) {
                $next = $text[$i + 1];
                if ($next === '/') {
                    $i += 2;
                    while ($i < $len && $text[$i] !== "\n") {
                        $i++;
                    }
                    if ($i < $len) {
                        $out .= "\n";
                    }
                    continue;
                }
                if ($next === '*') {
                    $i += 2;
                    while ($i + 1 < $len && ! ($text[$i] === '*' && $text[$i + 1] === '/')) {
                        $i++;
                    }
                    $i++;
                    continue;
                }
            }

            $out .= $c;
        }

        return $out;
    }

    /**
     * Remove trailing commas that precede a closing brace/bracket, scanning
     * outside string literals so commas inside strings are preserved.
     */
    private static function stripTrailingCommas(string $text): string
    {
        $out = '';
        $len = strlen($text);
        $inString = false;
        $escaped = false;

        for ($i = 0; $i < $len; $i++) {
            $c = $text[$i];

            if ($inString) {
                $out .= $c;
                if ($escaped) {
                    $escaped = false;
                } elseif ($c === '\\') {
                    $escaped = true;
                } elseif ($c === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($c === '"') {
                $inString = true;
                $out .= $c;
                continue;
            }

            if ($c === ',') {
                $j = $i + 1;
                while ($j < $len && ($text[$j] === ' ' || $text[$j] === "\t" || $text[$j] === "\n" || $text[$j] === "\r")) {
                    $j++;
                }
                if ($j < $len && ($text[$j] === '}' || $text[$j] === ']')) {
                    continue; // drop the comma
                }
            }

            $out .= $c;
        }

        return $out;
    }
}
