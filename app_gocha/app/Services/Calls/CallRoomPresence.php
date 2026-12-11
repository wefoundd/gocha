<?php

namespace App\Services\Calls;

/**
 * Who the provider says is in a room right now (RoomService ListParticipants).
 * The sweep uses it to catch up with webhooks the provider dropped.
 */
final class CallRoomPresence
{
    /**
     * @param  bool  $roomExists  false: the provider has no such room (it closed)
     * @param  array<string, string>  $participants  identity => session id of each connected participant
     */
    public function __construct(
        public readonly bool $roomExists,
        public readonly array $participants = [],
    ) {}
}
