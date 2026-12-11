<?php

namespace App\Providers;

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

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}
