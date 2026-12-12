<?php

namespace App\Services\Chat;

use App\Models\CatchUpItemDismissal;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageHide;
use App\Models\MessageTranscript;
use App\Models\SuggestedReply;
use App\Models\User;
use App\Services\Ai\Retrieval\RetrievalIndexer;
use App\Support\MessagePreview;
use App\Support\MessageType;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class MessageDeletionService
{
    /** Remembered once the retrieval tables were seen (forgetEmbeddings). */
    private static bool $retrievalTablesExist = false;

    public function delete(Conversation $conversation, Message $message, User $actor, string $scope): void
    {
        if ((int) $message->conversation_id !== (int) $conversation->id) {
            throw new InvalidArgumentException('Message does not belong to this conversation.');
        }

        if ($message->isDeletedForEveryone()) {
            return;
        }

        if ($scope === 'everyone') {
            if ((int) $message->sender_user_id !== (int) $actor->id) {
                throw new AuthorizationException('Only the sender can delete a message for everyone.');
            }
            // 3-11: the card is the order's record (and later its receipt) for both sides.
            if (MessageType::isCommerce((string) $message->type)) {
                throw new InvalidArgumentException('An order or reservation card stays in the chat. You can delete it for yourself.');
            }

            $deleted = DB::transaction(function () use ($conversation, $message) {
                // Lock order (docs/design/orders.md section 5): the conversation row first,
                // then the message. The last-message refresh below writes the conversation
                // anyway; taking it only then, after the message, deadlocked with a writer
                // that holds the conversation and waits for the message (4-07
                // SuggestedReplyService::store: conversation, users, message).
                Conversation::query()->whereKey($conversation->id)->lockForUpdate()->first();
                $locked = Message::query()->whereKey($message->id)->lockForUpdate()->first();
                if (! $locked || $locked->isDeletedForEveryone()) {
                    // Deleted by another request meanwhile: nothing left to do.
                    return false;
                }
                $locked->forceFill(['deleted_at' => now()])->save();
                // The transcript goes with the note (2-08).
                MessageTranscript::query()->where('message_id', $message->id)->delete();
                // And every reader's Catch Up dismissal of it (4-06): the row only
                // exists because the model classified this message. The message row
                // stays (deleted_at), so its foreign key does not cascade.
                CatchUpItemDismissal::query()->where('message_id', $message->id)->delete();
                // And the replies suggested in this chat (4-07): they answer this message
                // or were written with it in the prompt. A cache; made again without it.
                SuggestedReply::query()->where('conversation_id', $conversation->id)->delete();
                // So do its embeddings (4-03). Only while retrieval is on: with it off the
                // tables may not exist yet, and a search never returns a deleted message anyway.
                if (config('gocha.ai_retrieval.enabled')) {
                    $this->forgetEmbeddings((int) $message->id);
                }
                $this->refreshConversationLastMessage($conversation);

                return $locked->deleted_at;
            });
            if ($deleted) {
                // The caller's copy reads as deleted, as it did when it was saved directly.
                $message->forceFill(['deleted_at' => $deleted])->syncOriginalAttribute('deleted_at');
            }

            return;
        }

        if ($scope !== 'me') {
            throw new InvalidArgumentException('Delete scope must be me or everyone.');
        }

        MessageHide::query()->firstOrCreate([
            'message_id' => $message->id,
            'user_id' => $actor->id,
        ]);
    }

    /**
     * Delete-for-everyone must never fail because of the retrieval index: the
     * flag may be on before `php artisan migrate` created its tables. Then the
     * chunks are left to the daily `gocha:ai-retrieval prune`, and the search
     * never returns a deleted message anyway. The check is remembered for the
     * process once the tables exist (they are not dropped while it runs).
     */
    private function forgetEmbeddings(int $messageId): void
    {
        if (! self::$retrievalTablesExist) {
            if (! Schema::hasTable('ai_retrieval_chunks') || ! Schema::hasTable('ai_retrieval_dirty')) {
                return;
            }
            self::$retrievalTablesExist = true;
        }
        app(RetrievalIndexer::class)->forget($messageId);
    }

    private function refreshConversationLastMessage(Conversation $conversation): void
    {
        $latest = Message::query()
            ->where('conversation_id', $conversation->id)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->first();

        if (! $latest) {
            $conversation->forceFill([
                'last_message_body' => null,
                'last_message_at' => null,
                'last_message_sender_user_id' => null,
            ])->save();

            return;
        }

        $conversation->forceFill([
            'last_message_body' => MessagePreview::for($latest),
            'last_message_at' => $latest->created_at,
            'last_message_sender_user_id' => $latest->sender_user_id,
        ])->save();
    }
}
