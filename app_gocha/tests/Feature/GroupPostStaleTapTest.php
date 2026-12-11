<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\MessageResponse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Stale taps on group-post cards (2-05, docs/design/structured-card.md §4):
 * a tap made from an out-of-date card is refused or has no effect, never
 * the opposite of what the card showed.
 */
class GroupPostStaleTapTest extends TestCase
{
    use RefreshDatabase;

    public function test_release_is_refused_unless_the_offer_is_taken(): void
    {
        [$alice, $bob, , $chat] = $this->group();
        $id = $this->send($alice, $chat, ['type' => 'offer', 'title' => 'Couch']);
        $this->act($bob, $chat, $id, ['action' => 'claim'])->assertOk();

        // Two devices showed "Release"; the first wins.
        $this->act($alice, $chat, $id, ['action' => 'release'])->assertOk()
            ->assertJsonPath('message.post.offer.status', 'available');
        $this->act($alice, $chat, $id, ['action' => 'release'])->assertStatus(409)
            ->assertJsonPath('code', 'NOT_TAKEN');

        // Someone claimed in between: the second release must not undo that claim.
        $this->act($bob, $chat, $id, ['action' => 'claim'])->assertOk();
        $this->assertSame(1, MessageResponse::query()->where('message_id', $id)->where('choice', 'claim')->count());
    }

    public function test_mark_taken_is_refused_unless_the_offer_is_available(): void
    {
        [$alice, $bob, , $chat] = $this->group();
        $id = $this->send($alice, $chat, ['type' => 'offer', 'title' => 'Lamp']);

        // Bob claims while Alice's card still shows "Mark as taken".
        $this->act($bob, $chat, $id, ['action' => 'claim'])->assertOk();
        $this->act($alice, $chat, $id, ['action' => 'taken'])->assertStatus(409)
            ->assertJsonPath('code', 'ALREADY_TAKEN');

        // Bob's claim is untouched: the item is still his, not closed by the poster.
        $offer = $this->offerFor($bob, $chat, $id);
        $this->assertSame('taken', $offer['status']);
        $this->assertTrue($offer['myClaimed']);
        $this->assertTrue($offer['canUnclaim']);
    }

    public function test_offer_without_status_but_with_a_claim_counts_as_taken(): void
    {
        [$alice, $bob, $carol, $chat] = $this->group();
        // As an early build saved it: no status, one claim row.
        $offer = Message::query()->create([
            'conversation_id' => $chat,
            'sender_user_id' => $alice->id,
            'type' => 'offer',
            'body' => 'Old bike',
            'metadata' => ['offer' => ['title' => 'Old bike']],
        ]);
        MessageResponse::query()->create(['message_id' => $offer->id, 'user_id' => $bob->id, 'choice' => 'claim']);
        $id = (string) $offer->id;

        $carolView = $this->offerFor($carol, $chat, $id);
        $this->assertSame('taken', $carolView['status']);
        $this->assertFalse($carolView['canClaim']);

        $this->act($carol, $chat, $id, ['action' => 'claim'])->assertStatus(409)->assertJsonPath('code', 'ALREADY_TAKEN');
        $this->act($alice, $chat, $id, ['action' => 'taken'])->assertStatus(409)->assertJsonPath('code', 'ALREADY_TAKEN');
        $this->act($alice, $chat, $id, ['action' => 'release'])->assertOk()
            ->assertJsonPath('message.post.offer.status', 'available');

        // No status and no claim: still an open offer.
        $open = Message::query()->create([
            'conversation_id' => $chat,
            'sender_user_id' => $alice->id,
            'type' => 'offer',
            'body' => 'Old chair',
            'metadata' => ['offer' => ['title' => 'Old chair']],
        ]);
        $this->act($alice, $chat, (string) $open->id, ['action' => 'release'])->assertStatus(409);
        $this->act($bob, $chat, (string) $open->id, ['action' => 'claim'])->assertOk()
            ->assertJsonPath('message.post.offer.status', 'taken');
    }

    public function test_explicit_poll_vote_never_does_the_opposite_of_the_tap(): void
    {
        [$alice, $bob, , $chat] = $this->group();
        $id = $this->send($alice, $chat, ['type' => 'poll', 'question' => 'Day?', 'options' => ['Sat', 'Sun']]);

        // Two devices both show "not voted" and both send "vote Sat".
        $this->act($bob, $chat, $id, ['action' => 'vote', 'choice' => 'o1', 'selected' => true])->assertOk();
        $this->act($bob, $chat, $id, ['action' => 'vote', 'choice' => 'o1', 'selected' => true])->assertOk()
            ->assertJsonPath('message.post.poll.myChoices', ['o1'])
            ->assertJsonPath('message.post.poll.totalVotes', 1);

        // Single choice: voting Sun moves the vote.
        $this->act($bob, $chat, $id, ['action' => 'vote', 'choice' => 'o2', 'selected' => true])->assertOk()
            ->assertJsonPath('message.post.poll.myChoices', ['o2']);

        // A stale "unvote Sat" does not touch the Sun vote and does not add Sat.
        $this->act($bob, $chat, $id, ['action' => 'vote', 'choice' => 'o1', 'selected' => false])->assertOk()
            ->assertJsonPath('message.post.poll.myChoices', ['o2']);

        $this->act($bob, $chat, $id, ['action' => 'vote', 'choice' => 'o2', 'selected' => false])->assertOk()
            ->assertJsonPath('message.post.poll.myChoices', [])
            ->assertJsonPath('message.post.poll.totalVotes', 0);
        $this->act($bob, $chat, $id, ['action' => 'vote', 'choice' => 'o2', 'selected' => false])->assertOk()
            ->assertJsonPath('message.post.poll.totalVotes', 0);
    }

