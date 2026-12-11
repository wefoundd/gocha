<?php

namespace Tests\Feature;

use App\Models\ConversationParticipant;
use App\Models\MessageResponse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Community ride post (2-06): create rules, join / leave / close through
 * `act`, seats never oversold, stale taps refused, and the per-viewer card.
 */
class RidePostTest extends TestCase
{
    use RefreshDatabase;

    private const RIDE = [
        'type' => 'ride',
        'origin' => 'Woodmere',
        'destination' => 'JFK',
        'date' => '2099-05-01',
        'time' => '18:30',
        'seats' => 2,
    ];

    public function test_ride_is_created_with_its_fields(): void
    {
        [$alice, , , $chat] = $this->group();

        $this->actingAs($alice)->postJson("/api/conversations/{$chat}/messages", self::RIDE)
            ->assertCreated()
            ->assertJsonPath('message.type', 'ride')
            ->assertJsonPath('message.text', 'Woodmere → JFK')
            ->assertJsonPath('message.post.ride.seats', 2)
            ->assertJsonPath('message.post.ride.seatsLeft', 2)
            ->assertJsonPath('message.post.ride.canJoin', false)
            ->assertJsonPath('message.post.ride.canClose', true);

        $this->actingAs($alice)->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('conversations.0.preview', 'You: Ride: Woodmere → JFK');
    }

    public function test_ride_create_validation(): void
    {
        [$alice, , , $chat] = $this->group();
        $send = fn (array $override) => $this->actingAs($alice)
            ->postJson("/api/conversations/{$chat}/messages", array_merge(self::RIDE, $override));

        $send(['origin' => '  '])->assertStatus(422)->assertJsonValidationErrors('origin');
        $send(['destination' => null])->assertStatus(422)->assertJsonValidationErrors('destination');
        $send(['date' => null])->assertStatus(422)->assertJsonValidationErrors('date');
        $send(['date' => '01/05/2099'])->assertStatus(422)->assertJsonValidationErrors('date');
        $send(['date' => '2000-01-01'])->assertStatus(422)->assertJsonValidationErrors('date');
        $send(['time' => null])->assertStatus(422)->assertJsonValidationErrors('time');
        $send(['time' => '25:00'])->assertStatus(422)->assertJsonValidationErrors('time');
        $send(['seats' => 0])->assertStatus(422)->assertJsonValidationErrors('seats');
        $send(['seats' => 9])->assertStatus(422)->assertJsonValidationErrors('seats');
        $send(['seats' => 'two'])->assertStatus(422)->assertJsonValidationErrors('seats');
        $send(['seats' => null])->assertStatus(422)->assertJsonValidationErrors('seats');

        $send(['seats' => 8])->assertCreated();
    }

