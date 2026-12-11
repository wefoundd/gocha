<?php

namespace App\Services\Calls;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * LiveKit (cloud or self-hosted). Both directions use an HS256 JWT made with
 * the API key and secret, so no LiveKit SDK is needed:
 *
 * - join token: `iss` = API key, `sub` = identity, and a `video` grant for one room;
 * - webhook: the Authorization header is a JWT with `iss` = API key and
 *   `sha256` = base64 of the SHA-256 of the raw body.
 *
 * Rooms are opened, closed and cleared through the RoomService Twirp API with
 * a short admin token that is never handed to a client. A failure there is
 * logged and never stops a call action.
 */
class LiveKitMediaProvider implements CallMediaProvider
{
    public const NAME = 'livekit';

    /** HS256 needs a 256-bit key; LiveKit secrets are longer. */
    public const MIN_SECRET_LENGTH = 32;

    /** Accepted clock difference between this server and LiveKit, in seconds. */
    private const CLOCK_SKEW_SECONDS = 60;

    public function __construct(
        private readonly string $url,
        private readonly string $apiKey,
        private readonly string $apiSecret,
    ) {}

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
        $now = now();
        $expiresAt = $now->copy()->addSeconds(max(1, $ttlSeconds));

        $token = JWT::encode([
            'iss' => $this->apiKey,
            'sub' => $identity,
            'jti' => $identity,
            // No name or other personal data goes to the call provider; the app
            // shows names from our own call payload (docs/design/calls.md §7).
            'nbf' => $now->getTimestamp() - self::CLOCK_SKEW_SECONDS,
            'exp' => $expiresAt->getTimestamp(),
            'video' => [
                'room' => $room,
                'roomJoin' => true,
                'canPublish' => $canPublish,
                'canPublishData' => $canPublish,
                'canPublishSources' => $canPublish ? ['microphone', 'camera'] : [],
                'canSubscribe' => true,
            ],
        ], $this->apiSecret, 'HS256');

