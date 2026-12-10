<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Realtime channels (docs/design/realtime.md, section 2). Authorisation runs
| at POST /api/broadcasting/auth with the same Sanctum token as every other
| API call.
|
| The user channel is the only channel. Who receives an event is decided on
| the server for every event (App\Services\Chat\ChatRealtime), with the same
| participant rule as the API and the block list. Any other channel name is
| refused.
|
*/

Broadcast::channel('user.{userId}', function (User $user, string $userId) {
    return (int) $user->id === (int) $userId;
});
