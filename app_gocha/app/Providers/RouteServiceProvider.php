<?php

namespace App\Providers;

use App\Admin\AdminAuthService;
use App\Services\Auth\OtpResendCooldown;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Signed media URLs: one chat screen can request dozens of files at once.
        RateLimiter::for('media', function (Request $request) {
            return Limit::perMinute(600)->by($request->ip());
        });

        RateLimiter::for('otp-request', function (Request $request) {
            $channel = strtolower((string) $request->input('channel', 'email'));
            $identifier = strtolower((string) $request->input('identifier', $request->input('email', '')));
            $cooldown = app(OtpResendCooldown::class);

            if ($identifier !== '' && $cooldown->isActive($channel, $identifier)) {
                return [];
            }

            $limits = [];
            if ($identifier !== '') {
                $limits[] = Limit::perMinute((int) config('gocha.auth.otp_request_per_email_per_minute', 10))
                    ->by($channel.':'.$identifier);
            }

            $limits[] = Limit::perMinute((int) config('gocha.auth.otp_request_per_ip_per_minute', 40))
                ->by($request->ip());

            return $limits;
        });

        // Business photo changes (3-07): upload, import, reorder, cover, delete.
        RateLimiter::for('business-photos', function (Request $request) {
            return Limit::perMinute(30)->by('business-photos:'.($request->user()?->id ?: $request->ip()));
        });

        // 4-06: dismissing Catch Up items and undoing it.
        RateLimiter::for('catch-up-dismiss', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('gocha.attention.dismiss_per_minute', 60)))
                ->by('catch-up-dismiss:'.($request->user()?->id ?: $request->ip()));
        });

        // 4-07: reading (which may make) and hiding suggested replies.
        RateLimiter::for('suggested-replies', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('gocha.suggested_replies.per_minute', 30)))
                ->by('suggested-replies:'.($request->user()?->id ?: $request->ip()));
        });

        RateLimiter::for('otp-verify', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        RateLimiter::for('review-login', function (Request $request) {
            return Limit::perMinute(20)->by($request->ip());
        });

        // Keyed by the token itself: several devices of one user, or several
        // accounts on one device, must not eat each other's allowance.
        RateLimiter::for('token-rotate', function (Request $request) {
            $bearer = (string) $request->bearerToken();

            return Limit::perMinute((int) config('gocha.auth.device_tokens.rotate_per_minute', 12))
                ->by($bearer !== '' ? 'token:'.hash('sha256', $bearer) : 'ip:'.$request->ip());
        });

        // Every call mints a credential, so it gets its own, tighter limit.
        RateLimiter::for('device-token-issue', function (Request $request) {
            return Limit::perMinute((int) config('gocha.auth.device_tokens.issue_per_minute', 20))
                ->by($request->user()?->id ?: $request->ip());
        });

        // Calls (docs/design/calls-backend.md). These routes are outside the shared
        // `api` limit: a chat that polls must never use up the budget a user needs
        // to answer or hang up.
        RateLimiter::for('calls-start', function (Request $request) {
            return Limit::perMinute((int) config('gocha.calls.start_per_minute', 10))
                ->by('calls-start:'.($request->user()?->id ?: $request->ip()));
        });

        RateLimiter::for('calls-signal', function (Request $request) {
            return Limit::perMinute((int) config('gocha.calls.signal_per_minute', 120))
                ->by('calls-signal:'.($request->user()?->id ?: $request->ip()));
        });

        // Reads (active call, history, one call) have their own budget, so a client
        // that polls cannot use up what it needs to accept or hang up.
        RateLimiter::for('calls-read', function (Request $request) {
            return Limit::perMinute((int) config('gocha.calls.read_per_minute', 120))
                ->by('calls-read:'.($request->user()?->id ?: $request->ip()));
        });

        // Creating an order or reservation holds stock or a slot (3-10).
        RateLimiter::for('orders-create', function (Request $request) {
            return Limit::perMinute((int) config('orders.create_per_minute', 10))
                ->by('orders-create:'.($request->user()?->id ?: $request->ip()));
        });

        // Starting a payment calls Stripe (3-14).
        RateLimiter::for('payments-start', function (Request $request) {
            return Limit::perMinute((int) config('payments.start_per_minute', 20))
                ->by('payments-start:'.($request->user()?->id ?: $request->ip()));
        });

        // Stripe posts from its own addresses, in bursts. The signature is the
        // real gate; this only stops a flood.
        RateLimiter::for('stripe-webhook', function (Request $request) {
            return Limit::perMinute(6000)->by('stripe-webhook:'.$request->ip());
        });

        // The call service posts from a few addresses, several events per call.
        // The signature is the real gate; this only stops a flood.
        RateLimiter::for('calls-webhook', function (Request $request) {
            return Limit::perMinute((int) config('gocha.calls.webhook_per_minute', 6000))
                ->by('calls-webhook:'.$request->ip());
        });

        // Web admin sign-in (docs/design/admin.md). The account lockout is the
        // main defence; these only slow a flood down.
        RateLimiter::for('admin-login', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email', '')));

            return [
                Limit::perMinute((int) config('admin.login.per_ip_per_minute', 10))
                    ->by('admin-login:ip:'.$request->ip()),
                Limit::perMinute((int) config('admin.login.per_email_per_minute', 5))
                    ->by('admin-login:email:'.hash('sha256', $email)),
            ];
        });

        // Per address and per account that passed the password step, so
        // several addresses cannot share one account's code guesses.
        RateLimiter::for('admin-2fa', function (Request $request) {
            $pending = $request->hasSession() ? $request->session()->get(AdminAuthService::PENDING) : null;
            $accountId = is_array($pending) ? (string) ($pending['id'] ?? '') : '';

            return [
                Limit::perMinute((int) config('admin.login.two_factor_per_minute', 10))
                    ->by('admin-2fa:ip:'.$request->ip()),
                Limit::perMinute((int) config('admin.login.two_factor_per_account_per_minute', 10))
                    ->by('admin-2fa:account:'.($accountId !== '' ? $accountId : 'none:'.$request->ip())),
            ];
        });

        // Current password / code checks of a signed-in admin (account page).
        RateLimiter::for('admin-reauth', function (Request $request) {
            $id = $request->user('admin')?->getAuthIdentifier();

            return Limit::perMinute((int) config('admin.reauth.per_minute', 5))
                ->by('admin-reauth:'.($id !== null ? 'account:'.$id : 'ip:'.$request->ip()));
        });

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));

            // Web admin: own middleware group, never the app's `web` session.
            Route::middleware('admin.web')
                ->prefix('admin')
                ->name('admin.')
                ->group(base_path('routes/admin.php'));
        });
    }
}
