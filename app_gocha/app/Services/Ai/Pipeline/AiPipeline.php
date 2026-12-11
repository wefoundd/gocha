<?php

namespace App\Services\Ai\Pipeline;

use App\Jobs\Ai\ProcessConversationAi;
use App\Models\Conversation;
use App\Models\Message;
use App\Support\ConversationType;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Queue\RedisQueue;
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
 * a request: the hook writes one cache key per conversation and queues an id, and on a
 * `sync` queue outside local/testing it does nothing at all (the 5-minute
 * Catch Up sweep stays the fallback in every case).
 */
class AiPipeline
{
    /** Set while the `ai` queue is past the hard depth: sends queue nothing for a minute. */
    private const SHED_KEY = 'ai:pipeline:shed';

    /**
     * Tests rethrow so a bug is not hidden. Production reports and carries on:
     * the hook must never fail or slow down the send that called it.
     */
    public bool $rethrowFailures;

    public function __construct()
    {
        $this->rethrowFailures = app()->runningUnitTests();
    }

    public function enabled(): bool
    {
        return (bool) config('gocha.ai_pipeline.enabled');
    }

    public function queueName(): string
    {
        return (string) config('gocha.ai_pipeline.queue', 'ai');
    }

    /**
     * Called by ChatRealtime after the messages were committed and broadcast.
     * Never throws outside tests and never calls a model. Cost for one call,
     * however many conversations it covers (a broadcast list: up to 255):
     * one read of the shed flag, one query for the conversation types, one
     * cache write per conversation that has a consumer, and only for the
     * conversations that open a new window one query for the busy rate, one
     * read of the queue depth and one queue push each.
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

            // The queue is far behind: nothing is queued until the flag runs out.
            if (Cache::get(self::SHED_KEY)) {
                return;
            }

            // A message whose sender did not agree changes nothing the AI may read.
            // ChatRealtime already loaded the senders, so this runs no query there.
            (new EloquentCollection($messages))->loadMissing('sender');
            $consent = app(AiConsent::class);

            $conversationIds = [];
            foreach ($messages as $message) {
                if ($consent->messageMayStartWork($message)) {
                    $conversationIds[(int) $message->conversation_id] = true;
                }
            }

            $this->armMany(array_keys($conversationIds));
        } catch (Throwable $e) {
            if ($this->rethrowFailures) {
                throw $e;
            }

            // The sweep catches up; a pipeline fault must never reach the sender.
            report($e);
        }
    }

    /**
     * Make sure one job is pending for the conversation. Returns true when this
     * call queued it, false when one was already pending, no consumer handles
     * the conversation's type or the queue is too full.
     *
     * @param  int  $minDelay  seconds the job must at least wait (follow-up jobs)
     */
    public function arm(int $conversationId, int $minDelay = 0): bool
    {
        return $this->armMany([$conversationId], $minDelay) !== [];
    }

