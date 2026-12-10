<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Message sequence and cursor pagination (docs/design/realtime.md, sections 4 and 5).
 */
class MessageSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_conversation_numbers_its_own_messages_in_order(): void
    {
        [$alice, $bob, $first] = $this->directChat();
        [, , $second] = $this->directChat();

        $a = $this->message($first, $alice, 'a');
        $b = $this->message($first, $bob, 'b');
        $other = $this->message($second, $alice, 'other');
        $c = $this->message($first, $alice, 'c');

        $this->assertSame([1, 2, 3], [$a->sequence, $b->sequence, $c->sequence]);
        $this->assertSame(1, $other->sequence);
        $this->assertSame(3, $first->fresh()->message_sequence);

        // Through the API too, and the number is on the message object.
        $this->actingAs($alice)->postJson("/api/conversations/{$first->id}/messages", ['text' => 'd'])
            ->assertCreated()
            ->assertJsonPath('message.sequence', 4);
    }

    public function test_a_rolled_back_message_does_not_use_up_a_sequence(): void
    {
        [$alice, , $conversation] = $this->directChat();
        $this->message($conversation, $alice, 'kept');

        try {
            DB::transaction(function () use ($conversation, $alice) {
                $this->message($conversation, $alice, 'lost');
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame(2, $this->message($conversation, $alice, 'next')->sequence);
        $this->assertSame(2, $conversation->fresh()->message_sequence);
    }

    public function test_the_same_sequence_cannot_be_stored_twice_in_a_conversation(): void
    {
        [$alice, , $conversation] = $this->directChat();
        $this->message($conversation, $alice, 'one');

        $this->expectException(QueryException::class);
        DB::table('messages')->insert([
            'conversation_id' => $conversation->id,
            'sender_user_id' => $alice->id,
            'type' => 'text',
            'body' => 'duplicate',
            'sequence' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_the_migration_backfill_is_ordered_and_safe_to_run_again(): void
    {
        [$alice, $bob, $first] = $this->directChat();
        [, , $second] = $this->directChat();
        $ids = [
            $this->message($first, $alice, 'a')->id,
            $this->message($first, $bob, 'b')->id,
            $this->message($first, $alice, 'c')->id,
        ];
        $other = $this->message($second, $alice, 'x')->id;

        // The state production is in before the migration: no numbers yet.
        DB::table('messages')->update(['sequence' => null]);
        DB::table('conversations')->update(['message_sequence' => 0]);

        $migration = $this->sequenceMigration();
        $migration->up();

        $sequences = fn () => DB::table('messages')->orderBy('id')->pluck('sequence', 'id')->all();
        $expected = [$ids[0] => 1, $ids[1] => 2, $ids[2] => 3, $other => 1];
        $this->assertEquals($expected, $sequences());
        $this->assertSame(3, $first->fresh()->message_sequence);

        // A row written by older code after the migration is appended, nothing is renumbered.
        $late = DB::table('messages')->insertGetId([
            'conversation_id' => $first->id,
            'sender_user_id' => $bob->id,
            'type' => 'text',
            'body' => 'late',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $migration->up();
        $migration->up();

        $this->assertEquals($expected + [$late => 4], $sequences());
        $this->assertSame(5, $this->message($first, $alice, 'after')->sequence);
    }

    public function test_messages_without_cursor_params_keep_the_shipped_response(): void
    {
        [$alice, $bob, $conversation] = $this->directChat();
        for ($i = 1; $i <= 205; $i++) {
            $this->message($conversation, $i % 2 ? $alice : $bob, "m{$i}");
        }

        $response = $this->actingAs($bob)->getJson("/api/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonCount(200, 'messages')
            ->assertJsonMissingPath('paging');

        // Oldest first, and the cap keeps the newest messages.
        $this->assertSame('m6', $response->json('messages.0.text'));
        $this->assertSame('m205', $response->json('messages.199.text'));
        $this->assertSame(205, $response->json('messages.199.sequence'));
        $this->assertSame(['messages'], array_keys($response->json()));

        // Every field the shipped app reads is still there with the same meaning.
        $last = Message::query()->where('body', 'm205')->firstOrFail();
        $this->assertSame([
            'id' => (string) $last->id,
            'sequence' => 205,
            'type' => 'text',
            'text' => 'm205',
            'originalText' => 'm205',
            'isTranslated' => false,
            'sourceLanguage' => null,
            'sentAt' => $last->created_at->toIso8601String(),
            'senderUserId' => $alice->id,
            'senderName' => $alice->name,
            'senderAvatarLabel' => $response->json('messages.199.senderAvatarLabel'),
            'isOutgoing' => false,
            'status' => 'delivered',
            'post' => [],
        ], $response->json('messages.199'));
        $this->assertNotSame('', $response->json('messages.199.senderAvatarLabel'));

        $own = $this->actingAs($alice)->getJson("/api/conversations/{$conversation->id}/messages")->json('messages.199');
        $this->assertTrue($own['isOutgoing']);
        $this->assertSame('delivered', $own['status']);
    }

    public function test_messages_can_be_paged_backwards_and_caught_up_forwards(): void
    {
        [$alice, $bob, $conversation] = $this->directChat();
        for ($i = 1; $i <= 7; $i++) {
            $this->message($conversation, $alice, "m{$i}");
        }
        $url = "/api/conversations/{$conversation->id}/messages";

        // Newest page.
        $this->actingAs($bob)->getJson("{$url}?limit=3")
            ->assertOk()
            ->assertJsonPath('messages.*.sequence', [5, 6, 7])
            ->assertJsonPath('paging.direction', 'before')
            ->assertJsonPath('paging.hasMore', true)
            ->assertJsonPath('paging.oldestSequence', 5)
            ->assertJsonPath('paging.newestSequence', 7);

        // Scroll back.
        $this->actingAs($bob)->getJson("{$url}?limit=3&before=5")
            ->assertOk()
            ->assertJsonPath('messages.*.sequence', [2, 3, 4])
            ->assertJsonPath('paging.hasMore', true);
        $this->actingAs($bob)->getJson("{$url}?limit=3&before=2")
            ->assertOk()
            ->assertJsonPath('messages.*.sequence', [1])
            ->assertJsonPath('paging.hasMore', false);

        // Catch up after being offline at sequence 2.
        $this->actingAs($bob)->getJson("{$url}?limit=3&after=2")
            ->assertOk()
            ->assertJsonPath('messages.*.sequence', [3, 4, 5])
            ->assertJsonPath('paging.direction', 'after')
            ->assertJsonPath('paging.hasMore', true);
        $this->actingAs($bob)->getJson("{$url}?limit=3&after=5")
            ->assertOk()
            ->assertJsonPath('messages.*.sequence', [6, 7])
            ->assertJsonPath('paging.hasMore', false);
        $this->actingAs($bob)->getJson("{$url}?after=7")
            ->assertOk()
            ->assertJsonCount(0, 'messages')
            ->assertJsonPath('paging.hasMore', false)
            ->assertJsonPath('paging.newestSequence', null);

        $this->actingAs($bob)->getJson("{$url}?after=1&before=5")->assertStatus(422);
        $this->actingAs(User::factory()->create())->getJson("{$url}?after=0")->assertForbidden();
    }

    public function test_catch_up_never_returns_deleted_hidden_or_blocked_messages(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $carol = User::factory()->create();
        $conversation = Conversation::query()->create(['type' => 'group', 'name' => 'Trio', 'created_by_user_id' => $alice->id]);
        foreach ([$alice, $bob, $carol] as $member) {
            ConversationParticipant::query()->create(['conversation_id' => $conversation->id, 'user_id' => $member->id]);
        }

        $this->message($conversation, $alice, 'visible');
        $deleted = $this->message($conversation, $alice, 'deleted for everyone');
        $hidden = $this->message($conversation, $alice, 'deleted for bob');
        $this->message($conversation, $carol, 'from someone bob blocked');
        $this->message($conversation, $alice, 'last');

        $deleted->forceFill(['deleted_at' => now()])->save();
        $hidden->hides()->create(['user_id' => $bob->id]);
        UserBlock::query()->create(['blocker_user_id' => $bob->id, 'blocked_user_id' => $carol->id]);

        $this->actingAs($bob)->getJson("/api/conversations/{$conversation->id}/messages?after=0")
            ->assertOk()
            ->assertJsonPath('messages.*.sequence', [1, 5])
            ->assertJsonPath('paging.hasMore', false);
    }

    public function test_conversation_list_keeps_the_shipped_response_and_can_be_paged(): void
    {
        $alice = User::factory()->create();
        $ids = [];
        for ($i = 1; $i <= 5; $i++) {
            $other = User::factory()->create();
            $conversation = Conversation::query()->create(['type' => 'dm']);
            foreach ([$alice, $other] as $member) {
                ConversationParticipant::query()->create(['conversation_id' => $conversation->id, 'user_id' => $member->id]);
            }
            // Conversations 2 and 3 share a second, so the id has to break the tie.
            $conversation->forceFill([
                'last_message_body' => "chat {$i}",
                'last_message_at' => now()->subMinutes(10)->addMinutes(in_array($i, [2, 3], true) ? 2 : $i),
                'last_message_sender_user_id' => $alice->id,
            ])->save();
            $ids[$i] = $conversation->id;
        }
        // Two chats with no message yet. They were touched most recently, and still
        // come after every chat that has messages, newest update first.
        foreach ([6, 7] as $i) {
            $other = User::factory()->create();
            $conversation = Conversation::query()->create(['type' => 'dm']);
            foreach ([$alice, $other] as $member) {
                ConversationParticipant::query()->create(['conversation_id' => $conversation->id, 'user_id' => $member->id]);
            }
            DB::table('conversations')->where('id', $conversation->id)->update(['updated_at' => now()->addMinutes($i)]);
            $ids[$i] = $conversation->id;
        }
        $expected = [$ids[5], $ids[4], $ids[3], $ids[2], $ids[1], $ids[7], $ids[6]];

        // Shipped app: no params, whole list, no paging key.
        $legacy = $this->actingAs($alice)->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonCount(7, 'conversations')
            ->assertJsonMissingPath('paging');
        $this->assertSame(['conversations'], array_keys($legacy->json()));
        $legacyIds = $legacy->json('conversations.*.id');
        // Conversations 2 and 3 tie in the unpaged list, so compare around them.
        $this->assertSame([$ids[5], $ids[4]], array_slice($legacyIds, 0, 2));
        $this->assertSame([$ids[1], $ids[7], $ids[6]], array_slice($legacyIds, 4));

        $seen = [];
        $cursor = null;
        for ($page = 1; $page <= 4; $page++) {
            $response = $this->actingAs($alice)
                ->getJson('/api/conversations?limit=2'.($cursor ? '&cursor='.$cursor : ''))
                ->assertOk()
                ->assertJsonPath('paging.hasMore', $page < 4);
            $seen = array_merge($seen, $response->json('conversations.*.id'));
            $cursor = $response->json('paging.nextCursor');
        }

        $this->assertSame($expected, $seen);
        $this->assertNull($cursor);

        $this->actingAs($alice)->getJson('/api/conversations?cursor=not-a-cursor')
            ->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_CURSOR');
    }

    public function test_a_message_sent_during_the_backfill_lands_after_the_old_history(): void
    {
        [$alice, $bob, $conversation] = $this->directChat();
        $old = [
            $this->message($conversation, $alice, 'old 1')->id,
            $this->message($conversation, $bob, 'old 2')->id,
            $this->message($conversation, $alice, 'old 3')->id,
        ];

        // Production just before the backfill: columns exist, nothing is numbered.
        DB::table('messages')->update(['sequence' => null]);
        DB::table('conversations')->update(['message_sequence' => 0]);

        // New code is already serving requests: a message is sent before the backfill
        // reaches this conversation and takes number 1.
        $sent = $this->message($conversation, $bob, 'sent during the migration');
        $this->assertSame(1, $sent->sequence);

        $this->sequenceMigration()->up();

        $this->assertEquals(
            [$old[0] => 1, $old[1] => 2, $old[2] => 3, $sent->id => 4],
            DB::table('messages')->orderBy('id')->pluck('sequence', 'id')->all(),
        );
        $this->assertSame(4, $conversation->fresh()->message_sequence);
        $this->assertSame(5, $this->message($conversation, $alice, 'next')->sequence);
    }

    public function test_the_counter_is_moved_past_existing_messages_before_they_are_numbered(): void
    {
        [$alice, , $conversation] = $this->directChat();
        $this->message($conversation, $alice, 'old 1');
        $this->message($conversation, $alice, 'old 2');
        DB::table('messages')->update(['sequence' => null]);
        DB::table('conversations')->update(['message_sequence' => 0]);

        // Watch the statements of the migration: the counter update comes first.
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });
        $this->sequenceMigration()->up();

        $counter = collect($statements)->search(fn (string $sql) => str_starts_with($sql, 'UPDATE conversations SET message_sequence'));
        $firstNumbered = collect($statements)->search(fn (string $sql) => preg_match('/^update .messages. set .sequence. = \?/i', $sql) === 1);
        $this->assertNotFalse($counter);
        $this->assertNotFalse($firstNumbered);
        $this->assertLessThan($firstNumbered, $counter);
        $this->assertSame(2, $conversation->fresh()->message_sequence);
    }

    public function test_the_repair_command_numbers_rows_written_by_older_code_in_order(): void
    {
        [$alice, $bob, $conversation] = $this->directChat();
        [, , $untouched] = $this->directChat();
        $first = $this->message($conversation, $alice, 'one')->id;
        $second = $this->message($conversation, $bob, 'two')->id;
        $elsewhere = $this->message($untouched, $alice, 'elsewhere')->id;

        // A rollback: older code keeps writing rows with no sequence.
        $legacy = [];
        foreach (['legacy a', 'legacy b'] as $body) {
            $legacy[] = DB::table('messages')->insertGetId([
                'conversation_id' => $conversation->id,
                'sender_user_id' => $bob->id,
                'type' => 'text',
                'body' => $body,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // The new code comes back and a message is sent before anyone ran the repair.
        $after = $this->message($conversation, $alice, 'after the rollback');
        $this->assertSame(3, $after->sequence);

        // Unnumbered rows are invisible to sync until repaired.
        $this->actingAs($alice)->getJson("/api/conversations/{$conversation->id}/messages?after=0")
            ->assertJsonPath('messages.*.sequence', [1, 2, 3]);

        $this->artisan('gocha:messages-resequence', ['--dry-run' => true])
            ->expectsOutputToContain('2 message(s) without a sequence in 1 conversation(s)')
            ->assertSuccessful();
        $this->assertSame(2, DB::table('messages')->whereNull('sequence')->count());

        $this->artisan('gocha:messages-resequence')->assertSuccessful();

        $expected = [
            $first => 1,
            $second => 2,
            $legacy[0] => 3,
            $legacy[1] => 4,
            $after->id => 5,
            $elsewhere => 1,
        ];
        $sequences = fn () => DB::table('messages')->orderBy('id')->pluck('sequence', 'id')->all();
        $this->assertEquals($expected, $sequences());
        $this->assertSame(5, $conversation->fresh()->message_sequence);

        // Running it again changes nothing, and the next message continues the count.
        $this->artisan('gocha:messages-resequence')->assertSuccessful();
        $this->assertEquals($expected, $sequences());
        $this->assertSame(6, $this->message($conversation, $alice, 'next')->sequence);

        $this->actingAs($alice)->getJson("/api/conversations/{$conversation->id}/messages?after=0")
            ->assertJsonPath('messages.*.text', ['one', 'two', 'legacy a', 'legacy b', 'after the rollback', 'next']);
    }

    public function test_chat_keeps_working_while_the_sequence_columns_do_not_exist_yet(): void
    {
        [$alice, $bob, $conversation] = $this->directChat();
        $this->message($conversation, $alice, 'before');

        // The moment of a deploy: new code, old schema.
        $this->sequenceMigration()->down();
        app()->forgetScopedInstances();

        $this->actingAs($alice)->postJson("/api/conversations/{$conversation->id}/messages", ['text' => 'during'])
            ->assertCreated()
            ->assertJsonPath('message.text', 'during')
            ->assertJsonPath('message.sequence', null);

        $this->actingAs($bob)->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('conversations.0.unreadCount', 1);
        $this->actingAs($bob)->getJson("/api/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('messages.*.text', ['before', 'during']);
        $this->actingAs($bob)->postJson("/api/conversations/{$conversation->id}/read")->assertOk();
        $this->actingAs($bob)->getJson('/api/conversations')->assertJsonPath('conversations.0.unreadCount', 0);
        $this->assertSame(0, DB::table('messages')->whereNull('delivered_at')->where('sender_user_id', $alice->id)->count());

        // Only the new cursor requests have to wait, with a retryable answer.
        $this->actingAs($bob)->getJson("/api/conversations/{$conversation->id}/messages?after=0")
            ->assertStatus(503)
            ->assertJsonPath('retryable', true);

        // The migration then numbers everything, including what was sent meanwhile.
        $this->sequenceMigration()->up();
        app()->forgetScopedInstances();

        $this->actingAs($bob)->getJson("/api/conversations/{$conversation->id}/messages?after=0")
            ->assertOk()
            ->assertJsonPath('messages.*.text', ['before', 'during'])
            ->assertJsonPath('messages.*.sequence', [1, 2]);
    }

    private function sequenceMigration(): object
    {
        return require database_path('migrations/2026_12_10_000001_add_message_sequences.php');
    }

    /**
     * @return array{0: User, 1: User, 2: Conversation}
     */
    private function directChat(): array
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $conversation = Conversation::query()->create(['type' => 'dm']);
        foreach ([$alice, $bob] as $member) {
            ConversationParticipant::query()->create(['conversation_id' => $conversation->id, 'user_id' => $member->id]);
        }

        return [$alice, $bob, $conversation];
    }

    private function message(Conversation $conversation, User $sender, string $body): Message
    {
        return Message::query()->create([
            'conversation_id' => $conversation->id,
            'sender_user_id' => $sender->id,
            'type' => 'text',
            'body' => $body,
        ]);
    }
}
