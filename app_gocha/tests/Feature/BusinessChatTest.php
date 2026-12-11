<?php

namespace Tests\Feature;

use App\Models\BusinessListing;
use App\Models\Conversation;
use App\Models\User;
use App\Support\BusinessListingStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 3-02: chat with a business, owner only, with the server rules. */
class BusinessChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_starts_a_business_thread_and_reopens_the_same_one(): void
    {
        [$owner, $listing] = $this->business();
        $customer = User::factory()->create(['name' => 'Cara Customer']);

        $first = $this->actingAs($customer)->postJson("/api/businesses/{$listing->id}/conversation")
            ->assertCreated()
            ->assertJsonPath('conversation.type', 'dm')
            ->assertJsonPath('conversation.name', 'Bean There')
            ->assertJsonPath('conversation.isBusiness', true)
            ->assertJsonPath('conversation.businessRole', 'customer')
            ->assertJsonPath('conversation.business.id', $listing->id)
            ->assertJsonPath('conversation.business.acceptingMessages', true)
            ->assertJsonPath('conversation.otherUserId', $owner->id);
        $id = $first->json('conversation.id');

        $this->actingAs($customer)->postJson("/api/businesses/{$listing->id}/conversation")
            ->assertOk()
            ->assertJsonPath('conversation.id', $id);

        $conversation = Conversation::query()->findOrFail($id);
        $this->assertTrue($conversation->is_business);
        $this->assertSame($customer->id, (int) $conversation->created_by_user_id);
        $this->assertEqualsCanonicalizing(
            [$customer->id, $owner->id],
            $conversation->participantRows()->pluck('user_id')->map(fn ($v) => (int) $v)->all(),
        );
        $this->assertSame(1, Conversation::query()->count());
    }

    public function test_owner_sees_the_thread_labelled_with_the_customer_name(): void
    {
        [$owner, $listing] = $this->business();
        $customer = User::factory()->create(['name' => 'Cara Customer']);
        $id = $this->start($customer, $listing);

        $this->actingAs($customer)->postJson("/api/conversations/{$id}/messages", ['text' => 'Open today?'])
            ->assertCreated();

        $row = collect($this->actingAs($owner)->getJson('/api/conversations')->assertOk()->json('conversations'))
            ->firstWhere('id', $id);
        $this->assertSame('Cara Customer', $row['name']);
        $this->assertSame('owner', $row['businessRole']);
        $this->assertFalse($row['isBusiness']);
        $this->assertSame('Bean There', $row['business']['name']);
        $this->assertSame(1, $row['unreadCount']);

        $this->actingAs($owner)->postJson("/api/conversations/{$id}/messages", ['text' => 'Until 6'])
            ->assertCreated();
    }

    public function test_business_thread_is_separate_from_a_personal_chat(): void
    {
        [$owner, $listing] = $this->business();
        $customer = User::factory()->create();

        $personal = $this->actingAs($customer)->postJson('/api/conversations', ['participantUserId' => $owner->id])
            ->assertCreated()
            ->assertJsonPath('conversation.businessRole', null)
            ->json('conversation.id');
        $business = $this->start($customer, $listing);
        $this->assertNotSame($personal, $business);

        // Opening the personal chat again never lands in the business thread.
        $this->actingAs($customer)->postJson('/api/conversations', ['participantUserId' => $owner->id])
            ->assertOk()
            ->assertJsonPath('conversation.id', $personal);
    }

    public function test_a_business_thread_does_not_make_the_customer_a_status_contact(): void
    {
        [$owner, $listing] = $this->business();
        $customer = User::factory()->create();
        $this->start($customer, $listing);

        $this->actingAs($owner)->postJson('/api/statuses', ['text' => 'Personal update'])->assertCreated();

        $this->actingAs($customer)->getJson("/api/statuses/users/{$owner->id}")->assertForbidden();
    }

    public function test_cannot_message_a_business_that_is_not_approved(): void
    {
        foreach ([
            BusinessListingStatus::DRAFT,
            BusinessListingStatus::PENDING_REVIEW,
            BusinessListingStatus::REJECTED,
            BusinessListingStatus::UNPUBLISHED,
        ] as $status) {
            [, $listing] = $this->business(status: $status);
            $this->actingAs(User::factory()->create())
                ->postJson("/api/businesses/{$listing->id}/conversation")
                ->assertNotFound()
                ->assertJsonPath('code', 'NOT_FOUND');
        }

        $this->actingAs(User::factory()->create())
            ->postJson('/api/businesses/999999/conversation')
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
        $this->getJson('/api/businesses/no-such-business')->assertNotFound();
        $this->assertSame(0, Conversation::query()->count());
    }

    public function test_cannot_message_a_business_with_chat_disabled(): void
    {
        [, $listing] = $this->business(chatEnabled: false);

        $this->actingAs(User::factory()->create())
            ->postJson("/api/businesses/{$listing->id}/conversation")
            ->assertForbidden()
            ->assertJsonPath('code', 'BUSINESS_CHAT_DISABLED');
    }

    public function test_owner_cannot_message_their_own_business(): void
    {
        [$owner, $listing] = $this->business();

        $this->actingAs($owner)->postJson("/api/businesses/{$listing->id}/conversation")
            ->assertStatus(422)
            ->assertJsonPath('code', 'OWN_BUSINESS');
    }

    public function test_blocks_apply_in_both_directions(): void
    {
        [$owner, $listing] = $this->business();
        $customer = User::factory()->create();

        $this->actingAs($owner)->postJson('/api/blocks', ['userId' => $customer->id])->assertSuccessful();
        $this->actingAs($customer)->postJson("/api/businesses/{$listing->id}/conversation")
            ->assertForbidden()
            ->assertJsonPath('code', 'USER_BLOCKED');

        [$owner2, $listing2] = $this->business();
        $this->actingAs($customer)->postJson('/api/blocks', ['userId' => $owner2->id])->assertSuccessful();
        $this->actingAs($customer)->postJson("/api/businesses/{$listing2->id}/conversation")
            ->assertForbidden()
            ->assertJsonPath('code', 'USER_BLOCKED');
    }

    public function test_a_block_after_the_thread_exists_stops_messages(): void
    {
        [$owner, $listing] = $this->business();
        $customer = User::factory()->create();
        $id = $this->start($customer, $listing);

        $this->actingAs($owner)->postJson('/api/blocks', ['userId' => $customer->id])->assertSuccessful();

        $this->actingAs($customer)->postJson("/api/conversations/{$id}/messages", ['text' => 'Hello?'])
            ->assertForbidden()
            ->assertJsonPath('code', 'USER_BLOCKED');
    }

    public function test_customer_cannot_write_once_the_business_closes_but_owner_can_answer(): void
    {
        [$owner, $listing] = $this->business();
        $customer = User::factory()->create();
        $id = $this->start($customer, $listing);

        $listing->forceFill(['chat_enabled' => false])->save();
        $this->actingAs($customer)->postJson("/api/conversations/{$id}/messages", ['text' => 'Hi'])
            ->assertForbidden()
            ->assertJsonPath('code', 'BUSINESS_CHAT_UNAVAILABLE');
        $this->actingAs($owner)->postJson("/api/conversations/{$id}/messages", ['text' => 'We are closed'])
            ->assertCreated();

        $listing->forceFill(['chat_enabled' => true, 'status' => BusinessListingStatus::UNPUBLISHED])->save();
        $this->actingAs($customer)->postJson("/api/conversations/{$id}/messages", ['text' => 'Hi'])
            ->assertForbidden()
            ->assertJsonPath('code', 'BUSINESS_CHAT_UNAVAILABLE');
        $this->actingAs($customer)->getJson("/api/conversations/{$id}")
            ->assertOk()
            ->assertJsonPath('conversation.business.acceptingMessages', false);
    }

    public function test_owner_toggles_chat_on_their_listing_only(): void
    {
        [$owner, $listing] = $this->business();

        $this->actingAs(User::factory()->create())
            ->postJson("/api/businesses/mine/{$listing->id}/chat", ['enabled' => false])
            ->assertForbidden();
        $this->actingAs($owner)
            ->postJson("/api/businesses/mine/{$listing->id}/chat", ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('listing.chatEnabled', false);
        $this->getJson("/api/businesses/{$listing->slug}")->assertJsonPath('listing.chatEnabled', false);
    }

    public function test_new_business_threads_are_rate_limited_but_reopening_is_free(): void
    {
        config(['gocha.business_chat.new_per_hour' => 2]);
        $customer = User::factory()->create();
        [, $first] = $this->business();
        [, $second] = $this->business();
        [, $third] = $this->business();

        $this->start($customer, $first);
        $this->start($customer, $second);

        $this->actingAs($customer)->postJson("/api/businesses/{$third->id}/conversation")
            ->assertStatus(429)
            ->assertJsonPath('code', 'RATE_LIMITED')
            ->assertJsonPath('retryable', true)
            ->assertJsonPath('retryAfterSeconds', fn ($seconds) => $seconds > 0 && $seconds <= 3600);

        // An existing thread still opens.
        $this->actingAs($customer)->postJson("/api/businesses/{$first->id}/conversation")->assertOk();
        $this->assertSame(2, Conversation::query()->count());

        $this->travel(61)->minutes();
        $this->actingAs($customer)->postJson("/api/businesses/{$third->id}/conversation")->assertCreated();
    }

    public function test_requires_sign_in(): void
    {
        [, $listing] = $this->business();

        $this->postJson("/api/businesses/{$listing->id}/conversation")
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    private function start(User $customer, BusinessListing $listing): int
    {
        return (int) $this->actingAs($customer)
            ->postJson("/api/businesses/{$listing->id}/conversation")
            ->assertCreated()
            ->json('conversation.id');
    }

    /** @return array{0: User, 1: BusinessListing} */
    private function business(
        string $status = BusinessListingStatus::APPROVED,
        bool $chatEnabled = true,
    ): array {
        $owner = User::factory()->create(['name' => 'Olive Owner']);
        $listing = BusinessListing::query()->create([
            'owner_user_id' => $owner->id,
            'submitted_by_user_id' => $owner->id,
            'slug' => 'bean-there-'.str()->random(6),
            'name' => 'Bean There',
            'category' => 'cafe',
            'status' => $status,
            'chat_enabled' => $chatEnabled,
        ]);

        return [$owner, $listing];
    }
}
