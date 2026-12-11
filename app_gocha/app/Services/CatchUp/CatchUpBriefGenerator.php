<?php

namespace App\Services\CatchUp;

use App\Models\CatchUpBrief;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\PipelineHeartbeat;
use App\Models\User;
use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\OpenAiBudgetExceededException;
use App\Services\Ai\OpenAiCircuitOpenException;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Pipeline\AiGate;
use App\Services\Ai\Pipeline\AiRefusedException;
use App\Services\Ai\Pipeline\AiReservation;
use App\Services\Alerts\SuperAdminAlerter;
use App\Support\MessagePreview;
use App\Support\MessageType;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class CatchUpBriefGenerator
{
    /** A brief was written (one paid call). */
    public const WRITTEN = 'written';

    /** Nothing to do: no consent, no messages, or the brief is already current. */
    public const SKIPPED = 'skipped';

    /** The brief is stale but was refreshed a moment ago (pipeline only). */
    public const TOO_SOON = 'too_soon';

    public function __construct(
        private MeteredOpenAiClient $openAi,
        private CatchUpBriefValidator $validator,
        private SuperAdminAlerter $alerts,
        private AiGate $gate,
    ) {
    }

    /**
     * Refresh one person's brief of one conversation. Used by the AI pipeline
     * (docs/design/ai-pipeline.md) right after new messages; the sweep below
     * does the same for everyone every five minutes.
     *
     * @param  int  $minRefreshSeconds  leave a brief younger than this alone (0 = always refresh)
     * @return self::WRITTEN|self::SKIPPED|self::TOO_SOON
     *
     * @throws AiRefusedException when the pipeline's gate refuses the call
     */
    public function refreshParticipant(ConversationParticipant $participant, string $correlationId, int $minRefreshSeconds = 0): string
    {
        return $this->refresh($participant, $correlationId, $minRefreshSeconds);
    }

    public function generate(string $correlationId): int
    {
        $lockDomain = (string) config('gocha.catch_up.lock_domain', 'catch-up-generate');
        $lockSeconds = (int) config('gocha.catch_up.lock_seconds', 240);
        $lock = Cache::lock($lockDomain, $lockSeconds);

        if (! $lock->get()) {
            Log::info('skipped_lock_held', [
                'lock_domain' => $lockDomain,
                'job' => 'gocha:catch-up-generate',
                'correlation_id' => $correlationId,
            ]);
            $this->recordSkip($lockDomain);
            return 0;
        }

        $started = microtime(true);
        $written = 0;
        $failures = 0;

        try {
            $participants = ConversationParticipant::query()
                ->whereHas('conversation', fn ($query) => $query->whereNotNull('last_message_at'))
                ->orderBy('id')
                ->get();

            $maxRun = (int) config('gocha.catch_up.max_run_seconds', 240);
            $maxCalls = (int) config('gocha.catch_up.max_calls_per_run', 40);
            $calls = 0;

            foreach ($participants as $participant) {
                if ((microtime(true) - $started) >= ($maxRun - 20)) {
                    Log::warning('gocha.catch_up.time_cap', [
                        'correlation_id' => $correlationId,
                        'written' => $written,
                    ]);
                    break;
                }

                if ($calls >= $maxCalls) {
                    break;
                }

                try {
                    $didCall = $this->refreshBrief($participant, $correlationId);
                    if ($didCall) {
                        $calls++;
                        $written++;
                    }
                } catch (OpenAiCircuitOpenException|OpenAiBudgetExceededException $e) {
                    Log::warning('gocha.catch_up.stopped', [
                        'correlation_id' => $correlationId,
                        'reason' => $e->getMessage(),
                    ]);
                    break;
                } catch (AiRefusedException $e) {
                    // Pipeline on: the gate refused. One person's own limit does not stop the others.
                    if (! $e->stopsEveryone()) {
                        continue;
                    }
                    Log::warning('gocha.catch_up.stopped', [
                        'correlation_id' => $correlationId,
                        'reason' => $e->reason,
                    ]);
                    break;
                } catch (Throwable $e) {
                    $failures++;
                    Log::warning('gocha.catch_up.brief_failed', [
                        'correlation_id' => $correlationId,
                        'user_id' => $participant->user_id,
                        'conversation_id' => $participant->conversation_id,
                        'error' => $this->oneLine($e->getMessage()),
                    ]);
                }
            }

            $this->recordSuccess($lockDomain, $written, $correlationId);

            if ($failures > 0) {
                $this->alerts->send(
                    'catch-up',
                    'catch-up-generate',
                    $failures.' conversation brief(s) failed after retries in this run.',
                    '3 attempts, 2 seconds apart',
                    $correlationId,
                );
            }

            return $written;
        } finally {
            $lock->release();
        }
    }

    private function refreshBrief(ConversationParticipant $participant, string $correlationId): bool
    {
        return $this->refresh($participant, $correlationId, 0) === self::WRITTEN;
    }

    private function refresh(ConversationParticipant $participant, string $correlationId, int $minRefreshSeconds): string
    {
        $user = User::query()->find($participant->user_id);
        $conversation = Conversation::query()
            ->with('participants')
            ->find($participant->conversation_id);

        if (! $user || ! $conversation) {
            return self::SKIPPED;
        }

        // Summaries send chat text to OpenAI, so they need the reader's opt-in
        // and only include messages from senders who opted in (guideline 5.1.2).
        if (! $user->allowsAiProcessing()) {
            return self::SKIPPED;
        }

        $limit = (int) config('gocha.catch_up.max_messages_per_conversation', 20);
        $messages = Message::query()
            ->where('conversation_id', $conversation->id)
            ->with('sender')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->filter(fn (Message $message) => (int) $message->sender_user_id === (int) $user->id
                || ($message->sender?->allowsAiProcessing() ?? false))
            ->values();

        if ($messages->isEmpty()) {
            return self::SKIPPED;
        }

        /** @var Message $latest */
        $latest = $messages->last();
        $existing = CatchUpBrief::query()
            ->where('user_id', $user->id)
            ->where('conversation_id', $conversation->id)
            ->first();

        if ($existing && (int) $existing->source_message_id === (int) $latest->id) {
            return self::SKIPPED;
        }

        if ($minRefreshSeconds > 0 && $existing?->generated_at
            && $existing->generated_at->gt(now()->subSeconds($minRefreshSeconds))) {
            return self::TOO_SOON;
        }

        $transcript = $this->assembleTranscript($messages, $user);
        $decoded = $this->summarize($user, (int) $conversation->id, [
            [
                'role' => 'system',
                'content' => $this->systemPrompt(),
            ],
            [
                'role' => 'user',
                'content' => $transcript,
            ],
        ], $correlationId);

        $validated = $this->validator->validate($decoded);

        CatchUpBrief::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'conversation_id' => $conversation->id,
            ],
            [
                'summary' => $validated['summary'],
                'attention' => $validated['attention'],
                'plans' => $validated['plans'],
                'priority' => $validated['priority'],
                'source_message_id' => $latest->id,
                'source_created_at' => $latest->created_at,
                'generated_at' => now(),
            ],
        );

        Log::info('gocha.catch_up.brief_written', [
            'correlation_id' => $correlationId,
            'user_id' => $user->id,
            'conversation_id' => $conversation->id,
            'source_message_id' => $latest->id,
            'message_count' => $messages->count(),
            'priority' => $validated['priority'],
        ]);

        return self::WRITTEN;
    }

    /**
     * The one model call of a brief. Pipeline flag off: the shipped path
     * (hourly call budget of MeteredOpenAiClient). Flag on: through AiGate, so
     * consent, the circuit breaker, the money budgets and the ledger apply to
     * the sweep and to the event-driven jobs alike.
     *
     * @param  array<int, array{role: string, content: string}>  $prompt
     * @return array<string, mixed>
     */
    private function summarize(User $user, int $conversationId, array $prompt, string $correlationId): array
    {
        if (! $this->gate->enabled()) {
            return $this->openAi->chatJson($prompt, $correlationId, 'catch-up-summarize');
        }

        return $this->gate->run(
            AiFeature::CATCH_UP,
            $user,
            fn (AiReservation $reservation) => $this->openAi->chatJsonFor($reservation, $prompt, 'catch-up-summarize'),
            $conversationId,
            $correlationId,
        )->json;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Message>  $messages
     */
    private function assembleTranscript($messages, User $viewer): string
    {
        $lines = [];
        foreach ($messages as $message) {
            $who = (int) $message->sender_user_id === (int) $viewer->id
                ? 'You'
                : ($message->sender?->chatDisplayName() ?? 'Member');
            $text = trim((string) $message->body);
            if ($text === '') {
                $text = match ($message->type) {
                    // Named so the summary can say what was shared, not just "[file]".
                    MessageType::VOICE, MessageType::FILE => '['.MessagePreview::for($message).']',
                    default => '['.$message->type.']',
                };
            }
            $lines[] = $who.': '.$text;
        }

        return implode("\n", $lines);
    }

    private function systemPrompt(): string
    {
        return implode(' ', [
            'You summarize one chat for the viewer.',
            'Reply with JSON only using this exact shape:',
            '{"summary":"string","attention":["string"],"plans":[{"when":"string","what":"string"}],"priority":"high|medium|low"}',
            'summary is 1 or 2 sentences about what the viewer missed or the current state.',
            'attention lists only items that need the viewer reply or action. Use an empty array if none.',
            'plans lists dated plans mentioned in the messages. Use an empty array if none.',
            'priority is high if the viewer must act soon, medium if useful, low otherwise.',
            'Use only facts from the messages. Do not invent names, times, or plans.',
            'Do not use em dashes or en dashes.',
        ]);
    }

    private function recordSuccess(string $lockDomain, int $written, string $correlationId): void
    {
        PipelineHeartbeat::query()->updateOrCreate(
            ['lock_domain' => $lockDomain],
            [
                'completed_at' => now(),
                'row_count' => $written,
                'correlation_id' => $correlationId,
                'skip_streak' => 0,
                'last_skip_at' => null,
            ],
        );
    }

    private function recordSkip(string $lockDomain): void
    {
        $row = PipelineHeartbeat::query()->firstOrCreate(
            ['lock_domain' => $lockDomain],
            ['skip_streak' => 0],
        );
        $row->forceFill([
            'skip_streak' => ((int) $row->skip_streak) + 1,
            'last_skip_at' => now(),
        ])->save();
    }

    private function oneLine(string $value): string
    {
        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }
}
