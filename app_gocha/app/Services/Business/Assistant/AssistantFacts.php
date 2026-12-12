<?php

namespace App\Services\Business\Assistant;

use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Models\CatalogOptionGroup;
use App\Models\CatalogOptionValue;
use App\Support\CatalogCurrency;
use App\Support\OpeningHours;
use InvalidArgumentException;

/**
 * Everything the business assistant may answer from (4-10,
 * docs/design/ai-pipeline.md section 19): the approved profile and the
 * public catalog, as plain data. The prompt shows exactly this; the
 * validator checks the answer against exactly this (prices, links, item
 * refs, phone and email). Built from the database by fromListing(), or from
 * a fixture by fromArray() (the evaluation set), so both use the same rules.
 */
final class AssistantFacts
{
    public const ITEM_REFERENCE = 'c';

    /**
     * @param  array<string, mixed>  $profile  name, category, description, address, noPhysicalAddress, phone, email, website, openingHours
     * @param  list<array<string, mixed>>  $items  ref, type, name, description, priceMinor, durationMinutes, soldOut, options
     */
    private function __construct(
        public readonly array $profile,
        public readonly array $items,
        public readonly ?string $currency,
    ) {}

    /**
     * The approved profile and the available items, in the owner's order. The
     * caller has checked that the listing is approved.
     *
     * @param  iterable<CatalogItem>  $items  CatalogService::publicItems (option groups loaded)
     */
    public static function fromListing(BusinessListing $listing, iterable $items): self
    {
        $labels = (array) config('business.industry_labels', []);
        $category = is_string($listing->category) ? ($labels[$listing->category] ?? null) : null;
        $max = max(1, (int) config('gocha.business_assistant.catalog_items', 80));

        $rows = [];
        foreach ($items as $item) {
            if (count($rows) >= $max) {
                break;
            }
            $rows[] = [
                'ref' => self::ITEM_REFERENCE.$item->id,
                'type' => (string) $item->type,
                'name' => (string) $item->name,
                'description' => $item->description !== null ? (string) $item->description : null,
                'priceMinor' => (int) $item->price_minor,
                'currency' => (string) $item->currency,
                'durationMinutes' => $item->duration_minutes !== null ? (int) $item->duration_minutes : null,
                'soldOut' => $item->isSoldOut(),
                'options' => $item->optionGroups->map(fn (CatalogOptionGroup $group) => [
                    'name' => (string) $group->name,
                    'required' => (bool) $group->is_required,
                    'selection' => (string) $group->selection,
                    'values' => $group->values->map(fn (CatalogOptionValue $value) => [
                        'name' => (string) $value->name,
                        'priceDeltaMinor' => (int) $value->price_delta_minor,
                    ])->values()->all(),
                ])->values()->all(),
            ];
        }

        return self::fromArray([
            'profile' => [
                'name' => (string) $listing->name,
                'category' => $category,
                'description' => $listing->description,
                'address' => $listing->no_physical_address ? null : $listing->address,
                'noPhysicalAddress' => (bool) $listing->no_physical_address,
                'phone' => $listing->phone,
                'email' => $listing->email,
                'website' => $listing->website,
                'openingHours' => OpeningHours::clean(is_array($listing->opening_hours) ? $listing->opening_hours : [], 21),
            ],
            'items' => $rows,
        ]);
    }

    /**
     * @param  array{profile: array<string, mixed>, items?: list<array<string, mixed>>}  $data
     */
    public static function fromArray(array $data): self
    {
        $profile = is_array($data['profile'] ?? null) ? $data['profile'] : null;
        if ($profile === null || ! is_string($profile['name'] ?? null) || trim($profile['name']) === '') {
            throw new InvalidArgumentException('The facts need a profile with a name.');
        }

        $currency = null;
        $items = [];
        foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $item) {
            if (! is_array($item) || ! is_string($item['ref'] ?? null) || ! is_int($item['priceMinor'] ?? null)
                || ! is_string($item['currency'] ?? null) || ! CatalogCurrency::isSupported($item['currency'])) {
                throw new InvalidArgumentException('A catalog item needs a ref, priceMinor and a supported currency.');
            }
            // One currency per business (3-09): an item in another one would make prices ambiguous.
            $currency ??= $item['currency'];
            if ($item['currency'] !== $currency) {
                throw new InvalidArgumentException('A catalog has one currency.');
            }
            $items[] = $item;
        }

