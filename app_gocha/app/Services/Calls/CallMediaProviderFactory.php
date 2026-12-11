<?php

namespace App\Services\Calls;

use Illuminate\Support\Facades\Log;

/**
 * Picks the CallMediaProvider from config (`gocha.calls.provider`). A provider
 * that is named but not fully configured falls back to the null provider, so
 * a half-set .env never produces tokens signed with an empty secret.
 */
class CallMediaProviderFactory
{
    public static function make(): CallMediaProvider
    {
        $name = strtolower(trim((string) config('gocha.calls.provider', NullMediaProvider::NAME)));

        if ($name !== LiveKitMediaProvider::NAME) {
            return new NullMediaProvider;
        }

        $url = trim((string) config('gocha.calls.livekit.url'));
        $key = trim((string) config('gocha.calls.livekit.api_key'));
        $secret = (string) config('gocha.calls.livekit.api_secret');

        $refusal = match (true) {
            $url === '' => 'LIVEKIT_URL is empty',
            $key === '' => 'LIVEKIT_API_KEY is empty',
            strlen($secret) < LiveKitMediaProvider::MIN_SECRET_LENGTH => 'LIVEKIT_API_SECRET is missing or shorter than '.LiveKitMediaProvider::MIN_SECRET_LENGTH.' characters',
            default => null,
        };

        if ($refusal !== null) {
            Log::warning('gocha.calls.livekit_refused', ['reason' => $refusal]);

            return new NullMediaProvider;
        }

        return new LiveKitMediaProvider($url, $key, $secret);
    }
}
