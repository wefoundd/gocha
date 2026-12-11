<?php

namespace Tests\Feature\Admin;

use App\Admin\AdminAuthService;
use App\Admin\Totp;
use App\Http\Controllers\Admin\AccountController;
use App\Models\AdminAccount;
use App\Models\AdminAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Support\ActsAsAdmin;
use Tests\TestCase;

/**
 * Fixes from the PR #99 security review: the setup key lives in the pending
 * session until confirmed, one Hash::check on every refused password, the
 * lockout counted under a row lock, the 2FA limiter per account, and the
 * re-checks on the account page.
 */
class AdminAuthHardeningTest extends TestCase
{
    use ActsAsAdmin, RefreshDatabase;

    private function passwordStep(AdminAccount $account, ?string $password = null): TestResponse
    {
        return $this->adminPost('/admin/login', [
            'email' => $account->email,
            'password' => $password ?? self::ADMIN_PASSWORD,
        ]);
    }

    private function setupKey(): string
    {
        $page = $this->adminGet('/admin/two-factor')->assertOk()->assertSee('Set up two-step sign-in');
        $this->assertSame(1, preg_match('/[?&]secret=([A-Z2-7]+)/', (string) $page->getContent(), $match));

        return $match[1];
    }

    private static function codeFor(string $secret): string
    {
        return Totp::codeAt($secret, Totp::currentStep(now()->getTimestamp()));
    }

    private function assertNothingEnrolled(AdminAccount $account): void
    {
        $account->refresh();
        $this->assertNull($account->totp_secret);
        $this->assertNull($account->totp_confirmed_at);
        $this->assertNull($account->totp_last_step);
        $this->assertSame([], $account->recovery_codes ?? []);
    }

    // --- 2. setup key only in the pending session ------------------------------------------

    public function test_each_pending_session_gets_its_own_key_and_nothing_is_stored_before_confirmation(): void
    {
        $account = $this->makeAdmin('admin', twoFactor: false);

        // Session A.
        $this->passwordStep($account)->assertRedirect('/admin/two-factor');
        $keyA = $this->setupKey();
        $this->assertNothingEnrolled($account);
        $sessionA = $this->adminSession()->all();

        // A wrong code stores nothing either (it only counts as a failure).
        $this->adminPost('/admin/two-factor/setup', ['code' => '000000'])->assertRedirect('/admin/two-factor');
        $this->assertNothingEnrolled($account);
        $this->assertSame(1, $account->failed_attempts);

        // Session B (another browser, or the same person signing in again): a different key.
        $this->passwordStep($account)->assertRedirect('/admin/two-factor');
        $keyB = $this->setupKey();
        $this->assertNotSame($keyA, $keyB);
        $this->assertNothingEnrolled($account);

        // A's key is not B's: its code does not confirm anything here.
        $this->adminPost('/admin/two-factor/setup', ['code' => self::codeFor($keyA)])->assertRedirect('/admin/two-factor');
        $this->assertNothingEnrolled($account);

        // B's code confirms B's key: only now is it written to the account.
        $this->adminPost('/admin/two-factor/setup', ['code' => self::codeFor($keyB)])->assertOk()->assertSee('Save your recovery codes');
        $account->refresh();
        $this->assertSame($keyB, $account->totp_secret);
        $this->assertNotNull($account->totp_confirmed_at);

        // Session A, still pending, cannot replace the confirmed key with its own.
        $this->adminSession()->flush();
        $this->adminSession()->replace($sessionA);
        $this->adminPost('/admin/two-factor/setup', ['code' => self::codeFor($keyA)])->assertRedirect('/admin/two-factor');
        $this->assertSame($keyB, $account->refresh()->totp_secret);
        $this->adminGet('/admin/two-factor')->assertOk()->assertDontSee('Set up two-step sign-in');
    }

    public function test_confirm_enrolment_refuses_an_account_that_already_has_a_key(): void
    {
        $account = $this->makeAdmin();
        $before = $account->totp_secret;
        $other = Totp::generateSecret();

        $this->assertFalse(app(AdminAuthService::class)->confirmEnrolment($account, $other, self::codeFor($other)));
        $this->assertSame($before, $account->refresh()->totp_secret);
    }

