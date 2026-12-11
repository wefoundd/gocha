<?php

namespace Tests\Feature;

use App\Events\Calls\CallEnded;
use App\Models\Call;
use App\Models\Message;
use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\InteractsWithCalls;
use Tests\TestCase;

/**
 * POST /api/calls/webhook/{provider} (docs/design/calls-backend.md, section 7).
 * Anyone on the internet can reach it, so the signature is everything: an
 * unsigned or wrongly signed request must change nothing.
 */
class CallWebhookTest extends TestCase
{
    use InteractsWithCalls, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableCalls();
    }

    public function test_an_unsigned_or_wrongly_signed_webhook_is_refused(): void
    {
        [$call] = $this->activeCall();
        $body = $this->body('room_finished', $call);

        $attempts = [
            'no signature' => null,
            'not a token' => 'not-a-jwt',
            'another secret' => $this->sign($body, secret: 'someone-elses-secret-0123456789abcdefgh'),
            'another api key' => $this->sign($body, key: 'APIsomeoneelse'),
            'no body hash' => $this->sign($body, withHash: false),
            'hash of another body' => $this->sign($this->body('room_finished', $call, ['id' => 'EV_other'])),
            'expired' => $this->sign($body, expiresIn: -600),
            'no expiry' => $this->sign($body, expiresIn: null),
            'unsigned token' => $this->unsignedToken($body),
        ];

        foreach ($attempts as $label => $authorization) {
            $this->webhook($body, $authorization)
                ->assertStatus(401, $label)
                ->assertJsonPath('code', 'WEBHOOK_SIGNATURE_INVALID');
        }

        $this->assertSame('active', $this->callState($call->id));
        $this->assertSame(0, Message::query()->where('type', 'call')->count());

        // The same body, properly signed, is accepted.
        $this->webhook($body, $this->sign($body))->assertOk()->assertJsonPath('changed', true);
        $this->assertSame('ended', $this->callState($call->id));
    }

    public function test_only_the_configured_provider_has_a_webhook(): void
    {
        [$call] = $this->activeCall();
        $body = $this->body('room_finished', $call);

        $this->webhook($body, $this->sign($body), 'twilio')->assertNotFound();

        // With no provider configured nothing can be signed, so nothing is accepted.
        $this->enableCalls('null');
        $this->webhook($body, $this->sign($body), 'livekit')->assertNotFound();
        $this->webhook($body, $this->sign($body), 'null')->assertStatus(401);
        $this->assertSame('active', $this->callState($call->id));
    }

    public function test_room_finished_ends_the_call_once(): void
    {
        [$call, $alice, $bob] = $this->activeCall();
        $this->fakeCallEvents();
        $body = $this->body('room_finished', $call);

        $this->webhook($body, $this->sign($body))->assertOk()->assertJsonPath('changed', true);
        // The provider retries, or sends it again late.
        $this->webhook($body, $this->sign($body))->assertOk()->assertJsonPath('changed', false);

        $call->refresh();
        $this->assertSame(['ended', 'room_finished'], [$call->state, $call->end_reason]);
        $this->assertNull($call->active_conversation_id);
        $this->assertSame('left', $this->participantOf($call->id, $alice)->state);
        $this->assertSame('left', $this->participantOf($call->id, $bob)->state);
        $this->assertCount(1, $this->sentCallEvents(CallEnded::class));
        $this->assertSame(1, Message::query()->where('type', 'call')->count());
    }

    public function test_a_room_that_closes_while_it_rings_ends_the_ring(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $call = Call::query()->findOrFail($this->startCall($alice, $conversationId)->json('call.id'));
        $body = $this->body('room_finished', $call);

        $this->webhook($body, $this->sign($body))->assertOk()->assertJsonPath('changed', true);

        $call->refresh();
        $this->assertSame(['cancelled', 'room_finished'], [$call->state, $call->end_reason]);
        $this->assertSame('missed', $this->participantOf($call->id, $bob)->state);
    }

    public function test_participant_left_hangs_up_once_and_a_stale_one_is_ignored(): void
    {
        [$call, $alice, $bob] = $this->activeCall();
        $joinedAt = $this->participantOf($call->id, $bob)->joined_at;

        // Joined is only a confirmation: the accept already recorded it.
        $joined = $this->body('participant_joined', $call, ['participant' => ['identity' => (string) $bob->id]]);
        $this->webhook($joined, $this->sign($joined))->assertOk()->assertJsonPath('changed', false);

        // A "left" from before the user's current join (left and came back) ends nothing.
        $stale = $this->body('participant_left', $call, [
            'participant' => ['identity' => (string) $bob->id],
            'createdAt' => (string) $joinedAt->copy()->subSeconds(30)->getTimestamp(),
        ]);
        $this->webhook($stale, $this->sign($stale))->assertOk()->assertJsonPath('changed', false);
        $this->assertSame('active', $this->callState($call->id));

        // Someone who is not in the call, or an identity that is not ours.
        foreach (['999999', 'not-a-user'] as $identity) {
            $unknown = $this->body('participant_left', $call, ['participant' => ['identity' => $identity]]);
            $this->webhook($unknown, $this->sign($unknown))->assertOk()->assertJsonPath('changed', false);
        }
        $this->assertSame('active', $this->callState($call->id));

        $left = $this->body('participant_left', $call, [
            'participant' => ['identity' => (string) $bob->id],
            'createdAt' => (string) $joinedAt->copy()->addSeconds(30)->getTimestamp(),
        ]);
        $this->webhook($left, $this->sign($left))->assertOk()->assertJsonPath('changed', true);
        $this->webhook($left, $this->sign($left))->assertOk()->assertJsonPath('changed', false);

        $call->refresh();
        $this->assertSame(['ended', 'hangup'], [$call->state, $call->end_reason]);
        $this->assertSame(1, Message::query()->where('type', 'call')->count());

        // The app's own "leave" arriving after the webhook is harmless too.
        $this->callAction($bob, $call->id, 'leave')->assertOk()->assertJsonPath('call.state', 'ended');
    }

    public function test_the_callers_connection_dropping_while_it_rings_does_not_cancel_the_call(): void
    {
        [$alice, , $conversationId] = $this->directChat();
        $call = Call::query()->findOrFail($this->startCall($alice, $conversationId)->json('call.id'));

        $left = $this->body('participant_left', $call, ['participant' => ['identity' => (string) $alice->id]]);
        $this->webhook($left, $this->sign($left))->assertOk()->assertJsonPath('changed', false);

        $this->assertSame('ringing', $this->callState($call->id));
    }

    public function test_unknown_rooms_and_other_events_are_acknowledged_and_ignored(): void
    {
        [$call] = $this->activeCall();

        $unknownRoom = (string) json_encode(['event' => 'room_finished', 'room' => ['name' => 'gc_somebody_elses_room'], 'id' => 'EV_1']);
        $this->webhook($unknownRoom, $this->sign($unknownRoom))->assertOk()->assertJsonPath('changed', false);

        $other = $this->body('track_published', $call);
        $this->webhook($other, $this->sign($other))->assertOk()->assertJsonPath('changed', false);

        $this->assertSame('active', $this->callState($call->id));
    }

    /** @return array{0: Call, 1: User, 2: User} */
    private function activeCall(): array
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')->assertOk();
        $this->flushHeaders();

        return [Call::query()->findOrFail($callId), $alice, $bob];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function body(string $event, Call $call, array $extra = []): string
    {
        return (string) json_encode([
            'event' => $event,
            'room' => ['name' => $call->room_name, 'sid' => 'RM_test'],
            'id' => 'EV_test',
            'createdAt' => (string) now()->getTimestamp(),
            ...$extra,
        ]);
    }

    /** What LiveKit sends: a JWT made with the API key and secret that carries the SHA-256 of the body. */
    private function sign(
        string $body,
        string $key = self::LIVEKIT_KEY,
        string $secret = self::LIVEKIT_SECRET,
        bool $withHash = true,
        ?int $expiresIn = 300,
    ): string {
        return JWT::encode(array_filter([
            'iss' => $key,
            'nbf' => time() - 5,
            'exp' => $expiresIn !== null ? time() + $expiresIn : null,
            'sha256' => $withHash ? base64_encode(hash('sha256', $body, true)) : null,
        ]), $secret, 'HS256');
    }

    /** A token that claims `alg: none`: right claims, no signature. */
    private function unsignedToken(string $body): string
    {
        $encode = fn (array $part) => rtrim(strtr(base64_encode((string) json_encode($part)), '+/', '-_'), '=');

        return $encode(['typ' => 'JWT', 'alg' => 'none']).'.'.$encode([
            'iss' => self::LIVEKIT_KEY,
            'exp' => time() + 300,
            'sha256' => base64_encode(hash('sha256', $body, true)),
        ]).'.';
    }

    private function webhook(string $body, ?string $authorization, string $provider = 'livekit'): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/webhook+json', 'HTTP_ACCEPT' => 'application/json'];
        if ($authorization !== null) {
            $server['HTTP_AUTHORIZATION'] = $authorization;
        }

        return $this->call('POST', "/api/calls/webhook/{$provider}", [], [], [], $server, $body);
    }
}
