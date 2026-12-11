<?php

namespace Tests\Feature;

use App\Jobs\Business\ReadBusinessWebsite;
use App\Models\BusinessListing;
use App\Models\BusinessWebsiteRead;
use App\Models\User;
use App\Services\WebsiteReader\HostResolver;
use App\Services\WebsiteReader\SafeFetcher;
use App\Support\BusinessListingStatus;
use App\Support\WebsiteReadStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeWebsite;
use Tests\TestCase;

/**
 * Website reader endpoints (3-04): owner only, rate limited, queued, and
 * nothing internal is ever requested. The fake internet replaces DNS and HTTP.
 */
class BusinessWebsiteReadTest extends TestCase
{
    use RefreshDatabase;

    private FakeWebsite $web;

    protected function setUp(): void
    {
        parent::setUp();
        config(['gocha.website_reader.page_delay_ms' => 0]);

        $this->web = new FakeWebsite;
        $this->app->instance(HostResolver::class, $this->web);
        $this->app->bind(SafeFetcher::class, fn () => new SafeFetcher($this->web, $this->web));
    }

    private function listing(User $owner, ?string $website = null): BusinessListing
    {
        return BusinessListing::query()->create([
            'owner_user_id' => $owner->id,
            'submitted_by_user_id' => $owner->id,
            'slug' => 'biz-'.Str::random(8),
            'name' => 'Luigi',
            'status' => BusinessListingStatus::DRAFT,
            'website' => $website,
        ]);
    }

    private function path(BusinessListing $listing, ?int $readId = null): string
    {
        return '/api/businesses/mine/'.$listing->id.'/website-read'.($readId === null ? '' : '/'.$readId);
    }

