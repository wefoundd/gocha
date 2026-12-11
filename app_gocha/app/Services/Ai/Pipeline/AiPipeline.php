<?php

namespace App\Services\Ai\Pipeline;

use App\Jobs\Ai\ProcessConversationAi;
use App\Models\Conversation;
use App\Models\Message;
use App\Support\ConversationType;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

/**
 * The event-driven AI pipeline (4-01, docs/design/ai-pipeline.md).
 *
 *   new message -> messagesCreated() -> one delayed ProcessConversationAi per
 *   conversation and window (debounce) -> process() -> consumers -> AiGate.
 *
 * Off unless GOCHA_AI_PIPELINE_ENABLED is on. Nothing here calls OpenAI inside
 * a request: the hook only writes two cache keys and queues an id, and on a
 * `sync` queue outside local/testing it does nothing at all (the 5-minute
 * Catch Up sweep stays the fallback in every case).
 */
class AiPipeline
{
    public function enabled(): bool
    {
        return (bool) config('gocha.ai_pipeline.enabled');
    }

    public function queueName(): string
    {
        return (string) config('gocha.ai_pipeline.queue', 'ai');
    }

    /**
     * Called by ChatRealtime after the messages were committed. Never throws
     * outside tests and never delays the send.
     *
     * @param  list<Message>  $messages
     */
    public function messagesCreated(array $messages): void
    {
        if (! $this->enabled() || $messages === []) {
            return;
        }

        try {
            $types = (array) config('gocha.ai_pipeline.trigger_types', []);
            $messages = array_values(array_filter(
                $messages,
                fn (Message $message) => $message->deleted_at === null && in_array((string) $message->type, $types, true),
            ));
            if ($messages === []) {
                return;
            }

            if ($this->queueRunsInRequest()) {
                // Same gate as push and transcription: a sync queue would call OpenAI inside the request.
                if (Cache::add('gocha.ai_pipeline.sync_queue_warned', 1, 3600)) {
                    Log::warning('gocha.ai_pipeline.skipped_sync_queue');
                }

                return;
            }

            // A message whose sender did not agree changes nothing the AI may read.
            (new EloquentCollection($messages))->loadMissing('sender');
            $consent = app(AiConsent::class);

            $counts = [];
            foreach ($messages as $message) {
                if ($consent->allowsMessage($message)) {
                    $id = (int) $message->conversation_id;
                    $counts[$id] = ($counts[$id] ?? 0) + 1;
                }
            }

            foreach ($counts as $conversationId => $count) {
                $this->arm($conversationId, $count);
            }
        } catch (Throwable $e) {
            if (app()->runningUnitTests()) {
                throw $e;
            }

            // The sweep catches up; a pipeline fault must never reach the sender.
            report($e);
        }
    }

    /**
     * Make sure one job is pending for the conversation. Returns true when this
     * call queued it, false when one was already pending or the queue is too full.
     *
     * @param  int  $newMessages  counted towards the "busy conversation" rate
     * @param  int  $minDelay  seconds the job must at least wait (follow-up jobs)
     */
    public function arm(int $conversationId, int $newMessages = 0, int $minDelay = 0): bool
    {
        $debounce = (array) config('gocha.ai_pipeline.debounce');
        $busySeconds = (int) ($debounce['busy_seconds'] ?? 180);

        $rateKey = 'ai:pipeline:rate:'.$conversationId;
        $rate = 0;
        if ($newMessages > 0) {
            Cache::add($rateKey, 0, (int) ($debounce['busy_window_seconds'] ?? 300));
            $rate = (int) Cache::increment($rateKey, $newMessages);
        }

        // The debounce: only the first caller in a window gets past this line.
        $pendingKey = $this->pendingKey($conversationId);
        $longest = max($busySeconds, $minDelay) + 300;
        if (! Cache::add($pendingKey, 1, $longest)) {
            return false;
        }

        $depth = $this->queueDepth();
        $hard = (int) config('gocha.ai_pipeline.backpressure.hard_depth', 1000);
        if ($depth !== null && $depth >= $hard) {
            // Too far behind: queue nothing, and do not ask again for a minute.
            Cache::put($pendingKey, 1, 60);
            if (Cache::add('gocha.ai_pipeline.shed_hard_logged', 1, 300)) {
                Log::warning('gocha.ai_pipeline.shed', ['level' => 'queue_hard', 'depth' => $depth]);
            }

            return false;
        }

        $type = Conversation::query()->whereKey($conversationId)->value('type');
        $delay = $type === ConversationType::DM
            ? (int) ($debounce['direct_seconds'] ?? 20)
            : (int) ($debounce['group_seconds'] ?? 60);
        if ($rate >= (int) ($debounce['busy_messages'] ?? 30)) {
            $delay = $busySeconds;
        }
        $delay = max($delay, $minDelay);

        // If the job is lost the key runs out by itself and the next message queues again.
        Cache::put($pendingKey, 1, $delay + 300);
        ProcessConversationAi::dispatch($conversationId)->delay(now()->addSeconds($delay));

        return true;
    }

