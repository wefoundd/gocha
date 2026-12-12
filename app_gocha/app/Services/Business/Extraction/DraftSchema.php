<?php

namespace App\Services\Business\Extraction;

use App\Services\Ai\Output\JsonSchema;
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
     * no other key, every type right, every enum respected (the shared
     * checker of 4-04).
     */
    public static function conforms(mixed $value): bool
    {
        return JsonSchema::conforms($value, self::schema());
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
}
