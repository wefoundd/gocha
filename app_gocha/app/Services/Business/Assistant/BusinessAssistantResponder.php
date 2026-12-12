<?php

namespace App\Services\Business\Assistant;

use App\Models\BusinessListing;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Ai\MeteredOpenAiClient;
use App\Services\Ai\OpenAiUnusableAnswerException;
use App\Services\Ai\Pipeline\AiConsent;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Pipeline\AiGate;
use App\Services\Ai\Pipeline\AiRefusedException;
use App\Services\Ai\Pipeline\AiReservation;
use App\Services\Ai\Prompt\PromptBuilder;
use App\Services\Ai\Prompt\PromptSpec;
use App\Services\Business\CatalogService;
use App\Services\Chat\ChatRealtime;
use App\Services\Chat\ChatTypingService;
use App\Services\Push\MessagePushService;
use App\Support\ConversationType;
use App\Support\CorrelationId;
use App\Support\MessageSenderKind;
use App\Support\MessageType;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes one business-assistant answer for one business chat (4-10,
 * docs/design/ai-pipeline.md section 19). Runs only in the queued job
 * (AnswerBusinessCustomer), never inside a request.
 *
 * Silent (nothing sent) unless every check passes, in this order: the
 * switches; a 1:1 business chat whose listing is approved, open for messages
 * and has the assistant on; customer and owner still in it, the customer not
 * disabled, no block either way; no hand-over in this conversation's window;
 * the newest message is the customer's text; the owner is not around (wrote
 * by hand in the last `owner_quiet_minutes`, is typing, or read the chat after
 * the customer's newest message); the customer allows the feature
 * (AiConsent, version 2); the call caps per conversation and per business;
 * the gate (kill switch, consent, breaker, budgets). A soft failure (refused,
 * timeout, outage) sends nothing.
 *
 * The model's answer is checked against the facts (BusinessAssistantValidator).
 * A grounded answer is sent; anything else, and an answer that is not JSON,
 * becomes the fixed hand-over notice (no model words), once per window, and
 * the owner is told through the push path.
 *
 * The message is written for the business: sender_user_id is the owner (so
 * blocks, push and the chat list work as for any business message),
 * sender_kind marks it automated, and the payload shows the business name and
 * `automated: true`. Unlike a send by the owner it does not reset the owner's
 * unread count or read state.
 */
class BusinessAssistantResponder
{
    public function __construct(
        private AiConsent $consent,
        private AiGate $gate,
        private MeteredOpenAiClient $openAi,
        private BusinessAssistantValidator $validator,
        private CatalogService $catalog,
        private ChatTypingService $typing,
    ) {}

    public static function handoverKey(int $conversationId): string
    {
        return 'business-assistant:handover:'.$conversationId;
    }

    /**
     * @return string an outcome code (for logs and tests): `answered`, `handed_over`, or why nothing was sent
     */
    public function respond(int $conversationId): string
    {
        $outcome = $this->attempt($conversationId);
        Log::info('gocha.business_assistant.outcome', ['conversation_id' => $conversationId, 'outcome' => $outcome]);

        return $outcome;
    }