    public function test_explicit_multi_poll_and_rsvp_votes(): void
    {
        [$alice, $bob, , $chat] = $this->group();
        $poll = $this->send($alice, $chat, ['type' => 'poll', 'question' => 'Days?', 'kind' => 'multi', 'options' => ['Sat', 'Sun']]);

        $this->act($bob, $chat, $poll, ['action' => 'vote', 'choice' => 'o1', 'selected' => true])->assertOk();
        $this->act($bob, $chat, $poll, ['action' => 'vote', 'choice' => 'o2', 'selected' => true])->assertOk();
        $this->act($bob, $chat, $poll, ['action' => 'vote', 'choice' => 'o1', 'selected' => true])->assertOk()
            ->assertJsonPath('message.post.poll.myChoices', ['o1', 'o2']);
        $this->act($bob, $chat, $poll, ['action' => 'vote', 'choice' => 'o1', 'selected' => false])->assertOk()
            ->assertJsonPath('message.post.poll.myChoices', ['o2']);

        $rsvp = $this->send($alice, $chat, ['type' => 'rsvp', 'title' => 'Party']);
        $this->act($bob, $chat, $rsvp, ['action' => 'vote', 'choice' => 'going', 'selected' => true])->assertOk();
        $this->act($bob, $chat, $rsvp, ['action' => 'vote', 'choice' => 'going', 'selected' => true])->assertOk()
            ->assertJsonPath('message.post.rsvp.myChoice', 'going');
        $this->act($bob, $chat, $rsvp, ['action' => 'vote', 'choice' => 'maybe', 'selected' => false])->assertOk()
            ->assertJsonPath('message.post.rsvp.myChoice', 'going');
        $this->act($bob, $chat, $rsvp, ['action' => 'vote', 'choice' => 'maybe', 'selected' => true])->assertOk()
            ->assertJsonPath('message.post.rsvp.myChoice', 'maybe')
            ->assertJsonPath('message.post.rsvp.counts.going', 0);
    }

    public function test_vote_without_selected_still_toggles_for_shipped_apps(): void
    {
        [$alice, $bob, , $chat] = $this->group();
        $id = $this->send($alice, $chat, ['type' => 'poll', 'question' => 'Day?', 'options' => ['Sat', 'Sun']]);

        $this->act($bob, $chat, $id, ['action' => 'vote', 'choice' => 'o1'])->assertOk()
            ->assertJsonPath('message.post.poll.myChoices', ['o1']);
        $this->act($bob, $chat, $id, ['action' => 'vote', 'choice' => 'o1'])->assertOk()
            ->assertJsonPath('message.post.poll.myChoices', []);
        $this->act($bob, $chat, $id, ['action' => 'vote', 'choice' => 'o1', 'selected' => null])->assertOk()
            ->assertJsonPath('message.post.poll.myChoices', ['o1']);

        $this->act($bob, $chat, $id, ['action' => 'vote', 'choice' => 'o1', 'selected' => 'maybe'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('selected');
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function act(User $user, int $chat, string $id, array $body): TestResponse
    {
        return $this->actingAs($user)->postJson("/api/conversations/{$chat}/messages/{$id}/act", $body);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function send(User $user, int $chat, array $input): string
    {
        return (string) $this->actingAs($user)->postJson("/api/conversations/{$chat}/messages", $input)
            ->assertCreated()
            ->json('message.id');
    }

    /**
     * @return array<string, mixed>
     */
    private function offerFor(User $user, int $chat, string $id): array
    {
        $messages = $this->actingAs($user)->getJson("/api/conversations/{$chat}/messages")->assertOk()->json('messages');
        foreach ($messages as $message) {
            if ((string) $message['id'] === $id) {
                return $message['post']['offer'];
            }
        }
        $this->fail("Message {$id} not in the list.");
    }

    /**
     * @return array{0: User, 1: User, 2: User, 3: int}
     */
    private function group(): array
    {
        $alice = User::factory()->create(['name' => 'Sarah M.']);
        $bob = User::factory()->create(['name' => 'Bob Claim']);
        $carol = User::factory()->create(['name' => 'Carol Late']);

        $chat = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'type' => 'group',
            'name' => 'Five Towns Giveaways',
            'participantUserIds' => [$bob->id, $carol->id],
        ])->json('conversation.id');

        return [$alice, $bob, $carol, $chat];
    }
}
