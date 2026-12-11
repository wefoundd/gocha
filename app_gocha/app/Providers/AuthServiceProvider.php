<?php

namespace App\Providers;

// use Illuminate\Support\Facades\Gate;
use App\Admin\AdminSessionManager;
use App\Models\BusinessListing;
use App\Models\Order;
use App\Models\Reservation;
use App\Policies\BusinessListingPolicy;
use App\Policies\OrderPolicy;
use App\Policies\ReservationPolicy;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Auth;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The model to policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        BusinessListing::class => BusinessListingPolicy::class,
        Order::class => OrderPolicy::class,
        Reservation::class => ReservationPolicy::class,
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        // The `admin` guard: a session guard on the admin session store, so it
        // shares nothing with the `web` guard that Sanctum uses for the app.
        Auth::extend('admin-session', function ($app, string $name, array $config) {
            $guard = new SessionGuard(
                $name,
                Auth::createUserProvider($config['provider'] ?? null),
                $app->make(AdminSessionManager::class)->driver(),
            );

            $guard->setCookieJar($app['cookie']);
            $guard->setDispatcher($app['events']);
            $guard->setRequest($app->refresh('request', $guard, 'setRequest'));

            return $guard;
        });
    }
}
