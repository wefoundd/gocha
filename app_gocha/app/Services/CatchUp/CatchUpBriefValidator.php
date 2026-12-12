<?php

namespace App\Services\CatchUp;

use InvalidArgumentException;

class CatchUpBriefValidator
{
    /** 4-05 item kinds. 4-06 detection uses the same two. */
    public const NEEDS_ATTENTION = 'needs_attention';

    public const FOLLOW_UP = 'follow_up';

    public const KINDS = [self::NEEDS_ATTENTION, self::FOLLOW_UP];

    /** More raw items than this is not a brief, it is a broken answer. */
    private const MAX_RAW_ITEMS = 20;

    /**
     * Checks a model answer for one chat. Structural problems (unknown or
     * missing fields, wrong types) reject the whole answer. An item whose
     * `messageId` was not in this chat's prompt is dropped: the model may only
     * point at messages it was shown (4-05), never at an id it made up or read
     * inside a message.
     *
     * `items` (4-05) and `attention` (shipped) are both optional; when items are
     * present the legacy `attention` strings are their reasons, so older app
     * builds keep showing the same list.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<int, int|string>  $promptMessageIds  the ids of the messages in this chat's prompt
     * @return array{summary: string, attention: array<int, string>, plans: array<int, array{when: string, what: string}>, priority: string, items: array<int, array{kind: string, reason: string, messageId: int}>}
     */
    public function validate(array $payload, array $promptMessageIds = []): array
    {
        $allowed = ['summary', 'attention', 'plans', 'priority', 'items'];
        $unknown = array_diff(array_keys($payload), $allowed);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Catch Up payload has unknown fields.');
        }

        foreach (['summary', 'plans', 'priority'] as $key) {
            if (! array_key_exists($key, $payload)) {
                throw new InvalidArgumentException('Catch Up payload is missing '.$key.'.');
            }
        }
        if (! array_key_exists('attention', $payload) && ! array_key_exists('items', $payload)) {
            throw new InvalidArgumentException('Catch Up payload is missing items.');
        }

        if (! is_string($payload['summary'])) {
            throw new InvalidArgumentException('Catch Up summary must be a string.');
        }

        $summary = $this->cleanText($payload['summary'], 2000);
        if ($summary === '') {
            throw new InvalidArgumentException('Catch Up summary is empty.');
        }

        $payload['attention'] ??= [];
        if (! is_array($payload['attention']) || count($payload['attention']) > 8) {
            throw new InvalidArgumentException('Catch Up attention must be an array of up to 8 items.');
        }

        $attention = [];
        foreach ($payload['attention'] as $item) {
            if (! is_string($item)) {
                throw new InvalidArgumentException('Catch Up attention items must be strings.');
            }
            $text = $this->cleanText($item, 400);
            if ($text !== '') {
                $attention[] = $text;
            }
        }

        if (! is_array($payload['plans']) || count($payload['plans']) > 8) {
            throw new InvalidArgumentException('Catch Up plans must be an array of up to 8 items.');
        }

        $plans = [];
        foreach ($payload['plans'] as $plan) {
            if (! is_array($plan)) {
                throw new InvalidArgumentException('Catch Up plans must be objects.');
            }
            $planUnknown = array_diff(array_keys($plan), ['when', 'what']);
            if ($planUnknown !== []) {
                throw new InvalidArgumentException('Catch Up plan has unknown fields.');
            }
            if (! isset($plan['when'], $plan['what']) || ! is_string($plan['when']) || ! is_string($plan['what'])) {
                throw new InvalidArgumentException('Catch Up plan must include when and what strings.');
            }
            $when = $this->cleanText($plan['when'], 80);
            $what = $this->cleanText($plan['what'], 240);
            if ($what === '') {
                continue;
            }
            $plans[] = [
                'when' => $when,
                'what' => $what,
            ];
        }

        if (! is_string($payload['priority'])) {
            throw new InvalidArgumentException('Catch Up priority must be a string.');
        }

        $priority = strtolower(trim($payload['priority']));
        if (! in_array($priority, ['high', 'medium', 'low'], true)) {
            throw new InvalidArgumentException('Catch Up priority must be high, medium, or low.');
        }

        $items = $this->items($payload['items'] ?? [], $promptMessageIds);
        if ($items !== []) {
            // Older app builds read `attention`: the same items, attention first.
            $attention = array_map(
                fn (array $item) => $item['reason'],
                array_merge(
                    array_filter($items, fn (array $item) => $item['kind'] === self::NEEDS_ATTENTION),
                    array_filter($items, fn (array $item) => $item['kind'] === self::FOLLOW_UP),
                ),
            );
        }

        return [
            'summary' => $summary,
            'attention' => array_values($attention),
            'plans' => array_values($plans),
            'priority' => $priority,
            'items' => $items,
        ];
    }

    /**
     * The overall summary across a reader's chats (4-05): `{"summary": "..."}` only.
     *
     * @param  array<string, mixed>  $payload
     * @return array{summary: string}
     */
    public function validateOverview(array $payload): array
    {
        if (array_keys($payload) !== ['summary'] || ! is_string($payload['summary'])) {
            throw new InvalidArgumentException('Catch Up overview must be {"summary": string}.');
        }

        $summary = $this->cleanText($payload['summary'], 1200);
        if ($summary === '') {
            throw new InvalidArgumentException('Catch Up overview is empty.');
        }

        return ['summary' => $summary];
    }

    /**
     * @param  mixed  $raw
     * @param  array<int, int|string>  $promptMessageIds
     * @return array<int, array{kind: string, reason: string, messageId: int}>
     */
    private function items($raw, array $promptMessageIds): array
    {
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) > self::MAX_RAW_ITEMS) {
            throw new InvalidArgumentException('Catch Up items must be a list of up to '.self::MAX_RAW_ITEMS.' objects.');
        }

        $inPrompt = array_fill_keys(array_map('intval', $promptMessageIds), true);
        $max = max(0, (int) config('gocha.catch_up.max_items_per_conversation', 6));
        $items = [];
        $seen = [];

        foreach ($raw as $item) {
            if (! is_array($item) || array_diff(array_keys($item), ['kind', 'reason', 'messageId']) !== []) {
                throw new InvalidArgumentException('Catch Up items must be objects with kind, reason and messageId.');
            }

            $kind = is_string($item['kind'] ?? null) ? strtolower(trim($item['kind'])) : '';
            $reason = is_string($item['reason'] ?? null) ? $this->cleanText($item['reason'], 240) : '';
            $messageId = $this->messageId($item['messageId'] ?? null);

            // Dropped, not fatal: an unknown kind, no reason, or a message the model was not shown.
            if (! in_array($kind, self::KINDS, true) || $reason === '' || $messageId === null || ! isset($inPrompt[$messageId])) {
                continue;
            }

            $key = $kind.':'.$messageId;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $items[] = ['kind' => $kind, 'reason' => $reason, 'messageId' => $messageId];
            if (count($items) >= $max) {
                break;
            }
        }

        return $items;
    }

    /** A message reference `m123` (4-04 format), or the bare id as a number or digits; anything else is null. */
    private function messageId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^\s*m?(\d{1,18})\s*$/i', $value, $match) === 1) {
            $id = (int) $match[1];

            return $id > 0 ? $id : null;
        }

        return null;
    }

    private function cleanText(string $value, int $max): string
    {
        $value = str_replace(["\u{2014}", "\u{2013}", '—', '–'], ', ', $value);
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? $value);

        if (strlen($value) > $max) {
            $value = rtrim(substr($value, 0, $max));
        }

        return $value;
    }
}
