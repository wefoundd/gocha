<?php

namespace App\Services\Ai\Consent\Purgers;

use App\Models\Message;
use App\Services\Ai\Consent\AiDerivedDataPurger;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The stored machine translations of this person's messages
 * (`messages.metadata.translations`). The message itself is untouched.
 *
 * Each row is changed alone, read fresh under a row lock: a write to another
 * metadata key at the same moment (a translation for someone else, a detected
 * language, a commerce card) is not lost, and MessageTranslationService, which
 * takes the same lock, cannot write back what was just removed.
 */
class MessageTranslationPurger implements AiDerivedDataPurger
{
    public function purge(int $userId, ?CarbonInterface $before = null): void
    {
        Message::query()
            ->select('id')
            ->where('sender_user_id', $userId)
            ->where('metadata', 'like', '%"translations"%')
            // A message sent after they turned AI back on was translated under the new consent.
            ->when($before !== null, fn ($query) => $query->where('created_at', '<=', $before))
            ->chunkById(200, function ($messages) {
                foreach ($messages as $message) {
                    $this->removeTranslations((int) $message->id);
                }
            });
    }

    private function removeTranslations(int $messageId): void
    {
        DB::transaction(function () use ($messageId) {
            $raw = Message::query()->whereKey($messageId)->lockForUpdate()->toBase()->value('metadata');
            $metadata = is_string($raw) ? json_decode($raw, true) : null;
            if (! is_array($metadata) || ! array_key_exists('translations', $metadata)) {
                return;
            }
            unset($metadata['translations']);
            // Quietly: not an edit, so no timestamps and no model events.
            Message::query()->whereKey($messageId)->toBase()->update(['metadata' => json_encode($metadata)]);
        });
    }
}
