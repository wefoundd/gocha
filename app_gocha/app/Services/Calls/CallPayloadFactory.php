<?php

namespace App\Services\Calls;

use App\Models\Call;
use App\Models\CallParticipant;
use App\Models\User;
use App\Support\CallParticipantState;

/** The call object the API returns, built for one viewer. It never holds the room name. */
class CallPayloadFactory
{
    /**
     * @return array<string, mixed>
     */
    public function make(Call $call, User $viewer): array
    {
        $call->loadMissing('participants.user');
        $mine = $call->participants->firstWhere('user_id', $viewer->id);

        return [
            'id' => (int) $call->id,
            'conversationId' => (int) $call->conversation_id,
            'kind' => $call->kind,
            'state' => $call->state,
            'endReason' => $call->end_reason,
            'initiatorUserId' => (int) $call->initiator_user_id,
            'isOutgoing' => (int) $call->initiator_user_id === (int) $viewer->id,
            'startedAt' => $call->started_at?->toIso8601String(),
            'answeredAt' => $call->answered_at?->toIso8601String(),
            'endedAt' => $call->ended_at?->toIso8601String(),
            'durationSec' => $call->durationSeconds(),
            'myState' => $mine?->state,
            'participants' => $call->participants
                // "Not rung" would reveal a block, so those rows are only shown to their own user.
                ->filter(fn (CallParticipant $row) => $row->state !== CallParticipantState::INVITED
                    || (int) $row->user_id === (int) $viewer->id)
                ->map(fn (CallParticipant $row) => [
                    'userId' => (int) $row->user_id,
                    'name' => $row->user?->chatDisplayName() ?? 'Gocha user',
                    'state' => $row->state,
                    'reason' => $row->reason,
                    'joinedAt' => $row->joined_at?->toIso8601String(),
                    'leftAt' => $row->left_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
        ];
    }
}
