<?php

namespace Tests\Feature;

use App\Events\Calls\CallEnded;
use App\Jobs\Calls\EndDroppedParticipant;
use App\Models\Call;
use App\Models\Message;
use App\Models\User;
use App\Services\Calls\CallService;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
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

    public function test_participant_left_hangs_up_after_the_grace_and_a_wrong_sid_is_ignored(): void
    {
        [$call, , $bob] = $this->activeCall();
        $this->travelTo(now()->startOfSecond());

        $this->participantEvent('participant_joined', $call, $bob, 'PA_bob_1')->assertJsonPath('changed', true);

        // Someone who is not in the call, an identity that is not ours, or a session
        // that is not Bob's current one: nothing ends.
        foreach (['999999', 'not-a-user'] as $identity) {
            $unknown = $this->body('participant_left', $call, ['participant' => ['identity' => $identity, 'sid' => 'PA_x']]);
            $this->webhook($unknown, $this->sign($unknown))->assertOk()->assertJsonPath('changed', false);
        }
        $this->participantEvent('participant_left', $call, $bob, 'PA_bob_old')->assertJsonPath('changed', false);
        $this->participantEvent('participant_left', $call, $bob)->assertJsonPath('changed', false);
        $this->assertSame('active', $this->callState($call->id));

        // His real session drops (an aborted connection counts as a leave). The call
        // waits out the grace for him to come back.
        $this->participantEvent('participant_connection_aborted', $call, $bob, 'PA_bob_1')->assertJsonPath('changed', true);
        $this->travel(14)->seconds();
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_ring_expired=0 calls_stale_closed=0 calls_dropped_left=0');
        $this->assertSame('active', $this->callState($call->id));

        $this->travel(1)->seconds();
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_ring_expired=0 calls_stale_closed=0 calls_dropped_left=1');

        $call->refresh();
        $this->assertSame(['ended', 'hangup'], [$call->state, $call->end_reason]);
        $this->assertSame(1, Message::query()->where('type', 'call')->count());

        // The app's own "leave" arriving after that is harmless too.
        $this->callAction($bob, $call->id, 'leave')->assertOk()->assertJsonPath('call.state', 'ended');
    }

    public function test_a_reconnect_does_not_end_the_call(): void
    {
        [$call, , $bob] = $this->activeCall();

        // Measured in the 1B-01 spike: the old session leaves, a new one joins 0.1 s later.
        $this->participantEvent('participant_joined', $call, $bob, 'PA_bob_1');
        $this->participantEvent('participant_left', $call, $bob, 'PA_bob_1')->assertJsonPath('changed', true);
        $this->participantEvent('participant_joined', $call, $bob, 'PA_bob_2')->assertJsonPath('changed', true);

        $this->travel(1)->minutes();
        (new EndDroppedParticipant($call->id, $bob->id))->handle(app(CallService::class));
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_ring_expired=0 calls_stale_closed=0 calls_dropped_left=0');
        $this->assertSame('active', $this->callState($call->id));

        // The first session's leave arriving late changes nothing either.
        $this->participantEvent('participant_left', $call, $bob, 'PA_bob_1')->assertJsonPath('changed', false);
        $this->assertSame('active', $this->callState($call->id));
    }

    public function test_rejoining_a_group_call_after_a_drop_is_not_undone_by_the_old_drop(): void
    {
        [$alice, $bob, $carol, $conversationId] = $this->groupChat();
        $this->travelTo(now()->startOfSecond());
        $call = Call::query()->findOrFail($this->startCall($alice, $conversationId)->json('call.id'));
        $this->callAction($bob, $call->id, 'accept', 'device-bob-phone')->assertOk();
        $this->callAction($carol, $call->id, 'accept', 'device-carol-phone')->assertOk();

        // Bob's connection drops and the grace runs out: he leaves, the call goes on.
        $this->participantEvent('participant_joined', $call, $bob, 'PA_bob_1');
        $this->participantEvent('participant_left', $call, $bob, 'PA_bob_1')->assertJsonPath('changed', true);
        $this->travel(16)->seconds();
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_ring_expired=0 calls_stale_closed=0 calls_dropped_left=1');
        $this->assertSame('left', $this->participantOf($call->id, $bob)?->state);

        // He joins again; the next sweep, before his new join arrives, keeps him in.
        $this->callAction($bob, $call->id, 'accept', 'device-bob-phone')->assertOk();
        $this->travel(2)->seconds();
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_ring_expired=0 calls_stale_closed=0 calls_dropped_left=0');
        $this->assertSame('accepted', $this->participantOf($call->id, $bob)?->state);

        // A late join from his first visit does not replace the new session.
        $this->participantEvent('participant_joined', $call, $bob, 'PA_bob_2')->assertJsonPath('changed', true);
        $stale = $this->body('participant_joined', $call, ['participant' => ['identity' => (string) $bob->id, 'sid' => 'PA_bob_1'], 'createdAt' => now()->subMinute()->getTimestamp()]);
        $this->webhook($stale, $this->sign($stale))->assertOk()->assertJsonPath('changed', false);
        $this->assertSame('PA_bob_2', $this->participantOf($call->id, $bob)?->provider_session_id);
    }

    public function test_a_late_leave_from_the_ringing_phase_does_not_end_the_answered_call(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $this->travelTo(now()->startOfSecond());
        $call = Call::query()->findOrFail($this->startCall($alice, $conversationId)->json('call.id'));
        $droppedAt = now()->addSeconds(5);
        $this->travel(10)->seconds();
        $this->callAction($bob, $call->id, 'accept', 'device-bob-phone')->assertOk();

        // Alice's connection dropped while it rang; the event arrives after Bob answered.
        // No join was seen yet, so its time decides: before the answer means stale.
        $late = $this->body('participant_left', $call, [
            'participant' => ['identity' => (string) $alice->id, 'sid' => 'PA_alice_1'],
            'createdAt' => (string) $droppedAt->getTimestamp(),
        ]);
        $this->webhook($late, $this->sign($late))->assertOk()->assertJsonPath('changed', false);

        $this->travel(1)->minutes();
        $this->artisan('gocha:calls-sweep')->assertSuccessful();
        $this->assertSame('active', $this->callState($call->id));
    }

    public function test_a_repeated_event_id_is_handled_once(): void
    {
        [$call, , $bob] = $this->activeCall();

        $firstJoin = $this->body('participant_joined', $call, ['id' => 'EV_once', 'participant' => ['identity' => (string) $bob->id, 'sid' => 'PA_bob_1']]);
        $this->webhook($firstJoin, $this->sign($firstJoin))->assertOk()->assertJsonPath('changed', true);

        // Bob reconnects; then the provider delivers the first join again. Handled a
        // second time it would make the old session current and the new one's leave
        // would be ignored.
        $this->participantEvent('participant_joined', $call, $bob, 'PA_bob_2');
        $this->webhook($firstJoin, $this->sign($firstJoin))->assertOk()->assertJsonPath('changed', false);
        $this->assertSame('PA_bob_2', $this->participantOf($call->id, $bob)->provider_session_id);
    }

    public function test_someone_in_the_room_who_is_not_in_the_call_is_removed(): void
    {
        [$alice, $bob, $carol, $conversationId] = $this->groupChat();
        $call = Call::query()->findOrFail($this->startCall($alice, $conversationId)->json('call.id'));
        $this->callAction($bob, $call->id, 'accept', 'device-bob-phone')->assertOk();
        $this->callAction($carol, $call->id, 'decline')->assertOk();
        Http::fake(['calls.example.test/*' => Http::response([], 200)]);

        // Carol said no but holds an old token, or someone guessed an identity.
        $this->participantEvent('participant_joined', $call, $carol, 'PA_carol_1')->assertJsonPath('changed', false);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/twirp/livekit.RoomService/RemoveParticipant')
            && str_starts_with($request->url(), 'https://calls.example.test/')
            && $request['room'] === $call->room_name
            && $request['identity'] === (string) $carol->id
            && JWT::decode(substr($request->header('Authorization')[0], 7), new Key(self::LIVEKIT_SECRET, 'HS256'))->video->roomAdmin === true);

        // Bob is in the call: his join is recorded, nobody is removed.
        $this->participantEvent('participant_joined', $call, $bob, 'PA_bob_1')->assertJsonPath('changed', true);
        Http::assertSentCount(1);
    }

    private function participantEvent(string $event, Call $call, User $user, ?string $sid = null): TestResponse
    {
        $body = $this->body($event, $call, ['participant' => array_filter(['identity' => (string) $user->id, 'sid' => $sid])]);

        return $this->webhook($body, $this->sign($body))->assertOk();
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
            'id' => uniqid('EV_', true),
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
