<?php

namespace App\Services\Chat;

use App\Events\Chat\ConversationUpdated;
use App\Events\Chat\MessageCreated;
use App\Events\Chat\MessageDeleted;
use App\Events\Chat\MessageUpdated;
use App\Events\Chat\ReceiptUpdated;
use App\Events\Chat\UserTyping;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Ai\Pipeline\AiPipeline;
use App\Services\Ai\Retrieval\RetrievalIndexer;
use App\Services\Business\Assistant\BusinessAssistant;
use App\Services\Push\MessagePushService;
use App\Support\MessageType;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Decides who hears about a chat change and sends the realtime events
 * (docs/design/realtime.md). Every event goes to private user channels, and
 * the audience is worked out here, on the server, each time: someone who was
 * removed, blocked or disabled (3-17) stops receiving at once. Events go out after the
 * surrounding transaction commits, and a failure here never fails the request
 * that caused it.
 *
 * Bound as a scoped singleton (AppServiceProvider) so collect() can gather
 * the messages of one request.
 */
class ChatRealtime
{
    public const TYPING_TTL_SECONDS = 6;

    /**
     * Tests rethrow so a bug in event building is not hidden. Production reports
     * and carries on. A test can switch this off to prove the isolation.
     */
    public bool $rethrowFailures;

    /** @var list<Message>|null Messages gathered while collect() is running. */
    private ?array $collected = null;

    public function __construct(
        private readonly MessagePayloadFactory $payloads,
        private readonly MessagePushService $pushes,
    ) {
        $this->rethrowFailures = app()->runningUnitTests();
    }

    public function messageCreated(Message $message): void
    {
        if ($this->collected !== null) {
            $this->collected[] = $message;

            return;
        }

        $this->afterCommit(fn () => $this->sendCreated([$message]));
    }

    /**
     * Gather every message created inside $work and announce them together, so
     * a send that creates many messages (a broadcast list) loads conversations,
     * participants and blocks once instead of once per message.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function collect(Closure $work): mixed
    {
        if ($this->collected !== null) {
            return $work();
        }

        $this->collected = [];
        try {
            $result = $work();
        } finally {
            $messages = $this->collected;
            $this->collected = null;
        }

        if ($messages !== []) {
            $this->afterCommit(fn () => $this->sendCreated($messages));
        }

        return $result;
    }

    public function messageUpdated(Message $message, string $reason = 'post'): void
    {
        $this->afterCommit(function () use ($message, $reason) {
            // Retrieval (4-03, off by default): a voice note whose transcript arrived or was
            // removed is looked at again by the next AI job. Votes and card updates do not
            // change what is indexed. A future "edit message" must do the same. Guards itself.
            if ($reason === 'transcript') {
                $this->retrievalChanged($message);
                $this->catchUpTranscriptChanged($message);
            }

            // A message deleted for everyone is gone for good: never send it again.
            if (Message::query()->whereKey($message->id)->whereNotNull('deleted_at')->exists()) {
                return;
            }

            // People who deleted the message for themselves must not get it back.
            $hiddenFor = $message->hides()->pluck('user_id')->map(fn ($id) => (int) $id)->all();

            $this->sendMessageEvents(
                [$message],
                fn (Message $message, array $userIds, array $payload) => new MessageUpdated($userIds, [
                    'conversationId' => (int) $message->conversation_id,
                    'sequence' => $message->sequence,
                    'reason' => $reason,
                    'message' => $payload,
                ]),
                $hiddenFor,
            );
        });
    }

    /**
     * @param  'me'|'everyone'  $scope
     */
    public function messageDeleted(Conversation $conversation, Message $message, User $actor, string $scope): void
    {
        $this->afterCommit(function () use ($conversation, $message, $actor, $scope) {
            // "me" only concerns the actor's own devices. "everyone" reaches every listing
            // user, blocked or not: anyone who may hold the message must drop it.
            $userIds = $scope === 'everyone'
                ? $this->audience($conversation->loadMissing('participants'))->map(fn (User $user) => (int) $user->id)->all()
                : User::withoutDisabled([(int) $actor->id]);

            if ($userIds === []) {
                return;
            }

            event(new MessageDeleted($userIds, [
                'conversationId' => (int) $conversation->id,
                'messageId' => (string) $message->id,
                'sequence' => $message->sequence,
                'scope' => $scope,
            ]));

            if ($scope === 'everyone') {
                // The list preview may have changed.
                event(new ConversationUpdated($userIds, [
                    'conversationId' => (int) $conversation->id,
                    'reason' => 'message_deleted',
                ]));
            }
        });
    }

