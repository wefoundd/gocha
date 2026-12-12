<?php

namespace App\Services\Ai\Consent\Purgers;

use App\Models\CatchUpBrief;
use App\Models\CatchUpOverview;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Services\Ai\Consent\AiDerivedDataPurger;
use Carbon\CarbonInterface;

/**
 * Catch Up briefs that may contain this person: the ones written for them,
 * and (strict, owner decision after the PR #113 review) every reader's brief
 * of every conversation they are in or wrote in. No model call: a deleted
 * brief is written again on the next sweep or message, and the generator
 * leaves this person's messages out from now on.
 *
 * 4-05: the overall summaries of every one of those readers go too, whatever
 * their age, since they were written from the briefs deleted here (an
 * overview's own time says nothing about the briefs it repeats). They come
 * back on the next sweep from the briefs that are left. The readers are
 * taken from the brief rows themselves, read before they are deleted, plus
 * today's participants: a reader who has left the chat still has a brief of
 * it and an overview made from it (PR #118 review).
 */
class CatchUpBriefPurger implements AiDerivedDataPurger
{
    public function purge(int $userId, ?CarbonInterface $before = null): void
    {
        $inTheirChats = fn ($query) => $query
            ->whereIn('conversation_id', ConversationParticipant::query()->select('conversation_id')->where('user_id', $userId))
            // Also a group they have left: their messages are still in it.
            ->orWhereIn('conversation_id', Message::query()->select('conversation_id')->where('sender_user_id', $userId));

        $briefs = fn () => CatchUpBrief::query()
            ->where(fn ($query) => $query
                ->where('user_id', $userId)
                ->orWhere($inTheirChats));

        // Every reader with a brief that may contain this person, of any age, before anything is deleted.
        $readerIds = $briefs()->distinct()->pluck('user_id')
            ->merge(ConversationParticipant::query()->where($inTheirChats)->distinct()->pluck('user_id'))
            ->push($userId)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $briefs()
            ->when($before !== null, fn ($query) => $query->where(fn ($inner) => $inner
                ->whereNull('generated_at')
                ->orWhere('generated_at', '<=', $before)))
            ->delete();

        foreach (array_chunk($readerIds, 500) as $chunk) {
            CatchUpOverview::query()->whereIn('user_id', $chunk)->delete();
        }
    }
}
