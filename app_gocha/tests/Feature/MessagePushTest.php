<?php

namespace Tests\Feature;

use App\Jobs\Push\SendMessagePushes;
use App\Jobs\Push\SendTrailingConversationPush;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\DevicePushToken;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Auth\DeviceTokenService;
use App\Services\Push\MessagePushService;
use App\Services\Push\PushSender;
use App\Services\Push\PushTokenRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakePushSender;
use Tests\TestCase;

/**
 * Who gets a push for a new message and what it may say
 * (docs/design/push.md, sections 4 and 5).
 */
class MessagePushTest extends TestCase
{
    use RefreshDatabase;

    private FakePushSender $push;

    protected function setUp(): void
    {
        parent::setUp();

        config(['gocha.push.enabled' => true, 'gocha.push.collapse_seconds' => 0]);
        $this->push = new FakePushSender;
        $this->app->instance(PushSender::class, $this->push);
    }

    public function test_a_message_is_pushed_to_the_other_members_and_never_to_the_sender(): void
    {
        [$alice, $bob, $carol, $groupId] = $this->group();
        $this->device($alice, 'device-alice-0001');
        $this->device($bob, 'device-bob-00001', 'android');
        $this->device($carol, 'device-carol-0001', 'web');

        $messageId = (int) $this->send($alice, $groupId, 'Hello group')->json('message.id');

        $this->assertSame([$bob->id, $carol->id], $this->push->accountIds());

        $toBob = $this->push->sentTo($bob->id)[0];
        $this->assertSame('Neighbours', $toBob->title);
        $this->assertSame('Alice Owner: Hello group', $toBob->body);
        $this->assertSame('android', $toBob->platform);
        $this->assertFalse($toBob->contentHidden);
        $this->assertFalse($toBob->silent);
        $this->assertSame(1, $toBob->badge);
        // The payload names the account, so a tap opens the right one.
        $this->assertSame([
            'type' => 'message',
            'accountId' => (string) $bob->id,
            'conversationId' => (string) $groupId,
            'messageId' => (string) $messageId,
            'sequence' => '1',
            'contentHidden' => '0',
            'badge' => '1',
        ], $toBob->data());
    }

    public function test_a_direct_message_is_titled_with_the_sender(): void
    {
        [$alice, $bob, $dmId] = $this->directChat();
        $this->device($bob, 'device-bob-00001');

        $this->send($alice, $dmId, 'Lunch?');

        $this->assertCount(1, $this->push->sent);
        $this->assertSame('Alice Owner', $this->push->sent[0]->title);
        $this->assertSame('Lunch?', $this->push->sent[0]->body);
    }

    public function test_blocked_users_get_no_push_in_either_direction(): void
    {
        [$alice, $bob, $carol, $groupId] = $this->group();
        $dave = User::factory()->create();
        ConversationParticipant::query()->create(['conversation_id' => $groupId, 'user_id' => $dave->id]);
        foreach ([$bob, $carol, $dave] as $index => $member) {
            $this->device($member, "device-member-000{$index}");
        }
        UserBlock::query()->create(['blocker_user_id' => $alice->id, 'blocked_user_id' => $bob->id]);
        UserBlock::query()->create(['blocker_user_id' => $carol->id, 'blocked_user_id' => $alice->id]);

        $this->send($alice, $groupId, 'Hello group');

        $this->assertSame([$dave->id], $this->push->accountIds());
    }

    public function test_a_muted_chat_is_not_pushed_until_a_timed_mute_ends(): void
    {
        [$alice, $bob, $carol, $groupId] = $this->group();
        $this->device($bob, 'device-bob-00001');
        $this->device($carol, 'device-carol-0001');
        $this->flags($bob, $groupId, ['is_muted' => true]);
        $this->flags($carol, $groupId, ['is_muted' => true, 'muted_until' => now()->addHour()]);

        $this->send($alice, $groupId, 'Quiet');
        $this->assertSame([], $this->push->sent);

        $this->travel(2)->hours();
        $this->send($alice, $groupId, 'Loud again');
        $this->assertSame([$carol->id], $this->push->accountIds());
    }

