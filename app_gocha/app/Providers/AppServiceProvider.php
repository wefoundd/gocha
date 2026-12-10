<?php

namespace App\Providers;

use App\Services\Chat\ChatRealtime;
use App\Services\Chat\MessageSequencer;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One instance per request or job: both keep short-lived state.
        $this->app->scoped(ChatRealtime::class);
        $this->app->scoped(MessageSequencer::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