    public function test_the_password_step_is_audited(): void
    {
        $account = $this->makeAdmin();

        $this->passwordStep($account, 'wrong password here')->assertRedirect('/admin/login');
        $this->assertDatabaseMissing('admin_audit_log', ['action' => 'auth.password_ok']);

        $this->passwordStep($account)->assertRedirect('/admin/two-factor');
        $row = AdminAuditLog::query()->where('action', 'auth.password_ok')->sole();
        $this->assertSame($account->id, $row->admin_account_id);
        $this->assertSame($account->email, $row->actor_email);
        $this->assertSame((string) $account->id, $row->target_id);
    }

    // --- 3. one Hash::check, never a Hash::make, on every refusal --------------------------

    public function test_unknown_disabled_and_locked_emails_cost_exactly_one_hash_check(): void
    {
        $disabled = $this->makeAdmin();
        $disabled->forceFill(['disabled_at' => now()])->save();
        $locked = $this->makeAdmin();
        $locked->forceFill(['locked_until' => now()->addMinutes(10)])->save();

        $info = password_get_info(AdminAuthService::DUMMY_HASH);
        $this->assertSame('bcrypt', $info['algoName']);
        $this->assertSame(12, $info['options']['cost']);   // config/hashing.php default (BCRYPT_ROUNDS)

        foreach (['nobody@example.com', $disabled->email, $locked->email] as $email) {
            $hash = \Mockery::spy(HashManager::class);
            Hash::swap($hash);

            $this->assertNull(app(AdminAuthService::class)->checkPassword($email, 'some password'));

            $hash->shouldHaveReceived('check')->once()->with('some password', AdminAuthService::DUMMY_HASH);
            $hash->shouldNotHaveReceived('make');
        }
    }

    public function test_a_real_account_costs_one_hash_check_against_its_own_hash(): void
    {
        $account = $this->makeAdmin();
        Hash::spy();

        app(AdminAuthService::class)->checkPassword($account->email, 'some password');

        Hash::shouldHaveReceived('check')->once()->with('some password', $account->password);
        Hash::shouldNotHaveReceived('make');
    }

    // --- 4. lockout under a row lock ---------------------------------------------------------

    public function test_the_check_runs_inside_the_transaction_on_the_fresh_row(): void
    {
        $account = $this->makeAdmin();
        $auth = app(AdminAuthService::class);

        // Another request locked the account after this one loaded it: the stale
        // copy says "not locked", the locked row wins and the secret is not checked.
        $stale = AdminAccount::query()->findOrFail($account->id);
        AdminAccount::query()->whereKey($account->id)->update(['locked_until' => now()->addMinutes(5)]);
        $checked = false;
        $this->assertSame(AdminAuthService::LOCKED, $auth->attempt($stale, 'password', function () use (&$checked) {
            $checked = true;

            return true;
        }));
        $this->assertFalse($checked);
        $this->assertDatabaseHas('admin_audit_log', ['action' => 'auth.login_refused', 'admin_account_id' => $account->id]);

        // The count comes from the row as well: four failures by others, this one is the fifth.
        AdminAccount::query()->whereKey($account->id)->update(['locked_until' => null, 'failed_attempts' => 4]);
        $stale = AdminAccount::query()->findOrFail($account->id);
        $stale->failed_attempts = 0;
        $level = null;
        $outside = DB::transactionLevel();
        $this->assertSame(AdminAuthService::LOCKED, $auth->attempt($stale, 'totp', function (AdminAccount $row) use (&$level) {
            $level = DB::transactionLevel();

            return false;
        }));
        $this->assertSame($outside + 1, $level);
        $this->assertTrue($stale->isLocked());
        $this->assertDatabaseHas('admin_audit_log', ['action' => 'auth.locked', 'admin_account_id' => $account->id]);
    }

