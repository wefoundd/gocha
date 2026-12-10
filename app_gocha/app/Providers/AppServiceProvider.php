<?php

namespace App\Providers;

use App\Services\Chat\ChatRealtime;
use App\Services\Chat\MessageSequencer;
use App\Services\Push\PushSender;
use App\Services\Push\PushSenderFactory;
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

        // fcm, log or null, from config (docs/design/push.md). Never fcm outside production.
        $this->app->singleton(PushSender::class, fn () => PushSenderFactory::make());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
