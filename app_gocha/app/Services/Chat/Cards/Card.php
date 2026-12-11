<?php

namespace App\Services\Chat\Cards;

/**
 * The structured card (plan 6.2, task 2-02): one payload shape every
 * interactive message type is drawn from. Presenters build it with these
 * helpers so every card has every slot. Contract: docs/design/structured-card.md
 */
final class Card
{
    /**
     * The card contract version. Raise it only when a card needs a client
     * that understands something new (an app that knows a lower version
     * shows the read-only fallback). Adding a card type does not raise it.
     */
    public const VERSION = 1;

    public const MAX_ROWS = 4;

    public const STYLES = ['primary', 'secondary', 'destructive'];

    public const TONES = ['neutral', 'success', 'warning', 'danger', 'info'];

    /**
     * Row icons are names, not platform glyphs; the app maps them.
     */
    public const ICONS = ['location', 'time', 'calendar', 'people', 'price', 'route', 'info'];

    /**
     * @param  array<string, mixed>  $slots  any of: media, body, rows, choices, choiceMode,
     *                                       primaryAction, secondaryAction, statusBadge, footnote, compact,
     *                                       extraActions, subject
     * @return array<string, mixed>
     */
    public static function make(string $type, string $title, array $slots = []): array
    {
        $rows = array_values(array_filter($slots['rows'] ?? [], fn ($row) => is_array($row)));

        return [
            'version' => self::VERSION,
            'type' => $type,
            'media' => $slots['media'] ?? null,
            'title' => $title,
            'body' => self::nonEmpty($slots['body'] ?? null),
            'rows' => array_slice($rows, 0, self::MAX_ROWS),
            'choices' => array_values($slots['choices'] ?? []),
            'choiceMode' => ($slots['choiceMode'] ?? 'single') === 'multi' ? 'multi' : 'single',
            'primaryAction' => $slots['primaryAction'] ?? null,
            'secondaryAction' => $slots['secondaryAction'] ?? null,
            'statusBadge' => $slots['statusBadge'] ?? null,
            'footnote' => $slots['footnote'] ?? null,
            'compact' => (bool) ($slots['compact'] ?? false),
            // 3-11: more buttons after the two main ones (an owner's "No-show"
            // next to "Completed"), drawn as secondary buttons.
            'extraActions' => array_values(array_filter($slots['extraActions'] ?? [], fn ($action) => is_array($action))),
            // 3-11: what an order or reservation card is about, so the app can
            // send its buttons to the order API ({kind, id, businessId, role,
            // ...}); null for group posts, whose buttons go to `act`.
            'subject' => is_array($slots['subject'] ?? null) ? $slots['subject'] : null,
        ];
    }

    /**
     * A button. `id` is the `act` action the app sends back unchanged, with
     * `choice` when set. Only actions this viewer may take are sent.
     *
     * @return array<string, mixed>
     */
    public static function action(
        string $id,
        string $labelKey,
        string $label,
        string $style = 'primary',
        ?string $choice = null,
        bool $enabled = true,
    ): array {
        return [
            'id' => $id,
            'choice' => $choice,
            'labelKey' => $labelKey,
            'label' => $label,
            'enabled' => $enabled,
            'style' => in_array($style, self::STYLES, true) ? $style : 'primary',
        ];
    }

    /**
     * One icon + text line. `labelKey`/`label` is an optional translated
     * prefix ("Pickup"); `text` is user content shown as is.
     *
     * @return array<string, mixed>
     */
    public static function row(string $icon, string $text, ?string $labelKey = null, ?string $label = null): array
    {
        return [
            'icon' => in_array($icon, self::ICONS, true) ? $icon : 'info',
            'labelKey' => $labelKey,
            'label' => $label,
            'text' => $text,
        ];
    }

    /**
     * One answer of a poll-like card. Tapping it sends `act` with `action`
     * and `choice` = `id`.
     *
     * @return array<string, mixed>
     */
    public static function choice(
        string $id,
        string $label,
        int $count,
        bool $selected,
        bool $enabled,
        ?string $labelKey = null,
        string $action = 'vote',
    ): array {
        return [
            'id' => $id,
            'action' => $action,
            'labelKey' => $labelKey,
            'label' => $label,
            'count' => $count,
            'selected' => $selected,
            'enabled' => $enabled,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function badge(string $key, string $labelKey, string $label, string $tone = 'neutral'): array
    {
        return [
            'key' => $key,
            'labelKey' => $labelKey,
            'label' => $label,
            'tone' => in_array($tone, self::TONES, true) ? $tone : 'neutral',
        ];
    }

    /**
     * A translatable line. `label` is the English text with the params
     * already filled in, for apps that do not know `labelKey`.
     *
     * @param  array<string, string|int>  $params
     * @return array<string, mixed>
     */
    public static function text(string $labelKey, string $label, array $params = []): array
    {
        return [
            'labelKey' => $labelKey,
            'label' => $label,
            'params' => $params,
        ];
    }

    /**
     * @return array{kind: string, url: string}|null
     */
    public static function image(?string $url): ?array
    {
        return $url !== null && $url !== '' ? ['kind' => 'image', 'url' => $url] : null;
    }

    private static function nonEmpty(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
