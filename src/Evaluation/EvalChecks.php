<?php

declare(strict_types=1);

namespace Relay\Evaluation;

use Relay\Exceptions\SchemaViolationException;
use Relay\StructuredOutput;

/**
 * Factory for the built-in EvalCheck assertions.
 *
 * Every assertion returns an EvalCheck whose name is derived from the
 * arguments (so the same constraint aggregates consistently across runs in
 * EvalReport) and whose failure detail explains what was expected.
 */
final class EvalChecks
{
    /**
     * The output contains every given substring.
     *
     * @param string|list<string> $needles
     */
    public static function contains($needles): EvalCheck
    {
        $list = self::needleList($needles);
        $label = 'contains('.self::labels($list).')';

        return new EvalCheck($label, static function (EvalOutput $output) use ($list): ?string {
            $text = $output->text();
            $missing = [];
            foreach ($list as $needle) {
                if (strpos($text, $needle) === false) {
                    $missing[] = $needle;
                }
            }

            return $missing === []
                ? null
                : 'missing '.self::labels($missing);
        });
    }

    /**
     * The output contains at least one of the given substrings.
     *
     * @param string|list<string> $needles
     */
    public static function containsAny($needles): EvalCheck
    {
        $list = self::needleList($needles);
        $label = 'containsAny('.self::labels($list).')';

        return new EvalCheck($label, static function (EvalOutput $output) use ($list): ?string {
            $text = $output->text();
            foreach ($list as $needle) {
                if (strpos($text, $needle) !== false) {
                    return null;
                }
            }

            return 'none of '.self::labels($list).' found';
        });
    }

    /**
     * The output contains none of the given substrings.
     *
     * @param string|list<string> $needles
     */
    public static function notContains($needles): EvalCheck
    {
        $list = self::needleList($needles);
        $label = 'notContains('.self::labels($list).')';

        return new EvalCheck($label, static function (EvalOutput $output) use ($list): ?string {
            $text = $output->text();
            $found = [];
            foreach ($list as $needle) {
                if (strpos($text, $needle) !== false) {
                    $found[] = $needle;
                }
            }

            return $found === []
                ? null
                : 'unexpected '.self::labels($found);
        });
    }

    /**
     * The output matches a PCRE pattern (delimiters included).
     */
    public static function regex(string $pattern): EvalCheck
    {
        $label = 'regex('.self::label($pattern).')';

        return new EvalCheck($label, static function (EvalOutput $output) use ($pattern, $label): ?string {
            $matched = @preg_match($pattern, $output->text());
            if ($matched === false) {
                return 'invalid pattern '.$label;
            }

            return $matched === 1 ? null : 'pattern did not match';
        });
    }

    /**
     * The whole output equals the expected text after trimming both sides.
     */
    public static function equals(string $expected): EvalCheck
    {
        $label = 'equals('.self::label($expected).')';

        return new EvalCheck($label, static function (EvalOutput $output) use ($expected): ?string {
            $actual = trim($output->text());

            return $actual === trim($expected)
                ? null
                : 'expected '.self::label($expected).', got '.self::label($actual);
        });
    }

    /**
     * The structured output (or JSON-parsed answer) validates against a JSON
     * Schema subset via StructuredOutput::validate().
     *
     * @param array<string, mixed> $schema
     */
    public static function schema(array $schema): EvalCheck
    {
        $title = isset($schema['title']) && is_string($schema['title']) && $schema['title'] !== ''
            ? $schema['title']
            : 'schema';

        return new EvalCheck('schema('.$title.')', static function (EvalOutput $output) use ($schema): ?string {
            $value = $output->decoded();
            if ($value === null) {
                return 'output is not valid JSON object/array';
            }
            try {
                StructuredOutput::validate($value, $schema);
            } catch (SchemaViolationException $e) {
                return $e->getMessage();
            }

            return null;
        });
    }

    /**
     * Assert a value at a dot-separated JSON path. Nested keys and numeric
     * array indexes both work: 'items.0.id'. When called with one argument the
     * check only asserts that the path exists with a non-null value.
     *
     * @param mixed $expected
     */
    public static function jsonPath(string $path, $expected = null): EvalCheck
    {
        $hasExpected = func_num_args() >= 2;
        $label = $hasExpected
            ? 'jsonPath('.self::label($path).' == '.self::label(self::stringify($expected)).')'
            : 'jsonPath('.self::label($path).')';

        return new EvalCheck($label, static function (EvalOutput $output) use ($path, $expected, $hasExpected): ?string {
            $data = $output->decoded();
            if ($data === null) {
                return 'output is not valid JSON object/array';
            }
            $found = false;
            $actual = null;
            self::dig($data, $path, $found, $actual);
            if (! $found) {
                return 'path '.$path.' not found';
            }
            if (! $hasExpected) {
                return $actual === null ? 'path '.$path.' is null' : null;
            }
            if (self::looseEquals($actual, $expected)) {
                return null;
            }

            return sprintf(
                'path %s expected %s, got %s',
                $path,
                self::stringify($expected),
                self::stringify($actual)
            );
        });
    }

