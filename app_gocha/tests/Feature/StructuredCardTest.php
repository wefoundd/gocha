<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The structured card (2-02, docs/design/structured-card.md): slots resolved
 * per viewer, actions only through `act`, and the old `post` fields pinned so
 * shipped app versions keep working.
 */
class StructuredCardTest extends TestCase
{
    use RefreshDatabase;

    private const CARD_KEYS = [
        'version', 'type', 'media', 'title', 'body', 'rows', 'choices', 'choiceMode',
        'primaryAction', 'secondaryAction', 'statusBadge', 'footnote', 'compact',
        'extraActions', 'subject',
    ];

    public function test_offer_card_is_resolved_per_viewer_and_acts_through_act(): void
    {
        [$alice, $bob, $carol, $chat] = $this->group();

        $create = $this->actingAs($alice)->postJson("/api/conversations/{$chat}/messages", [
            'type' => 'offer',
            'title' => 'Free accent chair',
            'description' => 'Great condition.',
            'location' => 'Woodmere',
            'locationKind' => 'meetup',
        ])->assertCreated();
        $id = $create->json('message.id');

        $card = $create->json('message.card');
        $this->assertSame(self::CARD_KEYS, array_keys($card));
        $this->assertSame(1, $card['version']);
        $this->assertSame('offer', $card['type']);
        $this->assertSame('Free accent chair', $card['title']);
        $this->assertSame('Great condition.', $card['body']);
        $this->assertNull($card['media']);
        $this->assertSame(
            [['icon' => 'location', 'labelKey' => 'card.offer.meetup', 'label' => 'Meetup', 'text' => 'Woodmere']],
            $card['rows'],
        );
        // The poster marks it taken; they are not offered their own item.
        $this->assertSame('taken', $card['primaryAction']['id']);
        $this->assertSame('card.action.markTaken', $card['primaryAction']['labelKey']);
        $this->assertSame('Mark as taken', $card['primaryAction']['label']);
        $this->assertTrue($card['primaryAction']['enabled']);
        $this->assertSame('primary', $card['primaryAction']['style']);
        $this->assertNull($card['secondaryAction']);
        $this->assertNull($card['statusBadge']);
        $this->assertFalse($card['compact']);

        $bobCard = $this->cardFor($bob, $chat, $id);
        $this->assertSame('claim', $bobCard['primaryAction']['id']);
        $this->assertNull($bobCard['secondaryAction']);

        $carolCard = $this->cardFor($carol, $chat, $id);

        // Bob claims with exactly what his card offered.
        $claimed = $this->act($bob, $chat, $id, $bobCard['primaryAction'])->assertOk()->json('message.card');
        $this->assertTrue($claimed['compact']);
        $this->assertSame(['key' => 'taken', 'labelKey' => 'card.status.taken', 'label' => 'Taken', 'tone' => 'neutral'], $claimed['statusBadge']);
        $this->assertNull($claimed['primaryAction']);
        $this->assertSame('unclaim', $claimed['secondaryAction']['id']);
        $this->assertSame('card.offer.youClaimed', $claimed['footnote']['labelKey']);

        // Carol's card is stale: the server decides, not her card.
        $this->act($carol, $chat, $id, $carolCard['primaryAction'])->assertStatus(409)->assertJsonPath('code', 'ALREADY_TAKEN');
        $carolNow = $this->cardFor($carol, $chat, $id);
        $this->assertTrue($carolNow['compact']);
        $this->assertNull($carolNow['primaryAction']);
        $this->assertNull($carolNow['secondaryAction']);
        $this->assertSame(['name' => 'Bob Claim'], $carolNow['footnote']['params']);
        $this->assertSame('Claimed by Bob Claim', $carolNow['footnote']['label']);

        $aliceNow = $this->cardFor($alice, $chat, $id);
        $this->assertNull($aliceNow['primaryAction']);
        $this->assertSame('release', $aliceNow['secondaryAction']['id']);
        $this->assertSame('card.offer.claimedBy', $aliceNow['footnote']['labelKey']);

        // The poster releases; everyone is back to the open card.
        $released = $this->act($alice, $chat, $id, $aliceNow['secondaryAction'])->assertOk()->json('message.card');
        $this->assertFalse($released['compact']);
        $this->assertSame('taken', $released['primaryAction']['id']);
        $this->assertSame('claim', $this->cardFor($carol, $chat, $id)['primaryAction']['id']);
    }

