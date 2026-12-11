<?php

namespace App\Services\Business\Extraction;

use App\Support\BusinessContact;
use App\Support\CatalogCurrency;
use App\Support\CatalogItemType;
use App\Support\CatalogOptionSelection;
use App\Support\OpeningHours;

/**
 * Checks every value of a schema-conforming extraction answer (3-05).
 * The answer is untrusted: it may have been steered by text on a website
 * or in a photo. A value that breaks a rule is dropped (null, or the item
 * left out); nothing is repaired or guessed. What is left is an AI draft
 * that the owner still has to approve.
 *
 * Rules: category from config/business.php; prices non-negative integers of
 * minor units within the catalog maximum, converted from the copied decimal
 * by string arithmetic; one supported currency (config/catalog.php) for the
 * whole draft, an item priced in another one loses its price; lengths and
 * counts capped; phone and email checked; no links anywhere in text.
 */
final class DraftValidator
{
    public const STATUS = 'ai_draft';

    public const SOURCE_WEBSITE = 'website';

    public const SOURCE_UPLOAD = 'upload';

    /** Invisible characters (same set as the website reader) and control characters except newline. */
    private const INVISIBLE = '/[\x{0000}-\x{0008}\x{000E}-\x{001F}\x{007F}-\x{009F}\x{00AD}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}\x{E0000}-\x{E007F}]/u';

    /** A link or a script/data scheme anywhere in a text field drops the field. */
    private const LINK = '~(?:\b[a-z][a-z0-9+.\-]{1,20}://|\bwww\.|\b(?:javascript|vbscript|mailto)\s*:|\[[^\]]*\]\s*\()~iu';

    private int $dropped = 0;

    /**
     * @param  array<string, mixed>  $output  an answer that passed DraftSchema::conforms
     * @return array{
     *     profile: array<string, array{value: mixed, status: string, source: string}|null>,
     *     currency: string|null,
     *     items: list<array<string, mixed>>,
     *     dropped: int
     * }
     */
    public function validate(array $output, string $source): array
    {
        $this->dropped = 0;
        $config = (array) config('gocha.business_extraction');
        $catalog = (array) config('catalog.limits');

        $field = fn (mixed $value): ?array => $value === null ? null : ['value' => $value, 'status' => self::STATUS, 'source' => $source];

        $hours = is_array($output['openingHours'] ?? null)
            ? OpeningHours::clean($output['openingHours'], (int) ($config['max_hours_entries'] ?? 21))
            : [];
        $this->dropped += max(0, count((array) ($output['openingHours'] ?? [])) - count($hours));

        $profile = [
            'category' => $field($this->category($output['category'] ?? null)),
            'description' => $field($this->text($output['description'] ?? null, (int) ($config['description_max'] ?? 2000), true, true)),
            'phone' => $field($this->phone($output['phone'] ?? null, (int) ($config['phone_max'] ?? 32))),
            'email' => $field($this->email($output['email'] ?? null, (int) ($config['email_max'] ?? 254))),
            'address' => $field($this->text($output['address'] ?? null, (int) ($config['address_max'] ?? 255), false, false)),
            'openingHours' => $field($hours === [] ? null : $hours),
        ];

        $currency = $this->currency($output['currency'] ?? null, (array) ($output['items'] ?? []));

        $items = [];
        $seen = [];
        $maxItems = max(0, (int) ($config['max_items'] ?? 150));
        foreach ((array) ($output['items'] ?? []) as $raw) {
            if (count($items) >= $maxItems) {
                $this->dropped++;

                continue;
            }
            $item = is_array($raw) ? $this->item($raw, $currency, $catalog, $source) : null;
            if ($item === null) {
                $this->dropped++;

                continue;
            }
            $key = mb_strtolower($item['name']).'|'.$item['type'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $items[] = $item;
        }

        return ['profile' => $profile, 'currency' => $currency, 'items' => $items, 'dropped' => $this->dropped];
    }

    public function category(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value) && in_array($value, (array) config('business.industries', []), true)) {
            return $value;
        }
        $this->dropped++;

