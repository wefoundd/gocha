<?php

namespace App\Services\Business\Assistant;

use App\Jobs\Ai\AnswerBusinessCustomer;
use App\Models\BusinessListing;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Ai\Pipeline\AiPipeline;
use App\Support\ConversationType;
use App\Support\MessageType;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The 4-10 business assistant's switches and its trigger
 * (docs/design/ai-pipeline.md section 19).
 *
 * Trigger: a text message a customer wrote in their 1:1 business chat, while
 * the global switch, the AI pipeline flag and the business's own switch are
 * on and the listing is approved and takes messages. Never a message of the
 * owner's side, never an automated one, never a personal chat, group or
 * broadcast. The first such message opens a window (cache key per
 * conversation) and queues one delayed job on the `ai` queue; later messages
 * in the window ride along. Nothing here calls a model.
 */
class BusinessAssistant
{
    public function __construct(private AiPipeline $pipeline) {}

    /** The global kill switch and the pipeline flag (every call is paid through AiGate). */
    public static function enabled(): bool
    {
        return (bool) config('gocha.business_assistant.enabled') && (bool) config('gocha.ai_pipeline.enabled');
    }

    /** On, and a real queue would run the job (never a model call inside a request). For /api/meta. */
    public function canQueue(): bool
    {
        return self::enabled() && ! $this->pipeline->queueRunsInRequest();
    }

    /** May the assistant answer for this listing right now? Its own switch, approved, open for messages. */
    public static function activeFor(?BusinessListing $listing): bool
    {
        return $listing !== null
            && (bool) $listing->assistant_enabled
            && $listing->isApproved()
            && (bool) $listing->chat_enabled;
    }

    public static function pendingKey(int $conversationId): string
    {
        return 'business-assistant:pending:'.$conversationId;
    }

    /**
     * Called from ChatRealtime::sendCreated after commit. Off: one config read.
     * Never throws outside tests.
     *
     * @param  list<Message>  $messages
     */
    public function messagesCreated(array $messages): void
    {
        if (! self::enabled()) {
            return;
        }

        try {
            $candidates = array_values(array_filter(
                $messages,
                fn (Message $message) => (string) $message->type === MessageType::TEXT
                    && $message->sender_kind === null
                    && $message->deleted_at === null,
            ));
            if ($candidates === []) {
                return;
            }

            if ($this->pipeline->queueRunsInRequest()) {
                // The job would run, and call the model, inside the sender's request.
                if (Cache::add('business-assistant:sync-queue-warned', 1, 3600)) {
                    Log::warning('gocha.business_assistant.skipped_sync_queue');
                }

                return;
            }

            $conversations = Conversation::query()
                ->with('businessListing')
                ->whereIn('id', array_values(array_unique(array_map(fn (Message $message) => (int) $message->conversation_id, $candidates))))
                ->where('is_business', true)
                ->where('type', ConversationType::DM)
                ->whereNotNull('business_listing_id')
                ->get()
                ->keyBy('id');

            foreach ($candidates as $message) {
                $conversation = $conversations->get((int) $message->conversation_id);
                if ($conversation === null
                    // Only the customer's side: the owner (and anyone else) never triggers it.
                    || (int) $message->sender_user_id !== (int) $conversation->created_by_user_id
                    || (int) $message->sender_user_id === (int) $conversation->businessListing?->owner_user_id
                    || ! self::activeFor($conversation->businessListing)) {
                    continue;
                }

                $this->arm((int) $conversation->id);
            }
        } catch (Throwable $e) {
            if (app()->runningUnitTests()) {
                throw $e;
            }
            report($e);
        }
    }

    /** One pending job per conversation and window; a message inside the window adds nothing. */
    private function arm(int $conversationId): void
    {
        $delay = max(1, (int) config('gocha.business_assistant.debounce_seconds', 20));
        if (! Cache::add(self::pendingKey($conversationId), 1, $delay + 300)) {
            return;
        }

        try {
            AnswerBusinessCustomer::dispatch($conversationId)->delay($delay);
        } catch (Throwable $e) {
            // Let the next message try again.
            Cache::forget(self::pendingKey($conversationId));

            throw $e;
        }
    }
}
