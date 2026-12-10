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
use App\Support\MessageType;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Decides who hears about a chat change and sends the realtime events
 * (docs/design/realtime.md). Events go out after the surrounding transaction
 * commits, and a failure here never fails the request that caused it.
 */
class ChatRealtime
{
    public const TYPING_TTL_SECONDS = 6;

    public function __construct(private readonly MessagePayloadFactory $payloads) {}

    public function messageCreated(Message $message): void
    {
        $this->afterCommit(function () use ($message) {
            $this->sendMessageEvent($message, fn (array $userIds, array $payload) => new MessageCreated($userIds, [
                'conversationId' => (int) $message->conversation_id,
                'sequence' => $message->sequence,
                'message' => $payload,
            ]));
        });
    }

    public function messageUpdated(Message $message, string $reason = 'post'): void
    {
        $this->afterCommit(function () use ($message, $reason) {
            // People who deleted the message for themselves must not get it back.
            $hiddenFor = $message->hides()->pluck('user_id')->map(fn ($id) => (int) $id)->all();

            $this->sendMessageEvent(
                $message,
                fn (array $userIds, array $payload) => new MessageUpdated($userIds, [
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
                ? $this->audience($conversation)->map(fn (User $user) => (int) $user->id)->values()->all()
                : [(int) $actor->id];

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
                ? array_values(array_unique(array_map('intval', $onlyUserIds)))
                : $this->audience($conversation)->map(fn (User $user) => (int) $user->id)->values()->all();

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
            if ($conversation->isDirectMessage()) {
                $conversation->loadMissing('participants');
                $other = $conversation->otherParticipant($user);
                if ($other !== null && in_array((int) $other->id, $this->hiddenFor((int) $user->id), true)) {
                    return;
                }
            }

            event(new UserTyping((int) $conversation->id, [
                'conversationId' => (int) $conversation->id,
                'userId' => (int) $user->id,
                'name' => $user->chatDisplayName(),
                'typing' => $typing,
                'ttlSeconds' => self::TYPING_TTL_SECONDS,
            ]));
        });
    }

    /**
     * @param  'delivered'|'read'  $kind
     */
    public function receipt(int $conversationId, string $kind, User $by, int $upToSequence): void
    {
        $this->afterCommit(function () use ($conversationId, $kind, $by, $upToSequence) {
            event(new ReceiptUpdated($conversationId, [
                'conversationId' => $conversationId,
                'kind' => $kind,
                'byUserId' => (int) $by->id,
                'upToSequence' => $upToSequence,
                'at' => now()->toIso8601String(),
            ]));
        });
    }

    /**
     * Build the message for each recipient and send one event per distinct payload.
     *
     * @param  Closure(list<int>, array<string, mixed>): object  $makeEvent
     * @param  list<int>  $skipUserIds
     */
    private function sendMessageEvent(Message $message, Closure $makeEvent, array $skipUserIds = []): void
    {
        $conversation = Conversation::query()->with('participants')->find($message->conversation_id);
        if (! $conversation) {
            return;
        }

        // Loaded once here so building the payload per recipient runs no queries.
        $message->loadMissing('sender');
        if (MessageType::isInteractive((string) $message->type)) {
            $message->loadMissing('responses.user');
        }

        // Same rule as the unread bump: a block in either direction means no delivery.
        $skip = array_merge($skipUserIds, $this->hiddenFor((int) $message->sender_user_id));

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
            event($makeEvent($group['userIds'], $group['payload']));
        }
    }

    /**
     * Users who can list the conversation: its participants, or only the owner
     * for a broadcast list. Mirrors Conversation::allowsParticipant().
     *
     * @return Collection<int, User>
     */
    private function audience(Conversation $conversation): Collection
    {
        $conversation->loadMissing('participants');

        return $conversation->participants
            ->filter(fn (User $user) => ! $conversation->isBroadcast() || $conversation->isBroadcastOwner($user))
            ->values();
    }

    /** @return list<int> */
    private function hiddenFor(int $userId): array
    {
        return UserBlock::hiddenUserIdsFor($userId);
    }

    private function afterCommit(Closure $work): void
    {
        DB::afterCommit(function () use ($work) {
            try {
                $work();
            } catch (Throwable $e) {
                if (app()->runningUnitTests()) {
                    throw $e;
                }

                // Realtime is a fast path only. The data is saved and the app catches up over REST.
                report($e);
            }
        });
    }
}
