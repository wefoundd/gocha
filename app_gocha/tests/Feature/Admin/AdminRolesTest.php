<?php

namespace Tests\Feature\Admin;

use App\Admin\AdminPermission as P;
use App\Http\Middleware\Admin\EnsureAdminPermission;
use App\Models\AdminAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Support\ActsAsAdmin;
use Tests\TestCase;

class AdminRolesTest extends TestCase
{
    use ActsAsAdmin, RefreshDatabase;

    /** What only the admin role may do (task 3-16). */
    private const ADMIN_ONLY = [
        P::FEES_VIEW,
        P::FEES_MANAGE,
        P::BUSINESSES_VIEW,
        P::BUSINESSES_MANAGE,
        P::VERIFICATIONS_VIEW,
        P::VERIFICATIONS_MANAGE,
        P::ORDERS_VIEW,
        P::PAYOUTS_VIEW,
        P::AUDIT_VIEW,
        P::USERS_DISABLE,
        P::ADMINS_VIEW,
        P::ADMINS_MANAGE,
        P::AI_VIEW,
        P::AI_MANAGE,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Stand-ins for 3-17 pages: one changing route per permission.
        Route::middleware(['admin.web', 'admin.panel'])->prefix('admin/_test')->group(function () {
            foreach (P::all() as $permission) {
                Route::post($permission, fn () => 'done:'.$permission)->middleware('admin.can:'.$permission);
            }
        });
    }

    public function test_permission_map(): void
    {
        $this->assertSame(['admin', 'support'], P::ROLES);

        foreach (P::all() as $permission) {
            $this->assertTrue(P::allows('admin', $permission), $permission);
        }

        $this->assertEqualsCanonicalizing(
            [P::DASHBOARD_VIEW, P::ACCOUNT_SELF, P::REPORTS_VIEW, P::REPORTS_HANDLE, P::USERS_VIEW],
            P::forRole('support'),
        );

        foreach (self::ADMIN_ONLY as $permission) {
            $this->assertFalse(P::allows('support', $permission), $permission);
        }

        // Anything unknown gets nothing.
        foreach ([null, '', 'owner', 'ADMIN', 'superadmin'] as $role) {
            $this->assertSame([], P::forRole($role));
            $this->assertFalse(P::allows($role, P::DASHBOARD_VIEW));
        }
        $this->assertFalse(P::allows('admin', 'made.up'));
    }

    public function test_support_is_refused_on_admin_only_actions_and_admin_is_not(): void
    {
        $support = $this->makeAdmin('support');
        $this->signInAdmin($support);

        foreach (self::ADMIN_ONLY as $permission) {
            $this->adminPost('/admin/_test/'.$permission)->assertForbidden()->assertDontSee('done:');
        }
        foreach ([P::REPORTS_VIEW, P::REPORTS_HANDLE, P::USERS_VIEW] as $permission) {
            $this->adminPost('/admin/_test/'.$permission)->assertOk()->assertSee('done:'.$permission);
        }

        // Each refusal is in the audit log, with who and what.
        $denied = AdminAuditLog::query()->where('action', 'access.denied')->get();
        $this->assertCount(count(self::ADMIN_ONLY), $denied);
        $this->assertSame($support->id, $denied[0]->admin_account_id);
        $this->assertSame('support', $denied[0]->actor_role);
        $this->assertEqualsCanonicalizing(self::ADMIN_ONLY, $denied->map(fn ($row) => $row->after['permission'])->all());

        $admin = $this->makeAdmin('admin');
        $this->signInAdmin($admin);
        foreach (P::all() as $permission) {
            $this->adminPost('/admin/_test/'.$permission)->assertOk()->assertSee('done:'.$permission);
        }
    }

    public function test_role_is_read_on_every_request(): void
    {
        $account = $this->makeAdmin('admin');
        $this->signInAdmin($account);
        $this->adminGet('/admin/audit')->assertOk();

        $account->forceFill(['role' => 'support'])->save();
        $this->adminGet('/admin/audit')->assertForbidden();
        $this->adminGet('/admin')->assertOk()->assertDontSee('Verifications waiting')->assertSee('Open reports');
    }

    public function test_real_pages_follow_the_map(): void
    {
        $this->signInAdmin($this->makeAdmin('support'));
        $this->adminGet('/admin')->assertOk()->assertSee('Reports')->assertDontSee('Fees')->assertDontSee('Audit log');
        $this->adminGet('/admin/account')->assertOk();
        $this->adminGet('/admin/audit')->assertForbidden()->assertSee('Not allowed');

        $this->signInAdmin($this->makeAdmin('admin'));
        $this->adminGet('/admin')->assertOk()->assertSee('Fees')->assertSee('Audit log')->assertSee('Verifications waiting');
        $this->adminGet('/admin/audit')->assertOk();
    }

    public function test_every_admin_page_names_a_known_permission(): void
    {
        $checked = 0;

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'admin') || ! in_array('admin.panel', $route->middleware(), true)) {
                continue;
            }

            $can = array_values(array_filter(
                Route::gatherRouteMiddleware($route),
                fn ($m) => is_string($m) && str_starts_with($m, EnsureAdminPermission::class.':'),
            ));

            $this->assertNotEmpty($can, 'No admin.can:<permission> on /'.$route->uri());
            foreach ($can as $middleware) {
                $this->assertTrue(P::exists(substr($middleware, strlen(EnsureAdminPermission::class) + 1)), $middleware);
            }
            $checked++;
        }

        $this->assertGreaterThan(count(P::all()), $checked);
    }

    public function test_a_page_with_an_unknown_permission_fails_closed(): void
    {
        Route::middleware(['admin.web', 'admin.panel', 'admin.can:typo.permission'])->get('admin/_test-typo', fn () => 'open');

        $this->signInAdmin($this->makeAdmin('admin'));
        $this->adminGet('/admin/_test-typo')->assertStatus(500)->assertDontSee('open');
    }

    // --- the API gate (EnsureAdmin, users.is_admin) is unchanged --------------------------

    public function test_api_admin_gate_still_uses_is_admin_only(): void
    {
        $apiAdmin = User::factory()->create(['is_admin' => true]);
        $plain = User::factory()->create(['is_admin' => false]);

        $this->getJson('/api/admin/reports')->assertUnauthorized();
        $this->actingAs($plain)->getJson('/api/admin/reports')->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->actingAs($plain)->getJson('/api/admin/business-listings')->assertForbidden();
        $this->actingAs($plain)->getJson('/api/admin/verifications')->assertForbidden();
        $this->actingAs($apiAdmin)->getJson('/api/admin/reports')->assertOk();
        $this->actingAs($apiAdmin)->getJson('/api/admin/business-listings')->assertOk();
        $this->actingAs($apiAdmin)->getJson('/api/admin/verifications')->assertOk();

        // A web admin sign-in (either role) does not open the API admin routes...
        foreach (['admin', 'support'] as $role) {
            $account = $this->makeAdmin($role, userAttributes: ['is_admin' => false]);
            $this->actingAs($account->user)->getJson('/api/admin/verifications')->assertForbidden();
        }

        // ...and the API flag does not open the web admin.
        $this->app['auth']->forgetGuards();
        $this->actingAs($apiAdmin)->get('/admin')->assertRedirect('/admin/login');
    }
}
