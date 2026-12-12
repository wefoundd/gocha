<?php

namespace App\Services\CatchUp;

use App\Models\CatchUpBrief;
use App\Models\CatchUpOverview;
use App\Models\ConversationParticipant;
use App\Models\User;
use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\Pipeline\AiConsent;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Pipeline\AiGate;
use App\Services\Ai\Pipeline\AiRefusedException;
use App\Services\Ai\Pipeline\AiReservation;
use App\Services\Ai\Prompt\PromptBuilder;
use App\Services\Ai\Prompt\PromptSpec;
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
 */
class CatchUpOverviewGenerator
{
    public const WRITTEN = 'written';

    public const SKIPPED = 'skipped';

    public const TOO_SOON = 'too_soon';

    public function __construct(
        private MeteredOpenAiClient $openAi,
        private CatchUpBriefValidator $validator,
        private AiGate $gate,
        private AiConsent $consent,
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
                    if ($this->refresh($user, $correlationId) === self::WRITTEN) {
                        $written++;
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
     * Readers with enough briefs whose overview is missing, or older than the
     * newest brief and past the minimum refresh time. A cheap pre-filter; the
     * fingerprint in refresh() decides.
     *
     * @return list<int>
     */
    public function dueReaderIds(int $limit): array
    {
        $min = max(1, (int) config('gocha.catch_up.overview.min_conversations', 2));
        $cutoff = now()->subSeconds(max(0, (int) config('gocha.catch_up.overview.min_refresh_seconds', 900)));

        return CatchUpBrief::query()
            ->leftJoin('catch_up_overviews', 'catch_up_overviews.user_id', '=', 'catch_up_briefs.user_id')
            ->groupBy('catch_up_briefs.user_id', 'catch_up_overviews.generated_at')
            ->havingRaw('COUNT(*) >= ?', [$min])
            ->havingRaw('(catch_up_overviews.generated_at IS NULL OR (catch_up_overviews.generated_at < MAX(catch_up_briefs.generated_at) AND catch_up_overviews.generated_at <= ?))', [$cutoff])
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

        return $stored ? self::WRITTEN : self::SKIPPED;
    }

    /**
     * The reader's newest briefs of chats they are still in.
     *
     * @return Collection<int, CatchUpBrief>
     */
    private function sourceBriefs(User $user): Collection
    {
        return CatchUpBrief::query()
            ->where('user_id', $user->id)
            ->whereIn('conversation_id', ConversationParticipant::query()->select('conversation_id')->where('user_id', $user->id))
            ->with('conversation.participants')
            ->orderByDesc('generated_at')
            ->orderByDesc('id')
            ->limit(max(1, (int) config('gocha.catch_up.overview.max_conversations', 12)))
            ->get();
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
     * summary and the reasons of its open items. No message text.
     *
     * @param  Collection<int, CatchUpBrief>  $briefs
     * @return list<array{chat: int, kind: string, name: string, priority: string, summary: string, open: list<string>}>
     */
    private function summaries(Collection $briefs, User $user): array
    {
        $rows = [];
        foreach ($briefs->values() as $index => $brief) {
            $conversation = $brief->conversation;
            $rows[] = [
                'chat' => $index + 1,
                'kind' => $conversation?->isGroup() ? 'group' : 'direct',
                'name' => $this->oneLine((string) ($conversation?->displayNameFor($user) ?? 'Chat')),
                'priority' => (string) $brief->priority,
                'summary' => $this->oneLine((string) $brief->summary),
                'open' => collect($brief->items ?? [])
                    ->pluck('reason')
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
