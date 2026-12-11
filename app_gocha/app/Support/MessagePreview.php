<?php

namespace App\Support;

use App\Models\Message;
use App\Services\Calls\CallLog;

/** The one-line text shown for a message in chat lists, push and summaries. */
final class MessagePreview
{
    public static function for(Message $message): string
    {
        $type = (string) $message->type;
        $body = trim((string) $message->body);

        if (MessageType::isInteractive($type) || MessageType::isCommerce($type)) {
            return self::post($type, $body);
        }

        return $body !== '' ? $body : self::placeholder($type, $message->metadata);
    }

    /**
     * A group post: its type word and its own text ("Ride: Woodmere → JFK").
     * The text is what the card shows as its title (offer / RSVP title, poll
     * question, ride route); dates, seats, riders and votes are never added.
     * `$text` may be the viewer's translation of the body.
     */
    public static function post(string $type, string $text): string
    {
        $label = match ($type) {
            MessageType::OFFER => 'Offer',
            MessageType::POLL => 'Poll',
            MessageType::RSVP => 'RSVP',
            MessageType::RIDE => 'Ride',
            // 3-11: "Order: 2 items · $24.50", "Reservation: Fri 7:30 PM".
            MessageType::ORDER => 'Order',
            MessageType::RESERVATION => 'Reservation',
            default => 'Post',
        };
        $text = trim($text);

        return $text !== '' ? $label.': '.$text : $label;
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
