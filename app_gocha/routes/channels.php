<?php

use App\Models\Conversation;
use App\Models\User;
use App\Models\UserBlock;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Realtime channels (docs/design/realtime.md, section 2). Names live in
| App\Support\RealtimeChannel. Authorisation runs at POST /api/broadcasting/auth
| with the same Sanctum token as every other API call.
|
*/

// Message and conversation-list events, already shaped and filtered for this user.
Broadcast::channel('user.{userId}', function (User $user, string $userId) {
    return (int) $user->id === (int) $userId;
});

// Typing and receipts for one conversation. Same rule as the API's authorizeParticipant,
// and never between two people with a block in either direction.
Broadcast::channel('conversation.{conversationId}', function (User $user, string $conversationId) {
    $conversation = Conversation::query()->find((int) $conversationId);
    if (! $conversation || ! $conversation->allowsParticipant($user)) {
        return false;
    }

    if ($conversation->isDirectMessage()) {
        $otherUserId = $conversation->participantRows()
            ->where('user_id', '!=', $user->id)
            ->value('user_id');

        if ($otherUserId !== null && UserBlock::existsBetween((int) $user->id, (int) $otherUserId)) {
            return false;
        }
    }

    return true;
});
