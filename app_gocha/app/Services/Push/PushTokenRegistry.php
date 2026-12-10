<?php

namespace App\Services\Push;

use App\Models\DevicePushToken;
use App\Models\User;
use Illuminate\Http\Request;
use Throwable;

/**
 * The device_push_tokens table: one row per (device, account). Registering,
 * refreshing and every way a row goes away (docs/design/push.md, section 3).
 */
class PushTokenRegistry
{
    public const DEVICE_ID_PATTERN = '/^[A-Za-z0-9._:-]{8,128}$/';

    public const DEVICE_ID_HEADER = 'X-Gocha-Device-Id';

    /**
     * Register this account on this device, or refresh its token, platform,
     * app version and last-seen time. Other accounts on the device keep their
     * own rows.
     */
    public function register(User $user, string $deviceId, string $platform, string $token, ?string $appVersion): DevicePushToken
    {
        $hash = DevicePushToken::hashToken($token);

        DevicePushToken::query()->upsert(
            [[
                'user_id' => $user->id,
                'device_id' => $deviceId,
                'platform' => $platform,
                'token' => $token,
                'token_hash' => $hash,
                'app_version' => $appVersion,
                'last_seen_at' => now(),
            ]],
            ['device_id', 'user_id'],
            ['platform', 'token', 'token_hash', 'app_version', 'last_seen_at', 'updated_at'],
        );

        // The same token under another device id is the same install after its
        // device id was reset: keep one row, or the account is pushed twice.
        DevicePushToken::query()
            ->where('user_id', $user->id)
            ->where('token_hash', $hash)
            ->where('device_id', '!=', $deviceId)
            ->delete();

        return DevicePushToken::query()
            ->where('user_id', $user->id)
            ->where('device_id', $deviceId)
            ->firstOrFail();
    }

    /**
     * Sign-out: the account that is leaving stops receiving pushes on the
     * device the request names. Other accounts on the device are untouched.
     */
    public function forgetOnSignOut(Request $request, ?User $user): void
    {
        try {
            $this->forget($user?->id, $this->deviceIdFrom($request));
        } catch (Throwable $e) {
            // Signing out must never fail because of push bookkeeping.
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
