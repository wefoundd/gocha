<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\DevicePushToken;
use App\Models\LoginOtp;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\DeviceTokenService;
use App\Support\BusinessListingStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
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