    /**
     * arm() for many conversations at once (one send to a broadcast list).
     *
     * @param  list<int>  $conversationIds
     * @return list<int> the conversations a job was queued for
     */
    public function armMany(array $conversationIds, int $minDelay = 0): array
    {
        $conversationIds = array_values(array_unique(array_map('intval', $conversationIds)));
        if ($conversationIds === []) {
            return [];
        }

        // One query for every type, and conversations no consumer handles are dropped.
        $wanted = $this->consumedConversationTypes();
        $types = Conversation::query()->whereIn('id', $conversationIds)->pluck('type', 'id')
            ->filter(fn ($type) => in_array((string) $type, $wanted, true));
        if ($types->isEmpty()) {
            return [];
        }

        $debounce = (array) config('gocha.ai_pipeline.debounce');
        $busySeconds = (int) ($debounce['busy_seconds'] ?? 180);

        // The debounce: only the first caller in a window gets past this, one cache
        // write per conversation. If the job is lost the key runs out by itself.
        $ttl = max($busySeconds, $minDelay) + 300;
        $won = [];
        foreach ($types->keys() as $conversationId) {
            if (Cache::add($this->pendingKey((int) $conversationId), 1, $ttl)) {
                $won[] = (int) $conversationId;
            }
        }
        if ($won === []) {
            return [];
        }

        $depth = $this->queueDepth();
        $hard = (int) config('gocha.ai_pipeline.backpressure.hard_depth', 1000);
        if ($depth !== null && $depth >= $hard) {
            // Too far behind: queue nothing and ask nothing for a minute. The sweep catches up.
            Cache::put(self::SHED_KEY, 1, 60);
            foreach ($won as $conversationId) {
                Cache::forget($this->pendingKey($conversationId));
            }
            if (Cache::add('gocha.ai_pipeline.shed_hard_logged', 1, 300)) {
                Log::warning('gocha.ai_pipeline.shed', ['level' => 'queue_hard', 'depth' => $depth]);
            }

            return [];
        }

        $busy = array_flip($this->busyConversations($won, $debounce));
        foreach ($won as $conversationId) {
            $delay = $types[$conversationId] === ConversationType::DM
                ? (int) ($debounce['direct_seconds'] ?? 20)
                : (int) ($debounce['group_seconds'] ?? 60);
            if (isset($busy[$conversationId])) {
                $delay = $busySeconds;
            }

            try {
                ProcessConversationAi::dispatch($conversationId)->delay(now()->addSeconds(max($delay, $minDelay)));
            } catch (Throwable $e) {
                // Not queued: the next message must be able to try again at once.
                Cache::forget($this->pendingKey($conversationId));

                throw $e;
            }
        }

        return $won;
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
                if ($this->rethrowFailures) {
                    throw $e;
                }
                report($e);
            }
        }

        Cache::put('ai:pipeline:last_run', [
            'at' => now()->getTimestamp(),
            'calls' => $run->calls(),
        ], 86400);

        // Only a run that got something done, or put work off on purpose, queues a
        // follow-up: a run of failures would just repeat (the sweep is the fallback).
        // On a sync queue (tests, local) a follow-up would run inside this one.
        if ($run->wantsFollowUp() && config('queue.connections.'.config('queue.default').'.driver') !== 'sync') {
            $this->arm($conversationId, $run->deferSeconds());
        }
    }

    /**
     * Jobs ready to run on a queue: not the delayed ones (each conversation's
     * job waits out its debounce window) and not the ones running. On Redis
     * that is the length of the ready list; other drivers report their total
     * size. Null when it cannot be read.
     */
    public function queueDepth(?string $queue = null): ?int
    {
        try {
            $connection = Queue::connection();
            $name = $queue ?? $this->queueName();
            if ($connection instanceof RedisQueue) {
                return (int) $connection->getConnection()->llen($connection->getQueue($name));
            }

            return (int) $connection->size($name);
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Conversation types some consumer handles (`gocha.ai_pipeline.consumer_types`).
     *
     * @return list<string>
     */
    public function consumedConversationTypes(): array
    {
        $byConsumer = (array) config('gocha.ai_pipeline.consumer_types', []);
        $types = [];
        foreach (array_keys((array) config('gocha.ai_pipeline.consumers', [])) as $feature) {
            foreach ((array) ($byConsumer[$feature] ?? ConversationType::all()) as $type) {
                $types[(string) $type] = true;
            }
        }

        return array_keys($types);
    }

    /**
     * The conversations with at least `busy_messages` messages in the last
     * `busy_window_seconds`, in one grouped query (index conversation_id, created_at).
     *
     * @param  list<int>  $conversationIds
     * @param  array<string, mixed>  $debounce
     * @return list<int>
     */
    private function busyConversations(array $conversationIds, array $debounce): array
    {
        $threshold = max(1, (int) ($debounce['busy_messages'] ?? 30));

        return Message::query()
            ->whereIn('conversation_id', $conversationIds)
            ->where('created_at', '>=', now()->subSeconds((int) ($debounce['busy_window_seconds'] ?? 300)))
            ->groupBy('conversation_id')
            ->havingRaw('COUNT(*) >= ?', [$threshold])
            ->pluck('conversation_id')
            ->map(fn ($id) => (int) $id)
            ->all();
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
