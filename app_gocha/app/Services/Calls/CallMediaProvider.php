<?php

namespace App\Services\Calls;

/**
 * The call service that carries the audio and video (docs/design/calls-backend.md,
 * section 6). The call domain only needs two things from it: a join token and
 * its webhooks. Implementations: LiveKitMediaProvider, NullMediaProvider.
 * Chosen by CallMediaProviderFactory.
 */
interface CallMediaProvider
{
    /** The name in config and in the webhook path, e.g. "livekit". */
    public function name(): string;

    /**
     * A short-lived credential that lets one user join one room.
     *
     * @param  string  $identity  stable id of the user inside the room
     * @param  int  $ttlSeconds  how long the token may be used to join
     * @param  bool  $canPublish  false = listen and watch only
     */
    public function mintJoinToken(
        string $room,
        string $identity,
        string $displayName,
        int $ttlSeconds,
        bool $canPublish = true,
    ): CallJoinToken;

    /**
     * Open the room before the first token, with our size cap and a short
     * empty timeout. Never throws: without it the first join opens the room
     * with the provider's defaults.
     */
    public function createRoom(string $room, int $maxParticipants, int $emptyTimeoutSeconds): void;

    /** Close the room and disconnect everyone in it. Never throws. */
    public function deleteRoom(string $room): void;

    /**
     * Disconnect one participant from a room. Never throws. Someone who is
     * already gone counts as removed.
     */
    public function removeParticipant(string $room, string $identity): void;

    /**
     * Who is in the room now. Never throws: null when the provider could not
     * say (error, timeout, no provider), and null must never end a call.
     */
    public function roomPresence(string $room): ?CallRoomPresence;

    /**
     * Check that a webhook really comes from the provider and read it.
     *
     * @param  string  $body  the raw request body, byte for byte
     * @param  string|null  $authorization  the Authorization header
     *
     * @throws InvalidCallWebhook when it is unsigned, wrongly signed or unreadable
     */
    public function parseWebhook(string $body, ?string $authorization): CallWebhookEvent;
}
