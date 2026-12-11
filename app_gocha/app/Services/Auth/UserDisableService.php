<?php

namespace App\Services\Auth;

use App\Admin\AdminAccountManager;
use App\Admin\AdminAudit;
use App\Models\AdminAccount;
use App\Models\User;
use App\Services\Calls\CallService;
use App\Services\Push\PushTokenRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Turning a Gocha user off and on (3-17, admin only). There was no disable
 * mechanism before. A disabled user:
 *
 * - cannot sign in: OTP verify, the review login, an account switch and a
 *   device-token lookup all refuse them (ACCOUNT_DISABLED);
 * - loses every Sanctum token (device tokens included) and push token at once;
 * - is refused on every `auth:sanctum` request, so an app web session that is
 *   still open ends on its next request (Middleware\Authenticate);
 * - loses their web admin sign-in, if they have one: it is turned off through
 *   AdminAccountManager and audited `admins.disabled` in the same transaction
 *   (AdminAccount::isActive() also refuses a disabled user, so a live /admin
 *   session ends at its next page). Enabling the user does not turn it back on;
 * - receives no more realtime events (ChatRealtime / CallRealtime drop disabled
 *   recipients) and leaves every call they are in, after the commit.
 *
 * Their content, chats and businesses stay as they are. A business they own is
 * not suspended by this: that is a separate admin action.
 */
class UserDisableService
{
    public function __construct(
        private readonly ReviewLoginService $reviewLogin,
        private readonly PushTokenRegistry $pushTokens,
        private readonly AdminAccountManager $adminAccounts,
        private readonly AdminAudit $audit,
        private readonly CallService $calls,
    ) {}

    /**
     * Callers wrap this in their own transaction with their audit row; the
     * admin sign-in change and its audit row are written inside it.
     *
     * @return array{changed: bool, tokensRevoked: int, adminSignInDisabled: bool}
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

            // Also when the user was already disabled, so an older disable is repaired.
            $adminSignInDisabled = $this->disableAdminSignIn($locked);

            if ($locked->isDisabled()) {
                return ['changed' => false, 'tokensRevoked' => 0, 'adminSignInDisabled' => $adminSignInDisabled];
            }

            $locked->forceFill([
                'disabled_at' => now(),
                'disabled_by_user_id' => $by?->id,
                'disabled_reason' => $reason,
            ])->save();

            $revoked = $locked->tokens()->delete();
            $this->pushTokens->forgetUser((int) $locked->id);

            // Out of every call, once the disable is committed. Ending a call
            // deletes its room (1:1) or removes them from it (group), so their
            // media stops too. A failure here never undoes the disable.
            $userId = (int) $locked->id;
            DB::afterCommit(function () use ($userId) {
                try {
                    $this->calls->endForDisabledUser($userId);
                } catch (Throwable $e) {
                    report($e);
                }
            });

            return ['changed' => true, 'tokensRevoked' => (int) $revoked, 'adminSignInDisabled' => $adminSignInDisabled];
        });
    }

    /**
     * Signs nobody in: the person signs in again with a code. Never on
     * yourself. Their web admin sign-in stays off until an admin turns it on
     * (Admins page or gocha:admin-disable --enable).
     */
    public function enable(User $user, ?User $by = null): bool
    {
        if ($by !== null && (int) $by->id === (int) $user->id) {
            throw ValidationException::withMessages(['user' => ['You cannot enable your own account.']]);
        }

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

    /** Turns off the user's web admin sign-in, if any, with its audit row. */
    private function disableAdminSignIn(User $user): bool
    {
        $account = AdminAccount::query()->where('user_id', $user->id)->first();
        if ($account === null || ! $this->adminAccounts->setDisabled($account, true)) {
            return false;
        }

        $this->audit->record('admins.disabled', $account, ['disabled' => false], [
            'disabled' => true,
            'changed' => true,
            'because' => 'user_disabled',
            'user_id' => (int) $user->id,
        ]);

        return true;
    }
}
