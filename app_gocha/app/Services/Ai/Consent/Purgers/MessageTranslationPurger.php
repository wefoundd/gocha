<?php

namespace App\Services\Ai\Consent\Purgers;

use App\Models\Message;
use App\Services\Ai\Consent\AiDerivedDataPurger;

/**
 * The stored machine translations of this person's messages
 * (`messages.metadata.translations`). The message itself is untouched.
 */
class MessageTranslationPurger implements AiDerivedDataPurger
{
    public function purge(int $userId): void
    {
        Message::query()
            ->where('sender_user_id', $userId)
            ->where('metadata', 'like', '%"translations"%')
            ->chunkById(200, function ($messages) {
                foreach ($messages as $message) {
                    $metadata = is_array($message->metadata) ? $message->metadata : [];
                    if (! array_key_exists('translations', $metadata)) {
                        continue;
                    }
                    unset($metadata['translations']);
                    // Quietly: not an edit, so no timestamps and no model events.
                    Message::query()->whereKey($message->id)->update(['metadata' => json_encode($metadata)]);
                }
            });
    }
}
