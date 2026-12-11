<?php

namespace Tests\Feature;

use App\Events\Calls\CallAccepted;
use App\Events\Calls\CallCancelled;
use App\Events\Calls\CallDeclined;
use App\Events\Calls\CallEnded;
use App\Events\Calls\CallMissed;
use App\Events\Calls\CallParticipantChanged;
use App\Events\Calls\CallRinging;
use App\Jobs\Calls\ExpireCallRing;
use App\Models\Call;
use App\Models\CallParticipant;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Calls\CallRealtime;
use App\Services\Calls\CallService;
use App\Services\Push\PushSender;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Support\FakePushSender;
use Tests\Support\InteractsWithCalls;
use Tests\TestCase;

/**
 * The call state machine and who may do what (docs/design/calls-backend.md).
 * The plan's release gate for Phase 1B names these cases: double accept,
 * decline race, caller cancels, callee offline, blocked user, token minting.
 *
 * Tests run one request after another, so a "race" here is the loser arriving
 * second: it must be refused with the code that says who won, and must change
 * nothing. Real concurrency is settled by the same checks under a row lock.
 */
class CallTest extends TestCase
{
    use InteractsWithCalls, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableCalls();
    }

    public function test_calls_are_off_by_default_and_every_endpoint_says_so(): void
    {
        [$alice, , $conversationId] = $this->directChat();
        $this->startCall($alice, $conversationId)->assertCreated();
        $callId = (int) Call::query()->value('id');

        config(['gocha.calls.enabled' => false]);

        $endpoints = [
            ['POST', "/api/conversations/{$conversationId}/calls"],
            ['GET', "/api/conversations/{$conversationId}/calls/active"],
            ['GET', '/api/calls'],
            ['GET', "/api/calls/{$callId}"],
            ['POST', "/api/calls/{$callId}/accept"],
            ['POST', "/api/calls/{$callId}/decline"],
            ['POST', "/api/calls/{$callId}/cancel"],
            ['POST', "/api/calls/{$callId}/token"],
        ];

        foreach ($endpoints as [$method, $uri]) {
            $this->asUser($alice)->json($method, $uri)
                ->assertNotFound()
                ->assertJsonPath('code', 'CALLS_DISABLED');
        }

        // Nothing was touched.
        $this->assertSame('ringing', $this->callState($callId));
        $this->assertSame(1, Call::query()->count());

        $this->getJson('/api/meta')->assertJsonPath('calls.enabled', false);

        // The sweep does not leave it live: nobody may stay stuck "in a call".
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_disabled calls_closed=1')->assertSuccessful();
        $call = Call::query()->findOrFail($callId);
        $this->assertSame(['cancelled', 'disabled'], [$call->state, $call->end_reason]);
        $this->assertSame(0, CallParticipant::query()->whereNotNull('active_user_id')->count());
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_disabled calls_closed=0');
    }

    public function test_a_live_call_can_still_end_while_calls_are_off(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')->assertOk();

        config(['gocha.calls.enabled' => false]);

        $this->callAction($bob, $callId, 'leave')
            ->assertOk()
            ->assertJsonPath('call.state', 'ended')
            ->assertJsonPath('call.endReason', 'hangup');
        $this->assertSame(0, CallParticipant::query()->whereNotNull('active_user_id')->count());
        $this->assertContains('DeleteRoom', $this->roomServiceCalls());
    }

    public function test_with_no_media_provider_an_answered_call_is_closed_after_four_hours(): void
    {
        $this->enableCalls('null');
        [$alice, $bob, $conversationId] = $this->directChat();
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')->assertOk();

        $this->travel(239)->minutes();
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_ring_expired=0 calls_stale_closed=0 calls_dropped_left=0');
        $this->travel(1)->minutes();
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_ring_expired=0 calls_stale_closed=1 calls_dropped_left=0');

        $this->assertSame(['ended', 'stale'], [$this->callState($callId), Call::query()->whereKey($callId)->value('end_reason')]);
    }

    public function test_a_block_ends_a_live_one_to_one_call_and_its_room(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')->assertOk();

        $this->asUser($bob)->postJson('/api/blocks', ['userId' => $alice->id])->assertOk();

        $call = Call::query()->findOrFail($callId);
        $this->assertSame(['ended', 'blocked'], [$call->state, $call->end_reason]);
        $this->assertSame(0, CallParticipant::query()->whereNotNull('active_user_id')->count());
        $this->assertContains('DeleteRoom', $this->roomServiceCalls());
    }

    public function test_disabling_a_user_takes_them_out_of_their_calls_and_their_events(): void
    {
        // 1:1: the call ends and its room is deleted, whatever join token they hold.
        [$alice, $bob, $conversationId] = $this->directChat();
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')->assertOk();
        $this->fakeCallEvents();

        app(\App\Services\Auth\UserDisableService::class)->disable($bob, null, 'Abuse');

        $call = Call::query()->findOrFail($callId);
        $this->assertSame(['ended', 'hangup'], [$call->state, $call->end_reason]);
        $this->assertSame(0, CallParticipant::query()->whereNotNull('active_user_id')->count());
        $this->assertContains('DeleteRoom', $this->roomServiceCalls());
        // Alice hears it; disabled Bob is told nothing.
        $this->assertSame([$alice->id], $this->callEventRecipients(CallEnded::class));

        // Group: the call goes on without them, and they are removed from the room.
        [$carl, $dina, $erin, $groupId] = $this->groupChat();
        $groupCallId = (int) $this->startCall($carl, $groupId)->json('call.id');
        $this->callAction($dina, $groupCallId, 'accept', 'device-dina-01')->assertOk();
        $this->callAction($erin, $groupCallId, 'accept', 'device-erin-01')->assertOk();
        $this->fakeCallEvents();

        app(\App\Services\Auth\UserDisableService::class)->disable($erin, null, 'Abuse');

        $this->assertSame('active', $this->callState($groupCallId));
        $this->assertSame('left', $this->participantOf($groupCallId, $erin)->state);
        $this->assertSame('accepted', $this->participantOf($groupCallId, $dina)->state);
        $this->assertContains('RemoveParticipant', $this->roomServiceCalls());
        $this->assertSame([$carl->id, $dina->id], $this->callEventRecipients(CallParticipantChanged::class));

        // Later call events skip them too.
        $this->callAction($dina, $groupCallId, 'leave')->assertOk();
        $this->callAction($carl, $groupCallId, 'leave')->assertOk()->assertJsonPath('call.state', 'ended');
        $this->assertNotContains($erin->id, $this->callEventRecipients(CallEnded::class));
    }

    public function test_a_customer_cannot_call_a_business_that_is_not_taking_messages(): void
    {
        $owner = User::factory()->create();
        $customer = User::factory()->create();
        $listing = \App\Models\BusinessListing::query()->create([
            'owner_user_id' => $owner->id, 'submitted_by_user_id' => $owner->id, 'slug' => 'call-shop', 'name' => 'Call Shop',
            'status' => \App\Support\BusinessListingStatus::APPROVED, 'chat_enabled' => true,
        ]);
        $chatId = (int) $this->asUser($customer)->postJson("/api/businesses/{$listing->id}/conversation")->assertCreated()->json('conversation.id');

        // Chat off: the same answer as a message.
        $listing->forceFill(['chat_enabled' => false])->save();
        $this->startCall($customer, $chatId)->assertForbidden()->assertJsonPath('code', 'BUSINESS_CHAT_UNAVAILABLE');

        // Suspended by an admin (3-17).
        $listing->forceFill(['chat_enabled' => true, 'status' => \App\Support\BusinessListingStatus::SUSPENDED])->save();
        $this->startCall($customer, $chatId)->assertForbidden()->assertJsonPath('code', 'BUSINESS_CHAT_UNAVAILABLE');
        $this->assertSame(0, Call::query()->count());

        // The owner can still call the customer back, as they can still reply.
        $this->startCall($owner, $chatId, 'audio', 'device-owner-01')->assertCreated();
        $this->callAction($owner, (int) Call::query()->value('id'), 'cancel')->assertOk();

        // Live again: the customer can call.
        $listing->forceFill(['status' => \App\Support\BusinessListingStatus::APPROVED])->save();
        $this->startCall($customer, $chatId)->assertCreated();
    }

    public function test_only_the_answering_device_of_someone_in_the_call_gets_a_new_token(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $mallory = User::factory()->create();
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');

        // Rung but not answered yet: no token.
        $this->callAction($bob, $callId, 'token', 'device-bob-phone')->assertStatus(409)->assertJsonPath('code', 'CALL_NOT_JOINED');
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')->assertOk();

        $this->callAction($mallory, $callId, 'token')->assertForbidden()->assertJsonMissingPath('join');
        $this->callAction($bob, $callId, 'token', 'device-bob-tablet')
            ->assertStatus(409)
            ->assertJsonPath('code', 'CALL_ANSWERED_ELSEWHERE')
            ->assertJsonMissingPath('join');

        $fresh = $this->callAction($bob, $callId, 'token', 'device-bob-phone')->assertOk();
        $this->assertSame((string) $bob->id, $this->decodeJoinToken($fresh->json('join.token'))->sub);

        $this->callAction($alice, $callId, 'leave', 'device-caller-01')->assertOk();
        $this->callAction($bob, $callId, 'token', 'device-bob-phone')->assertStatus(409)->assertJsonPath('code', 'CALL_ENDED');
    }

    public function test_starting_a_call_rings_the_callee_and_only_events_without_secrets_go_out(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $this->fakeCallEvents();

        $response = $this->startCall($alice, $conversationId, 'video')
            ->assertCreated()
            ->assertJsonPath('call.state', 'ringing')
            ->assertJsonPath('call.kind', 'video')
            ->assertJsonPath('call.isOutgoing', true)
            ->assertJsonPath('call.myState', 'accepted')
            ->assertJsonPath('join.provider', 'livekit')
            ->assertJsonPath('join.url', 'wss://calls.example.test');

        $call = Call::query()->firstOrFail();
        $this->assertSame('ringing', $this->participantOf($call->id, $bob)->state);

        // The room name is random and only travels next to the token.
        $this->assertMatchesRegularExpression('/^gc_[a-z0-9]{32}$/', $call->room_name);
        $this->assertSame($call->room_name, $response->json('join.room'));
        $this->assertStringNotContainsString($call->room_name, (string) json_encode($response->json('call')));

        $this->assertSame([$alice->id, $bob->id], $this->callEventRecipients(CallRinging::class));
        $payload = $this->sentCallEvents(CallRinging::class)->first()->payload;
        $this->assertSame([
            'callId' => $call->id,
            'conversationId' => $conversationId,
            'kind' => 'video',
            'state' => 'ringing',
            'endReason' => null,
            'initiatorUserId' => $alice->id,
        ], collect($payload)->except('at')->all());

        // The callee sees the call but gets no token until they accept.
        $this->asUser($bob)->getJson("/api/calls/{$call->id}")
            ->assertOk()
            ->assertJsonPath('call.myState', 'ringing')
            ->assertJsonPath('call.isOutgoing', false)
            ->assertJsonMissingPath('join');
        $this->asUser($bob)->getJson("/api/conversations/{$conversationId}/calls/active")
            ->assertOk()
            ->assertJsonPath('call.id', $call->id);
    }

    public function test_only_conversation_members_get_a_token_and_its_claims_are_tight(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $mallory = User::factory()->create();

        // A stranger can neither start a call here nor reach one that exists.
        $this->startCall($mallory, $conversationId)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->assertSame(0, Call::query()->count());

        $this->travelTo(now()->startOfSecond());
        $started = $this->startCall($alice, $conversationId)->assertCreated();
        $call = Call::query()->firstOrFail();

        foreach (['accept', 'decline', 'cancel', 'leave'] as $action) {
            $this->callAction($mallory, $call->id, $action)->assertForbidden()->assertJsonMissingPath('join');
        }
        $this->asUser($mallory)->getJson("/api/calls/{$call->id}")->assertForbidden();
        $this->asUser($mallory)->getJson("/api/conversations/{$conversationId}/calls/active")->assertForbidden();
        $this->asUser($mallory)->getJson('/api/calls')->assertOk()->assertJsonCount(0, 'calls');
        $this->assertSame('ringing', $this->callState($call->id));

        $callerClaims = $this->decodeJoinToken($started->json('join.token'));
        $this->assertSame(self::LIVEKIT_KEY, $callerClaims->iss);
        $this->assertSame((string) $alice->id, $callerClaims->sub);
        $this->assertObjectNotHasProperty('name', $callerClaims);
        $this->assertSame($call->room_name, $callerClaims->video->room);
        $this->assertTrue($callerClaims->video->roomJoin);
        $this->assertTrue($callerClaims->video->canPublish);
        $this->assertTrue($callerClaims->video->canSubscribe);
        $this->assertSame(['microphone', 'camera'], $callerClaims->video->canPublishSources);
        // Nothing that would let the holder manage rooms or other people.
        $this->assertSame(
            ['canPublish', 'canPublishData', 'canPublishSources', 'canSubscribe', 'room', 'roomJoin'],
            collect((array) $callerClaims->video)->keys()->sort()->values()->all(),
        );
        // A minute to join, no longer; a dropped client asks for a new one.
        $this->assertSame(now()->addSeconds(60)->getTimestamp(), $callerClaims->exp);
        $this->assertSame(now()->addSeconds(60)->toIso8601String(), $started->json('join.expiresAt'));
        $this->assertNull($started->json('join.e2ee'));
        // The room was opened with our cap before the token was handed out.
        $this->assertSame(['CreateRoom'], $this->roomServiceCalls());

        $accepted = $this->callAction($bob, $call->id, 'accept', 'device-bob-0001')->assertOk();
        $calleeClaims = $this->decodeJoinToken($accepted->json('join.token'));
        $this->assertSame((string) $bob->id, $calleeClaims->sub);
        $this->assertSame($call->room_name, $calleeClaims->video->room);
    }

    public function test_double_accept_from_two_devices_has_one_winner(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');
        $this->fakeCallEvents();

        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')
            ->assertOk()
            ->assertJsonPath('call.state', 'active')
            ->assertJsonPath('call.myState', 'accepted')
            ->assertJsonStructure(['join' => ['token', 'room', 'url']]);
        $answeredAt = Call::query()->findOrFail($callId)->answered_at;

        // The tablet answers a moment later: it lost, and gets no token.
        $this->callAction($bob, $callId, 'accept', 'device-bob-tablet')
            ->assertStatus(409)
            ->assertJsonPath('code', 'CALL_ANSWERED_ELSEWHERE')
            ->assertJsonPath('callId', $callId)
            ->assertJsonMissingPath('join');

        // The winner repeating its request (a lost response) is fine and changes nothing.
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')
            ->assertOk()
            ->assertJsonStructure(['join' => ['token']]);

        $row = $this->participantOf($callId, $bob);
        $this->assertSame('accepted', $row->state);
        $this->assertSame('device:device-bob-phone', $row->accepted_device);
        $this->assertTrue($answeredAt->equalTo(Call::query()->findOrFail($callId)->answered_at));

        // One accept went out. Bob's own copy names the device so his other devices stop
        // ringing; the caller's copy does not.
        $accepted = $this->sentCallEvents(CallAccepted::class);
        $this->assertCount(2, $accepted);
        $toBob = $accepted->first(fn ($event) => $event->userIds === [$bob->id]);
        $toAlice = $accepted->first(fn ($event) => $event->userIds === [$alice->id]);
        $this->assertSame('device-bob-phone', $toBob->payload['deviceId']);
        $this->assertArrayNotHasKey('deviceId', $toAlice->payload);
        $this->assertSame('active', $toAlice->payload['state']);
        $this->assertSame($bob->id, $toAlice->payload['byUserId']);
    }

    public function test_decline_and_accept_cannot_both_win(): void
    {
        // Decline first: the call is over, the accept is refused.
        [$alice, $bob, $conversationId] = $this->directChat();
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');
        $this->fakeCallEvents();

        $this->callAction($bob, $callId, 'decline', 'device-bob-phone')
            ->assertOk()
            ->assertJsonPath('call.state', 'declined')
            ->assertJsonPath('call.endReason', 'declined');
        $this->callAction($bob, $callId, 'accept', 'device-bob-tablet')
            ->assertStatus(409)
            ->assertJsonPath('code', 'CALL_ENDED')
            ->assertJsonPath('state', 'declined')
            ->assertJsonMissingPath('join');
        // Declining again is harmless.
        $this->callAction($bob, $callId, 'decline', 'device-bob-tablet')->assertOk()->assertJsonPath('call.state', 'declined');

        $this->assertSame('declined', $this->callState($callId));
        $this->assertSame('declined', $this->participantOf($callId, $bob)->state);
        $this->assertSame('left', $this->participantOf($callId, $alice)->state);
        $this->assertSame([$alice->id, $bob->id], $this->callEventRecipients(CallDeclined::class));
        $this->assertCount(0, $this->sentCallEvents(CallAccepted::class));

        // Accept first: the call is on, the decline is refused and ends nothing.
        [$carol, $dave, $otherConversationId] = $this->directChat();
        $otherCallId = (int) $this->startCall($carol, $otherConversationId)->json('call.id');

        $this->callAction($dave, $otherCallId, 'accept', 'device-dave-phone')->assertOk();
        $this->callAction($dave, $otherCallId, 'decline', 'device-dave-tablet')
            ->assertStatus(409)
            ->assertJsonPath('code', 'CALL_ALREADY_ACCEPTED');

        $this->assertSame('active', $this->callState($otherCallId));
        $this->assertSame('accepted', $this->participantOf($otherCallId, $dave)->state);
    }

    public function test_the_caller_cancelling_and_the_callee_accepting_cannot_both_win(): void
    {
        // Cancel first.
        [$alice, $bob, $conversationId] = $this->directChat();
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');
        $this->fakeCallEvents();

        // Only the caller can cancel.
        $this->callAction($bob, $callId, 'cancel')->assertForbidden();

        $this->callAction($alice, $callId, 'cancel')
            ->assertOk()
            ->assertJsonPath('call.state', 'cancelled')
            ->assertJsonPath('call.endReason', 'cancelled');
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')
            ->assertStatus(409)
            ->assertJsonPath('code', 'CALL_ENDED')
            ->assertJsonPath('state', 'cancelled')
            ->assertJsonMissingPath('join');
        $this->callAction($alice, $callId, 'cancel')->assertOk()->assertJsonPath('call.state', 'cancelled');

        $bobRow = $this->participantOf($callId, $bob);
        $this->assertSame(['missed', 'cancelled'], [$bobRow->state, $bobRow->reason]);
        $this->assertNull($bobRow->active_user_id);
        $this->assertNull(Call::query()->findOrFail($callId)->answered_at);
        $this->assertSame([$alice->id, $bob->id], $this->callEventRecipients(CallCancelled::class));

        // The chat shows a missed call, unread for the callee only.
        $log = Message::query()->where('conversation_id', $conversationId)->where('type', 'call')->get();
        $this->assertCount(1, $log);
        $this->assertSame('cancelled', $log[0]->metadata['call']['state']);
        $this->assertSame(1, $this->unread($conversationId, $bob));
        $this->assertSame(0, $this->unread($conversationId, $alice));

        // Accept first: the cancel is refused and the call stays up.
        [$carol, $dave, $otherConversationId] = $this->directChat();
        $otherCallId = (int) $this->startCall($carol, $otherConversationId)->json('call.id');

        $this->callAction($dave, $otherCallId, 'accept', 'device-dave-phone')->assertOk();
        $this->callAction($carol, $otherCallId, 'cancel')
            ->assertStatus(409)
            ->assertJsonPath('code', 'CALL_ALREADY_ACCEPTED');
        $this->assertSame('active', $this->callState($otherCallId));
    }

    public function test_an_unanswered_call_times_out_as_missed(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $this->travelTo(now()->startOfSecond());
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');
        $this->fakeCallEvents();

        // Too early: neither the job nor the sweep touches a call that still rings.
        $this->travel(44)->seconds();
        (new ExpireCallRing($callId))->handle(app(CallService::class));
        $this->artisan('gocha:calls-sweep')->assertSuccessful();
        $this->assertSame('ringing', $this->callState($callId));

        $this->travel(1)->seconds();
        $this->artisan('gocha:calls-sweep')
            ->expectsOutput('calls_ring_expired=1 calls_stale_closed=0 calls_dropped_left=0')
            ->assertSuccessful();

        $call = Call::query()->findOrFail($callId);
        $this->assertSame(['missed', 'timeout'], [$call->state, $call->end_reason]);
        $this->assertNull($call->active_conversation_id);
        $bobRow = $this->participantOf($callId, $bob);
        $this->assertSame(['missed', 'timeout'], [$bobRow->state, $bobRow->reason]);
        $this->assertSame([$alice->id, $bob->id], $this->callEventRecipients(CallMissed::class));

        // Late answer, and the job running again after the sweep: nothing changes.
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')
            ->assertStatus(409)
            ->assertJsonPath('code', 'CALL_ENDED')
            ->assertJsonPath('state', 'missed');
        (new ExpireCallRing($callId))->handle(app(CallService::class));
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_ring_expired=0 calls_stale_closed=0 calls_dropped_left=0');

        $this->assertCount(1, $this->sentCallEvents(CallMissed::class));
        $this->assertSame(1, Message::query()->where('type', 'call')->count());
        $this->assertSame(1, $this->unread($conversationId, $bob));
    }

    public function test_a_timeout_that_arrives_after_the_answer_does_nothing(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');

        $this->travel(44)->seconds();
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')->assertOk();

        $this->travel(10)->seconds();
        (new ExpireCallRing($callId))->handle(app(CallService::class));
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_ring_expired=0 calls_stale_closed=0 calls_dropped_left=0');

        $this->assertSame('active', $this->callState($callId));
        $this->assertSame('accepted', $this->participantOf($callId, $bob)->state);
    }

    public function test_a_block_in_either_direction_stops_a_one_to_one_call(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $this->fakeCallEvents();
        $block = UserBlock::query()->create(['blocker_user_id' => $bob->id, 'blocked_user_id' => $alice->id]);

        // The blocked person cannot call, and neither can the one who blocked.
        $this->startCall($alice, $conversationId)->assertForbidden()->assertJsonPath('code', 'USER_BLOCKED');
        $this->startCall($bob, $conversationId)->assertForbidden()->assertJsonPath('code', 'USER_BLOCKED');
        $this->assertSame(0, Call::query()->count());
        $this->assertCount(0, $this->sentCallEvents(CallRinging::class));

        // A block made while the phone rings: no answer, no token.
        $block->delete();
        $callId = (int) $this->startCall($alice, $conversationId)->assertCreated()->json('call.id');
        UserBlock::query()->create(['blocker_user_id' => $alice->id, 'blocked_user_id' => $bob->id]);

        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')
            ->assertForbidden()
            ->assertJsonPath('code', 'USER_BLOCKED')
            ->assertJsonMissingPath('join');
        $this->assertSame('ringing', $this->callState($callId));
    }

    public function test_a_blocked_group_member_is_not_rung_and_the_block_is_not_revealed(): void
    {
        [$alice, $bob, $carol, $conversationId] = $this->groupChat();
        UserBlock::query()->create(['blocker_user_id' => $carol->id, 'blocked_user_id' => $alice->id]);
        $this->fakeCallEvents();

        $response = $this->startCall($alice, $conversationId)->assertCreated();
        $callId = (int) $response->json('call.id');

        $this->assertSame('invited', $this->participantOf($callId, $carol)->state);
        $this->assertSame([$alice->id, $bob->id], $this->callEventRecipients(CallRinging::class));
        // Others do not see a "not rung" row for her.
        $this->assertSame([$alice->id, $bob->id], collect($response->json('call.participants'))->pluck('userId')->sort()->values()->all());
        $this->asUser($carol)->getJson('/api/calls')->assertOk()->assertJsonCount(0, 'calls');

        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')->assertOk();
        $this->assertNotContains($carol->id, $this->callEventRecipients(CallAccepted::class));
        $this->assertNotContains($carol->id, $this->callEventRecipients(CallParticipantChanged::class));
    }

    public function test_a_callee_who_is_in_another_call_is_busy(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $carol = User::factory()->create(['name' => 'Carol Other']);
        $bobAndCarol = (int) $this->asUser($bob)->postJson('/api/conversations', ['participantUserId' => $carol->id])->json('conversation.id');
        $aliceAndCarol = (int) $this->asUser($alice)->postJson('/api/conversations', ['participantUserId' => $carol->id])->json('conversation.id');

        $firstCallId = (int) $this->startCall($bob, $bobAndCarol)->json('call.id');
        $this->callAction($carol, $firstCallId, 'accept', 'device-carol-01')->assertOk();
        $this->fakeCallEvents();

        // Alice calls Bob: recorded as missed (busy), nothing rings, no token.
        $this->startCall($alice, $conversationId)
            ->assertCreated()
            ->assertJsonPath('call.state', 'missed')
            ->assertJsonPath('call.endReason', 'busy')
            ->assertJsonPath('join', null);

        $busyCall = Call::query()->where('conversation_id', $conversationId)->firstOrFail();
        $bobRow = $this->participantOf($busyCall->id, $bob);
        $this->assertSame(['missed', 'busy'], [$bobRow->state, $bobRow->reason]);
        $this->assertCount(0, $this->sentCallEvents(CallRinging::class));
        $this->assertSame([$alice->id, $bob->id], $this->callEventRecipients(CallMissed::class));
        $this->assertSame(1, $this->unread($conversationId, $bob));
        // Bob's real call is untouched, and Alice is free to call someone else.
        $this->assertSame('active', $this->callState($firstCallId));

        // Someone who is in a call cannot start or answer another one.
        // The refusal names the call she is in, so the app can take her back to it.
        $this->startCall($carol, $aliceAndCarol)
            ->assertStatus(409)
            ->assertJsonPath('code', 'ALREADY_IN_CALL')
            ->assertJsonPath('callId', $firstCallId)
            ->assertJsonPath('conversationId', $bobAndCarol)
            ->assertJsonPath('state', 'active');
        $ringingCallId = (int) $this->startCall($alice, $aliceAndCarol)->json('call.id');
        $this->assertSame('missed', $this->callState($ringingCallId));
    }

    public function test_a_conversation_has_one_live_call_at_a_time(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');

        // Both pressed call at once: the second is told which call to answer instead.
        $this->startCall($bob, $conversationId, 'audio', 'device-bob-phone')
            ->assertStatus(409)
            ->assertJsonPath('code', 'CALL_IN_PROGRESS')
            ->assertJsonPath('callId', $callId);
        $this->assertSame(1, Call::query()->count());

        // The database refuses a second live call even if the check were skipped.
        try {
            Call::query()->create([
                'conversation_id' => $conversationId,
                'initiator_user_id' => $bob->id,
                'kind' => 'audio',
                'state' => 'ringing',
                'room_name' => 'gc_test_duplicate',
                'active_conversation_id' => $conversationId,
                'started_at' => now(),
            ]);
            $this->fail('A second live call was stored for one conversation.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(1, Call::query()->count());
        }

        // And one user cannot be in two calls.
        $this->expectException(UniqueConstraintViolationException::class);
        CallParticipant::query()->whereKey($this->participantOf($callId, $bob)->id)->update(['active_user_id' => $alice->id]);
    }

    public function test_a_one_to_one_call_ends_when_either_side_leaves_and_leaves_a_call_log(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        config(['gocha.push.enabled' => true, 'gocha.push.collapse_seconds' => 0]);
        $push = new FakePushSender;
        $this->app->instance(PushSender::class, $push);

        $this->travelTo(now()->startOfSecond());
        $callId = (int) $this->startCall($alice, $conversationId, 'video')->json('call.id');
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')->assertOk();
        $this->fakeCallEvents();

        $this->travel(125)->seconds();
        $this->callAction($bob, $callId, 'leave', 'device-bob-phone')
            ->assertOk()
            ->assertJsonPath('call.state', 'ended')
            ->assertJsonPath('call.endReason', 'hangup')
            ->assertJsonPath('call.durationSec', 125);
        // The other side hanging up as well, or a retry, is harmless.
        $this->callAction($alice, $callId, 'leave')->assertOk()->assertJsonPath('call.state', 'ended');
        $this->callAction($bob, $callId, 'leave')->assertOk();

        $this->assertSame(0, CallParticipant::query()->whereNotNull('active_user_id')->count());
        $this->assertSame([$alice->id, $bob->id], $this->callEventRecipients(CallEnded::class));
        $this->assertCount(1, $this->sentCallEvents(CallEnded::class));
        $this->assertSame(125, $this->sentCallEvents(CallEnded::class)->first()->payload['durationSec']);

        // No token for a call that is over.
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')->assertStatus(409)->assertJsonPath('code', 'CALL_ENDED');

        // The call log is an ordinary message of a new type. Older builds show its text.
        $messages = $this->asUser($bob)->getJson("/api/conversations/{$conversationId}/messages")->assertOk()->json('messages');
        $this->assertCount(1, $messages);
        $this->assertSame('call', $messages[0]['type']);
        $this->assertSame('Video call', $messages[0]['text']);
        $this->assertSame([
            'id' => $callId,
            'kind' => 'video',
            'state' => 'ended',
            'endReason' => 'hangup',
            'durationSec' => 125,
            'initiatorUserId' => $alice->id,
        ], $messages[0]['call']);
        // An answered call is not unread for anyone and is not announced as a new message.
        $this->assertSame(0, $this->unread($conversationId, $bob));
        $this->assertSame([], $push->sent);

        // Both are free again.
        $this->startCall($bob, $conversationId, 'audio', 'device-bob-phone')->assertCreated()->assertJsonPath('call.state', 'ringing');
    }

    public function test_a_group_call_goes_on_until_the_last_participant_leaves(): void
    {
        [$alice, $bob, $carol, $conversationId] = $this->groupChat();
        $this->travelTo(now()->startOfSecond());
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');
        $this->fakeCallEvents();

        // Bob says no: the call keeps ringing for Carol, and only Bob's devices are told.
        $this->callAction($bob, $callId, 'decline')->assertOk()->assertJsonPath('call.state', 'ringing');
        $this->assertSame([$bob->id], $this->callEventRecipients(CallDeclined::class));

        $this->callAction($carol, $callId, 'accept', 'device-carol-01')->assertOk()->assertJsonPath('call.state', 'active');

        // Bob changes his mind and joins the ongoing call from the chat banner.
        $this->asUser($bob)->getJson("/api/conversations/{$conversationId}/calls/active")
            ->assertOk()
            ->assertJsonPath('call.id', $callId)
            ->assertJsonPath('call.myState', 'declined');
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')
            ->assertOk()
            ->assertJsonPath('call.state', 'active')
            ->assertJsonStructure(['join' => ['token']]);

        // The caller leaves: the others carry on.
        $this->callAction($alice, $callId, 'leave')->assertOk()->assertJsonPath('call.state', 'active');
        $this->callAction($carol, $callId, 'leave')->assertOk()->assertJsonPath('call.state', 'active');
        $this->assertCount(0, $this->sentCallEvents(CallEnded::class));

        $this->callAction($bob, $callId, 'leave')->assertOk()->assertJsonPath('call.state', 'ended');
        $this->assertSame([$alice->id, $bob->id, $carol->id], $this->callEventRecipients(CallEnded::class));
        $this->asUser($alice)->getJson("/api/conversations/{$conversationId}/calls/active")->assertOk()->assertJsonPath('call', null);
    }

    public function test_a_full_group_call_refuses_one_more_joiner(): void
    {
        config(['gocha.calls.max_group_participants' => 2]);
        [$alice, $bob, , $conversationId] = $this->groupChat();
        $dave = User::factory()->create(['name' => 'Dave Late']);
        ConversationParticipant::query()->create(['conversation_id' => $conversationId, 'user_id' => $dave->id]);

        // Three members: the start already passes the cap.
        $this->startCall($alice, $conversationId)->assertStatus(422)->assertJsonPath('code', 'CALL_GROUP_TOO_LARGE');

        ConversationParticipant::query()->where('conversation_id', $conversationId)->where('user_id', $dave->id)->delete();
        config(['gocha.calls.max_group_participants' => 3]);
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')->assertOk();

        // Dave joins the group after the start; the call is not full yet.
        ConversationParticipant::query()->create(['conversation_id' => $conversationId, 'user_id' => $dave->id]);
        config(['gocha.calls.max_group_participants' => 2]);
        $this->callAction($dave, $callId, 'accept', 'device-dave-01')
            ->assertStatus(422)
            ->assertJsonPath('code', 'CALL_GROUP_TOO_LARGE')
            ->assertJsonPath('callId', $callId);
        $this->assertNull($this->participantOf($callId, $dave)?->active_user_id);

        // Someone leaves: there is room again.
        $this->callAction($bob, $callId, 'leave')->assertOk();
        $this->callAction($dave, $callId, 'accept', 'device-dave-01')->assertOk()->assertJsonPath('call.myState', 'accepted');
    }

    public function test_group_members_who_do_not_answer_stop_ringing_while_the_call_goes_on(): void
    {
        [$alice, $bob, $carol, $conversationId] = $this->groupChat();
        $this->travelTo(now()->startOfSecond());
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')->assertOk();
        $this->fakeCallEvents();

        $this->travel(45)->seconds();
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_ring_expired=1 calls_stale_closed=0 calls_dropped_left=0');

        $this->assertSame('active', $this->callState($callId));
        $carolRow = $this->participantOf($callId, $carol);
        $this->assertSame(['missed', 'timeout'], [$carolRow->state, $carolRow->reason]);
        $this->assertSame([$carol->id], $this->callEventRecipients(CallMissed::class));

        // She can still join later.
        $this->callAction($carol, $callId, 'accept', 'device-carol-01')->assertOk()->assertJsonPath('call.myState', 'accepted');
    }

    public function test_a_call_left_open_is_closed_by_the_sweep(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');
        $this->callAction($bob, $callId, 'accept', 'device-bob-phone')->assertOk();

        $this->travel(719)->minutes();
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_ring_expired=0 calls_stale_closed=0 calls_dropped_left=0');
        $this->travel(1)->minutes();
        $this->artisan('gocha:calls-sweep')->expectsOutput('calls_ring_expired=0 calls_stale_closed=1 calls_dropped_left=0');

        $call = Call::query()->findOrFail($callId);
        $this->assertSame(['ended', 'stale'], [$call->state, $call->end_reason]);
        $this->assertSame(0, CallParticipant::query()->whereNotNull('active_user_id')->count());
    }

    public function test_call_history_is_paged_and_holds_only_the_callers_own_calls(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $ids = [];
        foreach (range(1, 3) as $ignored) {
            $ids[] = $callId = (int) $this->startCall($alice, $conversationId)->json('call.id');
            $this->callAction($alice, $callId, 'cancel')->assertOk();
        }
        // Somebody else's call.
        [$carol, , $otherConversationId] = $this->directChat();
        $this->startCall($carol, $otherConversationId)->assertCreated();

        $first = $this->asUser($bob)->getJson('/api/calls?limit=2')
            ->assertOk()
            ->assertJsonPath('paging.hasMore', true)
            ->assertJsonPath('calls.0.id', $ids[2])
            ->assertJsonPath('calls.0.myState', 'missed')
            ->assertJsonPath('calls.1.id', $ids[1]);

        $this->asUser($bob)->getJson('/api/calls?limit=2&cursor='.$first->json('paging.nextCursor'))
            ->assertOk()
            ->assertJsonCount(1, 'calls')
            ->assertJsonPath('calls.0.id', $ids[0])
            ->assertJsonPath('paging.hasMore', false)
            ->assertJsonPath('paging.nextCursor', null);

        $this->asUser($bob)->getJson('/api/calls?cursor=not-a-cursor')->assertStatus(422)->assertJsonPath('code', 'INVALID_CURSOR');

        // Someone removed from the chat loses its calls.
        ConversationParticipant::query()->where('conversation_id', $conversationId)->where('user_id', $bob->id)->delete();
        $this->asUser($bob)->getJson('/api/calls')->assertOk()->assertJsonCount(0, 'calls');
        $this->asUser($bob)->getJson("/api/calls/{$ids[0]}")->assertForbidden();
    }

    public function test_a_broadcast_list_cannot_be_called_and_a_client_cannot_send_a_call_log(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $broadcastId = (int) $this->asUser($alice)->postJson('/api/conversations', [
            'type' => 'broadcast',
            'name' => 'News',
            'participantUserIds' => [$bob->id],
        ])->json('conversation.id');

        $this->startCall($alice, $broadcastId)->assertStatus(422)->assertJsonPath('code', 'CALL_NOT_SUPPORTED');
        $this->startCall($bob, $broadcastId)->assertForbidden();

        [$carol, , $conversationId] = $this->directChat();
        $this->asUser($carol)->postJson("/api/conversations/{$conversationId}/messages", [
            'type' => 'call',
            'text' => 'Missed voice call',
        ])->assertStatus(422);
        $this->assertSame(0, Message::query()->where('type', 'call')->count());
    }

    public function test_a_failing_broadcast_does_not_fail_the_call(): void
    {
        [$alice, , $conversationId] = $this->directChat();
        app(CallRealtime::class)->rethrowFailures = false;
        Event::listen(CallRinging::class, fn () => throw new \RuntimeException('socket server down'));

        $this->startCall($alice, $conversationId)->assertCreated()->assertJsonPath('call.state', 'ringing');
    }

    private function unread(int $conversationId, User $user): int
    {
        return (int) ConversationParticipant::query()
            ->where('conversation_id', $conversationId)
            ->where('user_id', $user->id)
            ->value('unread_count');
    }

    private function decodeJoinToken(string $token): object
    {
        return JWT::decode($token, new Key(self::LIVEKIT_SECRET, 'HS256'));
    }
}
