<?php

namespace App\Services\CatchUp\Attention;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * When a detected item no longer needs the reader (4-06). Plain rules over
 * ids and dates, no model call, so they hold at read time between two briefs
 * and in the evaluation harness alike.
 *
 * - question: answered once the reader wrote in the chat after it. In a
 *   private chat any later message of the reader counts, for good. In a group
 *   a later message may be about something else, so it only hides the
 *   question until the brief is written again with that message in it (the
 *   reader's message changes the prompt, so it will be); then the model's
 *   answer stands.
 * - deadline: over once its date plus the grace days has passed.
 * - promise: no rule. It goes when a later brief no longer names it (the
 *   model is told to leave out what the reader has done since), or when the
 *   reader dismisses it.
 */
final class AttentionResolution
{
    /**
     * @param  int  $readerLatestMessageId  the newest message the reader wrote in the chat that a brief may show (0: none)
     * @param  int  $briefLatestMessageId  the newest message the brief was written from
     */
    public static function isResolved(
        ?string $signal,
        int $messageId,
        ?string $dueOn,
        bool $privateChat,
        int $readerLatestMessageId,
        int $briefLatestMessageId,
        CarbonInterface $now,
    ): bool {
        if ($signal === AttentionSignal::QUESTION) {
            return $readerLatestMessageId > $messageId
                && ($privateChat || $readerLatestMessageId > $briefLatestMessageId);
        }

        if ($signal === AttentionSignal::DEADLINE && $dueOn !== null) {
            $day = self::day($dueOn);
            $grace = max(0, (int) config('gocha.attention.deadline_grace_days', 1));

            return $day !== null && $now->greaterThan($day->endOfDay()->addDays($grace));
        }

        return false;
    }

    /** A Y-m-d day as a UTC date, or null when it is not one. */
    public static function day(mixed $value): ?Carbon
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $match) !== 1
            || ! checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            return null;
        }

        try {
            return Carbon::createFromFormat('!Y-m-d', $value, 'UTC') ?: null;
        } catch (Throwable) {
            return null;
        }
    }
}