    public function test_offer_marked_taken_by_poster_has_no_claimer_footnote(): void
    {
        [$alice, $bob, , $chat] = $this->group();
        $id = $this->send($alice, $chat, ['type' => 'offer', 'title' => 'Couch']);

        $card = $this->act($alice, $chat, $id, ['id' => 'taken', 'choice' => null])->assertOk()->json('message.card');
        $this->assertTrue($card['compact']);
        $this->assertNull($card['footnote']);
        $this->assertSame('release', $card['secondaryAction']['id']);

        $bobCard = $this->cardFor($bob, $chat, $id);
        $this->assertNull($bobCard['primaryAction']);
        $this->assertNull($bobCard['secondaryAction']);

        // A member cannot do what only the poster's card offers.
        $this->act($bob, $chat, $id, ['id' => 'release', 'choice' => null])->assertStatus(403);
    }

    public function test_poll_card_choices_votes_and_close(): void
    {
        [$alice, $bob, , $chat] = $this->group();
        $id = $this->send($alice, $chat, [
            'type' => 'poll',
            'question' => 'Picnic day?',
            'kind' => 'multi',
            'options' => ['Saturday', 'Sunday'],
            'anonymous' => true,
        ]);

        $card = $this->cardFor($bob, $chat, $id);
        $this->assertSame(self::CARD_KEYS, array_keys($card));
        $this->assertSame('poll', $card['type']);
        $this->assertSame('Picnic day?', $card['title']);
        $this->assertSame('multi', $card['choiceMode']);
        $this->assertSame([], $card['rows']);
        $this->assertNull($card['primaryAction']);
        $this->assertNull($card['secondaryAction']);
        $this->assertSame(
            ['id' => 'o1', 'action' => 'vote', 'labelKey' => null, 'label' => 'Saturday', 'count' => 0, 'selected' => false, 'enabled' => true],
            $card['choices'][0],
        );
        $this->assertSame('card.poll.votesAnonymous', $card['footnote']['labelKey']);

        $choice = $card['choices'][1];
        $voted = $this->act($bob, $chat, $id, ['id' => $choice['action'], 'choice' => $choice['id']])->assertOk()->json('message.card');
        $this->assertTrue($voted['choices'][1]['selected']);
        $this->assertSame(1, $voted['choices'][1]['count']);
        $this->assertSame('1 vote · Anonymous', $voted['footnote']['label']);
        $this->assertSame('card.poll.oneVoteAnonymous', $voted['footnote']['labelKey']);
        $this->assertSame(['count' => 1], $voted['footnote']['params']);

        // Bob's vote is his own: Alice sees the count, not his selection.
        $aliceCard = $this->cardFor($alice, $chat, $id);
        $this->assertFalse($aliceCard['choices'][1]['selected']);
        $this->assertSame(1, $aliceCard['choices'][1]['count']);
        $this->assertSame('close', $aliceCard['secondaryAction']['id']);
        $this->assertSame('card.action.closePoll', $aliceCard['secondaryAction']['labelKey']);

        $closed = $this->act($alice, $chat, $id, $aliceCard['secondaryAction'])->assertOk()->json('message.card');
        $this->assertSame('closed', $closed['statusBadge']['key']);
        $this->assertFalse($closed['compact']);
        $this->assertNull($closed['secondaryAction']);
        $this->assertFalse($closed['choices'][0]['enabled']);

        $this->act($bob, $chat, $id, ['id' => 'vote', 'choice' => 'o1'])->assertStatus(422)->assertJsonPath('code', 'CLOSED');
    }