    /**
     * At least one retrieved source lists one of the needles in its
     * identifying fields (source / id / title / name / uri). Every needle must
     * be matched by some source.
     *
     * @param string|list<string> $needles
     */
    public static function sourcesContain($needles): EvalCheck
    {
        $list = self::needleList($needles);
        $label = 'sourcesContain('.self::labels($list).')';

        return new EvalCheck($label, static function (EvalOutput $output) use ($list): ?string {
            $haystacks = [];
            foreach ($output->sources as $source) {
                if (! is_array($source)) {
                    continue;
                }
                $parts = [];
                foreach (['source', 'id', 'title', 'name', 'uri'] as $key) {
                    if (isset($source[$key]) && is_scalar($source[$key])) {
                        $parts[] = (string) $source[$key];
                    }
                }
                $haystacks[] = self::lower(implode(' | ', $parts));
            }

            $missing = [];
            foreach ($list as $needle) {
                $lower = self::lower($needle);
                $hit = false;
                foreach ($haystacks as $haystack) {
                    if (strpos($haystack, $lower) !== false) {
                        $hit = true;
                        break;
                    }
                }
                if (! $hit) {
                    $missing[] = $needle;
                }
            }

            return $missing === []
                ? null
                : 'sources do not mention '.self::labels($missing);
        });
    }

    /**
     * Every named tool appears among the tool calls made by the case.
     *
     * @param string|list<string> $names
     */
    public static function toolsUsed($names): EvalCheck
    {
        $list = self::needleList($names);
        $label = 'toolsUsed('.implode(', ', $list).')';

        return new EvalCheck($label, static function (EvalOutput $output) use ($list): ?string {
            $used = $output->toolNames();
            $missing = [];
            foreach ($list as $name) {
                if (! in_array($name, $used, true)) {
                    $missing[] = $name;
                }
            }

            return $missing === []
                ? null
                : 'tools not called: '.implode(', ', $missing).' (called: '.(implode(', ', $used) ?: 'none').')';
        });
    }

    /**
     * None of the named tools were called.
     *
     * @param string|list<string> $names
     */
    public static function toolsNotUsed($names): EvalCheck
    {
        $list = self::needleList($names);
        $label = 'toolsNotUsed('.implode(', ', $list).')';

        return new EvalCheck($label, static function (EvalOutput $output) use ($list): ?string {
            $used = $output->toolNames();
            $bad = [];
            foreach ($list as $name) {
                if (in_array($name, $used, true)) {
                    $bad[] = $name;
                }
            }

            return $bad === []
                ? null
                : 'unexpected tool calls: '.implode(', ', $bad);
        });
    }

    /**
     * Escape hatch: any callable receiving the EvalOutput. Return true/null to
     * pass, or a string explaining the failure.
     */
    public static function custom(string $name, callable $evaluator): EvalCheck
    {
        return new EvalCheck($name, $evaluator);
    }

    /**
     * @param string|array<string> $needles
     * @return list<string>
     */
    private static function needleList($needles): array
    {
        $list = is_array($needles) ? $needles : [$needles];
        $out = [];
        foreach ($list as $needle) {
            if (! is_string($needle) || $needle === '') {
                throw new \InvalidArgumentException('EvalChecks: needles must be non-empty strings.');
            }
            $out[] = $needle;
        }
        if ($out === []) {
            throw new \InvalidArgumentException('EvalChecks: at least one needle is required.');
        }

        return array_values($out);
    }

    /**
     * @param list<string> $values
     */
    private static function labels(array $values): string
    {
        return implode(', ', array_map([self::class, 'label'], $values));
    }

    private static function label(string $value): string
    {
        $short = strlen($value) > 60 ? substr($value, 0, 57).'...' : $value;

        return '"'.addcslashes($short, "\"\\").'"';
    }

    /**
     * @param mixed $value
     */
    private static function stringify($value): string
    {
        if (is_string($value)) {
            return $value;
        }
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? gettype($value) : $encoded;
    }

    /**
     * @param array<string, mixed> $data
     * @param mixed                $value
     */
    private static function dig(array $data, string $path, bool &$found, &$value = null): bool
    {
        $current = $data;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($current) || ! array_key_exists($segment, $current)) {
                $found = false;

                return false;
            }
            $current = $current[$segment];
        }
        $found = true;
        $value = $current;

        return true;
    }

    /**
     * @param mixed $actual
     * @param mixed $expected
     */
    private static function looseEquals($actual, $expected): bool
    {
        if (is_numeric($actual) && is_numeric($expected)) {
            return (float) $actual === (float) $expected;
        }

        return $actual === $expected;
    }

    private static function lower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }
}
