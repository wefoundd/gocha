<?php

namespace App\Support;

use Closure;
use Illuminate\Validation\Rule;

/**
 * Validation rules for a catalog item as the API takes it (3-09), shared by
 * CatalogController and the AI draft apply step (3-05), so an approved draft
 * item passes exactly the checks a hand-typed item does.
 */
final class CatalogItemRules
{
    /**
     * @return array<string, mixed>
     */
    public static function rules(bool $partial): array
    {
        $limits = config('catalog.limits');
        $required = $partial ? 'sometimes' : 'required';

        return [
            'type' => ['sometimes', 'string', Rule::in(CatalogItemType::all())],
            'name' => [$required, 'string', 'min:1', 'max:'.$limits['name_max']],
            'description' => ['sometimes', 'nullable', 'string', 'max:'.$limits['description_max']],
            'priceMinor' => [$required, self::minorUnits((int) $limits['max_price_minor'])],
            'currency' => [$required, 'string', 'size:3', Rule::in(CatalogCurrency::codes())],
            'available' => ['sometimes', 'boolean'],
            'stock' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.$limits['max_stock']],
            'durationMinutes' => [
                'sometimes',
                'nullable',
                'integer',
                'min:'.$limits['min_duration_minutes'],
                'max:'.$limits['max_duration_minutes'],
            ],
            'options' => ['sometimes', 'nullable', 'array', 'max:'.$limits['max_option_groups']],
            'options.*.id' => ['sometimes', 'nullable', 'integer'],
            'options.*.name' => ['required', 'string', 'min:1', 'max:'.$limits['option_name_max']],
            'options.*.required' => ['sometimes', 'boolean'],
            'options.*.selection' => ['required', 'string', Rule::in(CatalogOptionSelection::all())],
            'options.*.values' => ['required', 'array', 'min:1', 'max:'.$limits['max_option_values']],
            'options.*.values.*.id' => ['sometimes', 'nullable', 'integer'],
            'options.*.values.*.name' => ['required', 'string', 'min:1', 'max:'.$limits['option_name_max']],
            'options.*.values.*.priceDeltaMinor' => ['sometimes', self::minorUnits((int) $limits['max_price_minor'])],
        ];
    }

    /**
     * Money in: a whole number of minor units, 0 to $max. A JSON float (12.5,
     * even 12.0) or a decimal string is refused, never rounded.
     */
    public static function minorUnits(int $max): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($max) {
            $isWhole = is_int($value) || (is_string($value) && preg_match('/^\d{1,12}$/', $value) === 1);
            if (! $isWhole) {
                $fail('The amount must be a whole number of the currency\'s smallest unit (for example cents).');

                return;
            }
            $number = (int) $value;
            if ($number < 0 || $number > $max) {
                $fail("The amount must be between 0 and {$max}.");
            }
        };
    }
}
