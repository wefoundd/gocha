<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GlobalSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_search_returns_contacts_messages_and_discoverable_people(): void
    {
        $alice = User::factory()->create(['name' => 'Alice Searcher']);
        $bob = User::factory()->create([
            'name' => 'Bob Contact',
            'email' => 'bob.contact@example.com',
            'discoverable' => true,
        ]);
        $carol = User::factory()->create([
            'name' => 'Carol Discover',
            'phone' => '+15551234567',
            'discoverable' => true,
        ]);
        User::factory()->create([
            'name' => 'Hidden Dana',
            'email' => 'dana.hidden@example.com',
            'discoverable' => false,
        ]);

        $conversationId = $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $bob->id,
        ])->json('conversation.id');

        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", [
            'text' => 'Need the quarterly report today',
        ]);

        $response = $this->actingAs($alice)->getJson('/api/search?q=quarterly');

        $response
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.text', 'Need the quarterly report today')
            ->assertJsonPath('messages.0.conversationId', $conversationId);

        $contactSearch = $this->actingAs($alice)->getJson('/api/search?q=bob.contact');
        $contactSearch
            ->assertOk()
            ->assertJsonCount(1, 'contacts')
            ->assertJsonPath('contacts.0.userId', $bob->id);

        $this->actingAs($alice)->getJson('/api/search?q=Carol')
            ->assertOk()
            ->assertJsonCount(1, 'people')
            ->assertJsonPath('people.0.displayName', 'Carol Discover');

        $peopleSearch = $this->actingAs($alice)->getJson('/api/search?q='.urlencode('Carol Discover'));
        $peopleSearch
            ->assertOk()
            ->assertJsonCount(1, 'people')
            ->assertJsonPath('people.0.displayName', 'Carol Discover');

        $this->actingAs($alice)->getJson('/api/search?q=555123')
            ->assertOk()
            ->assertJsonCount(0, 'people');
    }

    public function test_global_search_names_group_messages_with_the_group_title(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $conversationId = $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Trail Crew',
            'participantUserIds' => [$bob->id],
        ])->json('conversation.id');

        $this->actingAs($alice)->postJson("/api/conversations/{$conversationId}/messages", [
            'text' => 'Bring the quarterly maps',
        ]);

        $this->actingAs($bob)->getJson('/api/search?q=quarterly')
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.conversationName', 'Trail Crew')
            ->assertJsonPath('messages.0.conversationId', $conversationId);
    }

    public function test_discoverable_user_can_be_found_by_partial_name_username_or_email(): void
    {
        $searcher = User::factory()->create();
        User::factory()->create([
            'name' => 'giggly goo',
            'username' => 'gigglygoo',
            'email' => 'giggly@gocha.ai',
            'discoverable' => true,
        ]);
        User::factory()->create([
            'name' => 'Hidden From Search',
            'username' => 'hiddenfrom',
            'email' => 'hidden@gocha.ai',
            'discoverable' => false,
        ]);

        $this->actingAs($searcher)->getJson('/api/search?q=Giggly')
            ->assertOk()
            ->assertJsonCount(1, 'people')
            ->assertJsonPath('people.0.displayName', 'giggly goo');

        $this->actingAs($searcher)->getJson('/api/search?q=giggly')
            ->assertOk()
            ->assertJsonCount(1, 'people')
            ->assertJsonPath('people.0.username', 'gigglygoo');

        $this->actingAs($searcher)->getJson('/api/search?q=@gigglygoo')
            ->assertOk()
            ->assertJsonCount(1, 'people')
            ->assertJsonPath('people.0.username', 'gigglygoo');

        $this->actingAs($searcher)->getJson('/api/search?q=giggly@gocha.ai')
            ->assertOk()
            ->assertJsonCount(1, 'people')
            ->assertJsonPath('people.0.username', 'gigglygoo');

        $this->actingAs($searcher)->getJson('/api/search?q=hidden@gocha.ai')
            ->assertOk()
            ->assertJsonCount(0, 'people');
    }

    public function test_discoverable_user_can_be_found_by_exact_username_with_at_prefix(): void
    {
        $searcher = User::factory()->create();
        User::factory()->create([
            'name' => 'Hidden From Partial',
            'username' => 'gigglygoo',
            'discoverable' => true,
        ]);

        $this->actingAs($searcher)->getJson('/api/search?q=giggly')
            ->assertOk()
            ->assertJsonCount(1, 'people')
            ->assertJsonPath('people.0.username', 'gigglygoo');

        $this->actingAs($searcher)->getJson('/api/search?q=@gigglygoo')
            ->assertOk()
            ->assertJsonCount(1, 'people')
            ->assertJsonPath('people.0.username', 'gigglygoo');
    }

    public function test_global_search_skips_messages_deleted_for_everyone(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $chat = $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $bob->id,
        ])->assertCreated()->json('conversation.id');

        $deleted = $this->actingAs($alice)->postJson("/api/conversations/{$chat}/messages", [
            'text' => 'quarterly secret to unsend',
        ])->json('message.id');
        $this->actingAs($alice)->postJson("/api/conversations/{$chat}/messages", [
            'text' => 'quarterly plan that stays',
        ])->assertCreated();

        $this->actingAs($alice)
            ->postJson("/api/conversations/{$chat}/messages/{$deleted}/delete", ['scope' => 'everyone'])
            ->assertOk();

        // The body stays on the row, so the other person must not find it either.
        foreach ([$alice, $bob] as $viewer) {
            $this->actingAs($viewer)->getJson('/api/search?q=quarterly')
                ->assertOk()
                ->assertJsonCount(1, 'messages')
                ->assertJsonPath('messages.0.text', 'quarterly plan that stays');
        }
    }

    public function test_global_search_skips_messages_the_searcher_deleted_for_themselves(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $chat = $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $bob->id,
        ])->assertCreated()->json('conversation.id');

        $hidden = $this->actingAs($bob)->postJson("/api/conversations/{$chat}/messages", [
            'text' => 'quarterly note alice hid',
        ])->json('message.id');

        $this->actingAs($alice)
            ->postJson("/api/conversations/{$chat}/messages/{$hidden}/delete", ['scope' => 'me'])
            ->assertOk();

        $this->actingAs($alice)->getJson('/api/search?q=quarterly')
            ->assertOk()
            ->assertJsonCount(0, 'messages');

        // A hide is per person: the sender still finds it.
        $this->actingAs($bob)->getJson('/api/search?q=quarterly')
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.text', 'quarterly note alice hid');
    }

    public function test_repeated_global_search_does_not_invalidate_the_session(): void
    {
        $user = User::factory()->create(['name' => 'Search Stable']);

        foreach (['ab', 'abc', 'abcd', 'abcde'] as $query) {
            $this->actingAs($user)->getJson('/api/search?q='.$query)->assertOk();
        }

        $this->actingAs($user)->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }
}
