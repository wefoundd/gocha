<?php

namespace Tests\Feature\Admin;

use App\Admin\AdminPermission as P;
use App\Http\Middleware\Admin\EnsureAdminPermission;
use App\Models\AdminAccount;
use App\Models\AdminAuditLog;
use App\Models\BusinessListing;
use App\Models\ContentReport;
use App\Models\Order;
use App\Models\User;
use App\Models\VerificationSubmission;
use App\Support\BusinessListingStatus;
use App\Support\VerificationStatus;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Support\ActsAsAdmin;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

/**
 * The 3-17 admin pages: roles, audit rows, CSRF, verification documents,
 * reports, fees and admin sign-ins. Suspension and user disable rules are in
 * AdminModerationRulesTest.
 */
class AdminPagesTest extends TestCase
{
    use ActsAsAdmin, CommerceFixtures, RefreshDatabase;

    public function test_support_is_refused_on_every_page_and_action_its_role_lacks(): void
    {
        $support = $this->makeAdmin('support');
        $this->signInAdmin($support);
        $allowed = P::forRole('support');
        $refused = 0;
        $opened = 0;

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'admin') || ! in_array('admin.panel', $route->middleware(), true)) {
                continue;
            }
            $permission = $this->permissionOf($route);
            // Any id: the role is checked before the row is looked up.
            $uri = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
            $post = ! in_array('GET', $route->methods(), true);

            $this->signInAdmin($support);
            $response = $post ? $this->adminPost($uri) : $this->adminGet($uri);

            if (in_array($permission, $allowed, true)) {
                $this->assertNotSame(403, $response->getStatusCode(), $uri);
                $opened++;
            } else {
                $response->assertForbidden();
                $refused++;
            }
        }

        $this->assertGreaterThanOrEqual(25, $refused);
        $this->assertGreaterThanOrEqual(5, $opened);
        // Each refusal is audited.
        $this->assertSame($refused, AdminAuditLog::query()->where('action', 'access.denied')->count());
    }

    public function test_csrf_is_required_on_the_new_actions(): void
    {
        $admin = $this->makeAdmin();
        $listing = $this->listing(User::factory()->create(), BusinessListingStatus::PENDING_REVIEW);
        $this->signInAdmin($admin);

        $this->post("/admin/businesses/{$listing->id}/approve")->assertStatus(419);
        $this->post("/admin/businesses/{$listing->id}/approve", ['_token' => 'wrong'])->assertStatus(419);
        $this->post('/admin/fees', ['fee_percent' => '2', 'refund_returns_fee' => '1'])->assertStatus(419);
        $this->post('/admin/users/'.$admin->user_id.'/disable', ['reason' => 'x'])->assertStatus(419);
        $this->assertSame(BusinessListingStatus::PENDING_REVIEW, $listing->refresh()->status);

        $this->adminPost("/admin/businesses/{$listing->id}/approve")->assertRedirect();
        $this->assertSame(BusinessListingStatus::APPROVED, $listing->refresh()->status);
    }

    public function test_business_review_actions_are_audited_and_follow_the_status(): void
    {
        $admin = $this->makeAdmin();
        $owner = User::factory()->create();
        $pending = $this->listing($owner, BusinessListingStatus::PENDING_REVIEW);
        $other = $this->listing($owner, BusinessListingStatus::PENDING_REVIEW);
        $this->signInAdmin($admin);

        $this->adminGet('/admin/businesses?status=pending_review')->assertOk()->assertSee($pending->name);
        $this->adminGet("/admin/businesses/{$pending->id}")->assertOk()->assertSee('Approve');

        $this->adminPost("/admin/businesses/{$pending->id}/approve")->assertRedirect();
        $this->assertSame($admin->user_id, $pending->refresh()->reviewed_by_user_id);
        $this->assertAudit('businesses.approved', $pending->id, ['status' => 'approved']);

        // A reason is required, and a decided listing is not decided again.
        $this->adminPost("/admin/businesses/{$other->id}/reject", ['reason' => ''])->assertRedirect();
        $this->assertAdminErrors('reason');
        $this->adminPost("/admin/businesses/{$other->id}/reject", ['reason' => 'Not a real shop'])->assertRedirect();
        $this->assertSame('Not a real shop', $other->refresh()->rejection_reason);
        $this->assertAudit('businesses.rejected', $other->id, ['status' => 'rejected', 'reason' => 'Not a real shop']);

        $this->adminPost("/admin/businesses/{$other->id}/approve")->assertRedirect();
        $this->assertAdminErrors('listing');
        $this->assertSame(BusinessListingStatus::REJECTED, $other->refresh()->status);

        $this->adminPost("/admin/businesses/{$pending->id}/suspend", ['reason' => 'Fraud reports'])->assertRedirect();
        $this->assertSame(BusinessListingStatus::SUSPENDED, $pending->refresh()->status);
        $this->assertSame('Fraud reports', $pending->suspension_reason);
        $this->assertAudit('businesses.suspended', $pending->id, ['status' => 'suspended', 'reason' => 'Fraud reports']);

        $this->adminPost("/admin/businesses/{$pending->id}/unsuspend")->assertRedirect();
        $this->assertSame(BusinessListingStatus::APPROVED, $pending->refresh()->status);
        $this->assertNull($pending->suspension_reason);
        $this->assertAudit('businesses.unsuspended', $pending->id, ['status' => 'approved']);

        // Only a live listing can be suspended.
        $this->adminPost("/admin/businesses/{$other->id}/suspend", ['reason' => 'x'])->assertRedirect();
        $this->assertAdminErrors('listing');
        $this->assertSame(BusinessListingStatus::REJECTED, $other->refresh()->status);
    }

    public function test_verification_documents_are_served_only_to_admins_through_a_short_lived_link(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        Storage::disk('private')->put('verification/doc-1.png', 'PNGDATA');
        $submission = VerificationSubmission::query()->create([
            'business_listing_id' => $listing->id,
            'type' => 'business_listing',
            'document_path' => 'verification/doc-1.png',
            'status' => VerificationStatus::PENDING,
        ]);

        $admin = $this->makeAdmin();
        $this->signInAdmin($admin);

        $page = $this->adminGet("/admin/verifications/{$submission->id}")->assertOk();
        preg_match('#src="([^"]+/document\?[^"]+)"#', $page->getContent(), $match);
        $this->assertNotEmpty($match, 'The page shows the document inline.');
        $url = html_entity_decode($match[1]);
        $this->assertStringStartsWith('/admin/verifications/'.$submission->id.'/document?expires=', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertLessThanOrEqual(now()->addMinutes(5)->getTimestamp(), (int) $query['expires']);

        $before = AdminAuditLog::query()->where('action', 'verifications.document_viewed')->count();
        $file = $this->adminGet($url)->assertOk();
        $this->assertSame('PNGDATA', file_get_contents($file->baseResponse->getFile()->getPathname()));
        $this->assertSame('image/png', $file->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $file->headers->get('Cache-Control'));
        $this->assertSame($before + 1, AdminAuditLog::query()->where('action', 'verifications.document_viewed')->count());

        // No signature, a changed one, or an expired one: refused.
        $this->adminGet("/admin/verifications/{$submission->id}/document")->assertForbidden();
        $this->adminGet($url.'x')->assertForbidden();
        $this->travel(6)->minutes();
        $this->signInAdmin($admin);
        $this->adminGet($url)->assertForbidden();
        $this->travelBack();

        // A valid link is useless without an admin session that holds the permission.
        $fresh = URL::temporarySignedRoute('admin.verifications.document', now()->addMinutes(5), ['verificationSubmission' => $submission->id], false);
        $this->signInAdmin($this->makeAdmin('support'));
        $this->adminGet($fresh)->assertForbidden();
        $this->adminSession()->flush();
        $this->adminGet($fresh)->assertRedirect('/admin/login');
        $this->actingAs($owner)->get($fresh)->assertRedirect('/admin/login');
    }

    public function test_verification_decisions_are_audited_and_happen_once(): void
    {
        $person = User::factory()->create();
        $submission = VerificationSubmission::query()->create([
            'user_id' => $person->id,
            'type' => 'user_identity',
            'document_path' => 'verification/id.jpg',
            'status' => VerificationStatus::PENDING,
        ]);
        $admin = $this->makeAdmin();
        $this->signInAdmin($admin);

        $this->adminGet('/admin/verifications')->assertOk()->assertSee((string) $submission->id);
        $this->adminPost("/admin/verifications/{$submission->id}/reject", ['reason' => 'Blurry photo'])->assertRedirect();
        $this->assertSame(VerificationStatus::REJECTED, $submission->refresh()->status);
        $this->assertSame(VerificationStatus::REJECTED, $person->refresh()->user_verification_status);
        $this->assertAudit('verifications.rejected', $submission->id, ['status' => 'rejected', 'reason' => 'Blurry photo']);

        $this->adminPost("/admin/verifications/{$submission->id}/approve")->assertRedirect();
        $this->assertAdminErrors('submission');
        $this->assertSame(VerificationStatus::REJECTED, $submission->refresh()->status);
    }

    public function test_reports_are_closed_with_a_note_by_support_and_audited(): void
    {
        $reporter = User::factory()->create();
        $reported = User::factory()->create();
        $first = ContentReport::query()->create(['reporter_user_id' => $reporter->id, 'reported_user_id' => $reported->id, 'reason' => 'spam', 'status' => 'open', 'message_excerpt' => 'buy now']);
        $second = ContentReport::query()->create(['reporter_user_id' => $reporter->id, 'reported_user_id' => $reported->id, 'reason' => 'other', 'status' => 'open']);
        $support = $this->makeAdmin('support');
        $this->signInAdmin($support);

        $this->adminGet('/admin/reports')->assertOk()->assertSee('spam');
        $this->adminGet("/admin/reports/{$first->id}")->assertOk()->assertSee('buy now');

        $this->adminPost("/admin/reports/{$first->id}/close", ['outcome' => 'resolved'])->assertRedirect();
        $this->assertAdminErrors('note');
        $this->adminPost("/admin/reports/{$first->id}/close", ['outcome' => 'resolved', 'note' => 'Warned the user'])->assertRedirect();
        $first->refresh();
        $this->assertSame('resolved', $first->status);
        $this->assertSame('Warned the user', $first->resolution_note);
        $this->assertSame($support->user_id, $first->resolved_by_user_id);
        $this->assertAudit('reports.resolved', $first->id, ['status' => 'resolved', 'note' => 'Warned the user']);

        $this->adminPost("/admin/reports/{$second->id}/close", ['outcome' => 'dismissed', 'note' => 'Not a breach'])->assertRedirect();
        $this->assertSame('dismissed', $second->refresh()->status);
        $this->assertAudit('reports.dismissed', $second->id, ['status' => 'dismissed']);

        // A closed report is not closed the other way.
        $this->adminPost("/admin/reports/{$second->id}/close", ['outcome' => 'resolved', 'note' => 'x'])->assertRedirect();
        $this->assertAdminErrors('report');
        $this->assertSame('dismissed', $second->refresh()->status);

        // The app's admin API uses the same rule; resolving again is a no-op.
        $apiAdmin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($apiAdmin)->postJson("/api/admin/reports/{$first->id}/resolve")->assertOk()->assertJsonPath('report.status', 'resolved');
    }

    public function test_fee_page_waits_for_the_payments_tables(): void
    {
        if (Schema::hasTable('platform_fee_settings')) {
            $this->markTestSkipped('3-14 is merged: the fee table exists.');
        }

        $this->signInAdmin($this->makeAdmin());
        $this->adminGet('/admin/fees')->assertOk()->assertSee('not installed');
        $this->adminPost('/admin/fees', ['fee_percent' => '2', 'refund_returns_fee' => '1'])->assertRedirect('/admin/fees');
        $this->assertAdminErrors('fee');
        $this->adminGet('/admin/payouts')->assertOk()->assertSee('not installed');
    }

    public function test_a_fee_change_is_a_new_history_row_and_leaves_existing_orders_alone(): void
    {
        $this->createFeeTableIfMissing();
        $owner = User::factory()->create();
        $listing = $this->listing($owner);
        $existing = Order::query()->create([
            'kind' => 'order', 'business_listing_id' => $listing->id, 'business_name' => $listing->name,
            'customer_user_id' => User::factory()->create()->id, 'status' => 'paid', 'fulfilment_type' => 'pickup',
            'currency' => 'USD', 'total_minor' => 1250, 'fee_bps' => 100, 'fee_minor' => 13,
            'idempotency_key' => 'fee-test-0001', 'request_hash' => str_repeat('a', 64),
        ]);

        $admin = $this->makeAdmin();
        $this->signInAdmin($admin);
        $this->adminGet('/admin/fees')->assertOk()->assertSee('1.00%');

        $this->adminPost('/admin/fees', ['fee_percent' => '10.5', 'refund_returns_fee' => '1'])->assertRedirect();
        $this->assertAdminErrors('fee_percent');

        $this->adminPost('/admin/fees', ['fee_percent' => '2.5', 'refund_returns_fee' => '0'])->assertRedirect('/admin/fees');
        $row = \Illuminate\Support\Facades\DB::table('platform_fee_settings')->orderByDesc('id')->first();
        $this->assertSame(250, (int) $row->fee_bps);
        $this->assertFalse((bool) $row->refund_returns_fee);
        $this->assertSame($admin->user_id, (int) $row->changed_by_user_id);
        $this->assertSame(['feeBps' => 250, 'refundReturnsFee' => false], array_intersect_key(app(\App\Admin\Pages\FeeSettings::class)->current(), ['feeBps' => 0, 'refundReturnsFee' => 0]));
        $this->assertAudit('fees.changed', (string) $row->id, ['fee_bps' => 250]);
        $this->assertSame(100, AdminAuditLog::query()->where('action', 'fees.changed')->sole()->before['fee_bps']);

        // The order made before the change keeps its own copy.
        $existing->refresh();
        $this->assertSame(100, $existing->fee_bps);
        $this->assertSame(13, $existing->fee_minor);

        $this->adminPost('/admin/fees', ['fee_percent' => '1', 'refund_returns_fee' => '1'])->assertRedirect();
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('platform_fee_settings')->count());
        $this->adminGet('/admin/fees')->assertOk()->assertSee('2.50%')->assertSee('1.00%');
    }

    public function test_admin_sign_ins_are_managed_from_the_web_and_audited(): void
    {
        $me = $this->makeAdmin();
        $other = $this->makeAdmin('support');
        $newUser = User::factory()->create(['email' => 'helper@example.com']);
        $this->signInAdmin($me);

        $this->adminGet('/admin/admins')->assertOk()->assertSee($other->email);

        $this->adminPost('/admin/admins', ['email' => 'helper@example.com', 'role' => 'support', 'password' => 'short', 'password_confirmation' => 'short'])->assertRedirect();
        $this->assertAdminErrors('password');
        $this->adminPost('/admin/admins', ['email' => 'nobody@example.com', 'role' => 'support', 'password' => str_repeat('p', 14), 'password_confirmation' => str_repeat('p', 14)])->assertRedirect();
        $this->assertAdminErrors('email');

        $this->adminPost('/admin/admins', ['email' => 'Helper@Example.com', 'role' => 'support', 'password' => str_repeat('p', 14), 'password_confirmation' => str_repeat('p', 14)])->assertRedirect('/admin/admins');
        $created = AdminAccount::query()->where('user_id', $newUser->id)->sole();
        $this->assertSame('support', $created->role);
        $this->assertFalse($created->hasTwoFactor());
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check(str_repeat('p', 14), $created->password));
        $row = AdminAuditLog::query()->where('action', 'admins.created')->sole();
        $this->assertStringNotContainsString(str_repeat('p', 14), json_encode($row->after));

        // Not twice.
        $this->adminPost('/admin/admins', ['email' => 'helper@example.com', 'role' => 'admin', 'password' => str_repeat('q', 14), 'password_confirmation' => str_repeat('q', 14)])->assertRedirect();
        $this->assertAdminErrors('email');
        $this->assertSame('support', $created->refresh()->role);

        $version = $other->auth_version;
        $this->adminPost("/admin/admins/{$other->id}/disable")->assertRedirect('/admin/admins');
        $this->assertNotNull($other->refresh()->disabled_at);
        $this->assertGreaterThan($version, $other->auth_version);
        $this->assertAudit('admins.disabled', $other->id, ['disabled' => true]);

        $this->adminPost("/admin/admins/{$other->id}/enable")->assertRedirect('/admin/admins');
        $this->assertNull($other->refresh()->disabled_at);
        $this->assertAudit('admins.enabled', $other->id, ['disabled' => false]);

        $this->adminPost("/admin/admins/{$other->id}/reset-2fa")->assertRedirect('/admin/admins');
        $this->assertFalse($other->refresh()->hasTwoFactor());
        $this->assertAudit('admins.2fa_reset', $other->id, ['two_factor' => false]);

        // Never on yourself.
        $this->adminPost("/admin/admins/{$me->id}/disable")->assertRedirect();
        $this->assertAdminErrors('admin');
        $this->assertNull($me->refresh()->disabled_at);
        $this->adminGet('/admin')->assertOk();
    }

    public function test_orders_pages_are_read_only_and_show_the_history(): void
    {
        $owner = User::factory()->create();
        $customer = User::factory()->create();
        $listing = $this->listing($owner);
        $item = $this->product($listing);
        $orderId = $this->placeOrder($customer, $listing, [['itemId' => $item->id, 'quantity' => 1]])->assertCreated()->json('order.id');
        $this->pay($orderId);

        $this->signInAdmin($this->makeAdmin());
        $this->adminGet('/admin/orders')->assertOk()->assertSee($listing->name);
        $this->adminGet("/admin/orders/{$orderId}")->assertOk()->assertSee('Status history')->assertSee('awaiting payment')->assertSee('paid');

        foreach (Route::getRoutes() as $route) {
            if (preg_match('#^admin/(orders|reservations)#', $route->uri())) {
                $this->assertSame(['GET', 'HEAD'], $route->methods(), $route->uri());
            }
        }
    }

    // --- helpers ---------------------------------------------------------------------------

    private function permissionOf(\Illuminate\Routing\Route $route): string
    {
        foreach (Route::gatherRouteMiddleware($route) as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, EnsureAdminPermission::class.':')) {
                return substr($middleware, strlen(EnsureAdminPermission::class) + 1);
            }
        }

        $this->fail('No permission on /'.$route->uri());
    }

    /** @param  array<string, mixed>  $after */
    private function assertAudit(string $action, int|string $targetId, array $after): void
    {
        $row = AdminAuditLog::query()->where('action', $action)->where('target_id', (string) $targetId)->latest('id')->first();
        $this->assertNotNull($row, "No audit row {$action} for #{$targetId}");
        foreach ($after as $key => $value) {
            $this->assertSame($value, $row->after[$key] ?? null, "{$action}: {$key}");
        }
        $this->assertNotNull($row->admin_account_id);
    }

    /** The 3-14 table (PR #104), as its migration creates it, when this branch runs without it. */
    private function createFeeTableIfMissing(): void
    {
        if (Schema::hasTable('platform_fee_settings')) {
            return;
        }

        Schema::create('platform_fee_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('fee_bps');
            $table->boolean('refund_returns_fee');
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('effective_at');
            $table->dateTime('created_at');
        });
    }
}
