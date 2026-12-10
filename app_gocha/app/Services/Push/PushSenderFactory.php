<?php

namespace App\Services\Push;

use Illuminate\Support\Facades\Log;

/**
 * Picks the PushSender from config. Real pushes need all of: the kill switch
 * on, the fcm driver, APP_ENV=production, APP_URL on the production host and
 * a service account. Anything less sends nothing, so staging, which holds a
 * copy of real users and their tokens, cannot push even with a copied .env.
 */
class PushSenderFactory
{
    public static function make(): PushSender
    {
        if (! config('gocha.push.enabled')) {
            return new NullPushSender;
        }

        $driver = strtolower(trim((string) config('gocha.push.driver', 'null')));

        if ($driver === 'log') {
            return new LogPushSender;
        }

        if ($driver !== 'fcm') {
            return new NullPushSender;
        }

        $credentials = app(FcmCredentials::class);
        $refusal = match (true) {
            ! app()->environment('production') => 'not the production environment',
            ! self::onProductionHost() => 'APP_URL is not the production host',
            ! $credentials->isConfigured() => 'no service account or project id',
            default => null,
        };

        if ($refusal !== null) {
            Log::warning('gocha.push.fcm_refused', ['reason' => $refusal]);

            return new NullPushSender;
        }

        return new FcmPushSender($credentials);
    }

    private static function onProductionHost(): bool
    {
        $expected = strtolower(trim((string) config('gocha.push.production_host')));
        $actual = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return $expected !== '' && $actual === $expected;
    }
}
