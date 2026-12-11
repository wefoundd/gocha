<?php

namespace Tests\Feature\Admin;

use App\Admin\AdminAuthService;
use App\Admin\AdminSessionManager;
use App\Admin\Totp;
use App\Http\Middleware\Admin\AuthenticateAdmin;
use App\Http\Middleware\Admin\EnsureAdminTwoFactor;
use App\Models\AdminAccount;
use App\Models\AdminAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\ActsAsAdmin;
use Tests\TestCase;

class AdminAuthTest extends TestCase
{
    use ActsAsAdmin, RefreshDatabase;

    private function passwordStep(AdminAccount $account, ?string $password = null)
    {
        return $this->adminPost('/admin/login', [
            'email' => $account->email,
            'password' => $password ?? self::ADMIN_PASSWORD,
        ]);
    }

    /** The authenticator key the setup page shows (from its otpauth:// link). */
    private function setupKey(TestResponse $page): string
    {
        $this->assertSame(1, preg_match('/[?&]secret=([A-Z2-7]+)/', (string) $page->getContent(), $match), 'No setup key on the page.');

        return $match[1];
    }

    /** @return list<\Illuminate\Routing\Route> every signed-in admin page */
    private function panelRoutes(): array
    {
        $routes = [];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'admin') && in_array('admin.panel', $route->middleware(), true)) {
                $routes[] = $route;
            }
        }

        return $routes;
    }

    // --- sign-in flow ----------------------------------------------------------------------

    public function test_first_sign_in_enrols_two_factor_and_shows_recovery_codes_once(): void
    {
        $account = $this->makeAdmin('admin', twoFactor: false);

        $this->passwordStep($account)->assertRedirect('/admin/two-factor');

        // Password alone opens nothing.
        $this->adminGet('/admin')->assertRedirect('/admin/login');
        $this->passwordStep($account)->assertRedirect('/admin/two-factor');

        $secret = $this->setupKey($this->adminGet('/admin/two-factor')->assertOk()->assertSee('Set up two-step sign-in'));
        $this->assertNotSame('', $secret);

        // Until a code confirms it, the key is only in this session, encrypted.
        $account->refresh();
        $this->assertNull($account->totp_secret);
        $this->assertNull($account->totp_confirmed_at);
        $this->assertStringNotContainsString($secret, json_encode($this->adminSession()->get(AdminAuthService::TOTP_CANDIDATE)));
        // Reloading the page in the same session shows the same key.
        $this->assertSame($secret, $this->setupKey($this->adminGet('/admin/two-factor')));

        $response = $this->adminPost('/admin/two-factor/setup', ['code' => Totp::codeAt($secret, Totp::currentStep(now()->getTimestamp()))])
            ->assertOk()
            ->assertSee('Save your recovery codes');

        $account->refresh();
        $this->assertNotNull($account->totp_confirmed_at);
        $this->assertSame($secret, $account->totp_secret);
        // The stored key is encrypted, not the plain key.
        $this->assertStringNotContainsString($secret, (string) $account->getRawOriginal('totp_secret'));
        $this->assertNull($this->adminSession()->get(AdminAuthService::TOTP_CANDIDATE));
        $this->assertCount(8, $account->recovery_codes);

        // Recovery codes are stored hashed: the page shows codes the database does not hold.
        preg_match_all('/[A-Z2-7]{5}-[A-Z2-7]{5}/', $response->getContent(), $shown);
        $this->assertCount(8, $shown[0]);
        foreach ($shown[0] as $plain) {
            $this->assertStringNotContainsString($plain, (string) $account->getRawOriginal('recovery_codes'));
            $this->assertStringNotContainsString(str_replace('-', '', $plain), (string) $account->getRawOriginal('recovery_codes'));
        }
        $this->assertTrue(Hash::check(str_replace('-', '', $shown[0][0]), $account->recovery_codes[0]));

        $this->adminGet('/admin')->assertOk()->assertSee('Dashboard');
        $this->assertDatabaseHas('admin_audit_log', ['action' => 'auth.2fa_enrolled', 'admin_account_id' => $account->id]);
        $this->assertDatabaseHas('admin_audit_log', ['action' => 'auth.login', 'admin_account_id' => $account->id]);
    }

    public function test_sign_in_needs_password_then_code(): void
    {
        $account = $this->makeAdmin();

        $this->passwordStep($account)->assertRedirect('/admin/two-factor');
        // The password alone signs nobody in: the guard holds no account yet.
        $this->assertNull($this->adminSession()->get(Auth::guard('admin')->getName()));
        $this->assertNull($this->adminSession()->get(AdminAuthService::TWO_FACTOR));
        $this->adminGet('/admin')->assertRedirect('/admin/login');

        $this->passwordStep($account);
        $this->adminPost('/admin/two-factor', ['code' => '000000'])->assertStatus(302);
        $this->assertAdminErrors('code');
        $this->adminGet('/admin')->assertRedirect('/admin/login');

        $this->passwordStep($account);
        $this->adminPost('/admin/two-factor', ['code' => $this->totpCode($account)])->assertRedirect('/admin');
        $this->adminGet('/admin')->assertOk();
    }

    public function test_two_factor_step_needs_a_fresh_accepted_password(): void
    {
        $account = $this->makeAdmin();

        // No password step at all.
        $this->adminPost('/admin/two-factor', ['code' => $this->totpCode($account)])->assertRedirect('/admin/login');
        $this->adminGet('/admin')->assertRedirect('/admin/login');

        // Password step too long ago.
        $this->passwordStep($account);
        $this->travel(11)->minutes();
        $this->adminPost('/admin/two-factor', ['code' => $this->totpCode($account)])->assertRedirect('/admin/login');
        $this->adminGet('/admin')->assertRedirect('/admin/login');
    }

    public function test_accepted_password_is_void_once_the_account_changes(): void
    {
        config(['admin.login.per_email_per_minute' => 100]);
        $account = $this->makeAdmin();

        $changes = [
            'disabled' => fn () => $account->forceFill(['disabled_at' => now()])->save(),
            'locked' => fn () => $account->forceFill(['locked_until' => now()->addMinutes(5)])->save(),
            'credentials changed' => fn () => app(AdminAuthService::class)->bumpAuthVersion($account),
        ];

        foreach ($changes as $what => $change) {
            $account->forceFill(['disabled_at' => null, 'locked_until' => null])->save();
            $this->passwordStep($account)->assertRedirect('/admin/two-factor');

            $change();

            $this->adminPost('/admin/two-factor', ['code' => $this->totpCode($account)])->assertRedirect('/admin/login');
            $this->adminGet('/admin')->assertRedirect('/admin/login');
            $this->assertNull($this->adminSession()->get(AdminAuthService::PENDING), $what);
        }
    }

    public function test_a_totp_code_works_once(): void
    {
        $account = $this->makeAdmin();
        $code = $this->totpCode($account);

        $this->passwordStep($account);
        $this->adminPost('/admin/two-factor', ['code' => $code])->assertRedirect('/admin');
        $this->adminGet('/admin')->assertOk()->assertSee('Sign out');
        $this->adminPost('/admin/logout')->assertRedirect('/admin/login');
        $this->adminGet('/admin/login')->assertOk()->assertSee('You are signed out.')->assertDontSee('Sign out')->assertDontSee($account->email);

        // Same code, still inside its 30 seconds: refused.
        $this->passwordStep($account);
        $this->adminPost('/admin/two-factor', ['code' => $code])->assertStatus(302);
        $this->assertAdminErrors('code');
        $this->adminGet('/admin')->assertRedirect('/admin/login');

        // Two requests racing with one code: each loaded the account before the other finished.
        $this->travel(2)->minutes();
        $auth = app(AdminAuthService::class);
        $first = AdminAccount::query()->findOrFail($account->id);
        $second = AdminAccount::query()->findOrFail($account->id);
        $code = $this->totpCode($account);
        $this->assertTrue($auth->verifyTotp($first, $code));
        $this->assertFalse($auth->verifyTotp($second, $code));
    }

    public function test_a_recovery_code_works_once(): void
    {
        $account = $this->makeAdmin();
        $codes = app(AdminAuthService::class)->generateRecoveryCodes($account);

        $this->passwordStep($account);
        $this->adminPost('/admin/two-factor', ['recovery_code' => strtolower($codes[2])])->assertRedirect('/admin');
        $this->adminGet('/admin')->assertOk();
        $this->assertCount(7, $account->refresh()->recovery_codes);
        $this->assertDatabaseHas('admin_audit_log', ['action' => 'auth.recovery_code_used', 'admin_account_id' => $account->id]);

        $this->adminPost('/admin/logout');

        $this->passwordStep($account);
        $this->adminPost('/admin/two-factor', ['recovery_code' => $codes[2]])->assertStatus(302);
        $this->assertAdminErrors('code');
        $this->adminGet('/admin')->assertRedirect('/admin/login');
        $this->assertCount(7, $account->refresh()->recovery_codes);

        // Another one still works.
        $this->passwordStep($account);
        $this->adminPost('/admin/two-factor', ['recovery_code' => $codes[0]])->assertRedirect('/admin');
        $this->assertCount(6, $account->refresh()->recovery_codes);
    }

    // --- 2FA on every admin route ----------------------------------------------------------

    public function test_every_admin_page_requires_sign_in_and_finished_two_factor(): void
    {
        $routes = $this->panelRoutes();
        $this->assertGreaterThanOrEqual(6, count($routes));

        // Only the sign-in pages are outside the panel group.
        $outside = [];
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'admin') && ! in_array('admin.panel', $route->middleware(), true)) {
                $outside[] = $route->getName();
            }
        }
        sort($outside);
        $this->assertSame(
            ['admin.login', 'admin.login.store', 'admin.two-factor', 'admin.two-factor.enrol', 'admin.two-factor.verify'],
            $outside,
        );

        foreach ($routes as $route) {
            $middleware = Route::gatherRouteMiddleware($route);
            $this->assertContains(AuthenticateAdmin::class, $middleware, $route->uri());
            $this->assertContains(EnsureAdminTwoFactor::class, $middleware, $route->uri());
            $this->assertLessThan(
                array_search($route->getControllerClass(), $middleware, true) ?: PHP_INT_MAX,
                array_search(EnsureAdminTwoFactor::class, $middleware, true),
            );
        }

        $account = $this->makeAdmin();

        foreach ($routes as $route) {
            $uri = '/'.$route->uri();
            $post = ! in_array('GET', $route->methods(), true);

            // Signed out.
            $this->adminSession()->flush();
            ($post ? $this->adminPost($uri) : $this->adminGet($uri))->assertRedirect('/admin/login');

            // Signed in on the guard, but this session never finished 2FA.
            $this->signInAdmin($account, twoFactorDone: false);
            ($post ? $this->adminPost($uri) : $this->adminGet($uri))->assertRedirect('/admin/login');
            // ...and that ended the session.
            $this->assertNull($this->adminSession()->get(Auth::guard('admin')->getName()), $uri);
        }
    }

    public function test_two_factor_mark_of_another_account_or_old_credentials_is_refused(): void
    {
        $account = $this->makeAdmin();
        $other = $this->makeAdmin('support');

        $this->signInAdmin($account);
        $this->adminGet('/admin')->assertOk();

        // The 2FA mark belongs to someone else.
        $this->signInAdmin($account);
        $this->adminSession()->put(AdminAuthService::TWO_FACTOR, ['id' => $other->id, 'at' => time(), 'av' => $other->auth_version]);
        $this->adminGet('/admin')->assertRedirect('/admin/login');

        // Credentials changed since (password change, 2FA reset, disable): old sessions end.
        $this->signInAdmin($account);
        app(AdminAuthService::class)->bumpAuthVersion($account);
        $this->adminGet('/admin')->assertRedirect('/admin/login');

        // An account whose authenticator was removed has no valid 2FA.
        $account->refresh();
        $this->signInAdmin($account);
        $account->forceFill(['totp_confirmed_at' => null])->save();
        $this->adminGet('/admin')->assertRedirect('/admin/login');
    }

    // --- lockout and rate limit ------------------------------------------------------------

    public function test_wrong_passwords_lock_the_account(): void
    {
        config(['admin.login.per_email_per_minute' => 100, 'admin.login.per_ip_per_minute' => 100]);
        $account = $this->makeAdmin();

        for ($i = 0; $i < 4; $i++) {
            $this->passwordStep($account, 'wrong-password-'.$i)->assertStatus(302);
        $this->assertAdminErrors('email');
        }
        $this->assertFalse($account->refresh()->isLocked());

        $this->passwordStep($account, 'wrong-password-5')->assertStatus(302);
        $this->assertAdminErrors('email');
        $this->assertTrue($account->refresh()->isLocked());
        $this->assertDatabaseHas('admin_audit_log', ['action' => 'auth.locked', 'admin_account_id' => $account->id]);
        $this->assertSame(5, AdminAuditLog::query()->where('action', 'auth.login_failed')->count());

        // The right password is refused while locked, with the same message.
        $this->passwordStep($account)->assertStatus(302);
        $this->assertAdminErrors('email');
        $this->adminGet('/admin/two-factor')->assertRedirect('/admin/login');

        $this->travel(16)->minutes();
        $this->passwordStep($account)->assertRedirect('/admin/two-factor');
    }

    public function test_wrong_codes_lock_the_account_and_a_right_password_does_not_reset_the_count(): void
    {
        config(['admin.login.per_email_per_minute' => 100, 'admin.login.per_ip_per_minute' => 100, 'admin.login.two_factor_per_minute' => 100]);
        $account = $this->makeAdmin();
        $codes = app(AdminAuthService::class)->generateRecoveryCodes($account);

        $this->passwordStep($account);
        for ($i = 0; $i < 4; $i++) {
            $this->adminPost('/admin/two-factor', $i % 2 ? ['code' => '000000'] : ['recovery_code' => 'AAAAA-AAAAA'])->assertStatus(302);
        $this->assertAdminErrors('code');
        }

        // A new, correct password step must not give four more tries.
        $this->passwordStep($account)->assertRedirect('/admin/two-factor');
        $this->assertSame(4, $account->refresh()->failed_attempts);

        $this->adminPost('/admin/two-factor', ['code' => '000000'])->assertRedirect('/admin/login');
        $this->assertTrue($account->refresh()->isLocked());

        // Locked: neither the right code nor a recovery code gets in.
        $this->adminPost('/admin/two-factor', ['code' => $this->totpCode($account)])->assertRedirect('/admin/login');
        $this->passwordStep($account)->assertStatus(302);
        $this->assertAdminErrors('email');
        $this->adminPost('/admin/two-factor', ['recovery_code' => $codes[0]])->assertRedirect('/admin/login');
        $this->adminGet('/admin')->assertRedirect('/admin/login');
        $this->assertCount(8, $account->refresh()->recovery_codes);

        // A full sign-in after the lock clears the count.
        $this->travel(16)->minutes();
        $this->passwordStep($account);
        $this->adminPost('/admin/two-factor', ['code' => $this->totpCode($account)])->assertRedirect('/admin');
        $this->assertSame(0, $account->refresh()->failed_attempts);
    }

    public function test_sign_in_is_rate_limited(): void
    {
        config(['admin.login.max_attempts' => 1000]);
        $account = $this->makeAdmin();

        // Per email: 5 a minute, whatever the address they come from.
        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.($i + 1)])
                ->passwordStep($account, 'wrong')->assertStatus(302);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.99'])->passwordStep($account, 'wrong')->assertStatus(429);
        // Even the right password waits.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.98'])->passwordStep($account)->assertStatus(429);

        // Per address: 10 a minute across any emails.
        for ($i = 0; $i < 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
                ->adminPost('/admin/login', ['email' => "nobody{$i}@example.com", 'password' => 'x'])->assertStatus(302);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
            ->adminPost('/admin/login', ['email' => 'nobody99@example.com', 'password' => 'x'])->assertStatus(429);

        $this->travel(61)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.98'])->passwordStep($account)->assertRedirect('/admin/two-factor');
    }

    public function test_two_factor_step_is_rate_limited(): void
    {
        config(['admin.login.max_attempts' => 1000]);
        $account = $this->makeAdmin();

        $this->passwordStep($account);
        for ($i = 0; $i < 10; $i++) {
            $this->adminPost('/admin/two-factor', ['code' => '000000'])->assertStatus(302);
        }
        $this->adminPost('/admin/two-factor', ['code' => $this->totpCode($account)])->assertStatus(429);
    }

    // --- timeouts --------------------------------------------------------------------------

    public function test_idle_session_is_signed_out(): void
    {
        $account = $this->makeAdmin();
        $this->signInAdmin($account);

        $this->travel(14)->minutes();
        $this->adminGet('/admin')->assertOk();
        $this->travel(14)->minutes();
        $this->adminGet('/admin')->assertOk();

        $this->travel(16)->minutes();
        $this->adminGet('/admin')->assertRedirect('/admin/login');
        $this->assertNull($this->adminSession()->get(AdminAuthService::TWO_FACTOR));
        $this->adminGet('/admin')->assertRedirect('/admin/login');
    }

    public function test_session_ends_after_the_absolute_limit_even_when_active(): void
    {
        $account = $this->makeAdmin();
        $this->signInAdmin($account);

        for ($i = 0; $i < 47; $i++) {
            $this->travel(10)->minutes();
            $this->adminGet('/admin')->assertOk();
        }

        $this->travel(11)->minutes();
        $this->adminGet('/admin')->assertRedirect('/admin/login');
    }

    // --- who gets in -----------------------------------------------------------------------

    public function test_people_without_an_admin_sign_in_are_refused(): void
    {
        config(['admin.login.per_ip_per_minute' => 100]);

        // An app user with a password and the API admin flag, but no admin sign-in.
        $user = User::factory()->create(['is_admin' => true, 'password' => Hash::make('user-password-123')]);

        $this->adminPost('/admin/login', ['email' => $user->email, 'password' => 'user-password-123'])->assertStatus(302);
        $this->assertAdminErrors('email');
        $this->adminGet('/admin/two-factor')->assertRedirect('/admin/login');

        // Signed in to the app (web guard): still nothing under /admin.
        $this->actingAs($user);
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/audit')->assertRedirect('/admin/login');
        $this->actingAs($user, 'web')->post('/admin/logout', ['_token' => $this->adminToken()])->assertRedirect('/admin/login');

        // Unknown email: same answer as a wrong password.
        $this->adminPost('/admin/login', ['email' => 'nobody@example.com', 'password' => self::ADMIN_PASSWORD])->assertStatus(302);
        $this->assertAdminErrors(['email' => 'Those details did not work, or the account is locked for a few minutes.']);
    }

    public function test_disabled_or_unknown_role_account_is_refused_and_its_session_ends(): void
    {
        config(['admin.login.per_email_per_minute' => 100]);
        $account = $this->makeAdmin();

        $this->signInAdmin($account);
        $this->adminGet('/admin')->assertOk();

        $account->forceFill(['disabled_at' => now()])->save();
        $this->adminGet('/admin')->assertRedirect('/admin/login');
        $this->passwordStep($account)->assertStatus(302);
        $this->assertAdminErrors('email');

        $account->forceFill(['disabled_at' => null, 'role' => 'owner'])->save();
        $this->passwordStep($account)->assertStatus(302);
        $this->assertAdminErrors('email');
        $this->signInAdmin($account->refresh());
        $this->adminGet('/admin')->assertRedirect('/admin/login');
    }

    public function test_deleting_the_user_removes_the_admin_sign_in(): void
    {
        $account = $this->makeAdmin();
        $this->signInAdmin($account);

        $account->user->delete();

        $this->assertDatabaseMissing('admin_accounts', ['id' => $account->id]);
        $this->adminGet('/admin')->assertRedirect('/admin/login');
    }

    public function test_panel_can_be_switched_off(): void
    {
        config(['admin.enabled' => false]);

        $this->get('/admin/login')->assertNotFound();
        $this->signInAdmin($this->makeAdmin());
        $this->adminGet('/admin')->assertNotFound();
    }

    // --- CSRF ------------------------------------------------------------------------------

    public function test_csrf_token_is_required_on_every_changing_request(): void
    {
        $account = $this->makeAdmin();

        // Sign-in pages.
        $this->post('/admin/login', ['email' => $account->email, 'password' => self::ADMIN_PASSWORD])->assertStatus(419);
        $this->post('/admin/login', ['email' => $account->email, 'password' => self::ADMIN_PASSWORD, '_token' => 'wrong'])->assertStatus(419);
        $this->post('/admin/two-factor', ['code' => '123456'])->assertStatus(419);
        $this->post('/admin/two-factor/setup', ['code' => '123456'])->assertStatus(419);
        $this->assertSame(0, $account->refresh()->failed_attempts);

        // Signed-in pages: every non-GET admin route refuses a request without the token.
        $this->signInAdmin($account);
        $checked = 0;
        foreach ($this->panelRoutes() as $route) {
            foreach (array_diff($route->methods(), ['GET', 'HEAD']) as $method) {
                $this->call($method, '/'.$route->uri())->assertStatus(419);
                $checked++;
            }
        }
        $this->assertGreaterThanOrEqual(3, $checked);

        // Still signed in: the forged sign-out did nothing.
        $this->adminGet('/admin')->assertOk();

        // The cookie-derived header the app's SPA uses is not accepted here.
        $xsrf = app('encrypter')->encrypt(
            \Illuminate\Cookie\CookieValuePrefix::create('XSRF-TOKEN', app('encrypter')->getKey()).$this->adminToken(),
            false,
        );
        $this->withHeader('X-XSRF-TOKEN', $xsrf)->post('/admin/logout')->assertStatus(419);

        // With the token it works.
        $this->adminPost('/admin/logout')->assertRedirect('/admin/login');
        $this->adminGet('/admin')->assertRedirect('/admin/login');
    }

    // --- cookie and isolation from the app -------------------------------------------------

    public function test_admin_cookie_is_strict_secure_http_only_and_scoped_to_admin(): void
    {
        $response = $this->get('/admin/login')->assertOk();

        $cookies = collect($response->headers->getCookies())->keyBy(fn ($c) => $c->getName());

        $this->assertSame(['gocha_admin_session'], $cookies->keys()->all(), 'Only the admin cookie: no XSRF-TOKEN, no app session cookie.');

        $cookie = $cookies['gocha_admin_session'];
        $this->assertSame('/admin', $cookie->getPath());
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('strict', strtolower((string) $cookie->getSameSite()));
        $this->assertSame(0, $cookie->getExpiresTime(), 'Ends with the browser.');

        $this->assertNotSame(config('session.cookie'), $cookie->getName());
        $this->assertSame('lax', config('session.same_site'), 'The app session config is untouched.');
        $this->assertSame('/', config('session.path'));

        $response->assertHeader('X-Frame-Options', 'DENY');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString("default-src 'none'", (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("frame-ancestors 'none'", (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_admin_session_clean_up_never_deletes_app_sessions(): void
    {
        $appDir = storage_path('framework/testing/app-sessions-'.uniqid());
        $adminDir = $appDir.'-admin';
        File::ensureDirectoryExists($appDir);

        try {
            // An app web session last used a day ago: far inside its 30 days, far past the admin's 8 hours.
            $appSession = $appDir.'/'.str_repeat('a', 40);
            File::put($appSession, serialize(['_token' => 'app']));
            touch($appSession, time() - 86400);

            config([
                'session.driver' => 'file',
                'session.files' => $appDir,
                'session.lottery' => [1, 1], // clean up on every request
                'admin.session.files' => $adminDir,
            ]);
            $this->app->forgetInstance(AdminSessionManager::class);
            $this->app['auth']->forgetGuards();

            $this->get('/admin/login')->assertOk();
            $this->get('/admin/login')->assertOk();

            $this->assertFileExists($appSession, 'An admin request deleted an app session.');
            $this->assertCount(1, File::files($appDir), 'Admin sessions are not written to the app folder.');
            $this->assertNotEmpty(File::files($adminDir));

            // Its own old files are cleaned up.
            $stale = $adminDir.'/'.str_repeat('b', 40);
            File::put($stale, serialize([]));
            touch($stale, time() - 86400);
            $this->get('/admin/login')->assertOk();
            $this->assertFileDoesNotExist($stale);

            // A driver whose storage is shared with the app (database, redis): no clean-up at all.
            config(['session.driver' => 'array']);
            $this->app->forgetInstance(AdminSessionManager::class);
            $this->assertFalse($this->app->make(AdminSessionManager::class)->ownsStorage());
        } finally {
            File::deleteDirectory($appDir);
            File::deleteDirectory($adminDir);
        }
    }

    public function test_admin_session_and_app_session_do_not_mix(): void
    {
        config([
            'gocha.review_login.email' => 'google-review@gocha.ai',
            'gocha.review_login.password' => 'GochaReview2026!',
            'gocha.review_login.name' => 'Google Review',
        ]);

        $account = $this->makeAdmin();
        $appSession = app('session.store');
        $defaultGuard = config('auth.defaults.guard');

        $this->passwordStep($account);
        $this->adminPost('/admin/two-factor', ['code' => $this->totpCode($account)])->assertRedirect('/admin');
        $this->adminGet('/admin')->assertOk();

        // After admin requests the app has its own session store and default guard back.
        $this->assertSame($appSession, app('session.store'));
        $this->assertNotSame($appSession, $this->adminSession());
        $this->assertSame($defaultGuard, config('auth.defaults.guard'));
        $this->assertSame([], array_filter(array_keys($appSession->all()), fn ($k) => str_starts_with((string) $k, 'admin') || str_starts_with((string) $k, 'login_admin')));

        // A full admin sign-in is nothing to the API.
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/me')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->getJson('/api/admin/reports')->assertUnauthorized();

        // The Google Play review login still works next to a live admin session...
        $review = $this->withHeaders(['Origin' => 'http://localhost', 'Referer' => 'http://localhost'])
            ->postJson('/api/auth/review/login', ['email' => 'google-review@gocha.ai', 'password' => 'GochaReview2026!'])
            ->assertOk()
            ->assertJsonPath('user.email', 'google-review@gocha.ai');
        $this->assertNull(collect($review->headers->getCookies())->first(fn ($c) => $c->getName() === 'gocha_admin_session'));

        // ...and gives no way into /admin, while the admin stays signed in.
        $this->post('/admin/login', ['email' => 'google-review@gocha.ai', 'password' => 'GochaReview2026!', '_token' => $this->adminToken()])->assertStatus(302);
        $this->assertAdminErrors('email');
        $this->assertDatabaseMissing('admin_accounts', ['email' => 'google-review@gocha.ai']);
    }

    public function test_password_change_keeps_this_session_and_ends_the_others(): void
    {
        $account = $this->makeAdmin();
        $this->signInAdmin($account);
        $oldVersion = $account->auth_version;

        $this->adminPost('/admin/account/password', [
            'current_password' => 'not-the-password',
            'password' => 'a brand new long password',
            'password_confirmation' => 'a brand new long password',
        ])->assertStatus(302);
        $this->assertAdminErrors('current_password');

        $this->adminPost('/admin/account/password', [
            'current_password' => self::ADMIN_PASSWORD,
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertStatus(302);
        $this->assertAdminErrors('password');
        $this->assertTrue(Hash::check(self::ADMIN_PASSWORD, $account->refresh()->password));

        $this->adminPost('/admin/account/password', [
            'current_password' => self::ADMIN_PASSWORD,
            'password' => 'a brand new long password',
            'password_confirmation' => 'a brand new long password',
        ])->assertRedirect('/admin/account');

        $account->refresh();
        $this->assertTrue(Hash::check('a brand new long password', $account->password));
        $this->assertSame($oldVersion + 1, $account->auth_version);
        $this->adminGet('/admin')->assertOk();

        // A session from before the change carries the old version.
        $this->adminSession()->put(AdminAuthService::TWO_FACTOR, ['id' => $account->id, 'at' => time(), 'av' => $oldVersion]);
        $this->adminGet('/admin')->assertRedirect('/admin/login');
    }
}
