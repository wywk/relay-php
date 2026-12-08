<?php

declare(strict_types=1);

namespace Relay\Agent;

/**
 * Derive a tool's JSON Schema from a PHP callable's signature.
 *
 * Uses reflection + (optional) `@param` docblock tags so a typed handler can be
 * exposed to the model without hand-writing the parameter object every time:
 *
 *   function (string $city, int $days = 3): string { ... }
 *   -> properties: city:string (required), days:integer
 *
 * Supported scalar types: string, int (integer), float (number), bool, array.
 * Union/intersection and object types fall back to a permissive schema. This is
 * a convenience, not a full type system — for complex shapes pass an explicit
 * `$parameters` array to {@see \Relay\DTO\Tool::fromCallable()}.
 */
final class SchemaGenerator
{
    /**
     * Build the parameters JSON Schema for a callable.
     *
     * @return array<string, mixed>
     */
    public static function fromCallable(callable $handler): array
    {
        try {
            $reflection = self::reflect($handler);
        } catch (\ReflectionException $e) {
            return ['type' => 'object', 'properties' => new \stdClass(), 'required' => []];
        }

        $docParams = self::docblockParams($reflection);
        $properties = [];
        $required = [];

        foreach ($reflection->getParameters() as $param) {
            $name = $param->getName();
            if ($name === 'this') {
                continue;
            }

            $schema = self::typeToSchema($param);
            if (isset($docParams[$name]) && $docParams[$name] !== '') {
                $schema['description'] = $docParams[$name];
            }

            $properties[$name] = $schema;

            if (! $param->isOptional() && ! $param->isVariadic()) {
                $required[] = $name;
            }
        }

        return [
            'type' => 'object',
            'properties' => $properties === [] ? new \stdClass() : $properties,
            'required' => $required,
        ];
    }

    /**
     * @return \ReflectionFunctionAbstract
     */
    private static function reflect(callable $handler)
    {
        if (is_array($handler)) {
            return new \ReflectionMethod($handler[0], $handler[1]);
        }
        if (is_string($handler) && strpos($handler, '::') !== false) {
            return new \ReflectionMethod($handler);
        }
        if (is_object($handler) && ! $handler instanceof \Closure) {
            return new \ReflectionMethod($handler, '__invoke');
        }

        return new \ReflectionFunction($handler);
    }

    /**
     * @return array<string, string> param name => description from @param tags
     */
    private static function docblockParams(\ReflectionFunctionAbstract $reflection): array
    {
        $doc = $reflection->getDocComment();
        if ($doc === false || $doc === '') {
            return [];
        }

        $out = [];
        if (preg_match_all('/@param\s+([^\s]+)\s+\$([A-Za-z_][A-Za-z0-9_]*)\s*(.*)/', $doc, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $out[$m[2]] = trim($m[3]);
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private static function typeToSchema(\ReflectionParameter $param): array
    {
        $type = $param->getType();

        $schema = ['type' => 'string']; // default when untyped

        if ($type instanceof \ReflectionNamedType) {
            $schema = self::namedTypeToSchema($type->getName());
            if ($type->allowsNull()) {
                $schema['nullable'] = true;
            }
        } elseif ($type !== null) {
            return []; // union / intersection: permissive
        }

        if ($param->isDefaultValueAvailable()) {
            $default = $param->getDefaultValue();
            if (is_scalar($default) || $default === null) {
                $schema['default'] = $default;
            }
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private static function namedTypeToSchema(string $name): array
    {
        switch (strtolower($name)) {
            case 'string':
                return ['type' => 'string'];
            case 'int':
            case 'integer':
                return ['type' => 'integer'];
            case 'float':
            case 'double':
                return ['type' => 'number'];
            case 'bool':
            case 'boolean':
                return ['type' => 'boolean'];
            case 'array':
            case 'iterable':
                return ['type' => 'array', 'items' => new \stdClass()];
            default:
                return []; // mixed / object / class: permissive
        }
    }
}
