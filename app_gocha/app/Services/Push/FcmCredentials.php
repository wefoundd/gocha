<?php

namespace App\Services\Push;

use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * The Firebase service account: reads it from config and trades it for a
 * short-lived OAuth access token (signed by google/auth), kept in the cache
 * until shortly before it expires.
 */
class FcmCredentials
{
    public const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const CACHE_KEY = 'gocha.push.fcm_access_token';

    /** @var array<string, mixed>|null|false false = not read yet */
    private array|null|false $json = false;

    public function isConfigured(): bool
    {
        return $this->serviceAccount() !== null && $this->projectId() !== '';
    }

    public function projectId(): string
    {
        $fromConfig = trim((string) config('gocha.firebase.project_id'));

        return $fromConfig !== '' ? $fromConfig : trim((string) ($this->serviceAccount()['project_id'] ?? ''));
    }

    public function accessToken(): string
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $account = $this->serviceAccount();
        if ($account === null) {
            throw new RuntimeException('FCM service account is not configured.');
        }

        try {
            $token = (new ServiceAccountCredentials(self::SCOPE, $account))->fetchAuthToken($this->httpHandler());
        } catch (Throwable $e) {
            // The cause can quote the key file; keep it out of logs and failed_jobs.
            throw new RuntimeException('FCM access token request failed ('.$e::class.').');
        }

        $accessToken = is_array($token) ? ($token['access_token'] ?? null) : null;
        if (! is_string($accessToken) || $accessToken === '') {
            throw new RuntimeException('FCM access token request was refused.');
        }

        $lifetime = max(60, (int) ($token['expires_in'] ?? 3600) - 300);
        Cache::put(self::CACHE_KEY, $accessToken, $lifetime);

        return $accessToken;
    }

    /** After a 401 from FCM: the next send asks for a new token. */
    public function forgetAccessToken(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * FIREBASE_SERVICE_ACCOUNT_JSON as a file path, base64 of the file, or the
     * JSON itself.
     *
     * @return array<string, mixed>|null
     */
    private function serviceAccount(): ?array
    {
        if ($this->json !== false) {
            return $this->json;
        }

        $value = trim((string) config('gocha.push.service_account_json'));
        $raw = null;
        if ($value !== '') {
            if (str_starts_with($value, '{')) {
                $raw = $value;
            } elseif (is_file($value) && is_readable($value)) {
                $raw = (string) file_get_contents($value);
            } else {
                $decoded = base64_decode($value, true);
                $raw = $decoded === false ? null : $decoded;
            }
        }

        $json = is_string($raw) ? json_decode($raw, true) : null;
        $valid = is_array($json)
            && is_string($json['client_email'] ?? null) && $json['client_email'] !== ''
            && is_string($json['private_key'] ?? null) && $json['private_key'] !== '';

        return $this->json = $valid ? $json : null;
    }

    /**
     * google/auth sends its token request through Laravel's HTTP client, so
     * timeouts and Http::fake apply to it like to every other call.
     */
    private function httpHandler(): callable
    {
        return function (RequestInterface $request): ResponseInterface {
            return Http::connectTimeout((int) config('gocha.push.connect_timeout', 5))
                ->timeout((int) config('gocha.push.timeout', 10))
                ->withBody((string) $request->getBody(), $request->getHeaderLine('Content-Type') ?: 'application/x-www-form-urlencoded')
                ->send($request->getMethod(), (string) $request->getUri())
                ->toPsrResponse();
        };
    }
}
