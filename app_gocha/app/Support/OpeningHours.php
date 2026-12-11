<?php

namespace App\Support;

/**
 * Opening hours of a business (3-05): a list of {day, opens, closes}, day
 * `mon`..`sun`, times `HH:MM` in 24-hour form. `closes` may be earlier than
 * `opens` (open past midnight) and may be `24:00`. A day with no entry is
 * closed. Up to 3 entries a day (split shifts).
 */
final class OpeningHours
{
    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    private const MAX_PER_DAY = 3;

    /**
     * Valid entries only, sorted by day then opening time, duplicates
     * removed. An invalid entry is dropped, never repaired.
     *
     * @param  array<mixed>  $entries
     * @return list<array{day: string, opens: string, closes: string}>
     */
    public static function clean(array $entries, int $maxEntries): array
    {
        $kept = [];
        $perDay = [];
        foreach ($entries as $entry) {
            if (! self::isValidEntry($entry)) {
                continue;
            }
            $key = $entry['day'].'|'.$entry['opens'].'|'.$entry['closes'];
            if (isset($kept[$key]) || ($perDay[$entry['day']] ?? 0) >= self::MAX_PER_DAY || count($kept) >= $maxEntries) {
                continue;
            }
            $perDay[$entry['day']] = ($perDay[$entry['day']] ?? 0) + 1;
            $kept[$key] = ['day' => $entry['day'], 'opens' => $entry['opens'], 'closes' => $entry['closes']];
        }

        $list = array_values($kept);
        usort($list, static fn (array $a, array $b): int => [array_search($a['day'], self::DAYS, true), $a['opens']]
            <=> [array_search($b['day'], self::DAYS, true), $b['opens']]);

        return $list;
    }

    /**
     * Strict check for owner input: every entry must be valid.
     *
     * @param  array<mixed>  $entries
     */
    public static function allValid(array $entries, int $maxEntries): bool
    {
        if (! array_is_list($entries) || count($entries) > $maxEntries) {
            return false;
        }
        foreach ($entries as $entry) {
            if (! self::isValidEntry($entry)) {
                return false;
            }
        }

        return count(self::clean($entries, $maxEntries)) === count($entries);
    }

    public static function isValidEntry(mixed $entry): bool
    {
        if (! is_array($entry) || count($entry) !== 3 || ! array_key_exists('day', $entry)
            || ! array_key_exists('opens', $entry) || ! array_key_exists('closes', $entry)) {
            return false;
        }
        if (! is_string($entry['day']) || ! in_array($entry['day'], self::DAYS, true)) {
            return false;
        }
        if (! self::isTime($entry['opens'], false) || ! self::isTime($entry['closes'], true)) {
            return false;
        }

        return $entry['opens'] !== $entry['closes'];
    }

    private static function isTime(mixed $value, bool $allow24): bool
    {
        if (! is_string($value) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) !== 1) {
            return $allow24 && $value === '24:00';
        }

        return true;
    }
}
