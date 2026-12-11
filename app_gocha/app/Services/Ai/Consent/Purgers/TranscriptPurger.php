<?php

namespace App\Services\Ai\Consent\Purgers;

use App\Jobs\Chat\PurgeSenderTranscripts;
use App\Services\Ai\Consent\AiDerivedDataPurger;

/** The transcripts of this person's voice notes (2-08), and the chats are told. */
class TranscriptPurger implements AiDerivedDataPurger
{
    public function purge(int $userId): void
    {
        app()->call([new PurgeSenderTranscripts($userId), 'handle']);
    }
}
