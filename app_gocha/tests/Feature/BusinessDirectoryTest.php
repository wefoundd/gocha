<?php

namespace Tests\Feature;

use App\Models\BusinessListing;
use App\Models\User;
use App\Support\BusinessListingStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 3-01: Discover → Businesses reads the public directory with server-side filters. */
class BusinessDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_approved_listings_are_listed(): void
    {
        $this->listing('Live Cafe', 'cafe');
        foreach ([
            BusinessListingStatus::DRAFT,
            BusinessListingStatus::PENDING_REVIEW,
            BusinessListingStatus::REJECTED,
            BusinessListingStatus::UNPUBLISHED,
        ] as $status) {
            $this->listing("Hidden {$status}", 'cafe', status: $status);
        }

        $this->getJson('/api/businesses')
            ->assertOk()
            ->assertJsonCount(1, 'listings')
            ->assertJsonPath('listings.0.name', 'Live Cafe')
            ->assertJsonPath('categories', [['id' => 'cafe', 'label' => 'Cafe & Coffee Shop', 'count' => 1]]);
    }

    public function test_search_matches_name_description_address_and_category_label(): void
    {
        $this->listing('Bean There', 'cafe');
        $this->listing('Fix It', 'auto_repair', description: 'Brakes and tyres');
        $this->listing('Corner Shop', 'convenience_store', address: '12 Harbour Road');
        $this->listing('Nothing Here', 'legal');

        $this->assertSame(['Bean There'], $this->names(['q' => 'bean']));
        $this->assertSame(['Fix It'], $this->names(['q' => 'TYRES']));
        $this->assertSame(['Corner Shop'], $this->names(['q' => 'harbour']));
        // "coffee" is only in the category label of `cafe`.
        $this->assertSame(['Bean There'], $this->names(['q' => 'coffee']));
        $this->assertSame([], $this->names(['q' => 'zzz']));
    }

    public function test_search_treats_like_wildcards_as_text(): void
    {
        $this->listing('100% Juice', 'food');
        $this->listing('Plain Juice', 'food');
        $this->listing('Snake_Case Bar', 'bar_nightlife');
        $this->listing('SnakeXCase Bar', 'bar_nightlife');

        $this->assertSame(['100% Juice'], $this->names(['q' => '0%']));
        $this->assertSame(['Snake_Case Bar'], $this->names(['q' => 'e_c']));
    }

    public function test_category_filter_and_unknown_category(): void
    {
        $this->listing('Bean There', 'cafe');
        $this->listing('Fix It', 'auto_repair');

        $this->assertSame(['Fix It'], $this->names(['category' => 'auto_repair']));
        $this->assertSame([], $this->names(['category' => 'cafe', 'q' => 'fix']));

        $this->getJson('/api/businesses?category=not_a_category')
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR');
    }

    public function test_pages_are_ordered_by_name_and_do_not_overlap(): void
    {
        foreach (['Delta', 'Alpha', 'Echo', 'Charlie', 'Bravo'] as $name) {
            $this->listing($name, 'shop');
        }

        $first = $this->getJson('/api/businesses?limit=2')->assertOk();
        $first->assertJsonPath('paging.hasMore', true)->assertJsonPath('paging.nextPage', 2);
        $this->assertSame(['Alpha', 'Bravo'], array_column($first->json('listings'), 'name'));

        $this->assertSame(['Charlie', 'Delta'], $this->names(['limit' => 2, 'page' => 2]));

        $this->getJson('/api/businesses?limit=2&page=3')
            ->assertOk()
            ->assertJsonPath('paging.hasMore', false)
            ->assertJsonPath('paging.nextPage', null)
            ->assertJsonPath('listings.0.name', 'Echo');

        $this->getJson('/api/businesses?limit=500')->assertStatus(422);
    }

    /** @param array<string, mixed> $query */
    private function names(array $query): array
    {
        return array_column(
            $this->getJson('/api/businesses?'.http_build_query($query))->assertOk()->json('listings'),
            'name',
        );
    }

    private function listing(
        string $name,
        string $category,
        string $status = BusinessListingStatus::APPROVED,
        ?string $description = null,
        ?string $address = null,
    ): BusinessListing {
        $ownerId = User::factory()->create()->id;

        return BusinessListing::query()->create([
            'owner_user_id' => $ownerId,
            'submitted_by_user_id' => $ownerId,
            'slug' => str()->slug($name).'-'.str()->random(4),
            'name' => $name,
            'category' => $category,
            'description' => $description,
            'address' => $address,
            'status' => $status,
            'chat_enabled' => true,
        ]);
    }
}
