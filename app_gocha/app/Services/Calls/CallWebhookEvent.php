<?php

namespace App\Services\Calls;

use Illuminate\Support\Carbon;

/** A verified provider webhook, reduced to what the call domain acts on. */
final class CallWebhookEvent
{
    public const PARTICIPANT_JOINED = 'participant_joined';

    public const PARTICIPANT_LEFT = 'participant_left';

    public const ROOM_FINISHED = 'room_finished';

    /** Anything else the provider sends. Acknowledged and ignored. */
    public const OTHER = 'other';

    /**
     * @param  string|null  $identity  the participant, for participant events
     * @param  Carbon|null  $occurredAt  when the provider says it happened
     * @param  string|null  $participantSid  the provider's id of this one visit to the room
     */
    public function __construct(
        public readonly string $type,
        public readonly ?string $room,
        public readonly ?string $identity = null,
        public readonly ?Carbon $occurredAt = null,
        public readonly ?string $id = null,
        public readonly ?string $participantSid = null,
    ) {}
}
