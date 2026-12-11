<?php

namespace Tests\Feature;

use App\Models\BusinessListing;
use App\Models\BusinessStripeAccount;
use App\Models\StripePayout;
use App\Models\User;
use App\Services\Payments\StripeGatewayException;
use App\Support\BusinessListingStatus;
use App\Support\PaymentAccountStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CommerceFixtures;
use Tests\Support\PaymentFixtures;
use Tests\TestCase;

/**
 * A business's Stripe account (3-14, docs/design/payments-stripe.md section
 * 1): owner only, created once, status always read from Stripe.
 */
class PaymentOnboardingTest extends TestCase
{
    use CommerceFixtures;
    use PaymentFixtures;
    use RefreshDatabase;

    private User $owner;

    private BusinessListing $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enablePayments();
        $this->owner = User::factory()->create();
        $this->shop = $this->listing($this->owner);
    }

    private function url(string $path = ''): string
    {
        return "/api/businesses/mine/{$this->shop->id}/payments".$path;
    }

    public function test_only_the_owner_reaches_the_payment_account(): void
    {
        $stranger = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        $routes = [['get', ''], ['get', '/payouts'], ['post', '/account'], ['post', '/onboarding-link']];

        foreach ($routes as [$method, $path]) {
            $this->json($method, $this->url($path))->assertUnauthorized();
        }
        foreach ([$stranger, $admin] as $user) {
            foreach ($routes as [$method, $path]) {
                $this->actingAs($user)->json($method, $this->url($path))->assertForbidden();
            }
        }

        $this->assertSame([], $this->stripe->calls, 'Nobody but the owner makes Stripe do anything');
        $this->assertSame(0, BusinessStripeAccount::query()->count());

        $this->actingAs($this->owner)->getJson($this->url())->assertOk()
            ->assertJsonPath('payments.status', PaymentAccountStatus::NOT_STARTED)
            ->assertJsonPath('payments.canTakePayments', false);
    }

    public function test_the_account_is_created_once_and_reused(): void
    {
        $this->actingAs($this->owner)->postJson($this->url('/account'))->assertOk()
            ->assertJsonPath('payments.status', PaymentAccountStatus::INCOMPLETE)
            ->assertJsonPath('payments.canTakePayments', false);

        $created = $this->stripe->callsTo('createAccount');
        $this->assertCount(1, $created);
        $this->assertSame('gocha:acct:'.$this->shop->id, $created[0]['key']);
        $this->assertSame(['US', 'USD', $this->shop->id], [
            $created[0]['params']['country'], $created[0]['params']['currency'], $created[0]['params']['businessId'],
        ]);

        // Again, and through the link route: the same account, no second create.
        $this->actingAs($this->owner)->postJson($this->url('/account'))->assertOk();
        $link = $this->actingAs($this->owner)->postJson($this->url('/onboarding-link'))->assertOk()->json('onboarding.url');
        $this->assertStringStartsWith('https://connect.stripe.test/', $link);
        $this->assertCount(1, $this->stripe->callsTo('createAccount'));
        $this->assertSame(1, BusinessStripeAccount::query()->count());

        // A link is single-use: one per tap, never the same one.
        $again = $this->actingAs($this->owner)->postJson($this->url('/onboarding-link'))->assertOk()->json('onboarding.url');
        $this->assertNotSame($link, $again);

        // The row was lost before it was stored (a crash): the same key gives the same Stripe account.
        $accountId = BusinessStripeAccount::query()->value('stripe_account_id');
        BusinessStripeAccount::query()->delete();
        $this->actingAs($this->owner)->postJson($this->url('/account'))->assertOk();
        $this->assertSame($accountId, BusinessStripeAccount::query()->value('stripe_account_id'));
    }

    public function test_only_an_approved_business_can_set_up_payments(): void
    {
        $draft = $this->listing($this->owner, BusinessListingStatus::DRAFT);

        $this->actingAs($this->owner)->postJson("/api/businesses/mine/{$draft->id}/payments/onboarding-link")
            ->assertStatus(409)->assertJsonPath('code', 'BUSINESS_NOT_APPROVED');

        config(['payments.default_country' => 'PK']);
        $this->actingAs($this->owner)->postJson($this->url('/account'))
            ->assertStatus(409)->assertJsonPath('code', 'COUNTRY_NOT_SUPPORTED');

        $this->assertSame([], $this->stripe->calls);
    }

    public function test_the_status_is_what_stripe_says_now(): void
    {
        $this->actingAs($this->owner)->postJson($this->url('/account'))->assertOk();
        $account = BusinessStripeAccount::query()->firstOrFail();
        $acct = $account->stripe_account_id;
        $status = fn () => $this->actingAs($this->owner)->getJson($this->url('?refresh=1'))->assertOk()->json('payments');

        $this->assertSame(PaymentAccountStatus::INCOMPLETE, $status()['status']);

        // Everything sent, Stripe is checking.
        $this->stripe->setAccount($acct, ['details_submitted' => true]);
        $this->stripe->accounts[$acct]['requirements'] = [
            'currently_due' => [], 'past_due' => [], 'pending_verification' => ['individual.verification.document'],
            'disabled_reason' => 'requirements.pending_verification', 'current_deadline' => null,
        ];
        $this->assertSame(PaymentAccountStatus::PENDING_VERIFICATION, $status()['status']);

        // Without `refresh` the cached row answers and Stripe is not asked for the account.
        $this->stripe->activate($acct);
        $before = count($this->stripe->callsTo('retrieveAccount'));
        $this->assertSame(PaymentAccountStatus::PENDING_VERIFICATION, $this->actingAs($this->owner)->getJson($this->url())->json('payments.status'));
        $this->assertCount($before, $this->stripe->callsTo('retrieveAccount'));

        $active = $status();
        $this->assertSame([PaymentAccountStatus::ACTIVE, true, 1000], [$active['status'], $active['canTakePayments'], $active['balance']['available'][0]['amount']]);
        // The web domain for Apple Pay / Google Pay is registered once, when it can first charge.
        $status();
        $this->assertCount(1, $this->stripe->callsTo('registerPaymentMethodDomain'));

        // Stripe wants more, with a deadline: still selling, with a warning.
        $this->stripe->accounts[$acct]['requirements']['currently_due'] = ['company.tax_id'];
        $this->stripe->accounts[$acct]['requirements']['current_deadline'] = now()->addDays(10)->getTimestamp();
        $needed = $status();
        $this->assertSame([PaymentAccountStatus::ACTION_NEEDED, true, ['company.tax_id']], [$needed['status'], $needed['canTakePayments'], $needed['requirements']['currentlyDue']]);
        $this->assertNotNull($needed['requirements']['deadline']);

        // Stripe stops it.
        $this->stripe->accounts[$acct]['requirements'] = [
            'currently_due' => [], 'past_due' => [], 'pending_verification' => [],
            'disabled_reason' => 'rejected.fraud', 'current_deadline' => null,
        ];
        $this->stripe->setAccount($acct, ['charges_enabled' => false]);
        $restricted = $status();
        $this->assertSame([PaymentAccountStatus::RESTRICTED, false, 'rejected.fraud'], [$restricted['status'], $restricted['canTakePayments'], $restricted['requirements']['disabledReason']]);

        // A live-mode row on a test-mode server can never charge.
        $this->stripe->activate($acct);
        $status();
        $account->fresh()->forceFill(['livemode' => true])->save();
        $this->assertFalse($this->actingAs($this->owner)->getJson($this->url())->json('payments.canTakePayments'));
    }

    public function test_an_old_account_event_cannot_undo_a_newer_state(): void
    {
        $account = $this->connect($this->shop);
        $acct = $account->stripe_account_id;

        // An `account.updated` from before onboarding finished arrives late.
        // Its body says the account cannot charge; Stripe says it can.
        $this->connectEvent('account.updated', $acct, $acct, [
            'created' => now()->subDay()->getTimestamp(),
            'data' => ['object' => ['id' => $acct, 'charges_enabled' => false, 'details_submitted' => false]],
        ])->assertOk();

        $this->assertTrue($account->fresh()->charges_enabled);
        $this->assertSame('account_active', $this->lastEvent()->outcome);

        // An account that is not ours.
        $this->connectEvent('account.updated', 'acct_other', 'acct_other')->assertOk();
        $this->assertSame(['ignored', 'unknown_account'], [$this->lastEvent()->status, $this->lastEvent()->outcome]);
    }

    public function test_a_business_that_removes_gocha_in_stripe_stops_taking_paid_orders_and_can_connect_again(): void
    {
        $account = $this->connect($this->shop);
        $old = $account->stripe_account_id;
        $pizza = $this->product($this->shop);
        $customer = User::factory()->create();

        // A stale deauthorisation while we still have access changes nothing.
        $this->connectEvent('account.application.deauthorized', 'ca_gocha', $old)->assertOk();
        $this->assertSame(PaymentAccountStatus::ACTIVE, $account->fresh()->status());

        // Really removed: Stripe refuses us the account.
        unset($this->stripe->accounts[$old]);
        $this->connectEvent('account.application.deauthorized', 'ca_gocha', $old)->assertOk();
        $this->assertSame(PaymentAccountStatus::DISCONNECTED, $account->fresh()->status());
        $this->placeOrder($customer, $this->shop, [['itemId' => $pizza->id, 'quantity' => 1]])
            ->assertStatus(409)->assertJsonPath('code', 'PAYMENTS_UNAVAILABLE');

        // Setting up again makes a new account, under a new idempotency key.
        $this->actingAs($this->owner)->postJson($this->url('/onboarding-link'))->assertOk();
        $created = $this->stripe->callsTo('createAccount');
        $this->assertSame('gocha:acct:'.$this->shop->id.':1', end($created)['key']);
        $this->assertNotSame($old, $account->fresh()->stripe_account_id);
        $this->assertSame(PaymentAccountStatus::INCOMPLETE, $account->fresh()->status());
    }

    public function test_the_browser_links_stripe_uses_are_signed_and_returning_proves_nothing(): void
    {
        $this->actingAs($this->owner)->postJson($this->url('/onboarding-link'))->assertOk();
        $urls = $this->stripe->callsTo('createAccountLink')[0]['params'];
        $account = BusinessStripeAccount::query()->firstOrFail();
        $this->app['auth']->forgetGuards();

        // Tampered or unsigned: refused, Stripe is not called.
        $calls = count($this->stripe->calls);
        $this->get("/api/payments/onboarding/{$this->shop->id}/refresh")->assertForbidden();
        $other = $this->listing(User::factory()->create());
        $this->get(str_replace("/onboarding/{$this->shop->id}/", "/onboarding/{$other->id}/", $urls['refresh_url']))->assertForbidden();
        $this->get(preg_replace('/signature=\w{6}/', 'signature=000000', $urls['return_url']))->assertForbidden();
        $this->assertCount($calls, $this->stripe->calls);

        // Refresh (the link expired): a new link, and off to Stripe.
        $this->get($urls['refresh_url'])->assertRedirectContains('https://connect.stripe.test/setup/');
        $this->assertCount(2, $this->stripe->callsTo('createAccountLink'));

        // Return: the owner only left Stripe's page. The account is read again; it is not finished.
        $this->get($urls['return_url'])->assertRedirectContains('payments=return');
        $this->assertFalse($account->fresh()->charges_enabled);
        $this->assertNotNull($account->fresh()->synced_at);

        $this->stripe->activate($account->stripe_account_id);
        $this->get($urls['return_url'])->assertRedirectContains('business='.$this->shop->id);
        $this->assertTrue($account->fresh()->charges_enabled);

        // The links die.
        $this->travel(25)->hours();
        $this->get($urls['refresh_url'])->assertForbidden();
    }

    public function test_the_refresh_link_works_once_for_fifteen_minutes_and_only_the_newest(): void
    {
        $this->actingAs($this->owner)->postJson($this->url('/onboarding-link'))->assertOk();
        $first = $this->stripe->callsTo('createAccountLink')[0]['params']['refresh_url'];
        $this->app['auth']->forgetGuards();
        $this->assertStringContainsString('nonce=', $first);
        // Only a hash of the nonce is stored.
        parse_str((string) parse_url($first, PHP_URL_QUERY), $query);
        $this->assertNotSame($query['nonce'], BusinessStripeAccount::query()->sole()->onboarding_refresh_hash);
        $this->assertArrayNotHasKey('onboarding_refresh_hash', BusinessStripeAccount::query()->sole()->toArray());

        // Once: a new link and off to Stripe. Again: gone.
        $this->get($first)->assertRedirectContains('https://connect.stripe.test/setup/');
        $links = count($this->stripe->callsTo('createAccountLink'));
        $this->get($first)->assertStatus(410);
        $this->assertCount($links, $this->stripe->callsTo('createAccountLink'), 'A used link makes nothing');

        // The link the refresh made has its own nonce, and only it works.
        $second = $this->stripe->callsTo('createAccountLink')[1]['params']['refresh_url'];
        $this->actingAs($this->owner)->postJson($this->url('/onboarding-link'))->assertOk();
        $third = $this->stripe->callsTo('createAccountLink')[2]['params']['refresh_url'];
        $this->app['auth']->forgetGuards();
        $this->get($second)->assertStatus(410);

        // 15 minutes, not a day.
        $this->travel(16)->minutes();
        $this->get($third)->assertForbidden();

        // A nonce without the signature, or another nonce under a valid signature, does nothing.
        $this->actingAs($this->owner)->postJson($this->url('/onboarding-link'))->assertOk();
        $fourth = collect($this->stripe->callsTo('createAccountLink'))->last()['params']['refresh_url'];
        $this->app['auth']->forgetGuards();
        $this->get(preg_replace('/nonce=\w+/', 'nonce=forged', $fourth))->assertForbidden();
        $this->get($fourth)->assertRedirectContains('https://connect.stripe.test/setup/');
    }

    public function test_our_own_key_failing_on_a_sync_never_disconnects_the_account(): void
    {
        $account = $this->connect($this->shop);

        foreach ([['platform_api_key_expired', 401], [null, 403]] as [$code, $status]) {
            $this->stripe->failNext('retrieveAccount', new StripeGatewayException($code, $status));
            $this->actingAs($this->owner)->getJson($this->url().'?refresh=1')->assertStatus(502);
            $this->assertNull($account->fresh()->disconnected_at);
            $this->assertSame(PaymentAccountStatus::ACTIVE, $account->fresh()->status());
        }

        // Stripe's own "no access to this account": the business disconnected Gocha.
        $this->stripe->failNext('retrieveAccount', new StripeGatewayException('account_invalid', 403));
        $this->actingAs($this->owner)->getJson($this->url().'?refresh=1')->assertOk();
        $this->assertSame(PaymentAccountStatus::DISCONNECTED, $account->fresh()->status());
    }

    public function test_payouts_are_recorded_from_stripe_and_shown_to_the_owner(): void
    {
        $account = $this->connect($this->shop);
        $acct = $account->stripe_account_id;

        $paid = $this->stripe->payout($acct, 4200, 'in_transit');
        $this->connectEvent('payout.created', $paid, $acct)->assertOk();
        // `payout.paid` and a late `payout.created` in either order: Stripe's state now wins.
        $this->stripe->payouts[$paid]['status'] = 'paid';
        $this->connectEvent('payout.paid', $paid, $acct)->assertOk();
        $this->connectEvent('payout.created', $paid, $acct)->assertOk();

        $failed = $this->stripe->payout($acct, 900, 'failed', 'account_closed');
        $this->connectEvent('payout.failed', $failed, $acct)->assertOk();

        $this->assertSame(2, StripePayout::query()->count());
        $this->actingAs($this->owner)->getJson($this->url('/payouts'))->assertOk()
            ->assertJsonCount(2, 'payouts')
            ->assertJsonPath('payouts.0.status', 'failed')
            ->assertJsonPath('payouts.0.failureCode', 'account_closed')
            ->assertJsonPath('payouts.1.status', 'paid')
            ->assertJsonPath('payouts.1.amountMinor', 4200);
    }

    public function test_a_stripe_failure_is_a_clean_error_and_nothing_secret_is_logged(): void
    {
        $log = $this->captureLogs();
        $this->stripe->failNext('createAccount', new StripeGatewayException('api_connection_error', null, true));

        $this->actingAs($this->owner)->postJson($this->url('/account'))
            ->assertStatus(502)->assertJsonPath('code', 'PAYMENT_PROVIDER_ERROR');
        $this->assertSame(0, BusinessStripeAccount::query()->count());

        $link = $this->actingAs($this->owner)->postJson($this->url('/onboarding-link'))->assertOk()->json('onboarding.url');

        $all = implode("
", $log->getArrayCopy());
        $this->assertStringNotContainsString($link, $all, 'An onboarding link is single-use and must not be logged');
        $this->assertStringNotContainsString('sk_test_fake', $all);
        $this->assertStringNotContainsString('whsec_', $all);
    }
}
