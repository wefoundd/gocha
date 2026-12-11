<?php

namespace Tests\Feature\Admin;

use App\Admin\AdminAudit;
use App\Models\AdminAccount;
use App\Models\AdminAuditLog;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use LogicException;
use Tests\Support\ActsAsAdmin;
use Tests\TestCase;

class AdminAuditTest extends TestCase
{
    use ActsAsAdmin, RefreshDatabase;

    public function test_an_admin_action_records_who_what_target_and_where_from(): void
    {
        $account = $this->makeAdmin();
        $this->signInAdmin($account);

        $this->withHeader('User-Agent', 'AuditTestBrowser/1.0')
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->adminPost('/admin/account/password', [
                'current_password' => self::ADMIN_PASSWORD,
                'password' => 'a brand new long password',
                'password_confirmation' => 'a brand new long password',
            ])->assertRedirect('/admin/account');

        $row = AdminAuditLog::query()->where('action', 'account.password_changed')->sole();
        $this->assertSame($account->id, $row->admin_account_id);
        $this->assertSame($account->email, $row->actor_email);
        $this->assertSame('admin', $row->actor_role);
        $this->assertSame('AdminAccount', $row->target_type);
        $this->assertSame((string) $account->id, $row->target_id);
        $this->assertSame('203.0.113.7', $row->ip);
        $this->assertSame('AuditTestBrowser/1.0', $row->user_agent);
        $this->assertNotNull($row->created_at);
        $this->assertNotEmpty($row->correlation_id);

        // No secret anywhere in the table.
        $dump = json_encode(DB::table('admin_audit_log')->get());
        $this->assertStringNotContainsString('a brand new long password', $dump);
        $this->assertStringNotContainsString(self::ADMIN_PASSWORD, $dump);
        $this->assertStringNotContainsString((string) $account->refresh()->password, $dump);
        $this->assertStringNotContainsString((string) $account->totp_secret, $dump);
    }

