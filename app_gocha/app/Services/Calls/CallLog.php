<?php

namespace App\Services\Calls;

use App\Models\Call;
use App\Models\CallParticipant;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Support\CallKind;
use App\Support\CallParticipantState;
use App\Support\CallState;
use App\Support\MessagePreview;
use App\Support\MessageType;

/**
 * The chat entry a finished call leaves behind: one message of type `call`
 * sent by the caller, with no text of its own. What it says lives in
 * `metadata.call`; the label for chat lists and older app builds comes from
 * label() through MessagePreview.
 */
class CallLog
{
    /**
     * Write the entry. Runs inside the transaction that ends the call, so a
     * call is never over without its entry.
     */
    public function write(Call $call): Message
    {
        $message = Message::query()->create([
            'conversation_id' => $call->conversation_id,
            'sender_user_id' => $call->initiator_user_id,
            'type' => MessageType::CALL,
            'body' => null,
            'metadata' => [
                'call' => [
                    'id' => (int) $call->id,
                    'kind' => $call->kind,
                    'state' => $call->state,
                    'endReason' => $call->end_reason,
                    'durationSec' => $call->durationSeconds(),
                ],
            ],
        ]);

        Conversation::query()->whereKey($call->conversation_id)->first()?->forceFill([
            'last_message_body' => MessagePreview::for($message),
            'last_message_at' => $message->created_at,
            'last_message_sender_user_id' => $call->initiator_user_id,
        ])->save();

        // Only people who missed the call get an unread mark.
        $missedBy = CallParticipant::query()
            ->where('call_id', $call->id)
            ->where('state', CallParticipantState::MISSED)
            ->pluck('user_id');

        if ($missedBy->isNotEmpty()) {
            ConversationParticipant::query()
                ->where('conversation_id', $call->conversation_id)
                ->whereIn('user_id', $missedBy)
                ->increment('unread_count');
        }

        return $message;
    }

    /**
     * The same words for every viewer; the app can say more from `message.call`.
     */
    public static function label(mixed $metadata): string
    {
        $call = is_array($metadata) && is_array($metadata['call'] ?? null) ? $metadata['call'] : [];
        $kind = ($call['kind'] ?? null) === CallKind::VIDEO ? 'video call' : 'voice call';

        return ($call['state'] ?? null) === CallState::ENDED ? ucfirst($kind) : 'Missed '.$kind;
    }

    /**
     * The `call` object of a call-log message payload.
     *
     * @return array<string, mixed>|null
     */
    public static function payload(Message $message): ?array
    {
        $call = is_array($message->metadata) && is_array($message->metadata['call'] ?? null)
            ? $message->metadata['call']
            : null;
        if ($call === null) {
            return null;
        }

        return [
            'id' => is_numeric($call['id'] ?? null) ? (int) $call['id'] : null,
            'kind' => is_string($call['kind'] ?? null) ? $call['kind'] : CallKind::AUDIO,
            'state' => is_string($call['state'] ?? null) ? $call['state'] : CallState::ENDED,
            'endReason' => is_string($call['endReason'] ?? null) ? $call['endReason'] : null,
            'durationSec' => is_numeric($call['durationSec'] ?? null) ? (int) $call['durationSec'] : null,
            'initiatorUserId' => (int) $message->sender_user_id,
        ];
    }
}