    /** The job body: run every consumer the current load allows. */
    public function process(int $conversationId): void
    {
        // Messages that arrive from now on start a new window.
        Cache::forget($this->pendingKey($conversationId));

        if (! $this->enabled()) {
            return;
        }

        $conversation = Conversation::query()->find($conversationId);
        if (! $conversation) {
            return;
        }

        $correlationId = 'ai-pipeline-'.Str::uuid()->toString();
        $run = new AiPipelineRun(
            $conversation,
            $correlationId,
            (int) config('gocha.ai_pipeline.job.max_calls', 12),
            microtime(true) + (int) config('gocha.ai_pipeline.job.max_seconds', 50),
        );

        $depth = $this->queueDepth();
        $soft = (int) config('gocha.ai_pipeline.backpressure.soft_depth', 200);
        $minPriority = $depth !== null && $depth >= $soft ? AiFeature::PRIORITIES['high'] : 0;

        foreach ((array) config('gocha.ai_pipeline.consumers', []) as $feature => $class) {
            if (! AiFeature::exists((string) $feature)) {
                continue;
            }
            if (AiFeature::priority((string) $feature) < $minPriority) {
                if (Cache::add('gocha.ai_pipeline.shed_soft_logged:'.$feature, 1, 300)) {
                    Log::warning('gocha.ai_pipeline.shed', ['level' => 'queue_soft', 'feature' => $feature, 'depth' => $depth]);
                }

                continue;
            }

            try {
                app($class)->handle($run);
            } catch (AiRefusedException $e) {
                // Already logged by the gate. A budget or breaker refusal ends the job quietly.
                if ($e->reason === AiRefusedException::BREAKER_OPEN || $e->reason === AiRefusedException::DISABLED) {
                    break;
                }
            } catch (Throwable $e) {
                if (app()->runningUnitTests()) {
                    throw $e;
                }
                report($e);
            }
        }

        Cache::put('ai:pipeline:last_run', [
            'at' => now()->getTimestamp(),
            'calls' => $run->calls(),
        ], 86400);

        // On a sync queue (tests, local) a follow-up would run inside this one.
        if ($run->unfinished() && config('queue.connections.'.config('queue.default').'.driver') !== 'sync') {
            $this->arm($conversationId, 0, $run->deferSeconds());
        }
    }

    /** Jobs waiting, delayed or running on a queue. Null when it cannot be read. */
    public function queueDepth(?string $queue = null): ?int
    {
        try {
            return (int) Queue::connection()->size($queue ?? $this->queueName());
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * @return array{at: int, calls: int}|null
     */
    public function lastRun(): ?array
    {
        $last = Cache::get('ai:pipeline:last_run');

        return is_array($last) ? $last : null;
    }

    public function queueRunsInRequest(): bool
    {
        $driver = config('queue.connections.'.config('queue.default').'.driver');

        return $driver === 'sync' && ! app()->environment('local', 'testing');
    }

    private function pendingKey(int $conversationId): string
    {
        return 'ai:pipeline:pending:'.$conversationId;
    }
}
