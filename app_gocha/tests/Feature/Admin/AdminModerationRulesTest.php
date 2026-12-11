<?php

namespace Tests\Feature\Admin;

use App\Admin\AdminAuthService;
use App\Models\AccountLink;
use App\Models\AdminAccount;
use App\Models\AdminAuditLog;
use App\Models\BusinessListing;
use App\Models\ContentReport;
use App\Models\DevicePushToken;
use App\Models\LoginOtp;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\DeviceTokenService;
use App\Services\Auth\UserDisableService;
use App\Services\Business\BusinessListingService;
use App\Support\BusinessListingStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ActsAsAdmin;
use Tests\Support\CommerceFixtures;
use Tests\Support\PaymentFixtures;
use Tests\TestCase;

/**
 * What a suspended business and a disabled user can and cannot do (3-17,
 * docs/design/admin.md section 10).
 */
class AdminModerationRulesTest extends TestCase
{
    use ActsAsAdmin, CommerceFixtures, PaymentFixtures, RefreshDatabase;

    public function test_a_suspended_business_is_hidden_and_takes_nothing_new_while_open_orders_stay_with_the_owner(): void
    {
        $owner = User::factory()->create();
        $customer = User::factory()->create();
        $newCustomer = User::factory()->create();
        $listing = $this->listing($owner);
        $product = $this->product($listing);
        $service = $this->service($listing);

        // Before the suspension: a chat and a paid order.
        $chatId = $this->actingAs($customer)->postJson("/api/businesses/{$listing->id}/conversation")->assertCreated()->json('conversation.id');
        $orderId = $this->placeOrder($customer, $listing, [['itemId' => $product->id, 'quantity' => 1]])->assertCreated()->json('order.id');
        $this->pay($orderId);
        $unpaidId = $this->placeOrder($customer, $listing, [['itemId' => $product->id, 'quantity' => 1]])->assertCreated()->json('order.id');

        $this->signInAdmin($this->makeAdmin());
        $this->adminPost("/admin/businesses/{$listing->id}/suspend", ['reason' => 'Under investigation'])->assertRedirect();
        $this->assertSame(BusinessListingStatus::SUSPENDED, $listing->refresh()->status);

        // Discover and the public page.
        $this->getJson('/api/businesses')->assertOk()->assertJsonMissing(['id' => $listing->id]);
        $this->assertNotContains($listing->id, collect($this->getJson('/api/businesses')->json('listings'))->pluck('id')->all());
        $this->getJson("/api/businesses/{$listing->slug}")->assertNotFound();
        $this->getJson("/api/businesses/{$listing->id}/catalog")->assertNotFound();

        // New chats, and customer messages in the existing one.
        $this->actingAs($newCustomer)->postJson("/api/businesses/{$listing->id}/conversation")->assertNotFound();
        $this->actingAs($customer)->postJson("/api/conversations/{$chatId}/messages", ['text' => 'Hello?'])
            ->assertForbidden()->assertJsonPath('code', 'BUSINESS_CHAT_UNAVAILABLE');
        // The owner can still answer.
        $this->actingAs($owner)->postJson("/api/conversations/{$chatId}/messages", ['text' => 'We are paused, your order is coming'])->assertCreated();

        // New orders and reservations.
        $this->placeOrder($newCustomer, $listing, [['itemId' => $product->id, 'quantity' => 1]])->assertNotFound();
        $this->actingAs($newCustomer)->postJson("/api/businesses/{$listing->id}/reservations", [
            'idempotencyKey' => 'key-'.Str::random(12),
            'itemId' => $service->id,
            'startsAt' => now()->addDays(2)->setTime(10, 0)->toIso8601String(),
        ])->assertNotFound();

        // The open paid order: the owner keeps working it.
        $this->actingAs($owner)->postJson("/api/businesses/mine/{$listing->id}/orders/{$orderId}/transition", ['to' => 'received'])
            ->assertOk()->assertJsonPath('order.status', 'received');
        $this->actingAs($owner)->getJson("/api/businesses/mine/{$listing->id}/orders")->assertOk();
        // The unpaid one: the customer may still cancel it (it would otherwise expire on its timer).
        $this->actingAs($customer)->postJson("/api/orders/{$unpaidId}/cancel")->assertOk()->assertJsonPath('order.status', 'cancelled');

        // The owner cannot edit, resubmit or unpublish their way out.
        $this->actingAs($owner)->putJson("/api/businesses/mine/{$listing->id}", ['name' => 'New name'])->assertStatus(422);
        $this->actingAs($owner)->postJson("/api/businesses/mine/{$listing->id}/submit")->assertStatus(422);
        $this->actingAs($owner)->postJson("/api/businesses/mine/{$listing->id}/unpublish")->assertStatus(422);
        $this->assertSame(BusinessListingStatus::SUSPENDED, $listing->refresh()->status);
        $mine = collect($this->actingAs($owner)->getJson('/api/businesses/mine')->assertOk()->json('listings'))->firstWhere('id', $listing->id);
        $this->assertSame('suspended', $mine['status']);
        $this->assertSame('Under investigation', $mine['suspensionReason']);

        // The app's admin API cannot approve it out of suspension either.
        $apiAdmin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($apiAdmin)->postJson("/api/admin/business-listings/{$listing->id}/approve")->assertStatus(422);
        $this->assertSame(BusinessListingStatus::SUSPENDED, $listing->refresh()->status);

        // Unsuspended: everything reopens.
        $this->adminPost("/admin/businesses/{$listing->id}/unsuspend")->assertRedirect();
        $this->assertContains($listing->id, collect($this->getJson('/api/businesses')->json('listings'))->pluck('id')->all());
        $this->actingAs($newCustomer)->postJson("/api/businesses/{$listing->id}/conversation")->assertCreated();
        $this->placeOrder($newCustomer, $listing, [['itemId' => $product->id, 'quantity' => 1]])->assertCreated();
    }

