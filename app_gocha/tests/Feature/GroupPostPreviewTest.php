<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Chat list preview of group posts (2-07): every member sees the type word
 * and the post's title ("Ride: Woodmere → JFK"), not only the poster, and a
 * deleted last message falls back to the same words.
 */
class GroupPostPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_members_see_the_type_and_title_of_each_post_type(): void
    {
        [$alice, $bob, $chat] = $this->group();

        $posts = [
            [['type' => 'offer', 'title' => 'Free accent chair'], 'Offer: Free accent chair'],
            [['type' => 'poll', 'question' => 'Picnic day?', 'options' => ['Sat', 'Sun']], 'Poll: Picnic day?'],
            [['type' => 'rsvp', 'title' => 'BBQ', 'when' => 'Sunday 5pm'], 'RSVP: BBQ'],
            [[
                'type' => 'ride', 'origin' => 'Woodmere', 'destination' => 'JFK',
                'date' => '2099-05-01', 'time' => '18:30', 'seats' => 3,
            ], 'Ride: Woodmere → JFK'],
        ];

        foreach ($posts as [$input, $preview]) {
            $this->actingAs($alice)->postJson("/api/conversations/{$chat}/messages", $input)->assertCreated();

            $this->actingAs($bob)->getJson('/api/conversations')
                ->assertOk()
                ->assertJsonPath('conversations.0.preview', $preview);
            $this->actingAs($alice)->getJson('/api/conversations')
                ->assertJsonPath('conversations.0.preview', 'You: '.$preview);
        }

        // Only the route: the date, time and seats stay on the card.
        $preview = (string) $this->actingAs($bob)->getJson('/api/conversations')->json('conversations.0.preview');
        $this->assertStringNotContainsString('2099', $preview);
        $this->assertStringNotContainsString('18:30', $preview);
    }

    public function test_deleting_the_last_message_keeps_a_post_preview(): void
    {
        [$alice, $bob, $chat] = $this->group();

        $this->actingAs($alice)->postJson("/api/conversations/{$chat}/messages", [
            'type' => 'ride', 'origin' => 'Woodmere', 'destination' => 'JFK',
            'date' => '2099-05-01', 'time' => '18:30', 'seats' => 3,
        ])->assertCreated();
        $text = $this->actingAs($alice)->postJson("/api/conversations/{$chat}/messages", ['text' => 'see you'])
            ->assertCreated()->json('message.id');

        $this->actingAs($alice)
            ->postJson("/api/conversations/{$chat}/messages/{$text}/delete", ['scope' => 'everyone'])
            ->assertOk();

        $this->actingAs($alice)->getJson('/api/conversations')
            ->assertJsonPath('conversations.0.preview', 'You: Ride: Woodmere → JFK');
    }

    /** @return array{0: User, 1: User, 2: int} */
    private function group(): array
    {
        $alice = User::factory()->create(['name' => 'Sarah M.']);
        $bob = User::factory()->create(['name' => 'Bob Member']);

        $chat = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Five Towns',
            'participantUserIds' => [$bob->id],
        ])->json('conversation.id');

        return [$alice, $bob, $chat];
    }
}
