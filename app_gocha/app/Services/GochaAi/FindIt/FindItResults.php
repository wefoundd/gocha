<?php

namespace App\Services\GochaAi\FindIt;

use App\Models\Message;
use App\Models\User;
use App\Services\Ai\Pipeline\AiConsent;
use App\Services\Ai\Pipeline\AiFeature;
use App\Services\Ai\Retrieval\RetrievalSearch;
use App\Services\Ai\Retrieval\RetrievalSources;
use App\Services\CatchUp\Items\CatchUpItemVisibility;
use App\Support\MessagePreview;
use App\Support\MessageType;

/**
 * The read-time check and the shape of a "Find it" result (4-08).
 *
 * A message is shown, or handed to the model, only while the reader may see
 * it: the shared Catch Up item rule (CatchUpItemVisibility: the reader may
 * still open the chat (`listedFor`: a participant row, a broadcast list only
 * for its owner), not deleted for everyone, not hidden by the reader, sender
 * not blocked either way) with the sender's retrieval consent, and the chat
 * one retrieval searches (not hidden or locked by the reader). Results are
 * checked again here even though RetrievalSearch checked them, because a
 * card is built later than the search ran.
 */
class FindItResults
{
    public function __construct(
        private AiConsent $consent,
        private CatchUpItemVisibility $visibility,
        private RetrievalSearch $search,
    ) {
    }

    /**
     * The messages of these ids the reader may see now, in the given order.
     *
     * @param  list<int>  $ids
     * @param  bool  $forModel  true when the text goes to the model: then, while the owner's
     *                          interim rule holds (`index_before_consent` false), only messages sent
     *                          after their sender agreed to the retrieval wording, as for the index
     * @return list<Message> with sender and conversation (and its participants) loaded
     */
    public function visible(User $reader, array $ids, bool $forModel): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id) => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $visible = $this->visibility->visibleMessageIds($reader, $ids, AiFeature::RETRIEVAL_INDEX);
        $open = array_flip($this->search->currentConversationIds($reader));
        $visible = array_filter($visible, fn (int $conversationId) => isset($open[$conversationId]));
        if ($visible === []) {
            return [];
        }

        $messages = Message::query()
            ->whereIn('id', array_keys($visible))
            ->with(['sender', 'transcript', 'conversation.participants', 'conversation.businessListing'])
            ->get();
        if ($forModel && ! config('gocha.ai_retrieval.index.index_before_consent', false)) {
            $messages = $this->consent->filterMessagesSentSinceAgreement($messages, AiFeature::RETRIEVAL_INDEX);
        }
        $byId = $messages->keyBy('id');

        $out = [];
        foreach ($ids as $id) {
            $message = $byId->get($id);
            if ($message instanceof Message && (int) $message->conversation_id === $visible[$id]) {
                $out[] = $message;
            }
        }

        return $out;
    }

    /**
     * One result as the app shows it (search section and Gocha AI chat cards).
     *
     * @return array<string, mixed>
     */
    public function card(User $reader, Message $message, ?string $snippet = null): array
    {
        $conversation = $message->conversation;
        $outgoing = (int) $message->sender_user_id === (int) $reader->id;
        $fileName = (string) $message->type === MessageType::FILE && is_array($message->metadata)
            ? ($message->metadata['fileName'] ?? null)
            : null;

        return [
            'messageId' => (string) $message->id,
            'conversationId' => (int) $message->conversation_id,
            'conversationName' => $conversation?->displayNameFor($reader) ?? 'Conversation',
            'isGroup' => (bool) $conversation?->isGroup(),
            'senderName' => $outgoing ? null : ($message->sender?->chatDisplayName() ?? 'Gocha user'),
            'isOutgoing' => $outgoing,
            'type' => (string) $message->type,
            'fileName' => is_string($fileName) && trim($fileName) !== '' ? mb_substr($fileName, 0, 255) : null,
            'snippet' => $snippet ?? $this->snippet($message),
            'sentAt' => $message->created_at?->toIso8601String(),
        ];
    }

    /** The message's own text, cut, or its preview label ("Photo", the file name). */
    public function snippet(Message $message, int $max = 200): string
    {
        $texts = RetrievalSources::textsOf($message);
        $text = $texts[RetrievalSources::BODY] ?? $texts[RetrievalSources::FILE_NAME] ?? MessagePreview::for($message);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max)).'…' : $text;
    }
}
