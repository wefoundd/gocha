<?php

namespace App\Admin;

use App\Models\AdminAccount;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Admin sign-in rules (docs/design/admin.md, "Sign-in"): password, then TOTP
 * or a recovery code, with a lockout that counts every wrong secret.
 *
 * Session keys (all in the admin session, never the app's):
 *   admin.pending    {id, at, av}  password accepted, 2FA still to do
 *   admin.2fa        {id, at, av}  2FA done for this account
 *   admin.started_at / admin.last_seen  for the absolute and idle timeouts
 */
class AdminAuthService
{
    public const PENDING = 'admin.pending';

    public const TWO_FACTOR = 'admin.2fa';

    public const STARTED_AT = 'admin.started_at';

    public const LAST_SEEN = 'admin.last_seen';

    public function __construct(private readonly AdminAudit $audit) {}

    public function findByEmail(string $email): ?AdminAccount
    {
        $email = Str::lower(trim($email));

        return $email === '' ? null : AdminAccount::query()->where('email', $email)->first();
    }

    /**
     * The password step. Returns the account only when the password is right
     * and the account is active and not locked. Callers must not tell the
     * visitor which of those failed.
     */
    public function checkPassword(string $email, string $password): ?AdminAccount
    {
        $account = $this->findByEmail($email);

        if (! $account) {
            // Same work as a real check, so timing does not reveal who is an admin.
            Hash::check($password, $this->dummyHash());

            return null;
        }

        if (! $account->isActive() || $account->isLocked()) {
            Hash::check($password, $this->dummyHash());
            $this->audit->record('auth.login_refused', $account, null, [
                'reason' => $account->isActive() ? 'locked' : 'disabled',
            ], $account);

            return null;
        }

        if (! Hash::check($password, (string) $account->password)) {
            $this->registerFailure($account, 'password');

            return null;
        }

        return $account;
    }

    /** Counts a wrong password or code and locks the account at the limit. */
    public function registerFailure(AdminAccount $account, string $step): void
    {
        $max = max(1, (int) config('admin.login.max_attempts', 5));
        $minutes = max(1, (int) config('admin.login.lockout_minutes', 15));

        $locked = DB::transaction(function () use ($account, $max, $minutes): bool {
            $row = AdminAccount::query()->whereKey($account->getKey())->lockForUpdate()->first();
            if (! $row) {
                return false;
            }

            $attempts = $row->failed_attempts + 1;
            $lock = $attempts >= $max;

            $row->forceFill([
                'failed_attempts' => $lock ? 0 : $attempts,
                'locked_until' => $lock ? now()->addMinutes($minutes) : $row->locked_until,
            ])->save();

            return $lock;
        });

        $account->refresh();

        $this->audit->record('auth.login_failed', $account, null, ['step' => $step], $account);

        if ($locked) {
            $this->audit->record('auth.locked', $account, null, [
                'locked_until' => $account->locked_until,
            ], $account);
        }
    }

    public function beginPending(Request $request, AdminAccount $account): void
    {
        $session = $request->session();
        $session->invalidate();
        $session->put(self::PENDING, [
            'id' => $account->getKey(),
            'at' => now()->getTimestamp(),
            'av' => $account->auth_version,
        ]);
    }

    /** The account that passed the password step in this session, if still valid. */
    public function pendingAccount(Request $request): ?AdminAccount
    {
        $pending = $request->session()->get(self::PENDING);
        if (! is_array($pending) || ! isset($pending['id'], $pending['at'], $pending['av'])) {
            return null;
        }

        $limit = (int) config('admin.session.pending_minutes', 10) * 60;
        if (now()->getTimestamp() - (int) $pending['at'] > $limit) {
            $request->session()->forget(self::PENDING);

            return null;
        }

        $account = AdminAccount::query()->find($pending['id']);
        if (! $account || ! $account->isActive() || $account->isLocked() || $account->auth_version !== (int) $pending['av']) {
            $request->session()->forget(self::PENDING);

            return null;
        }

        return $account;
    }

    /**
     * Checks a TOTP code. A code (time step) is accepted once: the step is
     * stored and only a later one passes.
     */
    public function verifyTotp(AdminAccount $account, string $code, ?string $secret = null): bool
    {
        $secret ??= (string) $account->totp_secret;

        $step = Totp::verify(
            $secret,
            $code,
            (int) config('admin.two_factor.window', 1),
            $account->totp_last_step,
            now()->getTimestamp(),
        );

        if ($step === null) {
            return false;
        }

        // Atomic: of two requests with the same code, one wins.
        $claimed = AdminAccount::query()
            ->whereKey($account->getKey())
            ->where(fn ($q) => $q->whereNull('totp_last_step')->orWhere('totp_last_step', '<', $step))
            ->update(['totp_last_step' => $step]);

        if ($claimed !== 1) {
            return false;
        }

        $account->totp_last_step = $step;
        $account->syncOriginalAttribute('totp_last_step');

        return true;
    }

    /** Uses up one recovery code. Each code works once. */
    public function useRecoveryCode(AdminAccount $account, string $code): bool
    {
        $code = self::normalizeRecoveryCode($code);
        if ($code === '') {
            return false;
        }

        return DB::transaction(function () use ($account, $code): bool {
            $row = AdminAccount::query()->whereKey($account->getKey())->lockForUpdate()->first();
            $hashes = $row?->recovery_codes ?? [];

            foreach ($hashes as $index => $hash) {
                if (is_string($hash) && Hash::check($code, $hash)) {
                    unset($hashes[$index]);
                    $row->forceFill(['recovery_codes' => array_values($hashes)])->save();
                    $account->setRawAttributes($row->getAttributes(), true);

                    return true;
                }
            }

            return false;
        });
    }

    /**
     * Replaces the account's recovery codes. Only hashes are stored; the
     * returned plain codes must be shown once and never kept.
     *
     * @return list<string>
     */
    public function generateRecoveryCodes(AdminAccount $account): array
    {
        $plain = [];
        $count = max(1, (int) config('admin.two_factor.recovery_codes', 8));

        for ($i = 0; $i < $count; $i++) {
            // 50 bits each, shown as XXXXX-XXXXX.
            $raw = Totp::base32Encode(random_bytes(7));
            $plain[] = substr($raw, 0, 5).'-'.substr($raw, 5, 5);
        }

        $account->forceFill([
            'recovery_codes' => array_map(
                fn (string $code) => Hash::make(self::normalizeRecoveryCode($code)),
                $plain,
            ),
        ])->save();

        return $plain;
    }

    public static function normalizeRecoveryCode(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }

    /** Both steps passed: start the signed-in session. */
    public function completeLogin(Request $request, AdminAccount $account, string $method): void
    {
        $session = $request->session();
        $session->forget(self::PENDING);

        Auth::guard('admin')->login($account);
        // login() gives the session a new id, so a pre-login id is useless afterwards.

        $now = now()->getTimestamp();
        $session->put(self::TWO_FACTOR, ['id' => $account->getKey(), 'at' => $now, 'av' => $account->auth_version]);
        $session->put(self::STARTED_AT, $now);
        $session->put(self::LAST_SEEN, $now);

        $account->forceFill([
            'failed_attempts' => 0,
            'locked_until' => null,
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->save();

        $this->audit->record('auth.login', $account, null, ['method' => $method], $account);
    }

    /** True when this session finished 2FA for exactly this account and its current credentials. */
    public function twoFactorPassed(Session $session, AdminAccount $account): bool
    {
        $mark = $session->get(self::TWO_FACTOR);

        return is_array($mark)
            && isset($mark['id'], $mark['av'])
            && (int) $mark['id'] === (int) $account->getKey()
            && (int) $mark['av'] === $account->auth_version
            && $account->hasTwoFactor();
    }

    public function logout(Request $request): void
    {
        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /** Ends every session of the account (they carry the old version). */
    public function bumpAuthVersion(AdminAccount $account): void
    {
        $account->forceFill(['auth_version' => $account->auth_version + 1])->save();
    }

    private function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make(Str::random(40));
    }
}
