<?php

namespace App\Services\Ai\Output;

/**
 * Checks a decoded model answer against a JSON schema in code (4-04). The
 * provider's strict mode is not trusted on its own, and features that only
 * use JSON mode have no other check.
 *
 * The subset used by Gocha's schemas: type (with null unions), enum, object
 * properties / required / additionalProperties false, array items, and the
 * bounds maxLength, maxItems, minimum, maximum. An object may only have the
 * listed properties: an unknown key fails.
 */
final class JsonSchema
{
    private const MAX_DEPTH = 12;

    /**
     * @param  array<string, mixed>  $schema
     */
    public static function conforms(mixed $value, array $schema): bool
    {
        return self::matches($value, $schema, 0);
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private static function matches(mixed $value, array $schema, int $depth): bool
    {
        if ($depth > self::MAX_DEPTH || ! isset($schema['type'])) {
            return false;
        }

        $types = (array) $schema['type'];
        $type = match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) && ($value === [] || array_is_list($value)) => 'array',
            is_array($value) => 'object',
            default => 'other',
        };
        // An empty JSON object decodes to [] as well; accept it only where an object is expected.
        if ($value === [] && in_array('object', $types, true) && ! in_array('array', $types, true)) {
            $type = 'object';
        }
        // A whole number is a number too.
        if ($type === 'integer' && ! in_array('integer', $types, true) && in_array('number', $types, true)) {
            $type = 'number';
        }
        if (! in_array($type, $types, true)) {
            return false;
        }
        if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            return false;
        }

        if ($type === 'string' && isset($schema['maxLength']) && mb_strlen($value, 'UTF-8') > (int) $schema['maxLength']) {
            return false;
        }
        if (($type === 'integer' || $type === 'number')
            && ((isset($schema['minimum']) && $value < $schema['minimum']) || (isset($schema['maximum']) && $value > $schema['maximum']))) {
            return false;
        }

        if ($type === 'object') {
            $properties = (array) ($schema['properties'] ?? []);
            if (array_diff(array_keys($value), array_keys($properties)) !== []
                || array_diff((array) ($schema['required'] ?? []), array_keys($value)) !== []) {
                return false;
            }
            foreach ($properties as $key => $child) {
                if (array_key_exists($key, $value) && ! self::matches($value[$key], (array) $child, $depth + 1)) {
                    return false;
                }
            }
        }

        if ($type === 'array') {
            if (isset($schema['maxItems']) && count($value) > (int) $schema['maxItems']) {
                return false;
            }
            foreach ($value as $child) {
                if (! self::matches($child, (array) ($schema['items'] ?? []), $depth + 1)) {
                    return false;
                }
            }
        }

        return true;
    }
}
