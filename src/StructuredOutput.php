<?php

declare(strict_types=1);

namespace Relay;

use Relay\DTO\ChatResponse;
use Relay\Exceptions\SchemaViolationException;

/**
 * Lightweight JSON Schema validator for structured output.
 *
 * Supports the subset that matters for LLM structured output:
 * type, required, properties, items, enum — validated recursively.
 * Not a full spec implementation; strict conformance is enforced by
 * the provider side (`response_format: json_schema`), this is the
 * client-side safety net for providers that don't guarantee it.
 */
final class StructuredOutput
{
    /**
     * Decode and validate a ChatResponse against a JSON Schema.
     *
     * @param  array<string, mixed>  $schema  raw JSON Schema (object form)
     * @return array<string, mixed> the decoded JSON as an array
     *
     * @throws SchemaViolationException on invalid JSON or schema violations
     */
    public static function decode(ChatResponse $response, array $schema): array
    {
        $data = self::decodeContent($response->content);

        self::validate($data, $schema, '$');

        return $data;
    }

    /**
     * Decode a raw JSON string, tolerating markdown code fences some models wrap around output.
     *
     * @return mixed
     *
     * @throws SchemaViolationException
     */
    public static function decodeContent(string $content)
    {
        $trimmed = trim($content);

        if (strpos($trimmed, '```') === 0) {
            $trimmed = preg_replace('/^```[a-zA-Z]*\s*/', '', $trimmed);
            $trimmed = preg_replace('/\s*```$/', '', trim($trimmed));
        }

        $data = json_decode((string) $trimmed, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new SchemaViolationException(
                'Response content is not valid JSON: '.json_last_error_msg()
            );
        }

        return $data;
    }

    /**
     * Validate a decoded value against a JSON Schema subset, recursively.
     *
     * @param  mixed  $value
     * @param  array<string, mixed>  $schema
     *
     * @throws SchemaViolationException on the first violation found
     */
    public static function validate($value, array $schema, string $path = '$'): void
    {
        if (isset($schema['enum']) && is_array($schema['enum'])) {
            $matched = false;
            foreach ($schema['enum'] as $allowed) {
                if ($value === $allowed) {
                    $matched = true;
                    break;
                }
            }
            if (! $matched) {
                throw new SchemaViolationException(
                    sprintf('%s: value %s is not one of the allowed enum values.', $path, json_encode($value)),
                    $path
                );
            }
        }

        if (! isset($schema['type'])) {
            return;
        }

        $type = $schema['type'];

        if (! self::checkType($value, $type)) {
            throw new SchemaViolationException(
                sprintf('%s: expected type %s, got %s.', $path, $type, gettype($value)),
                $path
            );
        }

        if ($type === 'object') {
            /** @var array<string, mixed> $value */
            $properties = isset($schema['properties']) && is_array($schema['properties'])
                ? $schema['properties']
                : [];

            if (isset($schema['required']) && is_array($schema['required'])) {
                foreach ($schema['required'] as $required) {
                    if (! is_string($required) || ! array_key_exists($required, $value)) {
                        throw new SchemaViolationException(
                            sprintf('%s: missing required property "%s".', $path, (string) $required),
                            $path.'.'.(string) $required
                        );
                    }
                }
            }

            foreach ($value as $key => $child) {
                if (isset($properties[$key]) && is_array($properties[$key])) {
                    self::validate($child, $properties[$key], $path.'.'.$key);
                }
            }
        }

        if ($type === 'array' && isset($schema['items']) && is_array($schema['items'])) {
            /** @var list<mixed> $value */
            foreach ($value as $index => $item) {
                self::validate($item, $schema['items'], $path.'['.$index.']');
            }
        }
    }

    /**
     * @param  mixed  $value
     */
    private static function checkType($value, string $type): bool
    {
        switch ($type) {
            case 'object':
                return is_array($value);
            case 'array':
                return is_array($value);
            case 'string':
                return is_string($value);
            case 'integer':
                return is_int($value);
            case 'number':
                return is_int($value) || is_float($value);
            case 'boolean':
                return is_bool($value);
            case 'null':
                return $value === null;
            default:
                return true;
        }
    }
}