        $clean = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;

        return new self([
            'name' => trim($profile['name']),
            'category' => $clean($profile['category'] ?? null),
            'description' => $clean($profile['description'] ?? null),
            'address' => $clean($profile['address'] ?? null),
            'noPhysicalAddress' => (bool) ($profile['noPhysicalAddress'] ?? false),
            'phone' => $clean($profile['phone'] ?? null),
            'email' => $clean($profile['email'] ?? null),
            'website' => $clean($profile['website'] ?? null),
            'openingHours' => is_array($profile['openingHours'] ?? null) ? array_values($profile['openingHours']) : [],
        ], $items, $currency);
    }

    public function decimals(): int
    {
        return $this->currency !== null ? CatalogCurrency::decimals($this->currency) : 2;
    }

    public function website(): ?string
    {
        return $this->profile['website'];
    }

    /** @return list<string> the item refs (c<id>) the prompt shows */
    public function itemReferences(): array
    {
        return array_map(fn (array $item) => (string) $item['ref'], $this->items);
    }

    /**
     * Every amount an answer may quote, in minor units: each item's price,
     * each option's surcharge and each item's price with one of its own
     * surcharges added. Nothing else (no totals, no discounts).
     *
     * @return array<int, true>
     */
    public function allowedAmounts(): array
    {
        $amounts = [];
        foreach ($this->items as $item) {
            $price = (int) $item['priceMinor'];
            $amounts[$price] = true;
            foreach (is_array($item['options'] ?? null) ? $item['options'] : [] as $group) {
                foreach (is_array($group['values'] ?? null) ? $group['values'] : [] as $value) {
                    $delta = (int) ($value['priceDeltaMinor'] ?? 0);
                    $amounts[abs($delta)] = true;
                    $amounts[$price + $delta] = true;
                }
            }
        }

        return $amounts;
    }

    /** "12.50 USD", as the prompt writes every price. */
    public function money(int $minor): string
    {
        $decimals = $this->decimals();

        return number_format($minor / (10 ** $decimals), $decimals, '.', '').' '.($this->currency ?? '');
    }

    /**
     * The profile as the prompt's data block shows it.
     *
     * @return array<string, mixed>
     */
    public function profileForPrompt(): array
    {
        return array_filter($this->profile, fn ($value) => $value !== null && $value !== []);
    }

    /**
     * The catalog as the prompt's data block shows it: prices as text in the
     * one currency, so the model never has to convert minor units.
     *
     * @return list<array<string, mixed>>
     */
    public function catalogForPrompt(): array
    {
        return array_map(function (array $item) {
            $options = [];
            foreach (is_array($item['options'] ?? null) ? $item['options'] : [] as $group) {
                $options[] = [
                    'name' => (string) ($group['name'] ?? ''),
                    'required' => (bool) ($group['required'] ?? false),
                    'choose' => ($group['selection'] ?? 'single') === 'multi' ? 'one or more' : 'one',
                    'values' => array_map(fn (array $value) => array_filter([
                        'name' => (string) ($value['name'] ?? ''),
                        'surcharge' => (int) ($value['priceDeltaMinor'] ?? 0) !== 0 ? $this->money((int) $value['priceDeltaMinor']) : null,
                    ], fn ($field) => $field !== null), is_array($group['values'] ?? null) ? $group['values'] : []),
                ];
            }

            return array_filter([
                'ref' => (string) $item['ref'],
                'type' => (string) ($item['type'] ?? 'product'),
                'name' => (string) ($item['name'] ?? ''),
                'description' => $item['description'] ?? null,
                'price' => $this->money((int) $item['priceMinor']),
                'durationMinutes' => $item['durationMinutes'] ?? null,
                'soldOut' => ($item['soldOut'] ?? false) ? true : null,
                'options' => $options !== [] ? $options : null,
            ], fn ($field) => $field !== null);
        }, $this->items);
    }
}
