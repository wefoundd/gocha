<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\BusinessWebsiteReadController;
use App\Jobs\Business\ReadBusinessWebsite;
use App\Models\BusinessListing;
use App\Models\BusinessWebsiteRead;
use App\Models\User;
use App\Services\WebsiteReader\BusinessWebsiteReadService;
use App\Services\WebsiteReader\HostResolver;
use App\Services\WebsiteReader\SafeFetcher;
use App\Support\BusinessListingStatus;
use App\Support\WebsiteReadStatus;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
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
        // Off by default; these tests turn it on explicitly.
        config(['gocha.website_reader.enabled' => true, 'gocha.website_reader.page_delay_ms' => 0]);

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

    // ---- review fixes: queue, lock, atomic limits, guarded save, size cap, kill switch ----

    public function test_reads_run_on_their_own_queue(): void
    {
        Queue::fake();
        $owner = User::factory()->create();

        $this->actingAs($owner)->postJson($this->path($this->listing($owner)), ['url' => 'https://luigi.example.org'])
            ->assertStatus(202);

        Queue::assertPushedOn('website-reader', ReadBusinessWebsite::class);
    }

    public function test_a_start_that_finds_the_lock_taken_answers_in_progress(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        // Another request for the same business is between its checks and its insert.
        $held = Cache::lock(BusinessWebsiteReadController::LOCK_PREFIX.$listing->id, 10);
        $this->assertTrue($held->get());

        $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])
            ->assertStatus(200)
            ->assertExactJson(['websiteRead' => null]);

        Queue::assertNothingPushed();
        $this->assertSame(0, BusinessWebsiteRead::query()->count());
        $this->assertSame(0, RateLimiter::attempts('website-read:limit:global'), 'A refused start uses no allowance.');

        // Once the other request has saved its read, contention returns that read.
        $other = BusinessWebsiteRead::query()->create([
            'business_listing_id' => $listing->id, 'requested_by_user_id' => $owner->id,
            'url' => 'https://luigi.example.org/', 'status' => WebsiteReadStatus::QUEUED,
        ]);
        $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])
            ->assertStatus(200)
            ->assertJsonPath('websiteRead.id', $other->id);

        // The lock is per business and released after use.
        $this->actingAs($owner)->postJson($this->path($this->listing($owner)), ['url' => 'https://luigi.example.org'])
            ->assertStatus(202);
        $held->release();
        $other->update(['status' => WebsiteReadStatus::DONE]);
        $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])
            ->assertStatus(202);
        $this->assertTrue(Cache::lock(BusinessWebsiteReadController::LOCK_PREFIX.$listing->id, 10)->get());
    }

    public function test_the_limits_are_atomic_when_another_server_takes_the_last_slot(): void
    {
        Queue::fake();
        config(['gocha.website_reader.global_per_hour' => 1]);

        // Another web server takes the last global slot at the very moment this
        // request counts it: between any check and the increment.
        $racing = new class(app('cache')->driver()) extends CacheRateLimiter
        {
            public bool $raced = false;

            public function hit($key, $decaySeconds = 60)
            {
                if ($key === 'website-read:limit:global' && ! $this->raced) {
                    $this->raced = true;
                    parent::hit($key, $decaySeconds);
                }

                return parent::hit($key, $decaySeconds);
            }
        };
        RateLimiter::swap($racing);

        $owner = User::factory()->create();
        $this->actingAs($owner)->postJson($this->path($this->listing($owner)), ['url' => 'https://luigi.example.org'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'RATE_LIMITED');

        $this->assertTrue($racing->raced);
        Queue::assertNothingPushed();
        // Only the other server's read counts; this request's increments were taken back.
        $this->assertSame(1, RateLimiter::attempts('website-read:limit:global'));
        $this->assertSame(0, RateLimiter::attempts('website-read:limit:user:'.$owner->id));
    }

    public function test_a_refused_start_uses_up_no_other_allowance(): void
    {
        Queue::fake();
        config(['gocha.website_reader.per_user_per_hour' => 1, 'gocha.website_reader.global_per_hour' => 3]);
        $spammer = User::factory()->create();

        $this->actingAs($spammer)->postJson($this->path($this->listing($spammer)), ['url' => 'https://luigi.example.org'])
            ->assertStatus(202);
        foreach (range(1, 5) as $i) {
            $this->actingAs($spammer)->postJson($this->path($this->listing($spammer)), ['url' => 'https://luigi.example.org'])
                ->assertStatus(429);
        }

        // The spammer's refused attempts did not touch the global allowance: two more fit.
        foreach (range(1, 2) as $i) {
            $user = User::factory()->create();
            $this->actingAs($user)->postJson($this->path($this->listing($user)), ['url' => 'https://luigi.example.org'])
                ->assertStatus(202);
        }
        $last = User::factory()->create();
        $this->actingAs($last)->postJson($this->path($this->listing($last)), ['url' => 'https://luigi.example.org'])
            ->assertStatus(429);
    }

    public function test_a_failed_save_marks_the_read_failed_and_logs_no_content(): void
    {
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $this->web->host('luigi.example.org', '93.184.216.34')
            ->page('https://luigi.example.org/', '<title>TITLE_MARKER</title><p>BODY_MARKER</p>');
        // The final update fails. Its QueryException message quotes the SQL bindings: the page text.
        DB::statement("CREATE TRIGGER website_read_save_fails BEFORE UPDATE ON business_website_reads
            WHEN NEW.status = 'done' BEGIN SELECT RAISE(ABORT, 'disk full'); END");

        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = $event->message.' '.json_encode($event->context);
        });

        $this->actingAs($owner)->postJson($this->path($listing), ['url' => 'https://luigi.example.org'])
            ->assertStatus(202);

        $read = BusinessWebsiteRead::query()->firstOrFail();
        $this->assertSame(WebsiteReadStatus::FAILED, $read->status);
        $this->assertSame('save_failed', $read->reason);
        $this->assertNull($read->result);

        $this->assertContains(
            'gocha.website_reader.save_failed '.json_encode(['read_id' => $read->id, 'exception' => QueryException::class]),
            $logged
        );
        foreach ($logged as $line) {
            $this->assertStringNotContainsString('MARKER', $line);
        }
    }

    public function test_the_stored_result_is_capped_at_one_megabyte(): void
    {
        $this->assertSame(1024 * 1024, config('gocha.website_reader.max_result_bytes'));

        // Ten JSON-LD blocks of about 95 KB on each of two pages: about 1.9 MB in all.
        $block = '<script type="application/ld+json">'.json_encode([
            '@type' => 'Menu', 'items' => array_fill(0, 60, str_repeat('m', 1500)),
        ]).'</script>';
        $page = fn (string $text) => '<html><head>'.str_repeat($block, 10).'</head><body><a href="/menu">Menu</a><p>'.$text.'</p></body></html>';
        $this->web->host('luigi.example.org', '93.184.216.34')
            ->page('https://luigi.example.org/', $page('HOME_TEXT'))
            ->page('https://luigi.example.org/menu', $page('MENU_TEXT'));

        $owner = User::factory()->create();
        $this->actingAs($owner)->postJson($this->path($this->listing($owner)), ['url' => 'https://luigi.example.org'])
            ->assertStatus(202);

        $raw = BusinessWebsiteRead::query()->toBase()->value('result');
        $this->assertLessThanOrEqual(1024 * 1024, strlen($raw));
        $result = json_decode($raw, true);
        $this->assertTrue($result['truncated']);
        $this->assertSame(['home', 'menu'], array_column($result['pages'], 'kind'));
        // JSON-LD goes first, last page first, only as much as needed; the text stays whole.
        $this->assertSame([], $result['pages'][1]['jsonLd']);
        $this->assertCount(10, $result['pages'][0]['jsonLd']);
        $this->assertStringContainsString('MENU_TEXT', $result['pages'][1]['text']);
        $this->assertStringContainsString('HOME_TEXT', $result['pages'][0]['text']);
    }

    public function test_text_is_cut_only_after_all_json_ld_is_gone(): void
    {
        config(['gocha.website_reader.max_result_bytes' => 20_000]);
        $reads = app(BusinessWebsiteReadService::class);
        $page = fn (string $kind) => [
            'kind' => $kind, 'url' => 'https://luigi.example.org/'.$kind, 'title' => 'T', 'description' => '',
            'text' => str_repeat('é', 6000), 'truncated' => false, 'jsonLd' => [['name' => str_repeat('j', 3000)]],
        ];
        $result = ['version' => 1, 'pages' => [$page('home'), $page('menu'), $page('about')], 'images' => [], 'truncated' => false];

        $small = $reads->encodeResult(['pages' => [], 'truncated' => false]);
        $this->assertFalse(json_decode($small, true)['truncated'], 'A result under the cap is not touched.');

        $json = $reads->encodeResult($result);
        $this->assertLessThanOrEqual(20_000, strlen($json));
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($decoded['truncated']);
        $this->assertSame([[], [], []], array_column($decoded['pages'], 'jsonLd'));
        // 3 x 12,000 bytes of text: the last page is cut first, the home page is kept whole.
        $this->assertSame(str_repeat('é', 6000), $decoded['pages'][0]['text']);
        $this->assertFalse($decoded['pages'][0]['truncated']);
        $this->assertTrue($decoded['pages'][2]['truncated']);
        $this->assertLessThan(6000, mb_strlen($decoded['pages'][2]['text']));
        $this->assertTrue(mb_check_encoding($decoded['pages'][2]['text'], 'UTF-8'));
    }

    public function test_the_reader_is_off_by_default(): void
    {
        $saved = [$_ENV['GOCHA_WEBSITE_READER_ENABLED'] ?? null, $_SERVER['GOCHA_WEBSITE_READER_ENABLED'] ?? null, getenv('GOCHA_WEBSITE_READER_ENABLED')];
        unset($_ENV['GOCHA_WEBSITE_READER_ENABLED'], $_SERVER['GOCHA_WEBSITE_READER_ENABLED']);
        putenv('GOCHA_WEBSITE_READER_ENABLED');
        try {
            $config = require config_path('gocha.php');
        } finally {
            if ($saved[0] !== null) {
                $_ENV['GOCHA_WEBSITE_READER_ENABLED'] = $saved[0];
            }
            if ($saved[1] !== null) {
                $_SERVER['GOCHA_WEBSITE_READER_ENABLED'] = $saved[1];
            }
            if ($saved[2] !== false) {
                putenv('GOCHA_WEBSITE_READER_ENABLED='.$saved[2]);
            }
        }
        $this->assertFalse($config['website_reader']['enabled']);
        $this->assertSame(30, $config['website_reader']['global_per_hour']);
        $this->assertMatchesRegularExpression('/^GOCHA_WEBSITE_READER_ENABLED=false$/m', file_get_contents(base_path('.env.example')));

        // With the default, a start is refused and nothing is queued.
        Queue::fake();
        config(['gocha.website_reader.enabled' => $config['website_reader']['enabled']]);
        $owner = User::factory()->create();
        $this->actingAs($owner)->postJson($this->path($this->listing($owner)), ['url' => 'https://luigi.example.org'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'UNAVAILABLE');
        Queue::assertNothingPushed();
    }
}
