<?php

namespace App\Services\Calls;

use App\Models\Call;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one place ringing pushes leave from (docs/design/calls-backend.md,
 * section 8). Nothing is sent yet: the iOS VoIP push (1B-03) and the Android
 * high-priority data message (1B-04) are built here, through PushSender and
 * with the same gates as message pushes (docs/design/push.md): kill switch,
 * production host only, never inside a request.
 *
 * Called by CallRealtime after the call is committed.
 */
class CallPushService
{
    /**
     * These accounts are being rung for $call.
     *
     * @param  list<int>  $userIds  the callees to wake; never the caller
     */
    public function ringing(Call $call, array $userIds): void
    {
        if ($userIds === []) {
            return;
        }

        try {
            // Ids and counts only, like LogPushSender: no names, no tokens.
            Log::info('gocha.calls.push.ringing_not_sent', [
                'call_id' => (int) $call->id,
                'conversation_id' => (int) $call->conversation_id,
                'kind' => $call->kind,
                'accounts' => count($userIds),
                'push_enabled' => (bool) config('gocha.push.enabled'),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