    public function test_the_code_step_is_limited_per_account_across_addresses(): void
    {
        config(['admin.login.max_attempts' => 1000, 'admin.login.two_factor_per_minute' => 1000]);
        $account = $this->makeAdmin();
        $this->passwordStep($account);

        for ($i = 0; $i < 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.'.($i + 1)])
                ->adminPost('/admin/two-factor', ['code' => '000000'])->assertStatus(302);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.99'])
            ->adminPost('/admin/two-factor', ['code' => $this->totpCode($account)])->assertStatus(429);

        // Another account's pending session is not affected.
        $other = $this->makeAdmin();
        $this->withServerVariables(['REMOTE_ADDR' => '10.2.0.1'])->passwordStep($other)->assertRedirect('/admin/two-factor');
        $this->withServerVariables(['REMOTE_ADDR' => '10.2.0.1'])
            ->adminPost('/admin/two-factor', ['code' => $this->totpCode($other)])->assertRedirect('/admin');
    }

    // --- 5. re-checks on the account page ------------------------------------------------------

    public function test_wrong_current_passwords_sign_the_session_out(): void
    {
        $account = $this->makeAdmin();
        $this->signInAdmin($account);
        $wrong = [
            'current_password' => 'not-the-password',
            'password' => 'a brand new long password',
            'password_confirmation' => 'a brand new long password',
        ];

        $this->adminPost('/admin/account/password', $wrong)->assertRedirect('/admin/account');
        $this->adminPost('/admin/account/password', $wrong)->assertRedirect('/admin/account');
        $this->adminGet('/admin/account')->assertOk();

        // The third wrong entry ends the session.
        $this->adminPost('/admin/account/password', $wrong)->assertRedirect('/admin/login');
        $this->assertAdminErrors(['email' => AccountController::SIGNED_OUT]);
        $this->adminGet('/admin/account')->assertRedirect('/admin/login');

        $this->assertSame(3, AdminAuditLog::query()->where('action', 'account.password_change_refused')->count());
        $this->assertDatabaseHas('admin_audit_log', ['action' => 'account.reauth_locked', 'admin_account_id' => $account->id]);
        $this->assertTrue(Hash::check(self::ADMIN_PASSWORD, $account->refresh()->password));
    }

    public function test_wrong_codes_for_new_recovery_codes_sign_the_session_out_and_a_right_one_resets_the_count(): void
    {
        config(['admin.reauth.per_minute' => 100]);
        $account = $this->makeAdmin();
        $auth = app(AdminAuthService::class);
        $auth->generateRecoveryCodes($account);
        $this->signInAdmin($account);

        $this->adminPost('/admin/account/recovery-codes', ['code' => '000000'])->assertRedirect('/admin/account');
        $this->adminPost('/admin/account/recovery-codes', ['code' => '000000'])->assertRedirect('/admin/account');
        // A right code clears the count...
        $this->adminPost('/admin/account/recovery-codes', ['code' => $this->totpCode($account)])->assertOk();
        $this->assertNull($this->adminSession()->get(AdminAuthService::REAUTH_FAILURES));
        // ...so two more wrong ones still leave the session signed in, the third ends it.
        $this->adminPost('/admin/account/recovery-codes', ['code' => '000000'])->assertRedirect('/admin/account');
        $this->adminPost('/admin/account/recovery-codes', ['code' => '000000'])->assertRedirect('/admin/account');
        $this->adminGet('/admin/account')->assertOk();
        $this->adminPost('/admin/account/recovery-codes', ['code' => '000000'])->assertRedirect('/admin/login');
        $this->adminGet('/admin/account')->assertRedirect('/admin/login');

        $this->assertDatabaseHas('admin_audit_log', ['action' => 'account.reauth_locked', 'admin_account_id' => $account->id]);
    }

    public function test_account_page_re_checks_are_throttled(): void
    {
        config(['admin.reauth.max_failures' => 1000]);
        $account = $this->makeAdmin();
        $this->signInAdmin($account);

        for ($i = 0; $i < 5; $i++) {
            $this->adminPost('/admin/account/recovery-codes', ['code' => '000000'])->assertRedirect('/admin/account');
        }
        $this->adminPost('/admin/account/recovery-codes', ['code' => $this->totpCode($account)])->assertStatus(429);
        $this->adminPost('/admin/account/password', [
            'current_password' => self::ADMIN_PASSWORD,
            'password' => 'a brand new long password',
            'password_confirmation' => 'a brand new long password',
        ])->assertStatus(429);
    }
}
