<?php

namespace App\Admin;

use App\Models\AdminAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Changes to web admin sign-ins, shared by the artisan commands (3-16) and the
 * Admins page (3-17), so both apply the same rules. Callers write the audit
 * row (`cli.*` from artisan, `admins.*` from the web), in the same transaction.
 *
 * Every change here raises `auth_version`, which ends the account's sessions.
 */
class AdminAccountManager
{
    /**
     * New sign-in, or (CLI only) a new password and role for an existing one.
     * Re-enables the account and clears a lock. The authenticator stays.
     *
     * @return array{account: AdminAccount, created: bool, before: ?array{role: string, disabled: bool}}
     */
    public function save(User $user, string $email, string $role, string $password): array
    {
        return DB::transaction(function () use ($user, $email, $role, $password) {
            $account = AdminAccount::query()->where('user_id', $user->id)->lockForUpdate()->first();
            $before = $account ? ['role' => $account->role, 'disabled' => $account->disabled_at !== null] : null;

            $account ??= new AdminAccount(['user_id' => $user->id]);
            $created = ! $account->exists;

            $account->forceFill([
                'email' => $email,
                'role' => $role,
                'password' => $password,
                'password_changed_at' => now(),
                'failed_attempts' => 0,
                'locked_until' => null,
                'disabled_at' => null,
                // Signs out every session that used the old password or role.
                'auth_version' => ($account->auth_version ?? 0) + 1,
            ])->save();

            return ['account' => $account, 'created' => $created, 'before' => $before];
        });
    }

    /** Off signs the person out at once. Returns false when it already was in that state. */
    public function setDisabled(AdminAccount $account, bool $disabled): bool
    {
        return DB::transaction(function () use ($account, $disabled) {
            $locked = AdminAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            if (($locked->disabled_at !== null) === $disabled) {
                return false;
            }

            $locked->forceFill([
                'disabled_at' => $disabled ? now() : null,
                'auth_version' => $locked->auth_version + 1,
            ])->save();
            $account->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }

    /**
     * Removes the authenticator and recovery codes (lost phone). The password
     * alone then starts a new setup at the next sign-in.
     *
     * @return array{two_factor: bool, recovery_codes_left: int} what it was
     */
    public function resetTwoFactor(AdminAccount $account): array
    {
        return DB::transaction(function () use ($account) {
            $locked = AdminAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $before = ['two_factor' => $locked->hasTwoFactor(), 'recovery_codes_left' => $locked->recoveryCodesLeft()];

            $locked->forceFill([
                'totp_secret' => null,
                'totp_confirmed_at' => null,
                'totp_last_step' => null,
                'recovery_codes' => null,
                'failed_attempts' => 0,
                'locked_until' => null,
                'auth_version' => $locked->auth_version + 1,
            ])->save();
            $account->setRawAttributes($locked->getAttributes(), true);

            return $before;
        });
    }
}