    /**
     * Tell users their conversation list row changed. The event is thin; the app
     * refetches the row.
     *
     * @param  list<int>|null  $onlyUserIds  null = everyone who can list the conversation
     */
    public function conversationChanged(Conversation $conversation, string $reason, ?array $onlyUserIds = null): void
    {
        $this->afterCommit(function () use ($conversation, $reason, $onlyUserIds) {
            $userIds = $onlyUserIds !== null
                ? User::withoutDisabled($onlyUserIds)
                : $this->audience($conversation->loadMissing('participants'))->map(fn (User $user) => (int) $user->id)->all();

            if ($userIds === []) {
                return;
            }

            event(new ConversationUpdated($userIds, [
                'conversationId' => (int) $conversation->id,
                'reason' => $reason,
            ]));
        });
    }

    public function typing(Conversation $conversation, User $user, bool $typing): void
    {
        $this->afterCommit(function () use ($conversation, $user, $typing) {
            $userIds = $this->othersFor($conversation->loadMissing('participants'), $user);
            if ($userIds === []) {
                return;
            }

            event(new UserTyping($userIds, [
                'conversationId' => (int) $conversation->id,
                'userId' => (int) $user->id,
                'name' => $user->chatDisplayName(),
                'typing' => $typing,
                'ttlSeconds' => self::TYPING_TTL_SECONDS,
            ]));
        });
    }

    /**
     * Tell the other members that $by has received or read messages.
     *
     * @param  'delivered'|'read'  $kind
     * @param  array<int, int>  $upToSequenceByConversation  conversation id => highest sequence covered
     */
    public function receipts(string $kind, User $by, array $upToSequenceByConversation): void
    {
        if ($upToSequenceByConversation === []) {
            return;
        }
        // Read receipts off (1A-11): nobody is told that $by read anything.
        if ($kind === 'read' && ! $by->sendsReadReceipts()) {
            return;
        }

        $this->afterCommit(function () use ($kind, $by, $upToSequenceByConversation) {
            $conversations = Conversation::query()
                ->with('participants')
                ->whereIn('id', array_keys($upToSequenceByConversation))
                ->get();
            $hidden = UserBlock::hiddenUserIdsFor((int) $by->id);
            $at = now()->toIso8601String();

            foreach ($conversations as $conversation) {
                $userIds = $this->othersFor($conversation, $by, $hidden);
                if ($kind === 'read') {
                    // Members with read receipts off do not see other people's either.
                    $userIds = $this->withReadReceipts($conversation, $userIds);
                }
                if ($userIds === []) {
                    continue;
                }

                event(new ReceiptUpdated($userIds, [
                    'conversationId' => (int) $conversation->id,
                    'kind' => $kind,
                    'byUserId' => (int) $by->id,
                    'upToSequence' => (int) $upToSequenceByConversation[$conversation->id],
                    'at' => $at,
                ]));
            }
        });
    }

    /**
     * With retrieval off: one config read. With it on: one small write and one
     * debounced pipeline job for the conversation; never a model call here.
     */
    private function retrievalChanged(Message $message): void
    {
        if (! RetrievalIndexer::enabled()) {
            return;
        }

        try {
            if (! app(RetrievalIndexer::class)->markDirty($message)) {
                return;
            }
            // The same rule as for new messages: on a sync queue the job would run, and
            // call the model, inside this request. The next message's job picks it up.
            $pipeline = app(AiPipeline::class);
            if (! $pipeline->queueRunsInRequest()) {
                $pipeline->arm((int) $message->conversation_id);
            }
        } catch (Throwable $e) {
            if ($this->rethrowFailures) {
                throw $e;
            }
            report($e);
        }
    }

    /**
     * Catch Up (4-05) puts voice-note transcripts in its prompt: with the AI
     * pipeline on, a transcript that arrived (or went) refreshes the chat's
     * briefs soon instead of at the next message. The generator decides what
     * is stale; the debounce makes a second arm (retrieval above) a no-op.
     */
    private function catchUpTranscriptChanged(Message $message): void
    {
        try {
            $pipeline = app(AiPipeline::class);
            // Same rule as for new messages: never a model call inside this request.
            if (! $pipeline->enabled() || $pipeline->queueRunsInRequest()) {
                return;
            }
            $pipeline->arm((int) $message->conversation_id);
        } catch (Throwable $e) {
            if ($this->rethrowFailures) {
                throw $e;
            }
            report($e);
        }
    }

    /**
     * @param  list<Message>  $messages
     */
    private function sendCreated(array $messages): void
    {
        // Push (docs/design/push.md) is queued first and guards itself, so a
        // broadcast failure cannot lose it and it cannot stop the broadcast.
        $this->pushes->messagesCreated($messages);

        try {
            $this->sendMessageEvents(
                $messages,
                fn (Message $message, array $userIds, array $payload) => new MessageCreated($userIds, [
                    'conversationId' => (int) $message->conversation_id,
                    'sequence' => $message->sequence,
                    'message' => $payload,
                ]),
            );
        } finally {
            // AI pipeline (docs/design/ai-pipeline.md): off by default. After the broadcast,
            // so it never delays it, and even when the broadcast failed. One delayed job per
            // conversation at most, a few batched reads for the whole send; it guards itself
            // (never throws outside tests) and never calls a model here.
            app(AiPipeline::class)->messagesCreated($messages);
            // 4-10 business assistant (docs/design/ai-pipeline.md section 19): off by default,
            // then one config read. Queues one delayed job per business chat and window for a
            // customer's text; guards itself and never calls a model here.
            app(BusinessAssistant::class)->messagesCreated($messages);
        }
    }

