<?php

namespace App\Services\CatchUp\Attention;

use App\Services\CatchUp\Items\CatchUpItem;

/**
 * The three things 4-06 detects for a reader (docs/design/ai-pipeline.md
 * section 15), and how each maps onto the two item kinds the Catch Up tab
 * already has.
 */
final class AttentionSignal
{
    /** Someone asked the reader something and the reader has not answered. */
    public const QUESTION = 'question';

    /** The reader said they would do something and it still looks open. */
    public const PROMISE = 'promise';

    /** A date or deadline that concerns the reader. */
    public const DEADLINE = 'deadline';

    public const ALL = [self::QUESTION, self::PROMISE, self::DEADLINE];

    /** Detection and dismissal are on: their own switch, and the AI pipeline flag. */
    public static function enabled(): bool
    {
        return (bool) config('gocha.attention.enabled', false)
            && (bool) config('gocha.ai_pipeline.enabled', false);
    }

    public static function isSignal(mixed $value): bool
    {
        return is_string($value) && in_array($value, self::ALL, true);
    }

    /** The section a signal is shown in. */
    public static function kindFor(string $signal): string
    {
        return $signal === self::QUESTION ? CatchUpItem::NEEDS_ATTENTION : CatchUpItem::FOLLOW_UP;
    }

    /**
     * What a dismissal is stored under: the signal, or the kind for an item
     * without one. Never anything else.
     */
    public static function isDismissKey(mixed $value): bool
    {
        return self::isSignal($value)
            || in_array($value, [CatchUpItem::NEEDS_ATTENTION, CatchUpItem::FOLLOW_UP], true);
    }

    /**
     * The keys a dismissal of `$key` also covers: an item dismissed as a
     * question stays dismissed when a later brief names it without a signal
     * (the switch was turned off and on, or its sender's consent changed), and
     * the other way round.
     *
     * @return list<string>
     */
    public static function equivalentKeys(string $key): array
    {
        if (self::isSignal($key)) {
            return [$key, self::kindFor($key)];
        }

        return array_values(array_merge([$key], array_filter(self::ALL, fn (string $signal) => self::kindFor($signal) === $key)));
    }
}