    private function attempt(int $conversationId): string
    {
        if (! BusinessAssistant::enabled()) {
            return 'disabled';
        }

        $conversation = Conversation::query()->with('businessListing')->find($conversationId);
        if ($conversation === null || ! $conversation->isBusinessConversation() || $conversation->type !== ConversationType::DM) {
            return 'not_business';
        }
        $listing = $conversation->businessListing;
        if (! BusinessAssistant::activeFor($listing)) {
            return 'inactive';
        }

        $ownerId = (int) $listing->owner_user_id;
        $customerId = (int) $conversation->created_by_user_id;
        if ($customerId === 0 || $customerId === $ownerId
            || ConversationParticipant::query()->where('conversation_id', $conversationId)->whereIn('user_id', [$ownerId, $customerId])->count() !== 2) {
            return 'not_business';
        }
        $customer = User::query()->find($customerId);
        if ($customer === null || $customer->isDisabled() || UserBlock::existsBetween($customerId, $ownerId)) {
            return 'unavailable';
        }
        if (Cache::has(self::handoverKey($conversationId))) {
            // Handed over in this window: the owner has it now.
            return 'after_handover';
        }

        $newest = Message::query()->where('conversation_id', $conversationId)->whereNull('deleted_at')->orderByDesc('id')->first();
        if ($newest === null || (int) $newest->sender_user_id !== $customerId
            || (string) $newest->type !== MessageType::TEXT || $newest->sender_kind !== null) {
            return 'not_waiting';
        }
        if ($this->ownerIsAround($conversationId, $ownerId, $newest)) {
            return 'owner_active';
        }

        $questions = $this->unansweredCustomerMessages($conversationId, $customerId, $ownerId);
        if ($questions === []) {
            return 'not_waiting';
        }

        // The customer's words go to the model only with their consent (the gate asks again).
        if (! $this->consent->canTrigger($customer, AiFeature::BUSINESS_ASSISTANT)) {
            return 'consent';
        }
        if (! $this->takeCall($conversationId, (int) $listing->id)) {
            return 'capped';
        }

        $facts = AssistantFacts::fromListing($listing, $this->catalog->publicItems($listing));
        $prompt = BusinessAssistantPrompt::build(PromptBuilder::for(new PromptSpec(BusinessAssistantPrompt::FEATURE, BusinessAssistantPrompt::system())), $facts, $questions);
        $correlationId = CorrelationId::current();

        try {
            $decoded = $this->gate->run(
                AiFeature::BUSINESS_ASSISTANT,
                $customer,
                fn (AiReservation $reservation) => $this->openAi->chatJsonFor($reservation, $prompt, 'business-assistant'),
                $conversationId,
                $correlationId,
                AiGate::promptBytes($prompt->messages),
            )->json;
            $decision = $this->validator->decide($decoded, $facts);
        } catch (AiRefusedException) {
            // A budget, the breaker or consent said no before anything was sent: silent.
            return 'refused';
        } catch (OpenAiUnusableAnswerException) {
            // Answered, but not JSON: nothing of it is shown; the owner takes over.
            $decision = AssistantDecision::handover('unusable');
        } catch (Throwable $e) {
            Log::warning('gocha.business_assistant.failed', [
                'correlation_id' => $correlationId,
                'conversation_id' => $conversationId,
                'error' => $e::class,
            ]);

            return 'failed';
        }

        if (! $decision->isAnswer()) {
            Log::info('gocha.business_assistant.handover_reason', ['conversation_id' => $conversationId, 'reason' => $decision->reason]);
        }

        return $this->deliver($conversation, (int) $listing->id, $customer, $ownerId, (int) $newest->id, $decision);
    }

    /**
     * The owner is around: wrote by hand in the last `owner_quiet_minutes`
     * (an automated message does not count), is typing now, or read the chat
     * after the customer's newest message (has it open).
     */
    private function ownerIsAround(int $conversationId, int $ownerId, Message $newest): bool
    {
        $quiet = max(0, (int) config('gocha.business_assistant.owner_quiet_minutes', 10));
        $recentReply = Message::query()
            ->where('conversation_id', $conversationId)
            ->where('sender_user_id', $ownerId)
            ->whereNull('sender_kind')
            ->where('created_at', '>=', now()->subMinutes($quiet))
            ->exists();
        if ($recentReply || $this->typing->isTyping($conversationId, $ownerId)) {
            return true;
        }

        $readAt = ConversationParticipant::query()
            ->where('conversation_id', $conversationId)
            ->where('user_id', $ownerId)
            ->value('last_read_at');

        return $readAt !== null && $newest->created_at !== null && \Illuminate\Support\Carbon::parse($readAt)->greaterThanOrEqualTo($newest->created_at);
    }

    /**
     * The customer's text messages since the business side (the owner, or
     * this assistant) last wrote, newest `customer_messages`, oldest first.
     *
     * @return list<string>
     */
    private function unansweredCustomerMessages(int $conversationId, int $customerId, int $ownerId): array
    {
        $lastBusinessSide = (int) Message::query()
            ->where('conversation_id', $conversationId)
            ->where(fn ($query) => $query->where('sender_user_id', $ownerId)->orWhereNotNull('sender_kind'))
            ->max('id');

        return Message::query()
            ->where('conversation_id', $conversationId)
            ->where('sender_user_id', $customerId)
            ->where('type', MessageType::TEXT)
            ->whereNull('sender_kind')
            ->whereNull('deleted_at')
            ->where('id', '>', $lastBusinessSide)
            ->orderByDesc('id')
            ->limit(max(1, (int) config('gocha.business_assistant.customer_messages', 5)))
            ->pluck('body')
            ->reverse()
            ->map(fn ($body) => (string) $body)
            ->filter(fn (string $body) => trim($body) !== '')
            ->values()
            ->all();
    }

