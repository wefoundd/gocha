<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class BroadcastServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // POST /api/broadcasting/auth. Under /api because nginx only sends /api and
        // /sanctum to Laravel, and token-authenticated like the rest of the API.
        // It has its own rate limit so reconnects never eat the API budget.
        RateLimiter::for('broadcasting-auth', function (Request $request) {
            return Limit::perMinute(120)->by($request->user()?->id ?: $request->ip());
        });

        Broadcast::routes([
            'prefix' => 'api',
            'middleware' => [SubstituteBindings::class, 'auth:sanctum', 'throttle:broadcasting-auth'],
        ]);

        require base_path('routes/channels.php');
    }
}
