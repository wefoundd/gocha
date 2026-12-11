<?php

namespace Tests\Feature;

use App\Events\Calls\CallAccepted;
use App\Events\Calls\CallEnded;
use App\Events\Calls\CallRinging;
use App\Models\Call;
use App\Models\Message;
use App\Models\User;
use App\Services\Chat\MessagePayloadFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Support\InteractsWithCalls;
use Tests\TestCase;

/**
 * End-to-end media encryption for calls (1B-07, docs/design/calls-backend.md
 * section 12): where the per-call key may appear, and where it never does.
 */
class CallE2eeTest extends TestCase
{
    use InteractsWithCalls, RefreshDatabase;

    private const CAPABLE = ['X-Gocha-Call-E2EE' => '1'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableCalls();
        config(['gocha.calls.e2ee' => true]);
    }

    public function test_encryption_is_off_by_default_and_then_no_call_has_a_key(): void
    {
        // The default in the config file itself, whatever a local .env says.
        $this->assertStringContainsString("'e2ee' => env('GOCHA_CALLS_E2EE', false)", (string) file_get_contents(config_path('gocha.php')));

        config(['gocha.calls.e2ee' => false]);
        [$alice, $bob, $conversationId] = $this->directChat();

        // No capability header needed, and no key anywhere.
        $start = $this->startCall($alice, $conversationId)->assertCreated()->assertJsonPath('join.e2ee', null);
        $callId = (int) $start->json('call.id');
        $this->callAction($bob, $callId, 'accept', 'device-bob-01')->assertOk()->assertJsonPath('join.e2ee', null);

        $row = DB::table('calls')->where('id', $callId)->first();
        $this->assertSame(0, (int) $row->e2ee);
        $this->assertNull($row->e2ee_key);
    }

    public function test_the_key_is_in_the_join_of_start_accept_and_token_and_is_the_same_for_everyone(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();

        $start = $this->start($alice, $conversationId)->assertCreated();
        $callId = (int) $start->json('call.id');
        $key = $start->json('join.e2ee.key');

        $this->assertIsString($key);
        $this->assertSame(32, strlen((string) base64_decode($key, true)));
        $this->assertSame(0, $start->json('join.e2ee.keyIndex'));

        $accept = $this->action($bob, $callId, 'accept', 'device-bob-01')->assertOk();
        $this->assertSame($key, $accept->json('join.e2ee.key'));

        $token = $this->action($bob, $callId, 'token', 'device-bob-01')->assertOk();
        $this->assertSame($key, $token->json('join.e2ee.key'));

        // Fixed at creation: switching the config off does not change a live call.
        config(['gocha.calls.e2ee' => false]);
        $again = $this->action($alice, $callId, 'token', 'device-caller-01')->assertOk();
        $this->assertSame($key, $again->json('join.e2ee.key'));
    }

    public function test_every_call_gets_its_own_key(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();

        $first = $this->start($alice, $conversationId)->assertCreated();
        $this->action($alice, (int) $first->json('call.id'), 'cancel', 'device-caller-01')->assertOk();
        $second = $this->start($alice, $conversationId)->assertCreated();

        $this->assertNotSame($first->json('join.e2ee.key'), $second->json('join.e2ee.key'));
    }

    public function test_the_key_is_encrypted_at_rest(): void
    {
        [$alice, , $conversationId] = $this->directChat();

        $start = $this->start($alice, $conversationId)->assertCreated();
        $key = (string) $start->json('join.e2ee.key');

        $stored = (string) DB::table('calls')->where('id', $start->json('call.id'))->value('e2ee_key');

        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString($key, $stored);
        $this->assertSame($key, Crypt::decryptString($stored));
    }

