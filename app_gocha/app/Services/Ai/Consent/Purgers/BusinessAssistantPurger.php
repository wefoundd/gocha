<?php

namespace App\Services\Ai\Consent\Purgers;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Ai\Consent\AiDerivedDataPurger;
use App\Services\Chat\ChatRealtime;
use App\Services\Chat\MessageDeletionService;
use Carbon\CarbonInterface;

/**
 * 4-10: the business assistant's answers that came from this person's
 * messages, i.e. the automated messages in the business chats where they are
 * the customer (docs/design/ai-pipeline.md section 19). Each is deleted for
 * everyone through MessageDeletionService (the normal path: list preview,
 * dismissals, suggested replies, embeddings), its text is blanked on the row,
 * and both sides' apps are told to drop it. Up to the withdrawal time, like
 * the other purgers; safe to run twice. The hand-over markers hold no text
 * and expire, so they stay.
 *
 * Messages the owner wrote by hand are not AI output and are not touched.
 */
class BusinessAssistantPurger implements AiDerivedDataPurger
{
    public function __construct(private MessageDeletionService $deletions) {}

    public function purge(int $userId, ?CarbonInterface $before = null): void
    {
        $messages = self::automatedIn(self::businessChatsOf($userId))
            ->with('conversation', 'sender')
            ->when($before !== null, fn ($query) => $query->where('created_at', '<=', $before))
            ->orderBy('id')
            ->get();

        foreach ($messages as $message) {
            $conversation = $message->conversation;
            $sender = $message->sender;
            if ($conversation instanceof Conversation && $sender instanceof User && $message->deleted_at === null) {
                // The sender (the owner, on whose behalf it was written) deletes it for everyone.
                $this->deletions->delete($conversation, $message, $sender, 'everyone');
                app(ChatRealtime::class)->messageDeleted($conversation, $message, $sender, 'everyone');
            }
            // The row stays (sequence, receipts) but keeps no text.
            Message::query()->whereKey($message->id)->update(['body' => '', 'metadata' => null]);
        }
    }

    /** The business chats in which this person is the customer. */
    public static function businessChatsOf(int $userId)
    {
        return Conversation::query()
            ->where('is_business', true)
            ->where('created_by_user_id', $userId)
            ->select('id');
    }

    /**
     * Automated messages in these conversations (a subquery of ids).
     *
     * @return \Illuminate\Database\Eloquent\Builder<Message>
     */
    public static function automatedIn($conversationIds)
    {
        return Message::query()
            ->whereIn('conversation_id', $conversationIds)
            ->whereNotNull('sender_kind');
    }
}
