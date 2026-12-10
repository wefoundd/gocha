<?php

namespace App\Services\Push;

use App\Models\DevicePushToken;
use App\Models\User;
use App\Services\Auth\DeviceTokenService;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * The device_push_tokens table: one row per (device, account). Registering,
 * refreshing and every way a row goes away (docs/design/push.md, section 3).
 */
class PushTokenRegistry
{
    public const DEVICE_ID_PATTERN = '/^[A-Za-z0-9._:-]{8,128}$/';

    public const DEVICE_ID_HEADER = 'X-Gocha-Device-Id';

    public const MAX_DEVICES_PER_USER = 20;

    /**
     * Register this account on this device, or refresh its token, platform,
     * app version and last-seen time. Other accounts on the device keep their
     * own rows.
     *
     * @param  int|null  $accessTokenId  the Sanctum token of the session that registers, when it has one
     */
    public function register(User $user, string $deviceId, string $platform, string $token, ?string $appVersion, ?int $accessTokenId = null): DevicePushToken
    {
        $hash = DevicePushToken::hashToken($token);

        DevicePushToken::query()->upsert(
            [[
                'user_id' => $user->id,
                'personal_access_token_id' => $accessTokenId,
                'device_id' => $deviceId,
                'platform' => $platform,
                'token' => $token,
                'token_hash' => $hash,
                'app_version' => $appVersion,
                'last_seen_at' => now(),
            ]],
            ['device_id', 'user_id'],
            ['personal_access_token_id', 'platform', 'token', 'token_hash', 'app_version', 'last_seen_at', 'updated_at'],
        );

        // One token is one install. The same token under another device id means
        // the app data was wiped (new device id, same token): whoever was signed in
        // before is gone from that install, so every such row goes, for all accounts.
        // Otherwise their notifications would reach the person using the device now.
        DevicePushToken::query()
            ->where('token_hash', $hash)
            ->where('device_id', '!=', $deviceId)
            ->delete();

        $this->evictOldest($user, $deviceId);

        return DevicePushToken::query()
            ->where('user_id', $user->id)
            ->where('device_id', $deviceId)
            ->firstOrFail();
    }

    /** An account keeps at most MAX_DEVICES_PER_USER rows; the longest unseen go first. */
    private function evictOldest(User $user, string $keepDeviceId): void
    {
        $excess = DevicePushToken::query()->where('user_id', $user->id)->count() - self::MAX_DEVICES_PER_USER;
        if ($excess <= 0) {
            return;
        }

        $ids = DevicePushToken::query()
            ->where('user_id', $user->id)
            ->where('device_id', '!=', $keepDeviceId)
            ->orderBy('last_seen_at')
            ->orderBy('id')
            ->limit($excess)
            ->pluck('id');

        DevicePushToken::query()->whereIn('id', $ids->all())->delete();
    }

    /** The Sanctum token a request is signed in with; null for a web cookie session. */
    public function accessTokenIdFrom(Request $request): ?int
    {
        $token = $request->user()?->currentAccessToken();

        return $token instanceof PersonalAccessToken ? (int) $token->getKey() : null;
    }

    /**
     * Token rotation and account switch: the successor token takes over the
     * push rows of the token it replaces, so they are not deleted with it.
     * Never fails the authentication that triggered it.
     */
    public function carryOver(int $fromAccessTokenId, PersonalAccessToken $to): void
    {
        try {
            DevicePushToken::query()
                ->where('personal_access_token_id', $fromAccessTokenId)
                ->where('user_id', $to->tokenable_id)
                ->update(['personal_access_token_id' => $to->getKey()]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Sign-out. Rows registered with the bearer token are deleted with it by
     * the database (foreign key). This covers what that cannot: a web cookie
     * session, or a row registered under an earlier token, for the device the
     * request names. Reads only, and never fails the sign-out.
     */
    public function forgetOnSignOut(Request $request): void
    {
        try {
            $deviceId = $this->deviceIdFrom($request);
            if ($deviceId === null) {
                return;
            }

            $user = app(DeviceTokenService::class)->findValid($request->bearerToken())?->tokenable ?? $request->user();
            $this->forget($user?->id, $deviceId);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** forget() for callers whose own work must not fail because of push bookkeeping. */
    public function forgetQuietly(?int $userId, ?string $deviceId): void
    {
        try {
            $this->forget($userId, $deviceId);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** This account stops receiving pushes on this device. */
    public function forget(?int $userId, ?string $deviceId): void
    {
        if ($userId === null || $deviceId === null) {
            return;
        }

        DevicePushToken::query()
            ->where('user_id', $userId)
            ->where('device_id', $deviceId)
            ->delete();
    }

    /** Account deletion: the account stops receiving pushes everywhere. */
    public function forgetUser(int $userId): void
    {
        DevicePushToken::query()->where('user_id', $userId)->delete();
    }

    /**
     * FCM said the token is dead: it is dead for every account that used it.
     *
     * @param  list<string>  $tokens
     */
    public function pruneTokens(array $tokens): int
    {
        if ($tokens === []) {
            return 0;
        }

        return DevicePushToken::query()
            ->whereIn('token_hash', array_map([DevicePushToken::class, 'hashToken'], array_values(array_unique($tokens))))
            ->delete();
    }

    /**
     * The device a request comes from: `deviceId` in the body or query, else
     * the X-Gocha-Device-Id header. Null when absent or malformed.
     */
    public function deviceIdFrom(Request $request): ?string
    {
        foreach ([$request->input('deviceId'), $request->header(self::DEVICE_ID_HEADER)] as $candidate) {
            if (is_string($candidate) && preg_match(self::DEVICE_ID_PATTERN, $candidate) === 1) {
                return $candidate;
            }
        }

        return null;
    }
}
