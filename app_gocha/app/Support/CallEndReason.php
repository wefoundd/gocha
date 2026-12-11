<?php

namespace App\Support;

/** Why a call is over (`calls.end_reason`) or why a participant missed it (`call_participants.reason`). */
final class CallEndReason
{
    /** Someone in the call hung up, or the last participant left. */
    public const HANGUP = 'hangup';

    /** Nobody answered before the ring timeout. */
    public const TIMEOUT = 'timeout';

    /** The callee was already in another call. */
    public const BUSY = 'busy';

    public const DECLINED = 'declined';

    /** The caller hung up before anyone answered. */
    public const CANCELLED = 'cancelled';

    /** The call service reported that the room closed. */
    public const ROOM_FINISHED = 'room_finished';

    /** Closed by the sweep: live for longer than any real call. */
    public const STALE = 'stale';

    /** Participant only: the call ended while this user was still being rung. */
    public const ENDED = 'ended';
}