    public function test_rsvp_card_rows_choices_and_close(): void
    {
        [$alice, $bob, , $chat] = $this->group();
        $id = $this->send($alice, $chat, [
            'type' => 'rsvp',
            'title' => 'Block party',
            'when' => 'Sat 4pm',
            'where' => 'Cedar Park',
        ]);

        $card = $this->cardFor($bob, $chat, $id);
        $this->assertSame(self::CARD_KEYS, array_keys($card));
        $this->assertSame('rsvp', $card['type']);
        $this->assertSame([
            ['icon' => 'time', 'labelKey' => null, 'label' => null, 'text' => 'Sat 4pm'],
            ['icon' => 'location', 'labelKey' => null, 'label' => null, 'text' => 'Cedar Park'],
        ], $card['rows']);
        $this->assertSame(['going', 'maybe', 'cant'], array_column($card['choices'], 'id'));
        $this->assertSame(['card.rsvp.going', 'card.rsvp.maybe', 'card.rsvp.cant'], array_column($card['choices'], 'labelKey'));
        $this->assertSame('single', $card['choiceMode']);
        $this->assertNull($card['secondaryAction']);

        $going = $this->act($bob, $chat, $id, ['id' => 'vote', 'choice' => 'going'])->assertOk()->json('message.card');
        $this->assertSame([true, false, false], array_column($going['choices'], 'selected'));
        $this->assertSame(1, $going['choices'][0]['count']);

        $aliceCard = $this->cardFor($alice, $chat, $id);
        $this->assertSame([false, false, false], array_column($aliceCard['choices'], 'selected'));
        $this->assertSame('card.action.closeRsvp', $aliceCard['secondaryAction']['labelKey']);

        $closed = $this->act($alice, $chat, $id, $aliceCard['secondaryAction'])->assertOk()->json('message.card');
        $this->assertSame('closed', $closed['statusBadge']['key']);
        $this->assertSame([false, false, false], array_column($closed['choices'], 'enabled'));
    }

    public function test_old_offer_fields_are_unchanged(): void
    {
        [$alice, $bob, , $chat] = $this->group();
        $id = $this->send($alice, $chat, ['type' => 'offer', 'title' => 'Lamp', 'location' => 'Hewlett']);
        $this->act($bob, $chat, $id, ['id' => 'claim', 'choice' => null])->assertOk();

        $this->assertSame([
            'title' => 'Lamp',
            'description' => '',
            'location' => 'Hewlett',
            'locationKind' => 'pickup',
            'imageUrl' => null,
            'status' => 'taken',
            'quantity' => 1,
            'claimedCount' => 1,
            'claimedByUserId' => $bob->id,
            'claimedByName' => 'Bob Claim',
            'myClaimed' => true,
            'canClaim' => false,
            'canMarkTaken' => false,
            'canRelease' => false,
            'canUnclaim' => true,
        ], $this->messageFor($bob, $chat, $id)['post']['offer']);
    }

    public function test_old_poll_fields_are_unchanged(): void
    {
        [$alice, $bob, , $chat] = $this->group();
        $id = $this->send($alice, $chat, ['type' => 'poll', 'question' => 'Day?', 'options' => ['Sat', 'Sun']]);
        $this->act($bob, $chat, $id, ['id' => 'vote', 'choice' => 'o2'])->assertOk();

        $this->assertSame([
            'kind' => 'vote',
            'question' => 'Day?',
            'anonymous' => false,
            'closed' => false,
            'options' => [
                ['id' => 'o1', 'text' => 'Sat', 'count' => 0, 'selected' => false, 'voters' => []],
                ['id' => 'o2', 'text' => 'Sun', 'count' => 1, 'selected' => true, 'voters' => [['userId' => $bob->id, 'name' => 'Bob Claim']]],
            ],
            'totalVotes' => 1,
            'myChoices' => ['o2'],
            'canClose' => false,
        ], $this->messageFor($bob, $chat, $id)['post']['poll']);
    }

    public function test_old_rsvp_fields_are_unchanged(): void
    {
        [$alice, $bob, , $chat] = $this->group();
        $id = $this->send($alice, $chat, ['type' => 'rsvp', 'title' => 'Party', 'when' => 'Fri', 'where' => 'Park']);
        $this->act($bob, $chat, $id, ['id' => 'vote', 'choice' => 'maybe'])->assertOk();

        $this->assertSame([
            'title' => 'Party',
            'when' => 'Fri',
            'where' => 'Park',
            'closed' => false,
            'counts' => ['going' => 0, 'maybe' => 1, 'cant' => 0],
            'voters' => ['going' => [], 'maybe' => [['userId' => $bob->id, 'name' => 'Bob Claim']], 'cant' => []],
            'myChoice' => 'maybe',
            'canClose' => false,
        ], $this->messageFor($bob, $chat, $id)['post']['rsvp']);
    }

