<?php

namespace Tests\Support;

use App\Admin\AdminAuthService;
use App\Admin\AdminSessionManager;
use App\Admin\Totp;
use App\Models\AdminAccount;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;

/**
 * Helpers for /admin tests (docs/design/admin.md, "How to add a page").
 *
 *   $admin = $this->makeAdmin('support');
 *   $this->signInAdmin($admin);
 *   $this->adminPost('/admin/reports/5/resolve', [...])->assertRedirect();
 *
 * CSRF is enforced in tests, so changing requests go through adminPost().
 */
trait ActsAsAdmin
{
    public const ADMIN_PASSWORD = 'correct horse battery staple';

    /** An admin sign-in with a confirmed authenticator (unless $twoFactor is false). */
    protected function makeAdmin(string $role = 'admin', bool $twoFactor = true, array $userAttributes = []): AdminAccount
    {
        $user = User::factory()->create($userAttributes);

        $account = new AdminAccount(['user_id' => $user->id]);
        $account->forceFill([
            'email' => $user->email,
            'role' => $role,
            'password' => self::ADMIN_PASSWORD,
            'totp_secret' => $twoFactor ? Totp::generateSecret() : null,
            'totp_confirmed_at' => $twoFactor ? now() : null,
        ])->save();

        return $account->refresh();
    }

    protected function adminSession(): Session
    {
        return $this->app->make(AdminSessionManager::class)->driver();
    }

    /** The same session state a finished password + 2FA sign-in leaves. */
    protected function signInAdmin(AdminAccount $account, bool $twoFactorDone = true): static
    {
        Auth::guard('admin')->login($account);

        $now = now()->getTimestamp();
        $session = $this->adminSession();
        $session->put(AdminAuthService::STARTED_AT, $now);
        $session->put(AdminAuthService::LAST_SEEN, $now);
        if ($twoFactorDone) {
            $session->put(AdminAuthService::TWO_FACTOR, ['id' => $account->id, 'at' => $now, 'av' => $account->auth_version]);
        }

        return $this;
    }

    protected function adminToken(): string
    {
        $session = $this->adminSession();
        if (! $session->has('_token')) {
            $session->regenerateToken();
        }

        return $session->token();
    }

    /** Like a new browser request: the signed-in admin is read from the session again. */
    protected function adminGet(string $uri): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->get($uri);
    }

    /** POST with the CSRF token of the admin session. */
    protected function adminPost(string $uri, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->post($uri, $data + ['_token' => $this->adminToken()]);
    }

    /**
     * Validation errors of the last admin request. They live in the admin
     * session, so assertSessionHasErrors() (the app's session) cannot see them.
     *
     * @param  string|array<int|string, string>  $keys  field names, or field => exact message
     */
    protected function assertAdminErrors(string|array $keys): void
    {
        $bag = $this->adminSession()->get('errors')?->getBag('default');
        \PHPUnit\Framework\Assert::assertNotNull($bag, 'The admin session holds no validation errors.');

        foreach ((array) $keys as $key => $value) {
            if (is_int($key)) {
                \PHPUnit\Framework\Assert::assertTrue($bag->has($value), "No error for [{$value}]. Errors: ".json_encode($bag->toArray()));
            } else {
                \PHPUnit\Framework\Assert::assertContains($value, $bag->get($key), "Errors: ".json_encode($bag->toArray()));
            }
        }
    }

    protected function totpCode(AdminAccount $account, int $stepOffset = 0): string
    {
        return Totp::codeAt((string) $account->refresh()->totp_secret, Totp::currentStep(now()->getTimestamp()) + $stepOffset);
    }
}
