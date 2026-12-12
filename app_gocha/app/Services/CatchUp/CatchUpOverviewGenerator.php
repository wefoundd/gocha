<?php

namespace App\Services\CatchUp;

use App\Models\CatchUpBrief;
use App\Models\CatchUpOverview;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\Pipeline\AiConsent;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Pipeline\AiGate;
use App\Services\Ai\Pipeline\AiRefusedException;
use App\Services\Ai\Pipeline\AiReservation;
use App\Services\Ai\Prompt\PromptBuilder;
use App\Services\Ai\Prompt\PromptSpec;
use App\Services\CatchUp\Items\CatchUpItemSource;
use App\Services\CatchUp\Items\CatchUpItemVisibility;
use App\Support\ConversationType;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The overall Catch Up summary (4-05): one model call per reader over that
 * reader's per-chat summaries, **never raw messages**. The briefs were
 * already built only from what the reader can see and from senders who
 * agreed (CatchUpBriefGenerator), so nothing reaches this prompt that the
 * per-chat prompts could not hold.
 *
 * Paid only through AiGate as feature `catch_up_overview` (its own daily
 * budget, below `catch_up` in the degrade order). With the pipeline flag off
 * nothing is written and the app shows the shipped briefing line.
 *
 * Run by `gocha:catch-up-generate` after the per-chat briefs.
 *
 * Read through current() only (PR #118 review): an overview is shown only
 * while the pipeline flag and the kill switch are on and it was written from
 * exactly the briefs the reader would get now, each of them still made only
 * of messages the reader can see. A block, a message deleted for everyone,
 * leaving a chat or a deleted brief hides it at once.
 */
class CatchUpOverviewGenerator
{
    public const WRITTEN = 'written';

    public const SKIPPED = 'skipped';

    public const TOO_SOON = 'too_soon';

    /** The model was called (paid) but the answer was not stored. */
    public const DISCARDED = 'discarded';

    public function __construct(
        private MeteredOpenAiClient $openAi,
        private CatchUpBriefValidator $validator,
        private AiGate $gate,
        private AiConsent $consent,
        private CatchUpItemVisibility $visibility,
        private CatchUpItemSource $items,
    ) {
    }

    public function enabled(): bool
    {
        return $this->gate->enabled() && (bool) config('gocha.catch_up.overview.enabled', true);
    }

    /**
     * Refresh the overviews that are due, under their own lock, after the
     * per-chat sweep. Returns how many were written.
     */
    public function refreshDue(string $correlationId): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $lock = Cache::lock('catch-up-overview', 120);
        if (! $lock->get()) {
            return 0;
        }

        $written = 0;
        // Paid attempts, failed ones included: the run's cap.
        $calls = 0;
        $started = microtime(true);
        try {
            $max = max(0, (int) config('gocha.catch_up.overview.max_per_run', 10));
            foreach (User::query()->whereIn('id', $this->dueReaderIds($max * 3))->orderBy('id')->get() as $user) {
                if ($calls >= $max || (microtime(true) - $started) >= 60) {
                    break;
                }

                try {
                    $outcome = $this->refresh($user, $correlationId);
                    if ($outcome === self::WRITTEN) {
                        $written++;
                    }
                    // Every paid attempt counts toward the cap, also one whose answer was discarded.
                    if ($outcome === self::WRITTEN || $outcome === self::DISCARDED) {
                        $calls++;
                    }
                } catch (AiRefusedException $e) {
                    if ($e->stopsEveryone()) {
                        Log::warning('gocha.catch_up.overview_stopped', [
                            'correlation_id' => $correlationId,
                            'reason' => $e->reason,
                        ]);
                        break;
                    }
                } catch (Throwable $e) {
                    // A failed attempt may have been paid: it counts toward the run's cap.
                    $calls++;
                    Log::warning('gocha.catch_up.overview_failed', [
                        'correlation_id' => $correlationId,
                        'user_id' => $user->id,
                        'error' => trim(preg_replace('/\s+/', ' ', $e->getMessage()) ?? ''),
                    ]);
                }
            }
        } finally {
            $lock->release();
        }

        return $written;
    }

    /**
     * Readers with at least `min_conversations` briefs of chats they may open
     * whose overview is missing, or past the minimum refresh time and either
     * older than the newest brief or written from another number of briefs
     * (a chat left or a brief deleted). A cheap pre-filter; the fingerprint in
     * refresh() decides. An overview whose fingerprint no longer matches for
     * another reason (a block, a deleted message) is deleted when it is read
     * (current()), so it is missing here.
     *
     * @return list<int>
     */
    public function dueReaderIds(int $limit): array
    {
        $min = max(1, (int) config('gocha.catch_up.overview.min_conversations', 2));
        $max = max(1, (int) config('gocha.catch_up.overview.max_conversations', 12));
        $cutoff = now()->subSeconds(max(0, (int) config('gocha.catch_up.overview.min_refresh_seconds', 900)));

        return CatchUpBrief::query()
            ->leftJoin('catch_up_overviews', 'catch_up_overviews.user_id', '=', 'catch_up_briefs.user_id')
            // Only briefs sourceBriefs() would use: the reader still has a participant
            // row, and a broadcast list counts only for its owner.
            ->whereExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('conversation_participants')
                ->whereColumn('conversation_participants.conversation_id', 'catch_up_briefs.conversation_id')
                ->whereColumn('conversation_participants.user_id', 'catch_up_briefs.user_id'))
            ->whereExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('conversations')
                ->whereColumn('conversations.id', 'catch_up_briefs.conversation_id')
                ->where(fn ($access) => $access
                    ->where('conversations.type', '!=', ConversationType::BROADCAST)
                    ->orWhereColumn('conversations.created_by_user_id', 'catch_up_briefs.user_id')))
            ->groupBy('catch_up_briefs.user_id', 'catch_up_overviews.generated_at', 'catch_up_overviews.conversation_count')
            ->havingRaw('COUNT(*) >= ?', [$min])
            ->havingRaw(
                '(catch_up_overviews.generated_at IS NULL OR (catch_up_overviews.generated_at <= ? AND (catch_up_overviews.generated_at < MAX(catch_up_briefs.generated_at) OR catch_up_overviews.conversation_count <> (CASE WHEN COUNT(*) > ? THEN ? ELSE COUNT(*) END))))',
                [$cutoff, $max, $max],
            )
            ->orderByRaw('MAX(catch_up_briefs.generated_at) DESC')
            ->limit(max(1, $limit))
            ->pluck('catch_up_briefs.user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @return self::WRITTEN|self::SKIPPED|self::TOO_SOON
     *
     * @throws AiRefusedException when the gate refuses the call
     */
    public function refresh(User $user, string $correlationId): string
    {
        if (! $this->enabled() || ! $this->consent->canTrigger($user, AiConsent::CATCH_UP_OVERVIEW)) {
            return self::SKIPPED;
        }

        $briefs = $this->sourceBriefs($user);
        $existing = CatchUpOverview::query()->where('user_id', $user->id)->first();

        if ($briefs->count() < max(1, (int) config('gocha.catch_up.overview.min_conversations', 2))) {
            // One chat (or none) left: an older overview would talk about chats that are gone.
            $existing?->delete();

            return self::SKIPPED;
        }

        $fingerprint = $this->fingerprint($briefs);
        if ($existing && hash_equals((string) $existing->source_fingerprint, $fingerprint)) {
            return self::SKIPPED;
        }

        $minRefresh = max(0, (int) config('gocha.catch_up.overview.min_refresh_seconds', 900));
        if ($existing?->generated_at && $existing->generated_at->gt(now()->subSeconds($minRefresh))) {
            return self::TOO_SOON;
        }

        // 4-04: the summaries are model output made from other people's messages, and
        // chat names are chosen by members, so all of it is data in a marked block.
        $prompt = PromptBuilder::for(new PromptSpec('catch-up-overview', $this->systemPrompt()))
            ->dataJson(
                'chat_summaries',
                'the per-chat summaries written earlier for the viewer, one object per chat',
                $this->summaries($briefs, $user),
                (int) config('gocha.ai.prompt.catch_up_overview_string_chars', 1200),
            )
            ->build();

        $decoded = $this->gate->run(
            AiFeature::CATCH_UP_OVERVIEW,
            $user,
            fn (AiReservation $reservation) => $this->openAi->chatJsonFor($reservation, $prompt, 'catch-up-overview'),
            null,
            $correlationId,
            AiGate::promptBytes($prompt->messages),
        )->json;

        $validated = $this->validator->validateOverview($decoded);

        // Stored only if the reader still allows it and every brief it was written
        // from is unchanged. The brief rows stay locked until the overview is
        // written: a withdrawal purge deletes those briefs (and then the
        // overviews of their readers) either before this check, which then
        // fails, or after this commit, which deletes what was just stored.
        $ids = $briefs->pluck('id')->all();
        $stored = DB::transaction(function () use ($user, $ids, $fingerprint, $validated, $briefs) {
            if (! $this->consent->stillAllows((int) $user->id, AiConsent::CATCH_UP_OVERVIEW, lock: true)) {
                return false;
            }

            $current = CatchUpBrief::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($current->count() !== count($ids) || ! hash_equals($fingerprint, $this->fingerprint($current))) {
                return false;
            }

            CatchUpOverview::query()->updateOrCreate(
                ['user_id' => $user->id],
                [
                    'summary' => $validated['summary'],
                    'source_fingerprint' => $fingerprint,
                    'conversation_count' => $briefs->count(),
                    'generated_at' => now(),
                ],
            );

            return true;
        });

        Log::info($stored ? 'gocha.catch_up.overview_written' : 'gocha.catch_up.overview_discarded', [
            'correlation_id' => $correlationId,
            'user_id' => $user->id,
            'brief_count' => $briefs->count(),
        ]);

        return $stored ? self::WRITTEN : self::DISCARDED;
    }

    /**
     * The reader's overall summary if it may be shown now, otherwise null.
     * Shown only while the pipeline flag and the kill switch are on, and only
     * when it was written from exactly the briefs sourceBriefs() returns now
     * (same fingerprint) and those are at least `min_conversations`. A stored
     * overview that no longer matches is deleted, so the next sweep writes it
     * again from what the reader can see. With the flag or the kill switch
     * off nothing is deleted, only hidden. The caller checks the reader's own
     * consent.
     */
    public function current(User $user): ?CatchUpOverview
    {
        if (! $this->enabled()) {
            return null;
        }

        $overview = CatchUpOverview::query()->where('user_id', $user->id)->first();
        if (! $overview) {
            return null;
        }

        $briefs = $this->sourceBriefs($user);
        $min = max(1, (int) config('gocha.catch_up.overview.min_conversations', 2));
        if ($briefs->count() < $min
            || ! hash_equals((string) $overview->source_fingerprint, $this->fingerprint($briefs))
            || trim((string) $overview->summary) === '') {
            // Stale: it repeats a brief the reader no longer gets. Deleted only if no
            // newer overview was written meanwhile.
            CatchUpOverview::query()
                ->whereKey($overview->id)
                ->where('source_fingerprint', $overview->source_fingerprint)
                ->delete();

            return null;
        }

        return $overview;
    }

    /**
     * The reader's newest briefs of chats they may open (a participant row,
     * and a broadcast list only for its owner: Conversation::scopeListedFor),
     * leaving out any brief written from a message the reader can no longer
     * see (CatchUpItemVisibility: deleted for everyone, hidden by the reader,
     * sender blocked either way or no longer allowing Catch Up). The per-chat
     * sweep writes such a brief again without that message.
     *
     * @return Collection<int, CatchUpBrief>
     */
    private function sourceBriefs(User $user): Collection
    {
        $briefs = CatchUpBrief::query()
            ->where('user_id', $user->id)
            ->whereIn('conversation_id', Conversation::query()->listedFor($user)->select('conversations.id'))
            ->with('conversation.participants')
            ->orderByDesc('generated_at')
            ->orderByDesc('id')
            ->limit(max(1, (int) config('gocha.catch_up.overview.max_conversations', 12)))
            ->get();

        $sources = $briefs->mapWithKeys(fn (CatchUpBrief $brief) => [$brief->id => $this->sourceMessageIds($brief)]);
        $visible = $this->visibility->visibleMessageIds($user, $sources->flatten()->all());

        return $briefs
            ->filter(function (CatchUpBrief $brief) use ($sources, $visible) {
                foreach ($sources[$brief->id] as $messageId) {
                    if (($visible[$messageId] ?? null) !== (int) $brief->conversation_id) {
                        return false;
                    }
                }

                return true;
            })
            ->values();
    }

    /**
     * The messages a brief was written from: the stored list (PR #118 review),
     * or for an older brief its newest message only.
     *
     * @return list<int>
     */
    private function sourceMessageIds(CatchUpBrief $brief): array
    {
        if (is_array($brief->source_message_ids)) {
            return array_values(array_map('intval', $brief->source_message_ids));
        }

        return $brief->source_message_id ? [(int) $brief->source_message_id] : [];
    }

    /** @param  Collection<int, CatchUpBrief>  $briefs */
    private function fingerprint(Collection $briefs): string
    {
        $parts = $briefs
            ->map(fn (CatchUpBrief $brief) => $brief->id.'@'.($brief->generated_at?->getTimestamp() ?? 0))
            ->sort()
            ->values()
            ->all();

        return hash('sha256', implode('|', $parts));
    }

    /**
     * Only what the per-chat briefs say: the chat's name and kind, priority,
     * summary and the reasons of its open items. No message text. The items
     * come from the configured source and pass the same read-time check as
     * the tab (CatchUpItemVisibility), so a reason whose message the reader
     * can no longer see never reaches this prompt.
     *
     * @param  Collection<int, CatchUpBrief>  $briefs
     * @return list<array{chat: int, kind: string, name: string, priority: string, summary: string, open: list<string>}>
     */
    private function summaries(Collection $briefs, User $user): array
    {
        $open = [];
        foreach ($this->visibility->filter($user, $this->items->itemsFor($user, $briefs)) as $item) {
            $open[$item->conversationId][] = $item->reason;
        }

        $rows = [];
        foreach ($briefs->values() as $index => $brief) {
            $conversation = $brief->conversation;
            $rows[] = [
                'chat' => $index + 1,
                'kind' => $conversation?->isGroup() ? 'group' : 'direct',
                'name' => $this->oneLine((string) ($conversation?->displayNameFor($user) ?? 'Chat')),
                'priority' => (string) $brief->priority,
                'summary' => $this->oneLine((string) $brief->summary),
                'open' => collect($open[(int) $brief->conversation_id] ?? [])
                    ->filter(fn ($reason) => is_string($reason) && trim($reason) !== '')
                    ->take(3)
                    ->map(fn (string $reason) => $this->oneLine($reason))
                    ->values()
                    ->all(),
            ];
        }

        return $rows;
    }

    private function systemPrompt(): string
    {
        return implode(' ', [
            'You write the viewer\'s overall catch up across their chats.',
            'The data is a JSON list with one object per chat: its name, kind, priority, summary and open items, all written earlier for the viewer.',
            'In those summaries "you" means the viewer.',
            'Reply with JSON only using this exact shape: {"summary":"string"}',
            'summary is 2 or 3 short sentences: what needs the viewer first, then what else happened.',
            'Name chats by their name field. Use only facts from the data. Do not invent anything.',
            'Do not use em dashes or en dashes.',
        ]);
    }

    private function oneLine(string $value): string
    {
        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }
}
