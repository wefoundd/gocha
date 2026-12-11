<?php

namespace Tests\Feature;

use App\Models\Call;
use App\Models\User;
use App\Services\Calls\CallMediaProvider;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\InteractsWithCalls;
use Tests\TestCase;

/**
 * The sweep's reconcile (docs/design/calls-backend.md, section 8): LiveKit drops
 * webhooks when the API is slow, so each minute the sweep asks it who is in the
 * room of every call answered a while ago. A provider that cannot answer must
 * never end a call.
 */
class CallReconcileTest extends TestCase
{
    use InteractsWithCalls, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableCalls();
        $this->travelTo(now()->startOfSecond());
    }

    public function test_a_call_whose_room_is_gone_ends_as_room_finished(): void
    {
        [$old] = $this->activeCall();
        $this->travel(3)->minutes();
        [$recent] = $this->activeCall();
        $this->roomServiceAnswers['ListParticipants'] = fn () => Http::response(['code' => 'not_found', 'msg' => 'requested room does not exist'], 404);

        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_reconciled=1');

        $old->refresh();
        $this->assertSame(['ended', 'room_finished'], [$old->state, $old->end_reason]);
        // Answered a moment ago: not asked about yet.
        $this->assertSame('active', $this->callState($recent->id));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/twirp/livekit.RoomService/ListParticipants')
            && $request['room'] === $old->room_name
            && $this->grant($request)->room === $old->room_name
            && $this->grant($request)->roomAdmin === true);
        Http::assertNotSent(fn ($request) => ($request['room'] ?? null) === $recent->room_name);
    }

    /** The `video` grant of a RoomService request, checked against the test secret at the travelled time. */
    private function grant(Request $request): object
    {
        JWT::$timestamp = now()->getTimestamp();
        try {
            return JWT::decode(substr($request->header('Authorization')[0], 7), new Key(self::LIVEKIT_SECRET, 'HS256'))->video;
        } finally {
            JWT::$timestamp = null;
        }
    }

    public function test_someone_missing_from_the_room_leaves_after_a_second_poll(): void
    {
        [$call, $alice, $bob] = $this->activeCall();
        $this->inRoom([$alice->id => 'PA_alice_1']);
        $this->travel(3)->minutes();

        // First poll: Bob's leave webhook was lost. His drop starts now.
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_reconciled=2');
        $this->assertSame('active', $this->callState($call->id));
        $this->assertNotNull($this->participantOf($call->id, $bob)->provider_left_at);
        // Alice's lost join is recorded.
        $this->assertSame('PA_alice_1', $this->participantOf($call->id, $alice)->provider_session_id);

        // A minute later he is still not there: he leaves as if he hung up, which ends a 1:1 call.
        $this->travel(1)->minutes();
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_ring_expired=0 calls_stale_closed=0 calls_dropped_left=1');

        $call->refresh();
        $this->assertSame(['ended', 'hangup'], [$call->state, $call->end_reason]);
    }

    public function test_someone_back_in_the_room_is_not_taken_out(): void
    {
        [$call, $alice, $bob] = $this->activeCall();
        $this->inRoom([$alice->id => 'PA_alice_1']);
        $this->travel(3)->minutes();
        $this->artisan('gocha:calls-sweep')->assertSuccessful();
        $this->assertNotNull($this->participantOf($call->id, $bob)->provider_left_at);

        // He was back (his join webhook lost too) before the next poll.
        $this->inRoom([$alice->id => 'PA_alice_1', $bob->id => 'PA_bob_2']);
        $this->travel(1)->minutes();
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_ring_expired=0 calls_stale_closed=0 calls_dropped_left=0');

        $this->assertSame('active', $this->callState($call->id));
        $bobRow = $this->participantOf($call->id, $bob);
        $this->assertNull($bobRow->provider_left_at);
        $this->assertSame('PA_bob_2', $bobRow->provider_session_id);
    }

    public function test_a_group_member_missing_from_the_room_leaves_and_the_call_goes_on(): void
    {
        [$alice, $bob, $carol, $conversationId] = $this->groupChat();
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')->assertOk();
        $this->callAction($carol, $callId, 'accept', 'device-carol-phone')->assertOk();
        $this->inRoom([$alice->id => 'PA_a', $bob->id => 'PA_b']);

        $this->travel(3)->minutes();
        $this->artisan('gocha:calls-sweep')->assertSuccessful();
        $this->travel(1)->minutes();
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_ring_expired=0 calls_stale_closed=0 calls_dropped_left=1');

        $this->assertSame('active', $this->callState($callId));
        $this->assertSame('left', $this->participantOf($callId, $carol)->state);
        $this->assertSame('accepted', $this->participantOf($callId, $bob)->state);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/RemoveParticipant') && $request['identity'] === (string) $carol->id);
    }

    public function test_an_empty_room_ends_the_call_after_the_grace(): void
    {
        [$call] = $this->activeCall();
        // Protobuf JSON leaves out an empty list.
        $this->roomServiceAnswers['ListParticipants'] = fn () => Http::response([], 200);
        $this->travel(3)->minutes();

        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_reconciled=2');
        $this->assertSame('active', $this->callState($call->id));

        $this->travel(1)->minutes();
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_reconciled=1');

        $call->refresh();
        $this->assertSame(['ended', 'room_finished'], [$call->state, $call->end_reason]);
    }

    public function test_a_provider_that_cannot_answer_changes_nothing(): void
    {
        [$call] = $this->activeCall();
        $this->travel(3)->minutes();

        $answers = [
            fn () => Http::response(['code' => 'internal', 'msg' => 'boom'], 500),
            // A 404 that is not LiveKit's own "no such room" (a proxy, a wrong URL).
            fn () => Http::response('<html>Not Found</html>', 404),
            fn () => Http::response('<html>maintenance</html>', 200),
            fn () => throw new ConnectionException('timed out'),
        ];
        foreach ($answers as $answer) {
            $this->roomServiceAnswers['ListParticipants'] = $answer;
            $this->travel(1)->minutes();
            $this->artisan('gocha:calls-sweep')->assertSuccessful()->expectsOutput('calls_reconciled=0');
        }

        $this->assertSame('active', $this->callState($call->id));
        $this->assertSame(0, $call->participants()->whereNotNull('provider_left_at')->count());
    }

    public function test_after_three_failures_in_a_row_the_rest_waits(): void
    {
        foreach (range(1, 4) as $ignored) {
            $this->activeCall();
        }
        $this->travel(3)->minutes();
        $this->roomServiceAnswers['ListParticipants'] = fn () => Http::response([], 503);

        $this->artisan('gocha:calls-sweep')->assertSuccessful();

        $this->assertSame(3, collect($this->roomServiceCalls())->filter(fn ($method) => $method === 'ListParticipants')->count());
    }

    public function test_the_null_provider_is_never_asked(): void
    {
        $this->enableCalls('null');
        $this->activeCall();
        $this->travel(3)->minutes();

        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_reconciled=0');
        Http::assertNothingSent();
    }

    public function test_removing_someone_who_already_left_is_not_an_error(): void
    {
        $media = app(CallMediaProvider::class);
        $this->roomServiceAnswers['RemoveParticipant'] = fn () => Http::response(['code' => 'not_found', 'msg' => 'participant not found'], 404);
        Log::spy();

        $media->removeParticipant('gc_room', '42');
        Log::shouldNotHaveReceived('warning');

        $this->roomServiceAnswers['RemoveParticipant'] = fn () => Http::response(['code' => 'internal', 'msg' => 'boom'], 500);
        $media->removeParticipant('gc_room', '42');
        Log::shouldHaveReceived('warning')->once()->with('gocha.calls.livekit_api_failed', ['method' => 'RemoveParticipant', 'status' => 500]);
    }

    /** @param  array<int, string>  $people  user id => session id */
    private function inRoom(array $people): void
    {
        $participants = [];
        foreach ($people as $userId => $sid) {
            $participants[] = ['sid' => $sid, 'identity' => (string) $userId, 'state' => 'ACTIVE'];
        }
        // Someone on their way out is not counted.
        $participants[] = ['sid' => 'PA_gone', 'identity' => '999999', 'state' => 'DISCONNECTED'];

        $this->roomServiceAnswers['ListParticipants'] = fn () => Http::response(['participants' => $participants], 200);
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
}
