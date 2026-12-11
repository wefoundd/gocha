<?php

namespace App\Services\Ai\Pipeline;

use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The one place the pipeline asks "may this person's data go to the model"
 * (docs/design/ai-pipeline.md, "Consent"). Today it is the user's own switch,
 * User::allowsAiProcessing(). 4-02 changes the rule here, and only here.
 */
class AiConsent
{
    /** May AI work run for this user, and may their messages be read by it? */
    public function allows(?User $user): bool
    {
        return $user !== null && $user->allowsAiProcessing();
    }

    /** May this message be put in a prompt? Decided by its sender. */
    public function allowsMessage(Message $message): bool
    {
        return $this->allows($message->sender);
    }

    /**
     * The messages a prompt may contain: only those whose sender agreed.
     *
     * @param  Collection<int, Message>  $messages
     * @return Collection<int, Message>
     */
    public function filterMessages(Collection $messages): Collection
    {
        return $messages->filter(fn (Message $message) => $this->allowsMessage($message))->values();
    }
}
