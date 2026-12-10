<?php

namespace App\Services\Push;

use Illuminate\Support\Facades\Log;

/**
 * Writes one log line per push instead of sending it. Titles, bodies and
 * tokens are never logged: the log must not hold message text.
 */
class LogPushSender implements PushSender
{
    public function sendMany(array $messages): array
    {
        foreach ($messages as $message) {
            Log::info('gocha.push.log', [
                'account_id' => $message->accountId,
                'conversation_id' => $message->conversationId,
                'message_id' => $message->messageId,
                'platform' => $message->platform,
                'content_hidden' => $message->contentHidden,
                'silent' => $message->silent,
                'badge' => $message->badge,
                'token' => substr(hash('sha256', $message->token), 0, 12),
            ]);
        }

        return array_map(fn () => PushResult::sent(), $messages);
    }
}