        return new CallJoinToken(self::NAME, $this->url, $room, $identity, $token, $expiresAt, $canPublish);
    }

    public function createRoom(string $room, int $maxParticipants, int $emptyTimeoutSeconds): void
    {
        $this->roomService('CreateRoom', [
            'name' => $room,
            'max_participants' => $maxParticipants,
            'empty_timeout' => $emptyTimeoutSeconds,
        ], ['roomCreate' => true]);
    }

    public function deleteRoom(string $room): void
    {
        $this->roomService('DeleteRoom', ['room' => $room], ['roomCreate' => true]);
    }

    public function removeParticipant(string $room, string $identity): void
    {
        $response = $this->send('RemoveParticipant', ['room' => $room, 'identity' => $identity], ['room' => $room, 'roomAdmin' => true]);

        // "participant not found" (or no room): they already left, which is what we wanted.
        if ($response !== null && ! $response->successful() && ! self::isNotFound($response)) {
            Log::warning('gocha.calls.livekit_api_failed', ['method' => 'RemoveParticipant', 'status' => $response->status()]);
        }
    }

    public function roomPresence(string $room): ?CallRoomPresence
    {
        $response = $this->send('ListParticipants', ['room' => $room], ['room' => $room, 'roomAdmin' => true]);
        if ($response === null) {
            return null;
        }

        // Only LiveKit's own "no such room" answer counts; any other failure says nothing.
        if (self::isNotFound($response)) {
            return new CallRoomPresence(false);
        }

        if (! $response->successful()) {
            Log::warning('gocha.calls.livekit_api_failed', ['method' => 'ListParticipants', 'status' => $response->status()]);

            return null;
        }

        // Protobuf JSON leaves out an empty list: `{}` is an empty room.
        $data = $response->json();
        $list = is_array($data) ? ($data['participants'] ?? []) : null;
        if (! is_array($list)) {
            return null;
        }

        $participants = [];
        foreach ($list as $participant) {
            $identity = is_array($participant) ? ($participant['identity'] ?? null) : null;
            $state = $participant['state'] ?? null;
            // DISCONNECTED (3) is on its way out of the room.
            if (! is_string($identity) || $identity === '' || $state === 'DISCONNECTED' || $state === 3) {
                continue;
            }
            $sid = $participant['sid'] ?? null;
            $participants[$identity] = is_string($sid) ? $sid : '';
        }

        return new CallRoomPresence(true, $participants);
    }

    /** Twirp's `not_found` error: the room or the participant does not exist. */
    private static function isNotFound(Response $response): bool
    {
        return $response->status() === 404 && $response->json('code') === 'not_found';
    }

    /**
     * Call a RoomService method; any non-success is logged.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $grant
     */
    private function roomService(string $method, array $body, array $grant): bool
    {
        $response = $this->send($method, $body, $grant);
        if ($response === null) {
            return false;
        }

        if ($response->successful()) {
            return true;
        }

        Log::warning('gocha.calls.livekit_api_failed', ['method' => $method, 'status' => $response->status()]);

        return false;
    }

    /**
     * POST {https url}/twirp/livekit.RoomService/{method}. Short timeouts: these
     * run inside call requests, webhooks and the sweep, which must answer fast.
     * Null (logged) when the request itself failed.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $grant
     */
    private function send(string $method, array $body, array $grant): ?Response
    {
        try {
            $token = JWT::encode([
                'iss' => $this->apiKey,
                'nbf' => now()->getTimestamp() - self::CLOCK_SKEW_SECONDS,
                'exp' => now()->getTimestamp() + 60,
                'video' => $grant,
            ], $this->apiSecret, 'HS256');

            $base = (string) preg_replace(['#^wss://#i', '#^ws://#i'], ['https://', 'http://'], rtrim($this->url, '/'));

            return Http::withToken($token)
                ->acceptJson()
                ->connectTimeout(2)
                ->timeout(3)
                ->post($base.'/twirp/livekit.RoomService/'.$method, $body);
        } catch (Throwable $e) {
            Log::warning('gocha.calls.livekit_api_failed', ['method' => $method, 'error' => class_basename($e)]);
        }

        return null;
    }

    public function parseWebhook(string $body, ?string $authorization): CallWebhookEvent
    {
        $jwt = trim((string) $authorization);
        if (stripos($jwt, 'Bearer ') === 0) {
            $jwt = trim(substr($jwt, 7));
        }
        if ($jwt === '') {
            throw new InvalidCallWebhook('no signature');
        }

        $claims = $this->verify($jwt);

        // LiveKit always sets an expiry. Without one a captured request could be replayed forever.
        if (! is_numeric($claims->exp ?? null)) {
            throw new InvalidCallWebhook('no expiry');
        }

        if (! is_string($claims->iss ?? null) || ! hash_equals($this->apiKey, $claims->iss)) {
            throw new InvalidCallWebhook('signed with another api key');
        }

        $expected = base64_encode(hash('sha256', $body, true));
        if (! is_string($claims->sha256 ?? null) || ! hash_equals($expected, $claims->sha256)) {
            throw new InvalidCallWebhook('body does not match the signature');
        }

        $data = json_decode($body, true);
        if (! is_array($data) || ! is_string($data['event'] ?? null)) {
            throw new InvalidCallWebhook('unreadable body');
        }

        $room = $data['room']['name'] ?? null;
        $identity = $data['participant']['identity'] ?? null;
        $sid = $data['participant']['sid'] ?? null;
        // Protobuf JSON writes 64-bit numbers as strings.
        $createdAt = $data['createdAt'] ?? null;

        return new CallWebhookEvent(
            type: match ($data['event']) {
                'participant_joined' => CallWebhookEvent::PARTICIPANT_JOINED,
                // An aborted connection is a leave as far as the call is concerned.
                'participant_left', 'participant_connection_aborted' => CallWebhookEvent::PARTICIPANT_LEFT,
                'room_finished' => CallWebhookEvent::ROOM_FINISHED,
                default => CallWebhookEvent::OTHER,
            },
            room: is_string($room) && $room !== '' ? $room : null,
            identity: is_string($identity) && $identity !== '' ? $identity : null,
            occurredAt: is_numeric($createdAt) && (int) $createdAt > 0 ? Carbon::createFromTimestamp((int) $createdAt) : null,
            id: is_string($data['id'] ?? null) ? $data['id'] : null,
            participantSid: is_string($sid) && $sid !== '' ? $sid : null,
        );
    }

    private function verify(string $jwt): object
    {
        $leeway = JWT::$leeway;
        JWT::$leeway = self::CLOCK_SKEW_SECONDS;

        try {
            // Checks the HS256 signature and the exp / nbf claims.
            return JWT::decode($jwt, new Key($this->apiSecret, 'HS256'));
        } catch (Throwable $e) {
            throw new InvalidCallWebhook('bad signature: '.class_basename($e));
        } finally {
            JWT::$leeway = $leeway;
        }
    }
}
