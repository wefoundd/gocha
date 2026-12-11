<?php

namespace App\Services\Calls;

/**
 * No call service. Signalling works (ring, accept, end) but there is no media
 * and no token, and every webhook is refused. The default until a provider
 * is configured.
 */
class NullMediaProvider implements CallMediaProvider
{
    public const NAME = 'null';

    public function name(): string
    {
        return self::NAME;
    }

    public function mintJoinToken(
        string $room,
        string $identity,
        string $displayName,
        int $ttlSeconds,
        bool $canPublish = true,
    ): CallJoinToken {
        return new CallJoinToken(self::NAME, null, $room, $identity, null, now()->addSeconds($ttlSeconds), $canPublish);
    }

    public function createRoom(string $room, int $maxParticipants, int $emptyTimeoutSeconds): void {}

    public function deleteRoom(string $room): void {}

    public function removeParticipant(string $room, string $identity): void {}

    /** No media, so nobody can say who is in the room. */
    public function roomPresence(string $room): ?CallRoomPresence
    {
        return null;
    }

    public function parseWebhook(string $body, ?string $authorization): CallWebhookEvent
    {
        throw new InvalidCallWebhook('no call provider is configured');
    }
}
