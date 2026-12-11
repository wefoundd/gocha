<?php

namespace App\Services\Business\Extraction;

use App\Support\CatalogItemType;
use App\Support\CatalogOptionSelection;
use App\Support\OpeningHours;

/**
 * The fixed JSON schema of one extraction answer (3-05). Sent to OpenAI as a
 * strict Structured Outputs schema, and checked again here: an answer that
 * does not match it in every key and type is discarded whole. Values are
 * then checked one by one by DraftValidator.
 *
 * The schema has no URL field and no trust or status field (verification,
 * approval, listing status, fees, owner, contact routing): extraction can
 * never set those.
 */
final class DraftSchema
{
    public const NAME = 'business_draft';

    /**
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $nullableString = ['type' => ['string', 'null']];
        $categories = array_values(array_filter((array) config('business.industries', []), 'is_string'));

        $optionValue = self::object([
            'name' => ['type' => 'string'],
            'priceDelta' => $nullableString + ['description' => 'Extra charge as a plain decimal string such as "1.50", or null.'],
        ]);
        $optionGroup = self::object([
            'name' => ['type' => 'string'],
            'selection' => ['type' => 'string', 'enum' => CatalogOptionSelection::all()],
            'required' => ['type' => 'boolean'],
            'values' => ['type' => 'array', 'items' => $optionValue],
        ]);
        $item = self::object([
            'name' => ['type' => 'string'],
            'description' => $nullableString,
            'type' => ['type' => 'string', 'enum' => CatalogItemType::all()],
            'price' => $nullableString + ['description' => 'Price exactly as shown, as a plain decimal string such as "12.50", or null.'],
            'currency' => $nullableString + ['description' => 'ISO 4217 code in capitals, or null.'],
            'durationMinutes' => ['type' => ['integer', 'null']],
            'options' => ['type' => 'array', 'items' => $optionGroup],
        ]);
        $hours = self::object([
            'day' => ['type' => 'string', 'enum' => OpeningHours::DAYS],
            'opens' => ['type' => 'string', 'description' => 'HH:MM, 24-hour.'],
            'closes' => ['type' => 'string', 'description' => 'HH:MM, 24-hour; 24:00 allowed.'],
        ]);

        return self::object([
            'category' => ['type' => ['string', 'null'], 'enum' => array_merge($categories, [null])],
            'description' => $nullableString,
            'phone' => $nullableString,
            'email' => $nullableString,
            'address' => $nullableString,
            'currency' => $nullableString + ['description' => 'ISO 4217 code in capitals of the prices, or null.'],
            'openingHours' => ['type' => 'array', 'items' => $hours],
            'items' => ['type' => 'array', 'items' => $item],
        ]);
    }

    /**
     * Whether $value matches the schema exactly: every listed key present,
     * no other key, every type right, every enum respected.
     */
    public static function conforms(mixed $value): bool
    {
        return self::matches($value, self::schema(), 0);
    }

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @return array<string, mixed>
     */
    private static function object(array $properties): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => array_keys($properties),
            'properties' => $properties,
        ];
    }

    /**
     * The subset of JSON Schema used above: type (with null unions), enum,
     * object properties / required / additionalProperties false, array items.
     *
     * @param  array<string, mixed>  $schema
     */
    private static function matches(mixed $value, array $schema, int $depth): bool
    {
        if ($depth > 8) {
            return false;
        }

        $types = (array) $schema['type'];
        $type = match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_string($value) => 'string',
            is_array($value) && ($value === [] || array_is_list($value)) => 'array',
            is_array($value) => 'object',
            default => 'other',
        };
        // An empty JSON object decodes to [] as well; accept it only where an object is expected.
        if ($value === [] && in_array('object', $types, true) && ! in_array('array', $types, true)) {
            $type = 'object';
        }
        if (! in_array($type, $types, true)) {
            return false;
        }
        if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            return false;
        }

        if ($type === 'object') {
            $properties = $schema['properties'];
            if (array_diff(array_keys($value), array_keys($properties)) !== []
                || array_diff($schema['required'], array_keys($value)) !== []) {
                return false;
            }
            foreach ($properties as $key => $child) {
                if (! self::matches($value[$key], $child, $depth + 1)) {
                    return false;
                }
            }
        }

        if ($type === 'array') {
            foreach ($value as $child) {
                if (! self::matches($child, $schema['items'], $depth + 1)) {
                    return false;
                }
            }
        }

        return true;
    }
}