    public function test_every_changing_admin_request_leaves_a_row(): void
    {
        // A page that forgot to call AdminAudit::record().
        Route::middleware(['admin.web', 'admin.panel', 'admin.can:users.handle'])
            ->post('admin/_test/users/{user}/forgetful', fn (User $user) => 'changed '.$user->id)
            ->name('admin.test.forgetful');
        Route::getRoutes()->refreshNameLookups();

        $account = $this->makeAdmin('support');
        $target = User::factory()->create();

        $this->signInAdmin($account);
        $this->adminPost("/admin/_test/users/{$target->id}/forgetful")->assertOk();

        $row = AdminAuditLog::query()->where('action', 'request:admin.test.forgetful')->sole();
        $this->assertSame($account->id, $row->admin_account_id);
        $this->assertSame('User', $row->target_type);
        $this->assertSame((string) $target->id, $row->target_id);
        $this->assertSame(200, $row->after['status']);

        // Every real changing admin route: whatever the outcome, the row count grows.
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'admin') || str_contains($route->uri(), '_test')
                || ! in_array('admin.panel', $route->middleware(), true) || in_array('GET', $route->methods(), true)) {
                continue;
            }

            $this->signInAdmin($account->refresh());
            $before = AdminAuditLog::query()->count();
            $this->adminPost('/'.$route->uri(), ['code' => '000000']);
            $this->assertGreaterThan($before, AdminAuditLog::query()->count(), 'No audit row for POST /'.$route->uri());
            $checked++;
        }
        $this->assertGreaterThanOrEqual(3, $checked);

        // Reading does not write.
        $this->signInAdmin($account->refresh());
        $before = AdminAuditLog::query()->count();
        $this->adminGet('/admin')->assertOk();
        $this->adminGet('/admin/account')->assertOk();
        $this->assertSame($before, AdminAuditLog::query()->count());
    }

    public function test_sign_in_events_are_recorded_without_secrets(): void
    {
        $account = $this->makeAdmin();

        $this->adminPost('/admin/login', ['email' => $account->email, 'password' => 'a-wrong-password']);
        $this->adminPost('/admin/login', ['email' => $account->email, 'password' => self::ADMIN_PASSWORD]);
        $code = $this->totpCode($account);
        $this->adminPost('/admin/two-factor', ['code' => $code])->assertRedirect('/admin');
        $this->adminPost('/admin/logout');

        $this->assertSame(
            ['auth.login_failed', 'auth.password_ok', 'auth.login', 'auth.logout'],
            AdminAuditLog::query()->orderBy('id')->pluck('action')->all(),
        );
        $this->assertSame(['step' => 'password'], AdminAuditLog::query()->orderBy('id')->first()->after);

        $dump = json_encode(DB::table('admin_audit_log')->get());
        $this->assertStringNotContainsString('a-wrong-password', $dump);
        $this->assertStringNotContainsString($code, $dump);
    }

    public function test_summaries_drop_secrets_and_stay_small(): void
    {
        $clean = AdminAudit::sanitize([
            'name' => 'Cafe Uno',
            'fee_bps' => 250,
            'currency_code' => 'USD',
            'password' => 'hunter2hunter2',
            'new_password_confirmation' => 'hunter2hunter2',
            'totp_secret' => 'JBSWY3DPEHPK3PXP',
            'recovery_codes' => ['AAAAA-BBBBB'],
            'code' => '123456',
            'api_key' => 'sk_live_abc',
            'stripe_webhook_secret' => 'whsec_abc',
            'remember_token' => 'tok',
            'Authorization' => 'Bearer abc',
            'nested' => ['access_token' => 'abc', 'city' => 'Lahore', 'deep' => ['deeper' => ['deepest' => 1]]],
            // Whole words only: these are not secrets.
            'passport_number' => 'AB123',
            'footprint' => 'small',
            'codes_left' => 7,
            // ...and these are, in any spelling.
            'X-Api-Key' => 'xk_abc',
            'totpSecret' => 'JBSWY3DPEHPK3PXQ',
            'verificationCode' => '654321',
            'long' => str_repeat('x', 1000),
            'when' => now(),
            'object' => new \stdClass,
        ]);

        $this->assertSame('Cafe Uno', $clean['name']);
        $this->assertSame(250, $clean['fee_bps']);
        $this->assertSame('USD', $clean['currency_code']);
        $this->assertSame('AB123', $clean['passport_number']);
        $this->assertSame('small', $clean['footprint']);
        $this->assertSame(7, $clean['codes_left']);
        foreach (['password', 'new_password_confirmation', 'totp_secret', 'recovery_codes', 'code', 'api_key', 'stripe_webhook_secret', 'remember_token', 'Authorization', 'X-Api-Key', 'totpSecret', 'verificationCode'] as $key) {
            $this->assertSame('[redacted]', $clean[$key], $key);
        }
        $this->assertSame('[redacted]', $clean['nested']['access_token']);
        $this->assertSame('Lahore', $clean['nested']['city']);
        $this->assertSame('[nested]', $clean['nested']['deep']['deeper']);
        $this->assertLessThan(320, strlen($clean['long']));
        $this->assertIsString($clean['when']);
        $this->assertSame('[stdClass]', $clean['object']);

        $json = json_encode($clean);
        foreach (['hunter2', 'JBSWY3DP', 'AAAAA-BBBBB', '123456', 'sk_live', 'whsec_', 'Bearer'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }

        // record() applies it.
        $row = app(AdminAudit::class)->record('fees.changed', ['Fee', 1], ['fee_bps' => 200, 'api_key' => 'x'], ['fee_bps' => 250, 'password' => 'y']);
        $this->assertSame(['fee_bps' => 200, 'api_key' => '[redacted]'], $row->fresh()->before);
        $this->assertSame(['fee_bps' => 250, 'password' => '[redacted]'], $row->fresh()->after);
    }

    public function test_audit_rows_cannot_be_changed_or_removed(): void
    {
        $audit = app(AdminAudit::class);
        $row = $audit->record('fees.changed', ['Fee', 1], ['fee_bps' => 200], ['fee_bps' => 250]);
        $audit->record('users.disabled', ['User', 9]);

        $this->assertTrue(AdminAuditLog::databaseGuardActive());

        // Through the model.
        foreach ([
            fn () => $row->update(['action' => 'nothing.happened']),
            fn () => $row->forceFill(['actor_email' => 'someone@else.test'])->save(),
            fn () => $row->delete(),
            fn () => AdminAuditLog::destroy($row->id),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The audit model accepted a change.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
            $row = AdminAuditLog::query()->findOrFail($row->id);
        }

        // Around the model: the database refuses.
        foreach ([
            fn () => AdminAuditLog::query()->where('id', $row->id)->update(['action' => 'nothing.happened']),
            fn () => AdminAuditLog::query()->where('id', $row->id)->delete(),
            fn () => DB::table('admin_audit_log')->update(['after' => null]),
            fn () => DB::table('admin_audit_log')->where('id', '>', 0)->delete(),
            fn () => DB::statement('DELETE FROM admin_audit_log'),
            fn () => DB::statement("UPDATE admin_audit_log SET actor_email = 'x'"),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The database accepted a change to the audit log.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }

        $this->assertSame(2, DB::table('admin_audit_log')->count());
        $fresh = AdminAuditLog::query()->findOrFail($row->id);
        $this->assertSame('fees.changed', $fresh->action);
        $this->assertSame(['fee_bps' => 250], $fresh->after);

        // Removing the admin does not remove their history.
        $account = $this->makeAdmin();
        $audit->record('reports.resolved', ['ContentReport', 4], null, null, $account);
        $account->user->delete();
        $this->assertDatabaseMissing('admin_accounts', ['id' => $account->id]);
        $this->assertDatabaseHas('admin_audit_log', ['action' => 'reports.resolved', 'actor_email' => $account->email]);
    }

    public function test_no_admin_route_changes_the_audit_log(): void
    {
        $this->signInAdmin($this->makeAdmin());
        app(AdminAudit::class)->record('fees.changed', ['Fee', 1]);
        $id = AdminAuditLog::query()->value('id');

        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            foreach (['/admin/audit', "/admin/audit/{$id}"] as $uri) {
                $this->app['auth']->forgetGuards();
                $status = $this->{$method}($uri, ['_token' => $this->adminToken()])->getStatusCode();
                $this->assertContains($status, [404, 405], strtoupper($method).' '.$uri);
            }
        }

        $this->assertDatabaseHas('admin_audit_log', ['id' => $id, 'action' => 'fees.changed']);
    }

    public function test_viewer_lists_and_filters(): void
    {
        $audit = app(AdminAudit::class);
        $admin = $this->makeAdmin();
        $audit->record('fees.changed', ['Fee', 1], ['fee_bps' => 200], ['fee_bps' => 250], $admin);
        $audit->record('businesses.suspended', ['BusinessListing', 77], null, ['reason' => '<script>alert(1)</script>'], $admin);

        $this->signInAdmin($admin);

        $this->adminGet('/admin/audit')->assertOk()
            ->assertSee('fees.changed')
            ->assertSee('businesses.suspended')
            ->assertSee('#77')
            ->assertSee($admin->email)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('The database refuses any change or removal.');

        $this->adminGet('/admin/audit?action=fees')->assertOk()->assertSee('fees.changed')->assertDontSee('businesses.suspended');
        $this->adminGet('/admin/audit?target_type=BusinessListing&target_id=77')->assertOk()->assertSee('businesses.suspended')->assertDontSee('fees.changed');
        $this->adminGet('/admin/audit?actor=nobody@example.com')->assertOk()->assertSee('Nothing matches.');
        $this->adminGet('/admin/audit?from=not-a-date')->assertStatus(302);
    }

    // --- bootstrap commands ----------------------------------------------------------------

    public function test_admin_create_asks_for_the_password_and_never_takes_it_as_an_argument(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com', 'is_admin' => false]);

        $definition = $this->app[\Illuminate\Contracts\Console\Kernel::class]->all()['gocha:admin-create']->getDefinition();
        $this->assertSame(['email'], array_keys($definition->getArguments()));
        $this->assertFalse($definition->hasOption('password'));

        $this->artisan('gocha:admin-create', ['email' => ' Owner@Example.com '])
            ->expectsQuestion('Password (at least 12 characters)', 'correct horse battery')
            ->expectsQuestion('Password again', 'correct horse battery')
            ->expectsOutputToContain('Created the admin sign-in for owner@example.com (admin account ')
            ->assertSuccessful();

        $account = AdminAccount::query()->where('email', 'owner@example.com')->sole();
        $this->assertSame($user->id, $account->user_id);
        $this->assertSame('admin', $account->role);
        $this->assertFalse($account->hasTwoFactor());
        $this->assertNotSame('correct horse battery', $account->getRawOriginal('password'));
        // The API flag is a separate grant.
        $this->assertFalse($user->fresh()->is_admin);

        $row = AdminAuditLog::query()->where('action', 'cli.admin_created')->sole();
        $this->assertSame('artisan', $row->actor_email);
        $this->assertNull($row->admin_account_id);
        $this->assertStringNotContainsString('correct horse', json_encode(DB::table('admin_audit_log')->get()));

        // It works at the sign-in page.
        $this->adminPost('/admin/login', ['email' => 'owner@example.com', 'password' => 'correct horse battery'])
            ->assertRedirect('/admin/two-factor');
    }

    public function test_admin_create_refuses_bad_input(): void
    {
        User::factory()->create(['email' => 'owner@example.com']);

        $this->artisan('gocha:admin-create', ['email' => 'nobody@example.com'])
            ->expectsOutput('No user found with email nobody@example.com. Nothing changed.')
            ->assertFailed();

        $this->artisan('gocha:admin-create', ['email' => 'owner@example.com', '--role' => 'owner'])->assertFailed();

        $this->artisan('gocha:admin-create', ['email' => 'owner@example.com'])
            ->expectsQuestion('Password (at least 12 characters)', 'too-short')
            ->assertFailed();

        $this->artisan('gocha:admin-create', ['email' => 'owner@example.com'])
            ->expectsQuestion('Password (at least 12 characters)', 'correct horse battery')
            ->expectsQuestion('Password again', 'correct horse batterx')
            ->assertFailed();

        $this->assertSame(0, AdminAccount::query()->count());
        $this->assertSame(0, AdminAuditLog::query()->count());
    }

    public function test_admin_create_on_an_existing_sign_in_resets_password_and_role_after_confirmation(): void
    {
        $account = $this->makeAdmin('admin');
        $version = $account->auth_version;

        $this->artisan('gocha:admin-create', ['email' => $account->email, '--role' => 'support'])
            ->expectsConfirmation('An admin sign-in exists for '.$account->email.' (role admin). Set a new password and role support?', 'no')
            ->assertSuccessful();
        $this->assertSame('admin', $account->refresh()->role);

        $this->artisan('gocha:admin-create', ['email' => $account->email, '--role' => 'support'])
            ->expectsConfirmation('An admin sign-in exists for '.$account->email.' (role admin). Set a new password and role support?', 'yes')
            ->expectsQuestion('Password (at least 12 characters)', 'another long password')
            ->expectsQuestion('Password again', 'another long password')
            ->assertSuccessful();

        $account->refresh();
        $this->assertSame('support', $account->role);
        $this->assertSame($version + 1, $account->auth_version);
        $this->assertTrue($account->hasTwoFactor(), 'The authenticator is kept.');
        $this->assertDatabaseHas('admin_audit_log', ['action' => 'cli.admin_updated', 'target_id' => (string) $account->id]);
    }

    public function test_reset_two_factor_command(): void
    {
        $account = $this->makeAdmin();
        app(\App\Admin\AdminAuthService::class)->generateRecoveryCodes($account);
        $this->signInAdmin($account);
        $this->adminGet('/admin')->assertOk();

        $this->artisan('gocha:admin-reset-2fa', ['email' => 'nobody@example.com'])->assertFailed();

        $this->artisan('gocha:admin-reset-2fa', ['email' => $account->email])
            ->expectsConfirmation('Remove the authenticator and recovery codes of '.$account->email.'? Confirm their identity first.', 'yes')
            ->assertSuccessful();

        $account->refresh();
        $this->assertFalse($account->hasTwoFactor());
        $this->assertNull($account->totp_secret);
        $this->assertNull($account->recovery_codes);
        $this->assertDatabaseHas('admin_audit_log', ['action' => 'cli.2fa_reset', 'target_id' => (string) $account->id, 'actor_email' => 'artisan']);

        // The running session ends, and the next sign-in sets up a new authenticator.
        $this->adminGet('/admin')->assertRedirect('/admin/login');
        $this->adminPost('/admin/login', ['email' => $account->email, 'password' => self::ADMIN_PASSWORD])->assertRedirect('/admin/two-factor');
        $this->adminGet('/admin/two-factor')->assertOk()->assertSee('Set up two-step sign-in');
    }

    public function test_disable_command_and_revoke_turn_the_web_admin_off(): void
    {
        $account = $this->makeAdmin('admin', userAttributes: ['is_admin' => true]);
        $support = $this->makeAdmin('support', userAttributes: ['is_admin' => true]);
        $this->signInAdmin($account);

        $this->artisan('gocha:admin-disable', ['email' => $account->email])->assertSuccessful();
        $this->assertFalse($account->refresh()->isActive());
        $this->adminGet('/admin')->assertRedirect('/admin/login');
        $this->assertDatabaseHas('admin_audit_log', ['action' => 'cli.admin_disabled', 'target_id' => (string) $account->id]);

        $this->artisan('gocha:admin-disable', ['email' => $account->email, '--enable' => true])->assertSuccessful();
        $this->assertTrue($account->refresh()->isActive());

        // Revoking the API admin flag takes the web admin role with it.
        $this->artisan('gocha:admin', ['email' => $account->email, '--revoke' => true])
            ->expectsOutput('Their web admin sign-in (/admin) was turned off too.')
            ->assertSuccessful();
        $this->assertFalse($account->refresh()->isActive());
        $this->assertFalse($account->user->fresh()->is_admin);

        // A support sign-in never depended on the flag.
        $this->artisan('gocha:admin', ['email' => $support->email, '--revoke' => true])->assertSuccessful();
        $this->assertTrue($support->refresh()->isActive());
    }
}