    public function test_hidden_and_locked_chats_are_pushed_with_no_sender_and_no_text(): void
    {
        [$alice, $bob, $carol, $groupId] = $this->group();
        $this->device($bob, 'device-bob-00001');
        $this->device($carol, 'device-carol-0001');
        $this->flags($bob, $groupId, ['is_hidden' => true]);
        $this->flags($carol, $groupId, ['is_locked' => true]);

        $this->send($alice, $groupId, 'The secret plan');

        $this->assertCount(2, $this->push->sent);
        foreach ($this->push->sent as $push) {
            $this->assertSame(MessagePushService::GENERIC_TITLE, $push->title);
            $this->assertSame(MessagePushService::GENERIC_BODY, $push->body);
            $this->assertTrue($push->contentHidden);
            $this->assertSame('1', $push->data()['contentHidden']);
            $everything = serialize($push);
            $this->assertStringNotContainsString('secret', $everything);
            $this->assertStringNotContainsString('Alice', $everything);
            $this->assertStringNotContainsString('Neighbours', $everything);
        }
    }

    public function test_notification_preferences_are_respected(): void
    {
        [$alice, $bob, $carol, $groupId] = $this->group();
        $dave = User::factory()->create();
        ConversationParticipant::query()->create(['conversation_id' => $groupId, 'user_id' => $dave->id]);
        foreach ([$bob, $carol, $dave] as $index => $member) {
            $this->device($member, "device-member-000{$index}");
        }

        $this->actingAs($bob)->putJson('/api/me/settings', ['notifications' => ['messages' => false]])->assertOk();
        $this->actingAs($carol)->putJson('/api/me/settings', ['notifications' => ['previews' => false]])->assertOk();
        $this->actingAs($dave)->putJson('/api/me/settings', ['notifications' => ['sound' => false]])->assertOk();

        $this->send($alice, $groupId, 'Hello group');

        // messages off: no push at all.
        $this->assertSame([$carol->id, $dave->id], $this->push->accountIds());

        // previews off: generic text, with sound.
        $toCarol = $this->push->sentTo($carol->id)[0];
        $this->assertSame(MessagePushService::GENERIC_TITLE, $toCarol->title);
        $this->assertSame(MessagePushService::GENERIC_BODY, $toCarol->body);
        $this->assertTrue($toCarol->contentHidden);
        $this->assertFalse($toCarol->silent);

        // sound off: full text, silent.
        $toDave = $this->push->sentTo($dave->id)[0];
        $this->assertSame('Alice Owner: Hello group', $toDave->body);
        $this->assertTrue($toDave->silent);
    }