    public function test_message_keeps_its_old_top_level_fields_and_card_is_only_on_posts(): void
    {
        [$alice, , , $chat] = $this->group();
        $postId = $this->send($alice, $chat, ['type' => 'poll', 'question' => 'Q', 'options' => ['A', 'B']]);
        $textId = $this->send($alice, $chat, ['type' => 'text', 'text' => 'hello']);

        $post = $this->messageFor($alice, $chat, $postId);
        $this->assertSame([
            'id', 'sequence', 'type', 'text', 'originalText', 'isTranslated', 'sourceLanguage', 'sentAt',
            'senderUserId', 'senderName', 'senderAvatarLabel', 'isOutgoing', 'status', 'post', 'card',
        ], array_keys($post));
        $this->assertSame('Q', $post['text']);

        $text = $this->messageFor($alice, $chat, $textId);
        $this->assertArrayNotHasKey('card', $text);
        $this->assertSame([], $text['post']);
    }

    public function test_posts_saved_in_older_shapes_still_get_a_card(): void
    {
        [$alice, $bob, , $chat] = $this->group();

        // Metadata as early builds wrote it: no locationKind, imagePath, quantity or anonymous.
        $offer = Message::query()->create([
            'conversation_id' => $chat,
            'sender_user_id' => $alice->id,
            'type' => 'offer',
            'body' => 'Old bike',
            'metadata' => ['offer' => ['title' => 'Old bike', 'status' => 'available']],
        ]);
        $poll = Message::query()->create([
            'conversation_id' => $chat,
            'sender_user_id' => $alice->id,
            'type' => 'poll',
            'body' => 'Old poll',
            'metadata' => ['poll' => ['question' => 'Old poll', 'options' => [['id' => 'o1', 'text' => 'Yes'], ['id' => 'o2', 'text' => 'No']]]],
        ]);
        $rsvp = Message::query()->create([
            'conversation_id' => $chat,
            'sender_user_id' => $alice->id,
            'type' => 'rsvp',
            'body' => 'Old event',
            'metadata' => [],
        ]);

        $offerCard = $this->cardFor($bob, $chat, (string) $offer->id);
        $this->assertSame('Old bike', $offerCard['title']);
        $this->assertSame('card.offer.pickup', $offerCard['rows'][0]['labelKey']);
        $this->assertSame('claim', $offerCard['primaryAction']['id']);

        $pollCard = $this->cardFor($bob, $chat, (string) $poll->id);
        $this->assertSame(['o1', 'o2'], array_column($pollCard['choices'], 'id'));
        $this->assertSame('single', $pollCard['choiceMode']);

        $rsvpCard = $this->cardFor($bob, $chat, (string) $rsvp->id);
        $this->assertSame('Old event', $rsvpCard['title']);
        $this->assertSame([], $rsvpCard['rows']);
        $this->assertCount(3, $rsvpCard['choices']);

        $this->act($bob, $chat, (string) $offer->id, ['id' => 'claim', 'choice' => null])
            ->assertOk()
            ->assertJsonPath('message.card.compact', true)
            ->assertJsonPath('message.post.offer.status', 'taken');
    }

    /**
     * @param  array<string, mixed>  $action  a card action (id, choice) as the app sends it
     */
    private function act(User $user, int $chat, string $id, array $action): TestResponse
    {
        return $this->actingAs($user)->postJson("/api/conversations/{$chat}/messages/{$id}/act", array_filter([
            'action' => $action['id'],
            'choice' => $action['choice'] ?? null,
        ], fn ($value) => $value !== null));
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
    private function messageFor(User $user, int $chat, string $id): array
    {
        $messages = $this->actingAs($user)->getJson("/api/conversations/{$chat}/messages")->assertOk()->json('messages');
        foreach ($messages as $message) {
            if ((string) $message['id'] === $id) {
                return $message;
            }
        }
        $this->fail("Message {$id} not in the list.");
    }

    /**
     * @return array<string, mixed>
     */
    private function cardFor(User $user, int $chat, string $id): array
    {
        return $this->messageFor($user, $chat, $id)['card'];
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