        return null;
    }

    /**
     * Plain text: invisible and control characters removed, spaces folded,
     * trimmed. A link drops the field. Over $max: cut at a word when
     * $truncate (free text), otherwise dropped (names, addresses).
     */
    public function text(mixed $value, int $max, bool $truncate, bool $keepNewlines): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            $this->dropped++;

            return null;
        }

        $text = (string) preg_replace(self::INVISIBLE, '', $value);
        $text = $keepNewlines
            ? (string) preg_replace(["/[^\S\n]+/u", "/ *\n */u", "/\n{3,}/u"], [' ', "\n", "\n\n"], $text)
            : (string) preg_replace('/\s+/u', ' ', $text);
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        if (preg_match(self::LINK, $text) === 1) {
            $this->dropped++;

            return null;
        }
        if (mb_strlen($text) > $max) {
            if (! $truncate) {
                $this->dropped++;

                return null;
            }
            $cut = mb_substr($text, 0, $max);
            $space = mb_strrpos($cut, ' ');
            $text = rtrim($space !== false && $space > $max * 0.6 ? mb_substr($cut, 0, $space) : $cut);
        }

        return $text;
    }

    public function phone(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = is_string($value) ? trim($value) : null;
        if ($text !== null && BusinessContact::isPhone($text, $max)) {
            return $text;
        }
        $this->dropped++;

        return null;
    }

    public function email(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = is_string($value) ? trim($value) : null;
        if ($text !== null && BusinessContact::isEmail($text, $max)) {
            return $text;
        }
        $this->dropped++;

        return null;
    }

    /**
     * The one currency of the draft: the top-level code when it is a
     * supported one, else the code every priced item agrees on. Codes are
     * taken exactly as given (upper case, three letters); "usd" or "$" is
     * not a code.
     *
     * @param  array<mixed>  $items
     */
    public function currency(mixed $topLevel, array $items): ?string
    {
        if (is_string($topLevel) && CatalogCurrency::isSupported($topLevel)) {
            return $topLevel;
        }
        if ($topLevel !== null) {
            $this->dropped++;
        }

        $codes = [];
        foreach ($items as $item) {
            $code = is_array($item) ? ($item['currency'] ?? null) : null;
            if (is_string($code) && CatalogCurrency::isSupported($code)) {
                $codes[$code] = true;
            }
        }

        return count($codes) === 1 ? (string) array_key_first($codes) : null;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $catalog  config('catalog.limits')
     * @return array<string, mixed>|null null when the item has no usable name or type
     */
    public function item(array $raw, ?string $currency, array $catalog, string $source): ?array
    {
        $name = $this->text($raw['name'] ?? null, (int) $catalog['name_max'], false, false);
        $type = $raw['type'] ?? null;
        if ($name === null || ! is_string($type) || ! in_array($type, CatalogItemType::all(), true)) {
            return null;
        }

        // The draft has one currency. An item that states another one (or an
        // unsupported one) loses its price and its option surcharges.
        $itemCurrency = $raw['currency'] ?? null;
        $priced = $currency !== null && ($itemCurrency === null || $itemCurrency === $currency);
        $decimals = $currency !== null ? CatalogCurrency::decimals($currency) : 0;
        $max = (int) $catalog['max_price_minor'];

        $priceMinor = null;
        if (($raw['price'] ?? null) !== null) {
            $priceMinor = $priced ? MinorUnits::fromDecimal($raw['price'], $decimals, $max) : null;
            if ($priceMinor === null) {
                $this->dropped++;
            }
        }

        $duration = null;
        $rawDuration = $raw['durationMinutes'] ?? null;
        if ($rawDuration !== null) {
            $inRange = is_int($rawDuration)
                && $rawDuration >= (int) $catalog['min_duration_minutes']
                && $rawDuration <= (int) $catalog['max_duration_minutes'];
            if ($type === CatalogItemType::SERVICE && $inRange) {
                $duration = $rawDuration;
            } else {
                $this->dropped++;
            }
        }

        return [
            'status' => self::STATUS,
            'source' => $source,
            'type' => $type,
            'name' => $name,
            'description' => $this->text($raw['description'] ?? null, (int) $catalog['description_max'], true, true),
            'priceMinor' => $priceMinor,
            // The currency the price and every surcharge were converted in
            // (null when none was: no price and only zero surcharges).
            'currency' => $priced ? $currency : null,
            'durationMinutes' => $duration,
            'options' => $this->options((array) ($raw['options'] ?? []), $priced, $decimals, $catalog),
        ];
    }

    /**
     * @param  array<mixed>  $groups
     * @param  array<string, mixed>  $catalog
     * @return list<array{name: string, required: bool, selection: string, values: list<array{name: string, priceDeltaMinor: int}>}>
     */
    private function options(array $groups, bool $priced, int $decimals, array $catalog): array
    {
        $kept = [];
        foreach ($groups as $group) {
            if (count($kept) >= (int) $catalog['max_option_groups']) {
                $this->dropped++;

                continue;
            }
            $name = is_array($group) ? $this->text($group['name'] ?? null, (int) $catalog['option_name_max'], false, false) : null;
            $selection = is_array($group) ? ($group['selection'] ?? null) : null;
            $required = is_array($group) ? ($group['required'] ?? null) : null;
            if ($name === null || ! in_array($selection, CatalogOptionSelection::all(), true) || ! is_bool($required)) {
                $this->dropped++;

                continue;
            }

            $values = [];
            $seen = [];
            foreach ((array) ($group['values'] ?? []) as $value) {
                if (count($values) >= (int) $catalog['max_option_values']) {
                    $this->dropped++;

                    continue;
                }
                $valueName = is_array($value) ? $this->text($value['name'] ?? null, (int) $catalog['option_name_max'], false, false) : null;
                $rawDelta = is_array($value) ? ($value['priceDelta'] ?? null) : null;
                // No surcharge stated means none. A stated one must be valid and in the draft's currency.
                $delta = $rawDelta === null ? 0 : ($priced ? MinorUnits::fromDecimal($rawDelta, $decimals, (int) $catalog['max_price_minor']) : null);
                if ($valueName === null || $delta === null) {
                    $this->dropped++;

                    continue;
                }
                if (isset($seen[mb_strtolower($valueName)])) {
                    continue;
                }
                $seen[mb_strtolower($valueName)] = true;
                $values[] = ['name' => $valueName, 'priceDeltaMinor' => $delta];
            }

            if ($values === []) {
                $this->dropped++;

                continue;
            }
            $kept[] = ['name' => $name, 'required' => $required, 'selection' => $selection, 'values' => $values];
        }

        return $kept;
    }
}