    public function test_a_broadcast_list_pushes_each_recipient_as_a_direct_message(): void
    {
        $alice = User::factory()->create(['name' => 'Alice Owner']);
        $bob = User::factory()->create();
        $carol = User::factory()->create();
        $this->device($alice, 'device-alice-0001');
        $this->device($bob, 'device-bob-00001');
        $this->device($carol, 'device-carol-0001');
        UserBlock::query()->create(['blocker_user_id' => $carol->id, 'blocked_user_id' => $alice->id]);

        $broadcastId = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'broadcast',
            'name' => 'Customers',
            'participantUserIds' => [$bob->id, $carol->id],
        ])->json('conversation.id');

        $this->send($alice, $broadcastId, 'Snow day');

        // Bob only: Carol blocked the sender, and the list itself notifies nobody.
        $this->assertCount(1, $this->push->sent);
        $push = $this->push->sent[0];
        $this->assertSame($bob->id, $push->accountId);
        $this->assertSame('Alice Owner', $push->title);
        $this->assertSame('Snow day', $push->body);
        $this->assertNotSame($broadcastId, $push->conversationId);
        $this->assertSame('dm', Conversation::query()->findOrFail($push->conversationId)->type);
    }

    public function test_voice_file_photo_and_post_messages_get_a_readable_preview(): void
    {
        [$alice, $bob, , $groupId] = $this->group();
        $this->device($bob, 'device-bob-00001');

        $create = fn (array $attributes) => Message::query()->create($attributes + [
            'conversation_id' => $groupId,
            'sender_user_id' => $alice->id,
            'body' => '',
        ]);

        $create(['type' => 'voice', 'metadata' => ['durationSec' => 4]]);
        $create(['type' => 'file', 'metadata' => ['fileName' => 'Quote 2026.pdf']]);
        $create(['type' => 'image']);
        $create(['type' => 'poll', 'body' => 'Picnic day?']);
        $create(['type' => 'offer']);
        $create(['type' => 'rsvp', 'body' => 'BBQ on Sunday']);
        $create(['type' => 'ride', 'body' => 'Woodmere → JFK', 'metadata' => ['ride' => [
            'origin' => 'Woodmere', 'destination' => 'JFK', 'date' => '2099-05-01', 'time' => '18:30', 'seats' => 3,
        ]]]);
        $create(['type' => 'text', 'body' => str_repeat('long ', 100)]);

        $bodies = array_map(fn ($push) => $push->body, $this->push->sent);
        // Group posts say their type and title, like the chat list; a ride
        // never adds its date, time or seats (2-07).
        $this->assertSame([
            'Alice Owner: Voice message',
            'Alice Owner: Quote 2026.pdf',
            'Alice Owner: Photo',
            'Alice Owner: Poll: Picnic day?',
            'Alice Owner: Offer',
            'Alice Owner: RSVP: BBQ on Sunday',
            'Alice Owner: Ride: Woodmere → JFK',
        ], array_slice($bodies, 0, 7));
        $this->assertLessThanOrEqual(180, mb_strlen($bodies[7]));
    }

    public function test_each_account_on_a_device_is_pushed_and_the_badge_counts_the_whole_device(): void
    {
        [$alice, $bob, $dmId] = $this->directChat();
        $bobWork = User::factory()->create();
        $this->device($bob, 'device-shared-001', 'ios', 'fcm-token-shared-0001');
        $this->device($bobWork, 'device-shared-001', 'ios', 'fcm-token-shared-0001');
        $workDmId = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $bobWork->id,
        ])->json('conversation.id');

        $this->send($alice, $dmId, 'Personal');
        $this->send($alice, $workDmId, 'Work');

        $this->assertSame([$bob->id, $bobWork->id], $this->push->accountIds());
        $personal = $this->push->sentTo($bob->id)[0];
        $work = $this->push->sentTo($bobWork->id)[0];
        // Same device token, different target account and collapse key.
        $this->assertSame($personal->token, $work->token);
        $this->assertNotSame($personal->collapseKey, $work->collapseKey);
        $this->assertSame(1, $personal->badge);
        $this->assertSame(2, $work->badge);
    }

    public function test_the_badge_never_counts_an_account_that_only_claims_the_same_device_id(): void
    {
        [$alice, $bob, $dmId] = $this->directChat();
        $stranger = User::factory()->create();
        $this->device($bob, 'device-shared-001', 'ios', 'fcm-token-of-bob-0001');
        // Device ids are chosen by the client: someone else can send the same one.
        $this->device($stranger, 'device-shared-001', 'ios', 'fcm-token-stranger-01');
        $strangerDmId = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $stranger->id,
        ])->json('conversation.id');

        $this->send($alice, $strangerDmId, 'To the stranger');
        $this->send($alice, $strangerDmId, 'Again');
        $this->send($alice, $dmId, 'To Bob');

        $this->assertSame(1, $this->push->sentTo($bob->id)[0]->badge);
    }

    public function test_a_device_whose_sign_in_expired_or_was_revoked_is_not_pushed(): void
    {
        [$alice, $bob, $dmId] = $this->directChat();
        $tokens = app(DeviceTokenService::class);
        $registry = app(PushTokenRegistry::class);
        $expired = $tokens->issue($bob)->accessToken;
        $live = $tokens->issue($bob)->accessToken;
        $registry->register($bob, 'device-expired-01', 'ios', 'fcm-token-expired-001', null, (int) $expired->id);
        $registry->register($bob, 'device-live-0001', 'ios', 'fcm-token-live-00001', null, (int) $live->id);
        // Cookie-session rows have no Sanctum token and stay pushable.
        $registry->register($bob, 'device-web-00001', 'web', 'fcm-token-web-000001', null);
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->send($alice, $dmId, 'Hello');

        $pushed = array_map(fn ($push) => $push->token, $this->push->sent);
        sort($pushed);
        $this->assertSame(['fcm-token-live-00001', 'fcm-token-web-000001'], $pushed);
    }

    public function test_a_large_audience_is_split_into_one_job_per_part(): void
    {
        [$alice, , , $groupId] = $this->group();
        $extra = User::factory()->count(MessagePushService::FAN_OUT_SIZE)->create();
        ConversationParticipant::query()->insert($extra->map(fn (User $user) => [
            'conversation_id' => $groupId, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now(),
        ])->all());
        $this->device($extra->last(), 'device-last-0001');
        config(['gocha.push.enabled' => false]);
        $messageId = (int) $this->send($alice, $groupId, 'Big news')->json('message.id');
        config(['gocha.push.enabled' => true]);
        Queue::fake();

        app(MessagePushService::class)->deliver([$messageId]);

        // 103 members: two parts, ids only, and nothing sent by the splitting job itself.
        $parts = Queue::pushed(SendMessagePushes::class);
        $this->assertCount(2, $parts);
        $this->assertSame([MessagePushService::FAN_OUT_SIZE, 3], $parts->map(fn ($job) => count($job->userIds))->all());
        $this->assertSame([], $this->push->sent);

        foreach ($parts as $job) {
            $job->handle(app(MessagePushService::class));
        }
        $this->assertSame([$extra->last()->id], $this->push->accountIds());
    }

    public function test_the_kill_switch_off_queues_and_sends_nothing(): void
    {
        config(['gocha.push.enabled' => false]);
        [$alice, $bob, $dmId] = $this->directChat();
        $this->device($bob, 'device-bob-00001');
        Queue::fake();

        $messageId = (int) $this->send($alice, $dmId, 'Hello')->json('message.id');

        Queue::assertNotPushed(SendMessagePushes::class);

        // A job queued before the switch was turned off sends nothing either.
        (new SendMessagePushes([$messageId]))->handle(app(MessagePushService::class));
        $this->assertSame([], $this->push->sent);
    }

    public function test_queued_jobs_carry_ids_and_never_message_text(): void
    {
        config(['gocha.push.collapse_seconds' => 5]);
        [$alice, $bob, $dmId] = $this->directChat();
        $this->device($bob, 'device-bob-00001');
        Queue::fake();

        $first = (int) $this->send($alice, $dmId, 'A very private sentence')->json('message.id');

        $jobs = Queue::pushed(SendMessagePushes::class);
        $this->assertCount(1, $jobs);
        $this->assertSame([$first], $jobs[0]->messageIds);

        // What the queue (and failed_jobs) would store for each job.
        $service = app(MessagePushService::class);
        $jobs[0]->handle($service);
        $second = Message::query()->create([
            'conversation_id' => $dmId, 'sender_user_id' => $alice->id, 'type' => 'text', 'body' => 'A very private sentence',
        ]);
        (new SendMessagePushes([(int) $second->id]))->handle($service);
        $trailing = Queue::pushed(SendTrailingConversationPush::class);
        $this->assertCount(1, $trailing);

        foreach ([$jobs[0], $trailing[0]] as $job) {
            $stored = serialize($job).json_encode(get_object_vars($job));
            $this->assertStringNotContainsString('private', $stored);
            $this->assertStringNotContainsString('Alice', $stored);
        }
    }

    public function test_a_chat_is_pushed_at_most_once_per_window_then_once_more_with_the_newest_message(): void
    {
        config(['gocha.push.collapse_seconds' => 5]);
        [$alice, $bob, $dmId] = $this->directChat();
        $this->device($bob, 'device-bob-00001');
        Bus::fake([SendTrailingConversationPush::class]);

        $this->send($alice, $dmId, 'One');
        $this->send($alice, $dmId, 'Two');
        $this->send($alice, $dmId, 'Three');

        // Only the first went out; one trailing job is waiting for the window to close.
        $this->assertSame(['One'], array_map(fn ($push) => $push->body, $this->push->sent));
        Bus::assertDispatchedTimes(SendTrailingConversationPush::class, 1);
        $job = Bus::dispatched(SendTrailingConversationPush::class)[0];
        $this->assertSame(5, $job->delay);
        $this->assertSame([$bob->id, $dmId], [$job->userId, $job->conversationId]);

        $job->handle(app(MessagePushService::class));

        $this->assertSame(['One', 'Three'], array_map(fn ($push) => $push->body, $this->push->sent));
        $this->assertSame($this->push->sent[0]->collapseKey, $this->push->sent[1]->collapseKey);
        $this->assertSame(3, $this->push->sent[1]->badge);
    }

    public function test_the_trailing_push_is_dropped_when_the_chat_was_read_meanwhile(): void
    {
        config(['gocha.push.collapse_seconds' => 5]);
        [$alice, $bob, $dmId] = $this->directChat();
        $this->device($bob, 'device-bob-00001');
        Bus::fake([SendTrailingConversationPush::class]);

        $this->send($alice, $dmId, 'One');
        $this->send($alice, $dmId, 'Two');
        $this->actingAs($bob)->postJson("/api/conversations/{$dmId}/read")->assertOk();

        Bus::dispatched(SendTrailingConversationPush::class)[0]->handle(app(MessagePushService::class));

        $this->assertCount(1, $this->push->sent);
    }

    public function test_the_trailing_push_ignores_messages_from_someone_the_recipient_blocked(): void
    {
        config(['gocha.push.collapse_seconds' => 5]);
        [$alice, $bob, $carol, $groupId] = $this->group();
        $this->device($bob, 'device-bob-00001');
        UserBlock::query()->create(['blocker_user_id' => $bob->id, 'blocked_user_id' => $carol->id]);
        Bus::fake([SendTrailingConversationPush::class]);

        $this->send($alice, $groupId, 'One');
        $this->send($alice, $groupId, 'Two');
        $this->send($carol, $groupId, 'From the blocked member');

        $job = Bus::dispatched(SendTrailingConversationPush::class)[0];
        $job->handle(app(MessagePushService::class));

        // The held message is announced; the blocked member's newer one is not in its way.
        $this->assertSame(
            ['Alice Owner: One', 'Alice Owner: Two'],
            array_map(fn ($push) => $push->body, $this->push->sentTo($bob->id)),
        );
    }

    public function test_several_messages_of_one_chat_in_one_job_become_one_push(): void
    {
        [$alice, $bob, $dmId] = $this->directChat();
        $this->device($bob, 'device-bob-00001');
        config(['gocha.push.enabled' => false]);
        $ids = [];
        foreach (['One', 'Two', 'Three'] as $text) {
            $ids[] = (int) $this->send($alice, $dmId, $text)->json('message.id');
        }
        config(['gocha.push.enabled' => true]);

        app(MessagePushService::class)->deliver($ids);

        $this->assertSame(['Three'], array_map(fn ($push) => $push->body, $this->push->sent));
    }

    public function test_tokens_fcm_reports_dead_are_pruned_for_every_account(): void
    {
        [$alice, $bob, $dmId] = $this->directChat();
        $bobWork = User::factory()->create();
        $this->device($bob, 'device-old-00001', 'android', 'fcm-token-dead-00001');
        $this->device($bobWork, 'device-old-00001', 'android', 'fcm-token-dead-00001');
        $this->device($bob, 'device-new-00002', 'ios', 'fcm-token-live-00002');
        $this->push->deadTokens = ['fcm-token-dead-00001'];

        $this->send($alice, $dmId, 'Hello');

        $this->assertSame(['device-new-00002'], DevicePushToken::query()->pluck('device_id')->all());
    }

    public function test_nothing_is_pushed_from_inside_a_request_when_the_queue_is_sync(): void
    {
        [$alice, $bob, $dmId] = $this->directChat();
        $this->device($bob, 'device-bob-00001');
        // Production still on the sync queue: a push would call FCM inside the request.
        $this->app['env'] = 'production';

        $this->send($alice, $dmId, 'Hello');

        $this->app['env'] = 'testing';
        $this->assertSame([], $this->push->sent);
    }

    /** @return array{0: User, 1: User, 2: User, 3: int} */
    private function group(): array
    {
        $alice = User::factory()->create(['name' => 'Alice Owner']);
        $bob = User::factory()->create(['name' => 'Bob Member']);
        $carol = User::factory()->create(['name' => 'Carol Member']);

        $conversationId = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Neighbours',
            'participantUserIds' => [$bob->id, $carol->id],
        ])->json('conversation.id');

        return [$alice, $bob, $carol, $conversationId];
    }

    /** @return array{0: User, 1: User, 2: int} */
    private function directChat(): array
    {
        $alice = User::factory()->create(['name' => 'Alice Owner']);
        $bob = User::factory()->create(['name' => 'Bob Member']);

        $conversationId = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $bob->id,
        ])->json('conversation.id');

        return [$alice, $bob, $conversationId];
    }

    private function send(User $from, int $conversationId, string $text)
    {
        return $this->actingAs($from)
            ->postJson("/api/conversations/{$conversationId}/messages", ['text' => $text])
            ->assertCreated();
    }

    private function device(User $user, string $deviceId, string $platform = 'ios', ?string $token = null): void
    {
        app(PushTokenRegistry::class)->register($user, $deviceId, $platform, $token ?? 'fcm-token-of-'.$deviceId, '1.0.2');
    }

    /** @param  array<string, mixed>  $flags */
    private function flags(User $user, int $conversationId, array $flags): void
    {
        ConversationParticipant::query()
            ->where('conversation_id', $conversationId)
            ->where('user_id', $user->id)
            ->update($flags);
    }
}