    public function test_a_suspended_business_takes_no_payment_on_an_unpaid_order(): void
    {
        $this->enablePayments();
        $owner = User::factory()->create();
        $customer = User::factory()->create();
        $listing = $this->listing($owner);
        $this->connect($listing);
        $product = $this->product($listing);
        $orderId = $this->placeOrder($customer, $listing, [['itemId' => $product->id, 'quantity' => 1]])->assertCreated()->json('order.id');

        $this->signInAdmin($this->makeAdmin());
        $this->adminPost("/admin/businesses/{$listing->id}/suspend", ['reason' => 'Chargebacks'])->assertRedirect();

        $this->actingAs($customer)->postJson("/api/orders/{$orderId}/payment")
            ->assertStatus(409)->assertJsonPath('code', 'BUSINESS_UNAVAILABLE');
        $this->assertNull(Order::query()->findOrFail($orderId)->payment_intent_id);

        $this->adminPost("/admin/businesses/{$listing->id}/unsuspend")->assertRedirect();
        $this->actingAs($customer)->postJson("/api/orders/{$orderId}/payment")->assertOk();
    }

    public function test_disabling_a_user_revokes_their_tokens_and_blocks_every_sign_in(): void
    {
        config([
            'gocha.review_login.email' => 'google-review@gocha.ai',
            'gocha.review_login.password' => 'GochaReview2026!',
        ]);
        $person = User::factory()->create(['email' => 'target@example.com']);
        $plain = app(DeviceTokenService::class)->issue($person)->plainTextToken;
        DevicePushToken::query()->create([
            'user_id' => $person->id, 'device_id' => 'device-1', 'platform' => 'android', 'token' => 'fcm-1', 'token_hash' => hash('sha256', 'fcm-1'),
        ]);
        $this->withToken($plain)->getJson('/api/me')->assertOk();
        $this->app['auth']->forgetGuards();

        $admin = $this->makeAdmin();
        $this->signInAdmin($admin);
        $this->adminGet("/admin/users/{$person->id}")->assertOk()->assertSee('target@example.com')->assertDontSee($plain);

        $this->adminPost("/admin/users/{$person->id}/disable", ['reason' => 'Spam account'])->assertRedirect("/admin/users/{$person->id}");
        $person->refresh();
        $this->assertTrue($person->isDisabled());
        $this->assertSame(0, $person->tokens()->count());
        $this->assertSame(0, DevicePushToken::query()->where('user_id', $person->id)->count());
        $row = AdminAuditLog::query()->where('action', 'users.disabled')->sole();
        $this->assertSame((string) $person->id, $row->target_id);
        $this->assertSame(1, $row->after['sessions_revoked']);
        $this->assertSame('Spam account', $row->after['reason']);

        // The old token, and an app web session that is still open, are refused.
        $this->app['auth']->forgetGuards();
        $this->withToken($plain)->getJson('/api/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->actingAs($person)->getJson('/api/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();

        // A correct code does not sign them in.
        $this->otp($person->email, '424242');
        $this->postJson('/api/auth/otp/verify', ['email' => $person->email, 'code' => '424242', 'mode' => 'signin'])
            ->assertStatus(422)->assertJsonPath('code', 'ACCOUNT_DISABLED');
        $this->assertSame(0, $person->tokens()->count());
        // Nor does a device token for them, if one existed.
        $this->assertNull(app(DeviceTokenService::class)->findValid($plain));

        // Enabled again: the code works.
        $this->adminPost("/admin/users/{$person->id}/enable")->assertRedirect();
        $this->assertFalse($person->refresh()->isDisabled());
        $this->assertNotNull(AdminAuditLog::query()->where('action', 'users.enabled')->first());
        // Like a fresh request: earlier API calls in this test left `sanctum` as the default guard.
        $this->app['auth']->forgetGuards();
        $this->app['auth']->setDefaultDriver('web');
        $this->otp($person->email, '515151');
        $this->postJson('/api/auth/otp/verify', ['email' => $person->email, 'code' => '515151', 'mode' => 'signin'])
            ->assertOk()->assertJsonPath('user.id', $person->id);
    }

    public function test_disable_is_admin_only_and_refuses_yourself_and_the_review_account(): void
    {
        config([
            'gocha.review_login.email' => 'google-review@gocha.ai',
            'gocha.review_login.password' => 'GochaReview2026!',
        ]);
        $person = User::factory()->create();
        $review = User::factory()->create(['email' => 'google-review@gocha.ai']);

        $support = $this->makeAdmin('support');
        $this->signInAdmin($support);
        $this->adminGet('/admin/users?q='.$person->id)->assertOk()->assertSee((string) $person->email);
        $this->adminGet("/admin/users/{$person->id}")->assertOk()->assertDontSee('Disable:');
        $this->adminPost("/admin/users/{$person->id}/disable", ['reason' => 'x'])->assertForbidden();
        $this->assertFalse($person->refresh()->isDisabled());

        $admin = $this->makeAdmin();
        $this->signInAdmin($admin);
        $this->adminPost("/admin/users/{$admin->user_id}/disable", ['reason' => 'x'])->assertRedirect();
        $this->assertAdminErrors('user');
        $this->adminPost("/admin/users/{$review->id}/disable", ['reason' => 'x'])->assertRedirect();
        $this->assertAdminErrors('user');
        $this->assertFalse($review->refresh()->isDisabled());

        // The review login itself refuses a disabled review user (if one were ever disabled directly).
        $review->forceFill(['disabled_at' => now()])->save();
        $this->postJson('/api/auth/review/login', ['email' => 'google-review@gocha.ai', 'password' => 'GochaReview2026!'])
            ->assertForbidden()->assertJsonPath('code', 'ACCOUNT_DISABLED');
    }

    public function test_an_admin_whose_gocha_user_is_disabled_loses_the_panel_at_the_next_page(): void
    {
        $other = $this->makeAdmin();
        $this->signInAdmin($other);
        $this->adminGet('/admin')->assertOk();

        // The user is disabled while the admin sign-in itself is still on (an older
        // disable, or any path that does not go through UserDisableService).
        $other->user->forceFill(['disabled_at' => now()])->save();
        $this->assertNull($other->refresh()->disabled_at);

        $this->adminGet('/admin')->assertRedirect('/admin/login');
        $this->adminGet('/admin/users')->assertRedirect('/admin/login');
        // Nor can they sign in again with the right password.
        $this->assertNull(app(AdminAuthService::class)->checkPassword($other->email, self::ADMIN_PASSWORD));
        $this->assertFalse($other->refresh()->isActive());
    }

    public function test_disabling_a_user_turns_off_their_admin_sign_in_and_nobody_enables_themselves(): void
    {
        $me = $this->makeAdmin();
        $other = $this->makeAdmin();
        $this->signInAdmin($me);

        $this->adminPost("/admin/users/{$other->user_id}/disable", ['reason' => 'Compromised'])->assertRedirect("/admin/users/{$other->user_id}");

        $other->refresh();
        $this->assertNotNull($other->disabled_at);
        $row = AdminAuditLog::query()->where('action', 'admins.disabled')->sole();
        $this->assertSame((string) $other->id, $row->target_id);
        $this->assertSame('user_disabled', $row->after['because']);
        $this->assertSame($me->id, (int) $row->admin_account_id);
        $this->assertTrue(AdminAuditLog::query()->where('action', 'users.disabled')->sole()->after['admin_sign_in_disabled']);

        // Their session, even rebuilt with the new auth_version, is over.
        $this->signInAdmin($other);
        $this->adminGet('/admin')->assertRedirect('/admin/login');

        // Their admin sign-in cannot be turned on while the user is disabled.
        $this->signInAdmin($me);
        $this->adminPost("/admin/admins/{$other->id}/enable")->assertRedirect();
        $this->assertAdminErrors('admin');
        $this->assertNotNull($other->refresh()->disabled_at);

        // Enabling the user does not turn the admin sign-in back on.
        $this->adminPost("/admin/users/{$other->user_id}/enable")->assertRedirect();
        $this->assertFalse($other->user->refresh()->isDisabled());
        $this->assertNotNull($other->refresh()->disabled_at);
        $this->adminPost("/admin/admins/{$other->id}/enable")->assertRedirect('/admin/admins');
        $this->assertNull($other->refresh()->disabled_at);

        // Never on yourself: not from the page, not through the service.
        $this->adminPost("/admin/users/{$me->user_id}/enable")->assertRedirect();
        $this->assertAdminErrors('user');
        $mine = $me->user;
        $mine->forceFill(['disabled_at' => now()])->save();
        try {
            app(UserDisableService::class)->enable($mine, $mine);
            $this->fail('A disabled user enabled themselves.');
        } catch (ValidationException) {
            $this->assertTrue($mine->refresh()->isDisabled());
        }
    }

    public function test_a_disabled_user_gets_no_admin_sign_in(): void
    {
        $me = $this->makeAdmin();
        $person = User::factory()->create(['email' => 'banned@example.com', 'disabled_at' => now()]);
        $this->signInAdmin($me);

        $this->adminPost('/admin/admins', [
            'email' => 'banned@example.com', 'role' => 'support',
            'password' => str_repeat('p', 14), 'password_confirmation' => str_repeat('p', 14),
            'current_password' => self::ADMIN_PASSWORD,
        ])->assertRedirect();
        $this->assertAdminErrors('email');
        $this->assertFalse(AdminAccount::query()->where('user_id', $person->id)->exists());
    }

    public function test_a_stale_read_never_overwrites_a_suspension(): void
    {
        $owner = User::factory()->create();
        $apiAdmin = User::factory()->create(['is_admin' => true]);
        $listing = $this->listing($owner);
        $service = app(BusinessListingService::class);

        // Each path read the listing as `approved`, then an admin suspended it.
        $stale = BusinessListing::query()->findOrFail($listing->id);
        $this->signInAdmin($this->makeAdmin());
        $this->adminPost("/admin/businesses/{$listing->id}/suspend", ['reason' => 'Fraud'])->assertRedirect();
        $this->assertSame(BusinessListingStatus::APPROVED, $stale->status);

        foreach ([
            'unpublish' => fn () => $service->unpublish($stale),
            'approve' => fn () => $service->approve($stale, $apiAdmin),
            'reject' => fn () => $service->reject($stale, $apiAdmin, 'No'),
            'saveDraft' => fn () => $service->saveDraft($stale, ['name' => 'Renamed']),
            'submitForReview' => fn () => $service->submitForReview($stale),
        ] as $path => $run) {
            try {
                $run();
                $this->fail("{$path} wrote over the suspension.");
            } catch (ValidationException) {
                $this->assertSame(BusinessListingStatus::SUSPENDED, $listing->refresh()->status, $path);
            }
        }

        // The app's admin API refuses it too, approve and reject.
        $this->actingAs($apiAdmin)->postJson("/api/admin/business-listings/{$listing->id}/approve")->assertStatus(422);
        $this->actingAs($apiAdmin)->postJson("/api/admin/business-listings/{$listing->id}/reject", ['reason' => 'x'])->assertStatus(422);
        $this->assertSame(BusinessListingStatus::SUSPENDED, $listing->refresh()->status);
        $this->assertSame('Fraud', $listing->suspension_reason);
    }

    public function test_a_disabled_user_is_no_actor_on_the_public_sign_in_routes(): void
    {
        config([
            'gocha.review_login.email' => 'google-review@gocha.ai',
            'gocha.review_login.password' => 'GochaReview2026!',
        ]);
        $banned = User::factory()->create(['email' => 'banned@example.com', 'phone' => null, 'disabled_at' => now()]);
        $other = User::factory()->create(['email' => 'other@example.com']);
        $review = User::factory()->create(['email' => 'google-review@gocha.ai']);
        $otherToken = app(DeviceTokenService::class)->issue($other)->plainTextToken;

        // Linking a new email to the disabled account: no actor, so sign-in required.
        $this->actingAs($banned)->postJson('/api/auth/otp/request', ['email' => 'new@example.com', 'mode' => 'link'])->assertUnauthorized();
        $this->otp('new@example.com', '111111');
        $this->actingAs($banned)->postJson('/api/auth/otp/verify', ['email' => 'new@example.com', 'code' => '111111', 'mode' => 'link'])->assertUnauthorized();
        $this->assertSame('banned@example.com', $banned->refresh()->email);

        // Signing in to another account with "link current": nothing is linked to them.
        $this->otp('other@example.com', '222222');
        $this->actingAs($banned)->postJson('/api/auth/otp/verify', ['email' => 'other@example.com', 'code' => '222222', 'mode' => 'signin', 'linkCurrentAccount' => true])
            ->assertUnauthorized();

        // A device-token switch from their session: the switch works, no link is made.
        $this->app['auth']->forgetGuards();
        $this->actingAs($banned)->postJson('/api/auth/switch', ['deviceToken' => $otherToken])->assertOk()->assertJsonPath('user.id', $other->id);

        // The review login with "link current": refused, nothing linked; the review login itself still works.
        $this->app['auth']->forgetGuards();
        $this->actingAs($banned)->postJson('/api/auth/review/login', ['email' => 'google-review@gocha.ai', 'password' => 'GochaReview2026!', 'linkCurrentAccount' => true])
            ->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->app['auth']->forgetGuards();
        $this->app['auth']->setDefaultDriver('web');
        auth('web')->logout();
        $this->postJson('/api/auth/review/login', ['email' => 'google-review@gocha.ai', 'password' => 'GochaReview2026!'])
            ->assertOk()->assertJsonPath('user.id', $review->id);

        $this->assertSame(0, AccountLink::query()->count());
    }

    public function test_the_app_admin_api_resolving_a_report_closed_on_the_web_answers_its_current_state(): void
    {
        $reporter = User::factory()->create();
        $reported = User::factory()->create();
        $report = ContentReport::query()->create([
            'reporter_user_id' => $reporter->id, 'reported_user_id' => $reported->id, 'reason' => 'spam', 'status' => ContentReport::STATUS_OPEN,
        ]);
        $this->signInAdmin($this->makeAdmin('support'));
        $this->adminPost("/admin/reports/{$report->id}/close", ['outcome' => 'dismissed', 'note' => 'No breach'])->assertRedirect();

        $apiAdmin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($apiAdmin)->postJson("/api/admin/reports/{$report->id}/resolve")
            ->assertOk()->assertJsonPath('report.status', 'dismissed');
        $this->assertSame('No breach', $report->refresh()->resolution_note);
        $this->assertSame(ContentReport::STATUS_DISMISSED, $report->status);
    }

    private function otp(string $email, string $code): void
    {
        LoginOtp::query()->where('identifier', $email)->delete();
        LoginOtp::query()->create([
            'channel' => 'email',
            'identifier' => $email,
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(10),
        ]);
    }
}
