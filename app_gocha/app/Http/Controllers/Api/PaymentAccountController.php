<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessListing;
use App\Services\Payments\PaymentAccountService;
use App\Services\Payments\Payments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A business's Stripe account (3-14, docs/design/payments-stripe.md section
 * 1). Owner only (BusinessListingPolicy::managePayments). Every route answers
 * 404 while payments are switched off.
 */
class PaymentAccountController extends Controller
{
    public function __construct(private readonly PaymentAccountService $accounts) {}

    /** GET /businesses/mine/{businessListing}/payments (`?refresh=1` re-reads Stripe) */
    public function show(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->gate($businessListing);

        return response()->json([
            'payments' => $this->accounts->ownerPayload($businessListing, $request->boolean('refresh')),
        ]);
    }

    /** POST /businesses/mine/{businessListing}/payments/account: create the Stripe account, or reuse it. */
    public function store(BusinessListing $businessListing): JsonResponse
    {
        $this->gate($businessListing);
        $this->accounts->ensureAccount($businessListing);

        return response()->json(['payments' => $this->accounts->ownerPayload($businessListing)]);
    }

    /** POST /businesses/mine/{businessListing}/payments/onboarding-link: a link for the system browser. */
    public function onboardingLink(BusinessListing $businessListing): JsonResponse
    {
        $this->gate($businessListing);

        return response()->json(['onboarding' => $this->accounts->onboardingLink($businessListing)]);
    }

    /** GET /businesses/mine/{businessListing}/payments/payouts */
    public function payouts(BusinessListing $businessListing): JsonResponse
    {
        $this->gate($businessListing);

        return response()->json(['payouts' => $this->accounts->payouts($businessListing)]);
    }

    /**
     * GET /payments/onboarding/{businessListing}/refresh?nonce= (signed). Stripe sends the
     * owner's browser here when an onboarding link expired or was already
     * used: make a new one and go there. No session, so the URL is single
     * use and lives 15 minutes (signature plus a nonce consumed here); used
     * or expired it answers 410 and the owner starts again from the app.
     */
    public function onboardingRefresh(Request $request, BusinessListing $businessListing): Response|RedirectResponse
    {
        abort_unless(Payments::enabled(), 404);

        if (! $this->accounts->consumeRefreshNonce($businessListing, (string) $request->query('nonce', ''))) {
            return response('This link has expired or was already used. Open Gocha and continue setting up payments from there.', 410)
                ->header('Content-Type', 'text/plain; charset=utf-8')
                ->header('Cache-Control', 'no-store');
        }

        try {
            return redirect()->away($this->accounts->onboardingLink($businessListing)['url']);
        } catch (Throwable $e) {
            Log::notice('gocha.payments.onboarding_refresh_failed', ['business_id' => $businessListing->id, 'error' => $e::class]);

            return $this->backToApp($businessListing, 'retry');
        }
    }

    /**
     * GET /payments/onboarding/{businessListing}/return (signed). The owner left Stripe's
     * pages. That proves nothing: read the account again, then send them back
     * to the app, which shows the status it reads from the API.
     */
    public function onboardingReturn(BusinessListing $businessListing): RedirectResponse
    {
        if (Payments::enabled() && ($account = $this->accounts->find($businessListing))) {
            try {
                $this->accounts->sync($account);
            } catch (Throwable $e) {
                Log::notice('gocha.payments.onboarding_return_sync_failed', ['business_id' => $businessListing->id, 'error' => $e::class]);
            }
        }

        return $this->backToApp($businessListing, 'return');
    }

    private function backToApp(BusinessListing $businessListing, string $state): RedirectResponse
    {
        $url = (string) config('payments.onboarding.app_return_url');

        return redirect()->away($url.(str_contains($url, '?') ? '&' : '?').http_build_query([
            'payments' => $state,
            'business' => $businessListing->id,
        ]));
    }

    private function gate(BusinessListing $businessListing): void
    {
        abort_unless(Payments::enabled(), 404);
        $this->authorize('managePayments', $businessListing);
    }
}
