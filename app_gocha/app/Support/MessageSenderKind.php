<?php

namespace App\Support;

/**
 * Who wrote a message when it was not the person in `sender_user_id`
 * (`messages.sender_kind`, 4-10). NULL means a person wrote it.
 *
 * An automated message keeps the business owner as `sender_user_id` (so blocks,
 * push and the chat list work as for any business message) but is shown as the
 * business, with an "Automated reply" badge, and never counts as an owner reply
 * (docs/design/ai-pipeline.md section 19).
 */
final class MessageSenderKind
{
    /** The 4-10 business assistant, writing for the business. */
    public const BUSINESS_ASSISTANT = 'business_assistant';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::BUSINESS_ASSISTANT];
    }
}