    public function test_only_someone_who_may_join_gets_the_key(): void
    {
        [$alice, $bob, $carol, $conversationId] = $this->groupChat();
        $stranger = User::factory()->create();

        $start = $this->start($alice, $conversationId)->assertCreated();
        $callId = (int) $start->json('call.id');
        $key = (string) $start->json('join.e2ee.key');

        // Not a member of the chat.
        foreach (['accept', 'token'] as $action) {
            $response = $this->action($stranger, $callId, $action, 'device-x')->assertForbidden();
            $this->assertStringNotContainsString($key, (string) $response->getContent());
        }

        // Rung but not answered: no token, no key.
        $response = $this->action($bob, $callId, 'token', 'device-bob-01')->assertStatus(409)->assertJsonPath('code', 'CALL_NOT_JOINED');
        $this->assertStringNotContainsString($key, (string) $response->getContent());

        // Answered on another device of the same user: refused, no key.
        $this->action($bob, $callId, 'accept', 'device-bob-01')->assertOk();
        $response = $this->action($bob, $callId, 'accept', 'device-bob-02')->assertStatus(409)->assertJsonPath('code', 'CALL_ANSWERED_ELSEWHERE');
        $this->assertStringNotContainsString($key, (string) $response->getContent());

        // Declined: the answer has no join at all.
        $response = $this->action($carol, $callId, 'decline', 'device-carol-01')->assertOk();
        $this->assertStringNotContainsString($key, (string) $response->getContent());
        $this->assertArrayNotHasKey('join', $response->json());
    }

