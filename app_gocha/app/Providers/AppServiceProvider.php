<?php

namespace App\Providers;

use App\Admin\AdminAudit;
use App\Admin\AdminSessionManager;
use App\Services\Calls\CallMediaProvider;
use App\Services\Calls\CallMediaProviderFactory;
use App\Services\Calls\CallRealtime;
use App\Services\Chat\ChatRealtime;
use App\Services\Chat\MessageSequencer;
use App\Services\Payments\StripeGateway;
use App\Services\Payments\StripeSdkGateway;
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

        // Retrieval (4-03): where embeddings are kept, from gocha.ai_retrieval.store.
        $this->app->bind(\App\Services\Ai\Retrieval\VectorStore::class, fn () => \App\Services\Ai\Retrieval\VectorStoreFactory::make());

        // Catch Up items (4-05): the source named by gocha.catch_up.item_source, the briefs by default.
        $this->app->bind(\App\Services\CatchUp\Items\CatchUpItemSource::class, function ($app) {
            $source = $app->make((string) config('gocha.catch_up.item_source', \App\Services\CatchUp\Items\BriefItemSource::class));

            return $source instanceof \App\Services\CatchUp\Items\CatchUpItemSource ? $source : $app->make(\App\Services\CatchUp\Items\BriefItemSource::class);
        });

        // Stripe (3-14): every Stripe call goes through this; tests bind a fake.
        // Built only when first used, so a server without keys still boots.
        $this->app->singleton(StripeGateway::class, function () {
            $curl = new \Stripe\HttpClient\CurlClient();
            $curl->setTimeout((int) config('payments.stripe.timeout_seconds', 20));
            $curl->setConnectTimeout(10);
            \Stripe\ApiRequestor::setHttpClient($curl);

            return new StripeSdkGateway(
                (string) config('payments.stripe.secret_key'),
                (string) config('payments.stripe.api_version'),
                (string) config('payments.stripe.account_api'),
                (int) config('payments.stripe.max_network_retries', 2),
            );
        });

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
