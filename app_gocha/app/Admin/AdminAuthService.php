<?php

namespace App\Admin;

use App\Models\AdminAccount;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Admin sign-in rules (docs/design/admin.md, "Sign-in"): password, then TOTP
 * or a recovery code, with a lockout that counts every wrong secret.
 *
 * Session keys (all in the admin session, never the app's):
 *   admin.pending    {id, at, av}  password accepted, 2FA still to do
 *   admin.totp_candidate {id, secret}  first sign-in only: the authenticator key
 *                    being set up (encrypted). Written to the account only
 *                    when a code from it is confirmed.
 *   admin.reauth_failures  wrong current password / code on the account page
 *   admin.2fa        {id, at, av}  2FA done for this account
 *   admin.started_at / admin.last_seen  for the absolute and idle timeouts
 */
class AdminAuthService
{
    public const PENDING = 'admin.pending';

    public const TWO_FACTOR = 'admin.2fa';

    public const STARTED_AT = 'admin.started_at';

    public const LAST_SEEN = 'admin.last_seen';

    public const TOTP_CANDIDATE = 'admin.totp_candidate';

    public const REAUTH_FAILURES = 'admin.reauth_failures';

    /** attempt() results. */
    public const OK = 'ok';

    public const FAILED = 'failed';

    /** Locked or disabled: before the check, or by this failure. */
    public const LOCKED = 'locked';

    /**
     * A bcrypt hash of 32 random bytes that were thrown away, at the production cost
     * (config/hashing.php: BCRYPT_ROUNDS, default 12). Checked for unknown,
     * disabled and locked emails so every refusal costs one Hash::check, the
     * same as a real wrong password; the result is never used. Precomputed:
     * a Hash::make per request would cost twice as much and give it away.
     * If BCRYPT_ROUNDS changes, replace it with Hash::make(Str::random(40)) at the new cost.
     */
    public const DUMMY_HASH = '$2y$12$YKDSOK2n1JDIzDVhiFmjP.QH8FF2CFpnco8sREN2nu6hlECj8otYW';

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
            // One Hash::check on every path, so timing does not reveal who is an admin.
            Hash::check($password, self::DUMMY_HASH);

            return null;
        }

        $result = $this->attempt(
            $account,
            'password',
            fn (AdminAccount $row) => Hash::check($password, (string) $row->password),
            fn () => Hash::check($password, self::DUMMY_HASH),
        );

        if ($result !== self::OK) {
            return null;
        }

        $this->audit->record('auth.password_ok', $account, null, null, $account);

        return $account;
    }

    /**
     * One secret check (password, code or recovery code) under a row lock on
     * the account, so the lock state is read, the secret checked and a
     * failure counted as one step: parallel guesses queue up and see the
     * count of the ones before them. $account is refreshed afterwards.
     *
     * @param  Closure(AdminAccount): bool  $check  gets the locked, fresh row
     * @param  (Closure(): mixed)|null  $whenRefused  runs instead of $check on a locked or disabled account
     * @return string self::OK, self::FAILED or self::LOCKED
     */
    public function attempt(AdminAccount $account, string $step, Closure $check, ?Closure $whenRefused = null): string
    {
        $max = max(1, (int) config('admin.login.max_attempts', 5));
        $minutes = max(1, (int) config('admin.login.lockout_minutes', 15));

        [$result, $refused] = DB::transaction(function () use ($account, $check, $whenRefused, $max, $minutes): array {
            $row = AdminAccount::query()->whereKey($account->getKey())->lockForUpdate()->first();

            if (! $row || ! $row->isActive() || $row->isLocked()) {
                if ($whenRefused) {
                    $whenRefused();
                }

                return [self::LOCKED, $row ? ($row->isActive() ? 'locked' : 'disabled') : 'gone'];
            }

            if ($check($row)) {
                return [self::OK, null];
            }

            $attempts = $row->failed_attempts + 1;
            $lock = $attempts >= $max;

            $row->forceFill([
                'failed_attempts' => $lock ? 0 : $attempts,
                'locked_until' => $lock ? now()->addMinutes($minutes) : $row->locked_until,
            ])->save();

            return [$lock ? self::LOCKED : self::FAILED, null];
        });

        if ($refused === 'gone') {
            return $result;
        }

        $account->refresh();

        if ($refused !== null) {
            $this->audit->record('auth.login_refused', $account, null, ['reason' => $refused, 'step' => $step], $account);
        } elseif ($result !== self::OK) {
            $this->audit->record('auth.login_failed', $account, null, ['step' => $step], $account);

            if ($result === self::LOCKED) {
                $this->audit->record('auth.locked', $account, null, [
                    'locked_until' => $account->locked_until,
                ], $account);
            }
        }

        return $result;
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
     * The authenticator key being set up in this pending session. Kept only
     * in the session (encrypted), created on first use, so every pending
     * session gets its own and nothing is stored on the account before a
     * code confirms it ({@see self::confirmEnrolment()}).
     */
    public function enrolmentSecret(Request $request, AdminAccount $account, bool $create = true): ?string
    {
        $session = $request->session();
        $candidate = $session->get(self::TOTP_CANDIDATE);

        if (is_array($candidate) && (int) ($candidate['id'] ?? 0) === (int) $account->getKey() && is_string($candidate['secret'] ?? null)) {
            try {
                return Crypt::decryptString($candidate['secret']);
            } catch (DecryptException) {
                // Fall through: a new key.
            }
        }

        if (! $create) {
            return null;
        }

        $secret = Totp::generateSecret();
        $session->put(self::TOTP_CANDIDATE, ['id' => $account->getKey(), 'secret' => Crypt::encryptString($secret)]);

        return $secret;
    }

    /**
     * First sign-in: stores the key and marks it confirmed, only when the
     * code comes from that key. Call inside attempt() (row locked); refuses
     * an account that already has a confirmed authenticator, so a second
     * pending session cannot replace it.
     */
    public function confirmEnrolment(AdminAccount $row, string $secret, string $code): bool
    {
        if ($row->hasTwoFactor()) {
            return false;
        }

        $step = Totp::verify($secret, $code, (int) config('admin.two_factor.window', 1), null, now()->getTimestamp());
        if ($step === null) {
            return false;
        }

        $row->forceFill([
            'totp_secret' => $secret,
            'totp_confirmed_at' => now(),
            'totp_last_step' => $step,
        ])->save();

        return true;
    }

    /**
     * Checks a TOTP code against the account's confirmed key. A code (time
     * step) is accepted once: the step is stored and only a later one passes.
     */
    public function verifyTotp(AdminAccount $account, string $code): bool
    {
        $secret = (string) $account->totp_secret;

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
        $session->forget([self::PENDING, self::TOTP_CANDIDATE, self::REAUTH_FAILURES]);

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

    /**
     * A wrong current password or code on the account page of a signed-in
     * session. Counted in the session; at the limit the session is signed
     * out. Returns true when it was.
     */
    public function registerReauthFailure(Request $request, AdminAccount $account, string $action, string $reason): bool
    {
        $max = max(1, (int) config('admin.reauth.max_failures', 3));
        $failures = (int) $request->session()->get(self::REAUTH_FAILURES, 0) + 1;

        $this->audit->record($action, $account, null, ['reason' => $reason, 'failures' => $failures], $account);

        if ($failures < $max) {
            $request->session()->put(self::REAUTH_FAILURES, $failures);

            return false;
        }

        $this->audit->record('account.reauth_locked', $account, null, ['reason' => $reason, 'failures' => $failures], $account);
        $this->logout($request);

        return true;
    }

    public function clearReauthFailures(Request $request): void
    {
        $request->session()->forget(self::REAUTH_FAILURES);
    }
}
