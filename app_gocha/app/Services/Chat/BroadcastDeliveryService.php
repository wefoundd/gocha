<?php

namespace App\Services\Chat;

use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use App\Support\ConversationType;
use App\Support\MessagePreview;
use App\Support\MessageType;
use Illuminate\Support\Facades\DB;

class BroadcastDeliveryService
{
    public function __construct(
        private readonly ChatRealtime $realtime,
        private readonly MessageSequencer $sequencer,
    ) {}

    /**
     * Copy a broadcast-list message into the private chat with every recipient.
     *
     * Built to stay cheap for a long list: blocks, existing chats and the
     * per-chat bookkeeping are each one query for the whole list, and the
     * realtime events for all copies are prepared together. Only the message
     * insert itself (with its sequence) is per recipient.
     */
    public function deliver(Conversation $broadcast, Message $source, User $sender): void
    {
        if (! $broadcast->isBroadcast()) {
            return;
        }

        $broadcast->loadMissing('participants');
        // A block in either direction stops broadcast copies too.
        $hidden = UserBlock::hiddenUserIdsFor((int) $sender->id);

        $recipients = $broadcast->participants
            ->reject(fn (User $recipient) => (int) $recipient->id === (int) $sender->id
                || in_array((int) $recipient->id, $hidden, true))
            ->unique('id')
            ->values();

        if ($recipients->isEmpty()) {
            return;
        }

        $preview = $this->previewFor($source);

        $this->realtime->collect(fn () => DB::transaction(function () use ($recipients, $source, $sender, $preview) {
            $existing = $this->directConversationIds($sender, $recipients->map(fn (User $user) => (int) $user->id)->all());

            $dmIds = [];
            foreach ($recipients as $recipient) {
                $dmIds[] = $existing[(int) $recipient->id] ?? (int) $this->createDirect($sender, $recipient)->id;
            }
            $dmIds = array_values(array_unique($dmIds));

            // One sequence per chat, taken together under the same row locks as a normal send.
            $sequences = $this->sequencer->nextForMany($dmIds);

            $sentAt = null;
            foreach ($dmIds as $dmId) {
                $copy = new Message([
                    'conversation_id' => $dmId,
                    'sender_user_id' => $sender->id,
                    'type' => $source->type,
                    'body' => $source->body,
                    'metadata' => $source->metadata,
                ]);
                // Left unset when the columns do not exist yet; the model then decides.
                if (isset($sequences[$dmId])) {
                    $copy->sequence = $sequences[$dmId];
                }
                $copy->save();

                $sentAt = $copy->created_at;
            }

            // The preview comes from a message body that was already content-filtered.
            Conversation::query()->whereIn('id', $dmIds)->update([
                'last_message_body' => $preview,
                'last_message_at' => $sentAt,
                'last_message_sender_user_id' => $sender->id,
            ]);

            ConversationParticipant::query()
                ->whereIn('conversation_id', $dmIds)
                ->where('user_id', '!=', $sender->id)
                ->increment('unread_count');

            ConversationParticipant::query()
                ->whereIn('conversation_id', $dmIds)
                ->where('user_id', $sender->id)
                ->update([
                    'last_read_at' => $sentAt,
                    'unread_count' => 0,
                ]);
        }));
    }

    public function sendDirect(User $from, User $to, string $body): ?Message
    {
        if ((int) $from->id === (int) $to->id || UserBlock::existsBetween((int) $from->id, (int) $to->id)) {
            return null;
        }

        $text = trim($body);
        if ($text === '') {
            return null;
        }

        $dm = $this->findOrCreateDirect($from, $to);

        return $this->postText($dm, $from, $text, [(int) $to->id]);
    }

    /**
     * @param  list<int>  $notifyUserIds
     */
    public function postText(Conversation $conversation, User $sender, string $body, array $notifyUserIds): Message
    {
        $text = trim($body);
        $notify = collect($notifyUserIds)
            ->map(fn ($id) => (int) $id)
            ->reject(fn (int $id) => $id === (int) $sender->id)
            ->unique()
            ->values();

        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'sender_user_id' => $sender->id,
            'type' => MessageType::TEXT,
            'body' => $text,
        ]);

        $conversation->forceFill([
            'last_message_body' => $text,
            'last_message_at' => $message->created_at,
            'last_message_sender_user_id' => $sender->id,
        ])->save();

        if ($notify->isNotEmpty()) {
            ConversationParticipant::query()
                ->where('conversation_id', $conversation->id)
                ->whereIn('user_id', $notify->all())
                ->increment('unread_count');
        }

        ConversationParticipant::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $sender->id)
            ->update([
                'last_read_at' => $message->created_at,
                'unread_count' => 0,
            ]);

        return $message;
    }

    public function findOrCreateDirect(User $user, User $other): Conversation
    {
        $existing = Conversation::query()
            ->where('type', ConversationType::DM)
            ->personal()
            ->whereHas('participantRows', fn ($query) => $query->where('user_id', $user->id))
            ->whereHas('participantRows', fn ($query) => $query->where('user_id', $other->id))
            ->first();

        if ($existing) {
            return $existing;
        }

        return $this->createDirect($user, $other);
    }

    /**
     * The existing private chat with each of the given users, found in one query.
     *
     * @param  list<int>  $otherUserIds
     * @return array<int, int> other user id => conversation id
     */
    private function directConversationIds(User $user, array $otherUserIds): array
    {
        return DB::table('conversation_participants as mine')
            ->join('conversation_participants as theirs', 'theirs.conversation_id', '=', 'mine.conversation_id')
            ->join('conversations', 'conversations.id', '=', 'mine.conversation_id')
            ->where('conversations.type', ConversationType::DM)
            // A broadcast copy goes to the personal chat, never a business thread (3-02).
            ->where('conversations.is_business', false)
            ->where('mine.user_id', $user->id)
            ->whereIn('theirs.user_id', $otherUserIds)
            // Highest id first, so the lowest id is the one left in the map.
            ->orderByDesc('conversations.id')
            ->pluck('conversations.id', 'theirs.user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function createDirect(User $user, User $other): Conversation
    {
        return DB::transaction(function () use ($user, $other) {
            $conversation = Conversation::query()->create([
                'type' => ConversationType::DM,
            ]);

            ConversationParticipant::query()->create([
                'conversation_id' => $conversation->id,
                'user_id' => $user->id,
            ]);

            ConversationParticipant::query()->create([
                'conversation_id' => $conversation->id,
                'user_id' => $other->id,
            ]);

            return $conversation;
        });
    }

    private function previewFor(Message $message): string
    {
        return MessagePreview::for($message);
    }
}