    public function test_the_key_is_never_in_show_history_active_events_logs_or_the_call_message(): void
    {
        $this->fakeCallEvents();
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message.' '.json_encode($message->context);
        });

        [$alice, $bob, $conversationId] = $this->directChat();

        $start = $this->start($alice, $conversationId)->assertCreated();
        $callId = (int) $start->json('call.id');
        $key = (string) $start->json('join.e2ee.key');
        $this->assertStringNotContainsString($key, json_encode($start->json('call')));

        $accept = $this->action($bob, $callId, 'accept', 'device-bob-01')->assertOk();
        $this->assertStringNotContainsString($key, json_encode($accept->json('call')));

        $reads = [
            "/api/calls/{$callId}",
            '/api/calls',
            "/api/conversations/{$conversationId}/calls/active",
        ];
        foreach ($reads as $uri) {
            foreach ([$alice, $bob] as $user) {
                $body = (string) $this->asUser($user)->withHeaders(self::CAPABLE)->getJson($uri)->assertOk()->getContent();
                $this->assertStringNotContainsString($key, $body, $uri);
                $this->assertStringNotContainsString('e2ee', $body, $uri);
            }
        }

        // The model never serialises it (queued jobs, accidental dumps).
        $call = Call::query()->findOrFail($callId);
        $this->assertStringNotContainsString($key, (string) json_encode($call->toArray()));
        $this->assertArrayNotHasKey('e2ee_key', $call->toArray());

        $leave = $this->action($alice, $callId, 'leave', 'device-caller-01')->assertOk();
        $this->assertStringNotContainsString($key, (string) $leave->getContent());

        foreach ([CallRinging::class, CallAccepted::class, CallEnded::class] as $event) {
            $sent = $this->sentCallEvents($event);
            $this->assertNotEmpty($sent, $event);
            foreach ($sent as $one) {
                $wire = (string) json_encode([$one->broadcastWith(), get_object_vars($one)]);
                $this->assertStringNotContainsString($key, $wire, $event);
                $this->assertStringNotContainsString('e2ee', $wire, $event);
            }
        }

        // The call-log message in the chat.
        $message = Message::query()->where('conversation_id', $conversationId)->where('type', 'call')->firstOrFail();
        $payload = (string) json_encode([
            $message->getAttributes(),
            app(MessagePayloadFactory::class)->make($message->fresh(), $bob),
        ]);
        $this->assertStringNotContainsString($key, $payload);

        // Including the ringing-push seam, which logs today.
        $this->assertNotEmpty($logged);
        $this->assertStringNotContainsString($key, implode("\n", $logged));
    }

    public function test_the_key_is_cleared_when_the_call_ends_however_it_ends(): void
    {
        $endings = [
            'leave' => fn (User $alice, User $bob, int $callId) => $this->action($alice, $callId, 'leave', 'device-caller-01'),
            'cancel' => fn (User $alice, User $bob, int $callId) => $this->action($alice, $callId, 'cancel', 'device-caller-01'),
            'decline' => fn (User $alice, User $bob, int $callId) => $this->action($bob, $callId, 'decline', 'device-bob-01'),
            'timeout' => function (User $alice, User $bob, int $callId) {
                $this->travel(60)->seconds();
                $this->artisan('gocha:calls-sweep')->assertSuccessful();
            },
            'switched off' => function (User $alice, User $bob, int $callId) {
                config(['gocha.calls.enabled' => false]);
                $this->artisan('gocha:calls-sweep')->assertSuccessful();
                config(['gocha.calls.enabled' => true]);
            },
        ];

        foreach ($endings as $name => $end) {
            [$alice, $bob, $conversationId] = $this->directChat();
            $callId = (int) $this->start($alice, $conversationId)->assertCreated()->json('call.id');
            if ($name === 'leave') {
                $this->action($bob, $callId, 'accept', 'device-bob-01')->assertOk();
            }
            $this->assertNotNull(DB::table('calls')->where('id', $callId)->value('e2ee_key'), $name);

            $end($alice, $bob, $callId);

            $row = DB::table('calls')->where('id', $callId)->first();
            $this->assertNotContains($row->state, ['ringing', 'active'], $name);
            $this->assertNull($row->e2ee_key, $name);
            // The flag stays: it says what the call was.
            $this->assertSame(1, (int) $row->e2ee, $name);

            // And a late token request gets nothing.
            $this->action($alice, $callId, 'token', 'device-caller-01')
                ->assertStatus(409)
                ->assertJsonPath('code', 'CALL_ENDED')
                ->assertJsonMissingPath('join');
        }
    }

    public function test_a_build_without_the_capability_header_cannot_start_answer_or_rejoin(): void
    {
        $this->fakeCallEvents();
        [$alice, $bob, $conversationId] = $this->directChat();

        // Start: refused before a call exists or anyone is rung.
        $this->startCall($alice, $conversationId)
            ->assertStatus(426)
            ->assertJsonPath('code', 'CALL_UPDATE_REQUIRED')
            ->assertJsonMissingPath('join');
        $this->assertSame(0, Call::query()->count());
        $this->assertCount(0, $this->sentCallEvents(CallRinging::class));

        // "1" is the only value that counts.
        $this->asUser($alice, 'device-caller-01')->withHeaders(['X-Gocha-Call-E2EE' => 'true'])
            ->postJson("/api/conversations/{$conversationId}/calls")
            ->assertStatus(426);

        $start = $this->start($alice, $conversationId)->assertCreated();
        $callId = (int) $start->json('call.id');
        $key = (string) $start->json('join.e2ee.key');

        // Accept: refused, nothing changes, the call keeps ringing for a newer device.
        $refused = $this->callAction($bob, $callId, 'accept', 'device-bob-old')
            ->assertStatus(426)
            ->assertJsonPath('code', 'CALL_UPDATE_REQUIRED')
            ->assertJsonPath('callId', $callId)
            ->assertJsonMissingPath('join');
        $this->assertStringNotContainsString($key, (string) $refused->getContent());
        $this->assertSame('ringing', $this->callState($callId));
        $this->assertSame('ringing', $this->participantOf($callId, $bob)?->state);
        $this->assertCount(0, $this->sentCallEvents(CallAccepted::class));

        $this->action($bob, $callId, 'accept', 'device-bob-01')->assertOk()->assertJsonPath('join.e2ee.key', $key);

        // Token: the same device without the header gets no token.
        $refused = $this->callAction($bob, $callId, 'token', 'device-bob-01')
            ->assertStatus(426)
            ->assertJsonPath('code', 'CALL_UPDATE_REQUIRED')
            ->assertJsonMissingPath('join');
        $this->assertStringNotContainsString($key, (string) $refused->getContent());

        // Decline, leave and reading never need it: an old build can always get out.
        $this->callAction($bob, $callId, 'leave', 'device-bob-01')->assertOk();
        $this->assertSame('ended', $this->callState($callId));
    }

    public function test_someone_who_is_not_in_the_chat_is_refused_as_forbidden_not_as_an_old_build(): void
    {
        [$alice, , $conversationId] = $this->directChat();
        $stranger = User::factory()->create();
        $callId = (int) $this->start($alice, $conversationId)->assertCreated()->json('call.id');

        // Without the header: still 403, so the answer says nothing about the call.
        $this->callAction($stranger, $callId, 'accept', 'device-x')->assertForbidden();
        $this->callAction($stranger, $callId, 'token', 'device-x')->assertForbidden();
    }

    public function test_an_encrypted_call_that_lost_its_key_gives_no_token(): void
    {
        [$alice, , $conversationId] = $this->directChat();
        $callId = (int) $this->start($alice, $conversationId)->assertCreated()->json('call.id');

        // Unreadable (the app key changed), then gone.
        foreach (['not-a-ciphertext', null] as $stored) {
            DB::table('calls')->where('id', $callId)->update(['e2ee_key' => $stored]);

            $this->action($alice, $callId, 'token', 'device-caller-01')
                ->assertStatus(409)
                ->assertJsonPath('code', 'CALL_ENCRYPTION_UNAVAILABLE')
                ->assertJsonMissingPath('join');
        }
    }

    public function test_an_encrypted_call_whose_key_cannot_be_read_is_not_answered(): void
    {
        $this->fakeCallEvents();
        [$alice, $bob, $conversationId] = $this->directChat();
        $callId = (int) $this->start($alice, $conversationId)->assertCreated()->json('call.id');
        DB::table('calls')->where('id', $callId)->update(['e2ee_key' => 'not-a-ciphertext']);

        $this->action($bob, $callId, 'accept', 'device-bob-01')
            ->assertStatus(409)
            ->assertJsonPath('code', 'CALL_ENCRYPTION_UNAVAILABLE')
            ->assertJsonMissingPath('join');

        // Nothing changed: still ringing, Bob not answered, no other device told to stop.
        $this->assertSame('ringing', $this->callState($callId));
        $bobRow = $this->participantOf($callId, $bob);
        $this->assertSame('ringing', $bobRow?->state);
        $this->assertNull($bobRow?->accepted_device);
        $this->assertNull($bobRow?->active_user_id);
        $this->assertCount(0, $this->sentCallEvents(CallAccepted::class));
    }

    public function test_a_call_that_is_over_at_once_because_everyone_is_busy_has_no_key(): void
    {
        [$alice, $bob, $conversationId] = $this->directChat();
        $carol = User::factory()->create();
        $otherChat = (int) $this->actingAs($bob)->postJson('/api/conversations', ['participantUserId' => $carol->id])->json('conversation.id');
        $this->start($bob, $otherChat, 'device-bob-01')->assertCreated();

        $start = $this->start($alice, $conversationId)->assertCreated()->assertJsonPath('join', null);

        $this->assertSame('missed', $start->json('call.state'));
        $this->assertNull(DB::table('calls')->where('id', $start->json('call.id'))->value('e2ee_key'));
    }

    private function start(User $caller, int $conversationId, string $deviceId = 'device-caller-01'): TestResponse
    {
        return $this->asUser($caller, $deviceId)
            ->withHeaders(self::CAPABLE)
            ->postJson("/api/conversations/{$conversationId}/calls", ['kind' => 'audio']);
    }

    private function action(User $user, int $callId, string $action, string $deviceId): TestResponse
    {
        return $this->asUser($user, $deviceId)
            ->withHeaders(self::CAPABLE)
            ->postJson("/api/calls/{$callId}/{$action}");
    }
}