    public function test_the_owner_starts_a_read_and_polls_the_result(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $this->web->host('luigi.example.org', '93.184.216.34')
            ->page('https://luigi.example.org/', '<title>Luigi</title><p>Best pizza</p><img src="/a.jpg"><a href="/menu">Menu</a>')
            ->page('https://luigi.example.org/menu', '<p>Margherita 9</p>');

        // The test queue is sync: the job has run by the time the request returns.
        $start = $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'luigi.example.org'])
            ->assertStatus(202)
            ->assertJsonPath('websiteRead.url', 'https://luigi.example.org/')
            ->assertJsonMissingPath('websiteRead.result');

        $this->actingAs($owner)->getJson($this->path($listing, $start->json('websiteRead.id')))
            ->assertOk()
            ->assertJsonPath('websiteRead.status', WebsiteReadStatus::DONE)
            ->assertJsonPath('websiteRead.reason', null)
            ->assertJsonPath('websiteRead.pagesFetched', 2)
            ->assertJsonPath('websiteRead.robotsPolicy', 'unavailable_allow_all')
            ->assertJsonPath('websiteRead.result.pages.0.text', "Best pizza\nMenu")
            ->assertJsonPath('websiteRead.result.pages.1.kind', 'menu')
            ->assertJsonPath('websiteRead.result.images.0.url', 'https://luigi.example.org/a.jpg');

        $this->actingAs($owner)->getJson($this->path($listing))
            ->assertOk()
            ->assertJsonPath('websiteRead.id', $start->json('websiteRead.id'));

        $read = BusinessWebsiteRead::query()->firstOrFail();
        $this->assertNotNull($read->started_at);
        $this->assertNotNull($read->finished_at);
        $this->assertSame($owner->id, $read->requested_by_user_id);
    }

    public function test_the_listing_website_is_used_when_no_url_is_sent(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $listing = $this->listing($owner, 'https://luigi.example.org/home');

        $this->actingAs($owner)->postJson($this->path($listing))
            ->assertStatus(202)
            ->assertJsonPath('websiteRead.status', WebsiteReadStatus::QUEUED)
            ->assertJsonPath('websiteRead.url', 'https://luigi.example.org/home');

        Queue::assertPushed(ReadBusinessWebsite::class, 1);

        $this->actingAs($owner)->postJson($this->path($this->listing($owner)))
            ->assertStatus(422)
            ->assertJsonValidationErrors('url');
    }

    public function test_only_the_owner_can_start_or_read(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $listing = $this->listing($owner);

        $this->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])->assertStatus(401);
        $this->getJson($this->path($listing))->assertStatus(401);

        foreach ([$stranger, $admin] as $other) {
            $this->actingAs($other)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])
                ->assertStatus(403);
        }
        Queue::assertNothingPushed();
        $this->assertSame(0, BusinessWebsiteRead::query()->count());

        $readId = $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])
            ->assertStatus(202)->json('websiteRead.id');

        $this->actingAs($stranger)->getJson($this->path($listing, $readId))->assertStatus(403);
        $this->actingAs($stranger)->getJson($this->path($listing))->assertStatus(403);

        // A read cannot be fetched through another listing, even one the caller owns.
        $strangerListing = $this->listing($stranger);
        $this->actingAs($stranger)->getJson($this->path($strangerListing, $readId))->assertStatus(404);
    }

    public function test_a_stranger_cannot_use_up_the_owners_allowance(): void
    {
        Queue::fake();
        config(['gocha.website_reader.per_business_per_hour' => 1]);
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $listing = $this->listing($owner);

        foreach (range(1, 3) as $i) {
            $this->actingAs($stranger)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])
                ->assertStatus(403);
        }

        $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])
            ->assertStatus(202);
    }

    public static function unsafeUrls(): array
    {
        return [
            ['http://127.0.0.1/'], ['http://169.254.169.254/latest/meta-data/'], ['http://localhost/'],
            ['http://2130706433/'], ['http://0x7f.0.0.1/'], ['http://[::1]/'], ['http://[::ffff:127.0.0.1]/'],
            ['ftp://luigi.example.org/'], ['file:///etc/passwd'], ['https://user:pw@luigi.example.org/'],
            ['https://luigi.example.org:8443/'], ['http://10.0.0.1/'], ['intranet'],
        ];
    }

    #[DataProvider('unsafeUrls')]
    public function test_an_unsafe_url_is_refused_before_anything_is_queued(string $url): void
    {
        Queue::fake();
        $owner = User::factory()->create();

        $this->actingAs($owner)->postJson($this->path($this->listing($owner)), ['url' => $url])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors('url');

        Queue::assertNothingPushed();
        $this->assertSame(0, BusinessWebsiteRead::query()->count());
    }

    public function test_a_site_that_resolves_to_an_internal_address_fails_with_a_reason(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $this->web->host('sneaky.example.org', '10.0.0.5')->page('https://sneaky.example.org/', 'secret');

        $readId = $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://sneaky.example.org'])
            ->assertStatus(202)->json('websiteRead.id');

        $this->actingAs($owner)->getJson($this->path($listing, $readId))
            ->assertOk()
            ->assertJsonPath('websiteRead.status', WebsiteReadStatus::FAILED)
            ->assertJsonPath('websiteRead.reason', 'address_blocked')
            ->assertJsonPath('websiteRead.result', null);

        $this->assertSame([], $this->web->requested);
    }

    public function test_reads_are_limited_per_business(): void
    {
        Queue::fake();
        config(['gocha.website_reader.per_business_per_hour' => 2, 'gocha.website_reader.per_user_per_hour' => 50]);
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $other = $this->listing($owner);

        foreach (range(1, 2) as $i) {
            $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])
                ->assertStatus(202);
            BusinessWebsiteRead::query()->update(['status' => WebsiteReadStatus::DONE]);
        }

        $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'RATE_LIMITED')
            ->assertJsonPath('retryable', true)
            ->assertHeader('Retry-After');

        // Another business of the same owner has its own allowance.
        $this->actingAs($owner)->postJson($this->path($other), ['url' => 'https://luigi.example.org'])
            ->assertStatus(202);

        Queue::assertPushed(ReadBusinessWebsite::class, 3);

        $this->travel(61)->minutes();
        $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])
            ->assertStatus(202);
    }

    public function test_reads_are_limited_per_user_across_businesses(): void
    {
        Queue::fake();
        config(['gocha.website_reader.per_business_per_hour' => 50, 'gocha.website_reader.per_user_per_hour' => 2]);
        $owner = User::factory()->create();
        $someoneElse = User::factory()->create();

        foreach (range(1, 2) as $i) {
            $this->actingAs($owner)->postJson($this->path($this->listing($owner)), ['url' => 'https://luigi.example.org'])
                ->assertStatus(202);
        }

        $response = $this->actingAs($owner)->postJson($this->path($this->listing($owner)), ['url' => 'https://luigi.example.org'])
            ->assertStatus(429);
        $this->assertGreaterThan(0, $response->json('retryAfterSeconds'));

        $this->actingAs($someoneElse)->postJson($this->path($this->listing($someoneElse)), ['url' => 'https://luigi.example.org'])
            ->assertStatus(202);

        Queue::assertPushed(ReadBusinessWebsite::class, 3);
    }

    public function test_reads_are_limited_across_all_users(): void
    {
        Queue::fake();
        config(['gocha.website_reader.global_per_hour' => 1]);
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->actingAs($first)->postJson($this->path($this->listing($first)), ['url' => 'https://luigi.example.org'])
            ->assertStatus(202);
        $this->actingAs($second)->postJson($this->path($this->listing($second)), ['url' => 'https://luigi.example.org'])
            ->assertStatus(429);
    }

    public function test_a_second_start_returns_the_read_in_progress(): void
    {
        Queue::fake();
        config(['gocha.website_reader.per_business_per_hour' => 1]);
        $owner = User::factory()->create();
        $listing = $this->listing($owner);

        $first = $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])
            ->assertStatus(202)->json('websiteRead.id');

        $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])
            ->assertStatus(200)
            ->assertJsonPath('websiteRead.id', $first);

        Queue::assertPushed(ReadBusinessWebsite::class, 1);
    }

    public function test_a_read_that_never_ran_is_reported_as_failed(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $readId = $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])
            ->assertStatus(202)->json('websiteRead.id');

        $this->travel(11)->minutes();

        $this->actingAs($owner)->getJson($this->path($listing, $readId))
            ->assertOk()
            ->assertJsonPath('websiteRead.status', WebsiteReadStatus::FAILED)
            ->assertJsonPath('websiteRead.reason', 'timeout');
    }

    public function test_the_kill_switch_and_a_sync_queue_in_production_turn_it_off(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $listing = $this->listing($owner);

        config(['gocha.website_reader.enabled' => false]);
        $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'UNAVAILABLE');

        // A sync queue would fetch the site inside the web request: refused outside local and testing.
        config(['gocha.website_reader.enabled' => true, 'queue.default' => 'sync']);
        $this->app['env'] = 'production';
        try {
            $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])
                ->assertStatus(503);
        } finally {
            $this->app['env'] = 'testing';
        }

        Queue::assertNothingPushed();
    }

    public function test_page_content_never_reaches_the_log_or_the_queue(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $this->web->host('luigi.example.org', '93.184.216.34')
            ->page('https://luigi.example.org/?q=URL_MARKER', '<title>TITLE_MARKER</title><p>BODY_MARKER</p>');

        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = $event->message.' '.json_encode($event->context);
        });

        $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://luigi.example.org/?q=URL_MARKER'])
            ->assertStatus(202);

        $this->assertSame(WebsiteReadStatus::DONE, BusinessWebsiteRead::query()->firstOrFail()->status);
        $this->assertNotEmpty($logged);
        foreach ($logged as $line) {
            $this->assertStringNotContainsString('MARKER', $line);
        }

        // The job carries the read id only.
        $this->assertStringNotContainsString('luigi', serialize(new ReadBusinessWebsite(7)));
    }

    public function test_old_reads_of_a_business_are_pruned(): void
    {
        Queue::fake();
        config(['gocha.website_reader.per_business_per_hour' => 50, 'gocha.website_reader.per_user_per_hour' => 50, 'gocha.website_reader.keep_reads' => 2]);
        $owner = User::factory()->create();
        $listing = $this->listing($owner);

        foreach (range(1, 4) as $i) {
            $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])->assertStatus(202);
            BusinessWebsiteRead::query()->update(['status' => WebsiteReadStatus::DONE]);
        }

        $this->assertSame(2, BusinessWebsiteRead::query()->count());
    }
}
