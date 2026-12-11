<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Push\PushTokenRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turning a Gocha user off and on (3-17, admin only). There was no disable
 * mechanism before. A disabled user:
 *
 * - cannot sign in: OTP verify, the review login, an account switch and a
 *   device-token lookup all refuse them (ACCOUNT_DISABLED);
 * - loses every Sanctum token (device tokens included) and push token at once;
 * - is refused on every `auth:sanctum` request, so an app web session that is
 *   still open ends on its next request (Middleware\Authenticate).
 *
 * Their content, chats and businesses stay as they are. A business they own is
 * not suspended by this: that is a separate admin action.
 */
class UserDisableService
{
    public function __construct(
        private readonly ReviewLoginService $reviewLogin,
        private readonly PushTokenRegistry $pushTokens,
    ) {}

    /**
     * @return array{changed: bool, tokensRevoked: int}
     */
    public function disable(User $user, ?User $by, string $reason): array
    {
        if ($by !== null && (int) $by->id === (int) $user->id) {
            throw ValidationException::withMessages(['user' => ['You cannot disable your own account.']]);
        }

        // The Google Play / App Store review sign-in must keep working (CLAUDE.md).
        $reviewEmail = $this->reviewLogin->configuredEmail();
        if ($reviewEmail !== null && $user->email !== null && strtolower((string) $user->email) === $reviewEmail) {
            throw ValidationException::withMessages(['user' => ['This is the store review account. It cannot be disabled here.']]);
        }

        return DB::transaction(function () use ($user, $by, $reason) {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($locked->isDisabled()) {
                return ['changed' => false, 'tokensRevoked' => 0];
            }

            $locked->forceFill([
                'disabled_at' => now(),
                'disabled_by_user_id' => $by?->id,
                'disabled_reason' => $reason,
            ])->save();

            $revoked = $locked->tokens()->delete();
            $this->pushTokens->forgetUser((int) $locked->id);

            return ['changed' => true, 'tokensRevoked' => (int) $revoked];
        });
    }

    /** Signs nobody in: the person signs in again with a code. */
    public function enable(User $user): bool
    {
        return DB::transaction(function () use ($user) {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isDisabled()) {
                return false;
            }

            $locked->forceFill([
                'disabled_at' => null,
                'disabled_by_user_id' => null,
                'disabled_reason' => null,
            ])->save();

            return true;
        });
    }
}