    /**
     * Build each message for each recipient and send one event per distinct payload.
     * Conversations, participants, senders and blocks are loaded once for the whole
     * batch, and building a payload runs no queries.
     *
     * @param  list<Message>  $messages
     * @param  Closure(Message, list<int>, array<string, mixed>): object  $makeEvent
     * @param  list<int>  $skipUserIds
     */
    private function sendMessageEvents(array $messages, Closure $makeEvent, array $skipUserIds = []): void
    {
        $messages = array_values(array_filter($messages, fn (Message $message) => $message->deleted_at === null));
        if ($messages === []) {
            return;
        }

        $conversations = Conversation::query()
            ->with('participants')
            ->whereIn('id', array_values(array_unique(array_map(fn (Message $message) => (int) $message->conversation_id, $messages))))
            ->get()
            ->keyBy('id');

        $batch = new EloquentCollection($messages);
        $batch->loadMissing('sender');
        (new EloquentCollection(array_filter(
            $messages,
            fn (Message $message) => MessageType::isInteractive((string) $message->type),
        )))->loadMissing('responses.user');
        // Order and reservation cards (3-11) are drawn from their row.
        (new EloquentCollection(array_filter(
            $messages,
            fn (Message $message) => MessageType::isCommerce((string) $message->type),
        )))->loadMissing(Message::COMMERCE_RELATIONS);

        // Only posts have responses. Marking the others as loaded (and empty) keeps the
        // payload builder from asking the database once per message.
        foreach ($messages as $message) {
            if (! $message->relationLoaded('responses')) {
                $message->setRelation('responses', new EloquentCollection);
            }
        }

        $hiddenBySender = [];

        foreach ($messages as $message) {
            $conversation = $conversations->get((int) $message->conversation_id);
            if (! $conversation) {
                continue;
            }

            // Same rule as the unread bump: a block in either direction means no delivery.
            $senderId = (int) $message->sender_user_id;
            $hiddenBySender[$senderId] ??= UserBlock::hiddenUserIdsFor($senderId);
            $skip = array_merge($skipUserIds, $hiddenBySender[$senderId]);

            $groups = [];
            foreach ($this->audience($conversation) as $viewer) {
                if (in_array((int) $viewer->id, $skip, true)) {
                    continue;
                }

                $payload = $this->payloads->make($message, $viewer, null, true);
                $key = md5((string) json_encode($payload));
                $groups[$key] ??= ['userIds' => [], 'payload' => $payload];
                $groups[$key]['userIds'][] = (int) $viewer->id;
            }

            foreach ($groups as $group) {
                event($makeEvent($message, $group['userIds'], $group['payload']));
            }
        }
    }

    /**
     * Users who can list the conversation: its participants, or only the owner
     * for a broadcast list. Mirrors Conversation::allowsParticipant(). Expects
     * participants to be freshly loaded by the caller. A disabled user (3-17)
     * is never in it: a socket they still hold open must hear nothing more.
     * Every event of this class reaches users through here or withoutDisabled().
     *
     * @return Collection<int, User>
     */
    private function audience(Conversation $conversation): Collection
    {
        return $conversation->participants
            ->filter(fn (User $user) => ! $conversation->isBroadcast() || $conversation->isBroadcastOwner($user))
            ->reject(fn (User $user) => $user->isDisabled())
            ->values();
    }

    /**
     * The audience of something $actor did, without the actor and without anyone
     * blocked in either direction.
     *
     * @param  list<int>|null  $hidden  the actor's hidden ids when already known
     * @return list<int>
     */
    private function othersFor(Conversation $conversation, User $actor, ?array $hidden = null): array
    {
        $hidden ??= UserBlock::hiddenUserIdsFor((int) $actor->id);

        return $this->audience($conversation)
            ->map(fn (User $user) => (int) $user->id)
            ->reject(fn (int $id) => $id === (int) $actor->id || in_array($id, $hidden, true))
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $userIds
     * @return list<int>
     */
    private function withReadReceipts(Conversation $conversation, array $userIds): array
    {
        $optedOut = $conversation->participants
            ->reject(fn (User $user) => $user->sendsReadReceipts())
            ->map(fn (User $user) => (int) $user->id)
            ->all();

        return array_values(array_diff($userIds, $optedOut));
    }

    private function afterCommit(Closure $work): void
    {
        DB::afterCommit(function () use ($work) {
            try {
                $work();
            } catch (Throwable $e) {
                if ($this->rethrowFailures) {
                    throw $e;
                }

                // Realtime is a fast path only. The data is saved and the app catches up over REST.
                report($e);
            }
        });
    }
}
