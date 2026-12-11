<?php

namespace App\Providers;

use App\Admin\AdminAudit;
use App\Admin\AdminSessionManager;
use App\Services\Calls\CallMediaProvider;
use App\Services\Calls\CallMediaProviderFactory;
use App\Services\Calls\CallRealtime;
use App\Services\Chat\ChatRealtime;
use App\Services\Chat\MessageSequencer;
use App\Services\Push\PushSender;
use App\Services\Push\PushSenderFactory;
use App\Services\WebsiteReader\DnsHostResolver;
use App\Services\WebsiteReader\HostResolver;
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
        $this->app->scoped(CallRealtime::class);

        // fcm, log or null, from config (docs/design/push.md). Never fcm outside production.
        $this->app->singleton(PushSender::class, fn () => PushSenderFactory::make());

        // Website reader (3-04): the real DNS lookup; tests bind a fake.
        $this->app->bind(HostResolver::class, DnsHostResolver::class);

        // Web admin (docs/design/admin.md): one admin session store per process.
        $this->app->singleton(AdminSessionManager::class);
        $this->app->singleton(AdminAudit::class);

        // livekit or null, from config (docs/design/calls-backend.md).
        $this->app->singleton(CallMediaProvider::class, fn () => CallMediaProviderFactory::make());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