    /**
     * Counts the call against the conversation's hourly and the business's
     * daily cap, before the call. False (nothing counted further) at a cap.
     */
    private function takeCall(int $conversationId, int $listingId): bool
    {
        $now = now();
        $caps = [
            ['business-assistant:calls:conversation:'.$conversationId.':'.$now->format('YmdH'), (int) config('gocha.business_assistant.max_calls_per_conversation_hour', 6), 3700],
            ['business-assistant:calls:business:'.$listingId.':'.$now->format('Ymd'), (int) config('gocha.business_assistant.max_calls_per_business_day', 200), 90000],
        ];
        foreach ($caps as [$key, $max]) {
            if ($max <= 0 || (int) Cache::get($key, 0) >= $max) {
                Log::info('gocha.business_assistant.capped', ['conversation_id' => $conversationId, 'business_id' => $listingId]);

                return false;
            }
        }
        foreach ($caps as [$key, , $ttl]) {
            Cache::add($key, 0, $ttl);
            Cache::increment($key);
        }

        return true;
    }

    private function deliver(Conversation $conversation, int $listingId, User $customer, int $ownerId, int $answeredUpTo, AssistantDecision $decision): string
    {
        $conversationId = (int) $conversation->id;
        $handover = ! $decision->isAnswer();
        if ($handover && ! Cache::add(self::handoverKey($conversationId), 1, max(1, (int) config('gocha.business_assistant.handover_window_minutes', 60)) * 60)) {
            // One notice per window (a second job raced this one).
            return 'after_handover';
        }

        $outcome = 'not_sent';
        try {
            $message = DB::transaction(function () use ($conversation, $listingId, $customer, $ownerId, $answeredUpTo, $decision, $handover, &$outcome) {
                // Lock order (orders.md section 5): conversation, users, listing.
                Conversation::query()->whereKey($conversation->id)->lockForUpdate()->first();
                // The customer may have withdrawn consent while the model answered: then
                // nothing is sent (the hand-over notice is model-free, but it answers a
                // message the model was shown, so it goes too).
                if (! $this->consent->stillAllows((int) $customer->id, AiFeature::BUSINESS_ASSISTANT, true)) {
                    $outcome = 'consent';

                    return null;
                }
                // Suspended, unapproved, switched off or closed meanwhile: off at once.
                $listing = BusinessListing::query()->whereKey($listingId)->sharedLock()->first();
                if (! BusinessAssistant::activeFor($listing) || (int) $listing->owner_user_id !== $ownerId) {
                    $outcome = 'inactive';

                    return null;
                }
                // The owner answered (or another job did) while the model was busy.
                $businessSideSince = Message::query()
                    ->where('conversation_id', $conversation->id)
                    ->where('id', '>', $answeredUpTo)
                    ->where(fn ($query) => $query->where('sender_user_id', $ownerId)->orWhereNotNull('sender_kind'))
                    ->exists();
                if ($businessSideSince) {
                    $outcome = 'owner_active';

                    return null;
                }

                $body = $handover ? BusinessAssistantCopy::handover($customer->language) : (string) $decision->reply;
                $message = Message::query()->create([
                    'conversation_id' => $conversation->id,
                    'sender_user_id' => $ownerId,
                    'sender_kind' => MessageSenderKind::BUSINESS_ASSISTANT,
                    'type' => MessageType::TEXT,
                    'body' => $body,
                    'metadata' => ['assistant' => [
                        'kind' => $handover ? AssistantDecision::HANDOVER : AssistantDecision::ANSWER,
                        // Shown as the sender; kept so the payload needs no query.
                        'businessName' => (string) $listing->name,
                    ]],
                ]);

                $conversation->forceFill([
                    'last_message_body' => $message->body,
                    'last_message_at' => $message->created_at,
                    'last_message_sender_user_id' => $ownerId,
                ])->save();

                // The customer gets an unread like any business message. The owner's row is
                // left alone: an automated reply is not the owner reading or answering.
                ConversationParticipant::query()
                    ->where('conversation_id', $conversation->id)
                    ->where('user_id', $customer->id)
                    ->increment('unread_count');

                $outcome = $handover ? 'handed_over' : 'answered';

                return $message;
            });
        } catch (Throwable $e) {
            Log::warning('gocha.business_assistant.store_failed', ['conversation_id' => $conversationId, 'error' => $e::class]);
            $message = null;
            $outcome = 'store_failed';
        }

        if ($message === null) {
            if ($handover) {
                Cache::forget(self::handoverKey($conversationId));
            }

            return $outcome;
        }

        if ($handover) {
            // The owner's devices hear about it through the push path (the customer's message
            // already bumped their unread count), and their chat list row refreshes.
            app(MessagePushService::class)->commerceUpdated((int) $message->id, [$ownerId], null, BusinessAssistantCopy::OWNER_PUSH);
            app(ChatRealtime::class)->conversationChanged($conversation, 'assistant_handover', [$ownerId]);
        }

        return $outcome;
    }
}