    public function test_ride_is_refused_in_a_direct_chat(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $chat = $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $bob->id,
        ])->json('conversation.id');

        $this->actingAs($alice)->postJson("/api/conversations/{$chat}/messages", self::RIDE)
            ->assertStatus(422)
            ->assertJsonPath('code', 'GROUP_ONLY');
    }

    public function test_join_and_leave(): void
    {
        [$alice, $bob, $carol, $chat] = $this->group();
        $id = $this->send($alice, $chat);

        $this->act($bob, $chat, $id, 'join')->assertOk()
            ->assertJsonPath('message.post.ride.myJoined', true)
            ->assertJsonPath('message.post.ride.seatsLeft', 1)
            ->assertJsonPath('message.post.ride.canJoin', false)
            ->assertJsonPath('message.post.ride.canLeave', true)
            ->assertJsonPath('message.post.ride.riders', [['userId' => $bob->id, 'name' => 'Bob Claim']]);

        // A second "I'm in" (double tap, second device) takes no second seat.
        $this->act($bob, $chat, $id, 'join')->assertOk()->assertJsonPath('message.post.ride.seatsTaken', 1);

        $carolView = $this->messageFor($carol, $chat, $id)['post']['ride'];
        $this->assertFalse($carolView['myJoined']);
        $this->assertTrue($carolView['canJoin']);

        $this->act($bob, $chat, $id, 'leave')->assertOk()
            ->assertJsonPath('message.post.ride.myJoined', false)
            ->assertJsonPath('message.post.ride.seatsLeft', 2)
            ->assertJsonPath('message.post.ride.riders', []);
    }

    public function test_the_last_seat_cannot_be_oversold(): void
    {
        [$alice, $bob, $carol, $chat] = $this->group();
        $dave = $this->addMember($chat, 'Dave Late');
        $id = $this->send($alice, $chat);

        // Dave's card still offers "I'm in" while Bob and Carol take both seats.
        $this->assertTrue($this->messageFor($dave, $chat, $id)['post']['ride']['canJoin']);
        $this->act($bob, $chat, $id, 'join')->assertOk();
        $this->act($carol, $chat, $id, 'join')->assertOk()
            ->assertJsonPath('message.post.ride.full', true);

        $this->act($dave, $chat, $id, 'join')->assertStatus(409)->assertJsonPath('code', 'RIDE_FULL');
        $this->assertSame(2, MessageResponse::query()->where('message_id', $id)->count());

        // A seat frees up: the next join gets it.
        $this->act($carol, $chat, $id, 'leave')->assertOk();
        $this->act($dave, $chat, $id, 'join')->assertOk()->assertJsonPath('message.post.ride.seatsLeft', 0);
    }

    public function test_stale_taps_are_refused(): void
    {
        [$alice, $bob, $carol, $chat] = $this->group();
        $id = $this->send($alice, $chat);

        // "Leave" from a card that is out of date: not on the ride.
        $this->act($bob, $chat, $id, 'leave')->assertStatus(409)->assertJsonPath('code', 'NOT_JOINED');

        $this->act($bob, $chat, $id, 'join')->assertOk();
        $this->act($alice, $chat, $id, 'close')->assertOk()->assertJsonPath('message.post.ride.closed', true);

        // Closed: no new rider, nobody leaves, a second close is refused.
        $this->act($carol, $chat, $id, 'join')->assertStatus(409)->assertJsonPath('code', 'CLOSED');
        $this->act($bob, $chat, $id, 'leave')->assertStatus(409)->assertJsonPath('code', 'CLOSED');
        $this->act($alice, $chat, $id, 'close')->assertStatus(409)->assertJsonPath('code', 'CLOSED');
        // A repeated "I'm in" from a rider changes nothing.
        $this->act($bob, $chat, $id, 'join')->assertOk()->assertJsonPath('message.post.ride.seatsTaken', 1);
    }

    public function test_only_the_poster_closes_and_the_poster_cannot_join(): void
    {
        [$alice, $bob, , $chat] = $this->group();
        $id = $this->send($alice, $chat);

        $this->act($bob, $chat, $id, 'close')->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->act($alice, $chat, $id, 'join')->assertStatus(422)->assertJsonPath('code', 'OWN_RIDE');
        $this->act($alice, $chat, $id, 'close')->assertOk();
    }

    public function test_ride_actions_do_not_apply_to_other_posts(): void
    {
        [$alice, $bob, , $chat] = $this->group();
        $poll = (string) $this->actingAs($alice)->postJson("/api/conversations/{$chat}/messages", [
            'type' => 'poll', 'question' => 'Day?', 'options' => ['Sat', 'Sun'],
        ])->json('message.id');
        $ride = $this->send($alice, $chat);

        $this->act($bob, $chat, $poll, 'join')->assertStatus(422)->assertJsonPath('code', 'WRONG_TYPE');
        $this->act($bob, $chat, $ride, 'claim')->assertStatus(422)->assertJsonPath('code', 'WRONG_TYPE');
    }

    public function test_card_is_resolved_per_viewer(): void
    {
        [$alice, $bob, $carol, $chat] = $this->group();
        $id = $this->send($alice, $chat);

        $poster = $this->cardFor($alice, $chat, $id);
        $this->assertSame('ride', $poster['type']);
        $this->assertSame('Woodmere → JFK', $poster['title']);
        $this->assertSame([
            ['icon' => 'calendar', 'labelKey' => null, 'label' => null, 'text' => '2099-05-01'],
            ['icon' => 'time', 'labelKey' => null, 'label' => null, 'text' => '18:30'],
        ], $poster['rows']);
        $this->assertNull($poster['primaryAction']);
        $this->assertSame('close', $poster['secondaryAction']['id']);
        $this->assertSame('card.action.closeRide', $poster['secondaryAction']['labelKey']);
        $this->assertNull($poster['statusBadge']);
        $this->assertSame(
            ['labelKey' => 'card.ride.seatsLeft', 'label' => '2 of 2 seats left', 'params' => ['count' => 2, 'total' => 2]],
            $poster['footnote'],
        );

        $bobCard = $this->cardFor($bob, $chat, $id);
        $this->assertSame('join', $bobCard['primaryAction']['id']);
        $this->assertSame('card.action.joinRide', $bobCard['primaryAction']['labelKey']);
        $this->assertNull($bobCard['secondaryAction']);

        // Bob joins with exactly what his card offered.
        $joined = $this->actingAs($bob)->postJson("/api/conversations/{$chat}/messages/{$id}/act", [
            'action' => $bobCard['primaryAction']['id'],
        ])->assertOk()->json('message.card');
        $this->assertNull($joined['primaryAction']);
        $this->assertSame('leave', $joined['secondaryAction']['id']);
        $this->assertSame('joined', $joined['statusBadge']['key']);
        $this->assertSame('success', $joined['statusBadge']['tone']);
        $this->assertSame('card.ride.oneSeatLeft', $joined['footnote']['labelKey']);
        $this->assertSame(['icon' => 'people', 'labelKey' => null, 'label' => null, 'text' => 'Bob Claim'], $joined['rows'][2]);

        // Carol takes the last seat; the ride is full for everyone else.
        $this->act($carol, $chat, $id, 'join')->assertOk();
        $aliceNow = $this->cardFor($alice, $chat, $id);
        $this->assertSame('full', $aliceNow['statusBadge']['key']);
        $this->assertSame('card.ride.noSeatsLeft', $aliceNow['footnote']['labelKey']);
        $this->assertSame('Bob Claim, Carol Late', $aliceNow['rows'][2]['text']);
        $this->assertSame('close', $aliceNow['secondaryAction']['id']);

        $outsiderToRide = $this->addMember($chat, 'Dave Late');
        $daveCard = $this->cardFor($outsiderToRide, $chat, $id);
        $this->assertNull($daveCard['primaryAction']);
        $this->assertNull($daveCard['secondaryAction']);
        $this->assertSame('full', $daveCard['statusBadge']['key']);

        // Closed: a badge, no actions for anyone.
        $this->act($alice, $chat, $id, 'close')->assertOk();
        foreach ([$alice, $bob, $outsiderToRide] as $viewer) {
            $card = $this->cardFor($viewer, $chat, $id);
            $this->assertSame('closed', $card['statusBadge']['key']);
            $this->assertNull($card['primaryAction']);
            $this->assertNull($card['secondaryAction']);
        }
    }

    private function act(User $user, int $chat, string $id, string $action): TestResponse
    {
        return $this->actingAs($user)->postJson("/api/conversations/{$chat}/messages/{$id}/act", ['action' => $action]);
    }

    private function send(User $user, int $chat): string
    {
        return (string) $this->actingAs($user)->postJson("/api/conversations/{$chat}/messages", self::RIDE)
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

    private function addMember(int $chat, string $name): User
    {
        $member = User::factory()->create(['name' => $name]);
        ConversationParticipant::query()->create([
            'conversation_id' => $chat,
            'user_id' => $member->id,
        ]);

        return $member;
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
            'name' => 'Five Towns Rides',
            'participantUserIds' => [$bob->id, $carol->id],
        ])->json('conversation.id');

        return [$alice, $bob, $carol, $chat];
    }
}
