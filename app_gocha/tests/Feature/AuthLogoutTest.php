<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthLogoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_logout_clears_the_web_session(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/me')->assertOk();

        $this
            ->withHeaders([
                'Origin' => 'http://localhost',
                'Referer' => 'http://localhost',
            ])
            ->actingAs($user)
            ->postJson('/api/auth/logout')
            ->assertOk()
            ->assertJsonPath('message', 'Signed out.');

        $this->app['auth']->forgetGuards();

        $this->getJson('/api/me')->assertUnauthorized();
    }

    public function test_clear_session_endpoint_clears_web_session(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/me')->assertOk();

        $this
            ->withHeaders([
                'Origin' => 'http://localhost',
                'Referer' => 'http://localhost',
            ])
            ->getJson('/api/auth/clear-session')
            ->assertOk()
            ->assertJsonPath('message', 'Session cleared.');

        $this->app['auth']->forgetGuards();

        $this->getJson('/api/me')->assertUnauthorized();
    }

    public function test_clear_session_works_via_post(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/me')->assertOk();

        $this
            ->withHeaders([
                'Origin' => 'http://localhost',
                'Referer' => 'http://localhost',
            ])
            ->postJson('/api/auth/clear-session')
            ->assertOk()
            ->assertJsonPath('message', 'Session cleared.');

        $this->app['auth']->forgetGuards();

        $this->getJson('/api/me')->assertUnauthorized();
    }

    public function test_legacy_get_clear_session_ignores_cross_site_browser_requests(): void
    {
        $user = User::factory()->create()->fresh();

        foreach (['cross-site', 'same-site'] as $fetchSite) {
            $this->actingAs($user)
                ->withHeaders(['Sec-Fetch-Site' => $fetchSite])
                ->getJson('/api/auth/clear-session')
                ->assertForbidden();

            $this->assertSame($user->id, auth('web')->id());
            $this->getJson('/api/me')->assertOk();
        }
    }

    public function test_legacy_get_clear_session_still_revokes_a_shipped_build_token(): void
    {
        $user = User::factory()->create();
        $token = app(\App\Services\Auth\DeviceTokenService::class)->issue($user)->plainTextToken;

        // Native clients send no Sec-Fetch-Site header.
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/auth/clear-session')
            ->assertOk()
            ->assertJsonPath('message', 'Session cleared.');

        $this->assertNull(\Laravel\Sanctum\PersonalAccessToken::findToken($token));
    }

    public function test_otp_request_succeeds_with_stale_csrf_header(): void
    {
        User::factory()->create(['email' => 'nate@wefoundd.com']);

        $this
            ->withHeaders([
                'Origin' => 'http://localhost',
                'Referer' => 'http://localhost',
                'X-XSRF-TOKEN' => 'stale-token',
            ])
            ->postJson('/api/auth/otp/request', [
                'channel' => 'email',
                'identifier' => 'nate@wefoundd.com',
                'mode' => 'signin',
            ])
            ->assertOk();
    }

    public function test_logout_works_without_prior_guard_check(): void
    {
        $user = User::factory()->create();

        $this
            ->withHeaders([
                'Origin' => 'http://localhost',
                'Referer' => 'http://localhost',
            ])
            ->actingAs($user)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->app['auth']->forgetGuards();

        $this->getJson('/api/me')->assertUnauthorized();
    }
}
