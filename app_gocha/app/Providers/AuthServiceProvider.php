<?php

namespace App\Providers;

// use Illuminate\Support\Facades\Gate;
use App\Models\BusinessListing;
use App\Models\Order;
use App\Models\Reservation;
use App\Policies\BusinessListingPolicy;
use App\Policies\OrderPolicy;
use App\Policies\ReservationPolicy;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;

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
        //
    }
}
