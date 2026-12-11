<?php

namespace App\Support;

use App\Models\Message;
use App\Services\Calls\CallLog;

/** The one-line text shown for a message in chat lists and summaries. */
final class MessagePreview
{
    public static function for(Message $message): string
    {
        $body = trim((string) $message->body);

        return $body !== '' ? $body : self::placeholder((string) $message->type, $message->metadata);
    }

    /** What stands in for a message that has no text of its own. */
    public static function placeholder(string $type, mixed $metadata = null): string
    {
        $fileName = is_array($metadata) && is_string($metadata['fileName'] ?? null)
            ? trim($metadata['fileName'])
            : '';

        return match ($type) {
            MessageType::IMAGE => 'Photo',
            MessageType::VOICE => 'Voice message',
            MessageType::FILE => $fileName !== '' ? $fileName : 'File',
            MessageType::CALL => CallLog::label($metadata),
            default => 'Message',
        };
    }
}
