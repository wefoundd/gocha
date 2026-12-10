<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\DeviceTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * 1A-17 (docs/design/auth-tokens.md). The rule these tests protect: no token
 * a client still depends on stops working because of rotation, and shipped
 * builds (which send no capability header) are never expired or rotated.
 */
class DeviceTokenLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const HINT = 'X-Gocha-Token-Rotate';

    /** A request as a real token client sends it: fresh guard, own headers. */
    private function send(string $method, string $uri, string $token, bool $rotationCapable): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $headers = ['Authorization' => 'Bearer '.$token];
        if ($rotationCapable) {
            $headers['X-Gocha-Token-Rotation'] = '1';
        }

        return $this->withHeaders($headers)->json($method, $uri);
    }

    private function shippedBuild(string $method, string $uri, string $token): TestResponse
    {
        return $this->send($method, $uri, $token, false);
    }

    private function newBuild(string $method, string $uri, string $token): TestResponse
    {
        return $this->send($method, $uri, $token, true);
    }

    /** A token as issued before this change, or to a shipped build today. */
    private function legacyToken(User $user): string
    {
        return app(DeviceTokenService::class)->issue($user)->plainTextToken;
    }

    /** A token as issued to a rotation-capable client. */
    private function expiringToken(User $user): string
    {
        $request = Request::create('/', 'POST');
        $request->headers->set('X-Gocha-Token-Rotation', '1');

        return app(DeviceTokenService::class)->issue($user, $request)->plainTextToken;
    }

    public function test_shipped_builds_are_never_hinted_rotated_or_expired(): void
    {
        $user = User::factory()->create();
        $token = $this->legacyToken($user);

        $this->travel(3)->years();

        $this->shippedBuild('GET', '/api/me', $token)
            ->assertOk()
            ->assertHeaderMissing(self::HINT);

        // Even if such a client reached the endpoint, nothing is rotated.
        $this->shippedBuild('POST', '/api/auth/token/rotate', $token)
            ->assertOk()
            ->assertJsonPath('rotated', false);

        $this->assertSame(1, $user->tokens()->count());
        $this->assertNull(PersonalAccessToken::findToken($token)->expires_at);

        $this->travel(3)->years();

        $this->shippedBuild('GET', '/api/me', $token)->assertOk();
    }

    public function test_tokens_get_an_expiry_only_for_rotation_capable_clients(): void
    {
        $user = User::factory()->create();
        $token = $this->legacyToken($user);

        $shipped = $this->shippedBuild('POST', '/api/auth/device-token', $token)->assertOk()->json('deviceToken');
        $this->assertNull(PersonalAccessToken::findToken($shipped)->expires_at);

        $capable = $this->newBuild('POST', '/api/auth/device-token', $token)->assertOk()->json('deviceToken');
        $expiresAt = PersonalAccessToken::findToken($capable)->expires_at;
        $this->assertNotNull($expiresAt);
        $this->assertEqualsWithDelta(now()->addDays(180)->timestamp, $expiresAt->timestamp, 5);
    }

    public function test_grandfathered_token_is_rotated_on_next_use_by_a_new_build(): void
    {
        $user = User::factory()->create();
        $old = $this->legacyToken($user);

        $this->newBuild('GET', '/api/me', $old)
            ->assertOk()
            ->assertHeader(self::HINT, 'due');

        $new = $this->newBuild('POST', '/api/auth/token/rotate', $old)
            ->assertOk()
            ->assertJsonPath('rotated', true)
            ->assertJsonPath('userId', $user->id)
            ->json('deviceToken');

        $this->assertNotSame($old, $new);
        $this->assertNotNull(PersonalAccessToken::findToken($new)->expires_at);

        // First use of the successor retires the old token after a grace period.
        $this->newBuild('GET', '/api/me', $new)
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertHeaderMissing(self::HINT);

        // Requests that were already in flight with the old token still work.
        $this->travel(5)->minutes();
        $this->newBuild('GET', '/api/me', $old)->assertOk()->assertHeaderMissing(self::HINT);

        $this->travel(6)->minutes();
        $this->newBuild('GET', '/api/me', $old)
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->newBuild('GET', '/api/me', $new)->assertOk();
    }

    public function test_old_token_keeps_working_when_the_rotation_response_is_lost(): void
    {
        $user = User::factory()->create();
        $old = $this->legacyToken($user);

        // The response never reaches the client: the successor is never used.
        $this->newBuild('POST', '/api/auth/token/rotate', $old)->assertJsonPath('rotated', true);

        $this->travel(30)->days();
        $this->newBuild('GET', '/api/me', $old)->assertOk()->assertHeader(self::HINT, 'due');

        // The retry gets a working successor.
        $retry = $this->newBuild('POST', '/api/auth/token/rotate', $old)
            ->assertJsonPath('rotated', true)
            ->json('deviceToken');

        $this->newBuild('GET', '/api/me', $retry)->assertOk();
        $this->travel(11)->minutes();
        $this->newBuild('GET', '/api/me', $old)->assertUnauthorized();
        $this->newBuild('GET', '/api/me', $retry)->assertOk();
    }

    public function test_rotation_is_only_due_after_the_rotation_age(): void
    {
        $user = User::factory()->create();
        $token = $this->expiringToken($user);

        $this->newBuild('GET', '/api/me', $token)->assertOk()->assertHeaderMissing(self::HINT);
        $this->newBuild('POST', '/api/auth/token/rotate', $token)->assertOk()->assertJsonPath('rotated', false);
        $this->assertSame(1, $user->tokens()->count());

        $this->travel(15)->days();

        $this->newBuild('GET', '/api/me', $token)->assertOk()->assertHeader(self::HINT, 'due');
        $this->newBuild('POST', '/api/auth/token/rotate', $token)->assertOk()->assertJsonPath('rotated', true);
    }

    public function test_expiry_slides_with_use_and_an_idle_token_returns_401(): void
    {
        $user = User::factory()->create();
        $token = $this->expiringToken($user);

        // 300 days in total, but never idle for 180.
        $this->travel(100)->days();
        $this->newBuild('GET', '/api/me', $token)->assertOk();
        $this->travel(100)->days();
        $this->newBuild('GET', '/api/me', $token)->assertOk();
        $this->travel(100)->days();
        $this->newBuild('GET', '/api/me', $token)->assertOk();

        $this->travel(181)->days();
        $this->newBuild('GET', '/api/me', $token)
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->assertNull(app(DeviceTokenService::class)->resolveUser($token));
    }

    public function test_each_account_on_a_device_rotates_independently(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $aliceOld = $this->legacyToken($alice);
        $bobToken = $this->legacyToken($bob);

        $aliceNew = $this->newBuild('POST', '/api/auth/token/rotate', $aliceOld)
            ->assertJsonPath('userId', $alice->id)
            ->json('deviceToken');
        $this->newBuild('GET', '/api/me', $aliceNew)->assertJsonPath('user.id', $alice->id);

        $this->travel(11)->minutes();

        $this->newBuild('GET', '/api/me', $aliceOld)->assertUnauthorized();
        // Bob's token on the same device is untouched and still due.
        $this->newBuild('GET', '/api/me', $bobToken)
            ->assertOk()
            ->assertJsonPath('user.id', $bob->id)
            ->assertHeader(self::HINT, 'due');
    }

    public function test_sign_out_revokes_the_token_and_its_unconfirmed_family(): void
    {
        $user = User::factory()->create();
        $old = $this->legacyToken($user);
        $new = $this->newBuild('POST', '/api/auth/token/rotate', $old)->json('deviceToken');

        // Signing out with the old token also kills the unused successor.
        $this->newBuild('POST', '/api/auth/logout', $old)->assertOk();
        $this->assertNull(PersonalAccessToken::findToken($old));
        $this->assertNull(PersonalAccessToken::findToken($new));

        // Signing out with a successor also kills the token it replaces.
        $old = $this->legacyToken($user);
        $new = $this->newBuild('POST', '/api/auth/token/rotate', $old)->json('deviceToken');
        $this->newBuild('POST', '/api/auth/logout', $new)->assertOk();
        $this->assertNull(PersonalAccessToken::findToken($old));
        $this->assertNull(PersonalAccessToken::findToken($new));
    }

    public function test_issuing_a_token_no_longer_deletes_old_tokens_that_are_still_in_use(): void
    {
        $user = User::factory()->create();
        $token = $this->legacyToken($user);

        $this->travel(2)->years();
        $this->shippedBuild('GET', '/api/me', $token)->assertOk();

        // Used to delete every device token created over a year ago.
        $this->legacyToken($user);

        $this->shippedBuild('GET', '/api/me', $token)->assertOk();
    }

    public function test_rotation_is_rate_limited_per_token_and_a_429_does_not_end_the_session(): void
    {
        $user = User::factory()->create();
        $token = $this->legacyToken($user);
        $other = $this->legacyToken(User::factory()->create());

        for ($i = 0; $i < 12; $i++) {
            $this->newBuild('POST', '/api/auth/token/rotate', $token)->assertOk();
        }

        $this->newBuild('POST', '/api/auth/token/rotate', $token)
            ->assertStatus(429)
            ->assertJsonPath('code', 'RATE_LIMITED');

        // The limited token is still a valid session, and other tokens are not limited.
        $this->newBuild('GET', '/api/me', $token)->assertOk()->assertJsonPath('user.id', $user->id);
        $this->newBuild('POST', '/api/auth/token/rotate', $other)->assertOk();
    }

    public function test_device_token_issue_is_rate_limited(): void
    {
        $user = User::factory()->create();
        $token = $this->legacyToken($user);

        for ($i = 0; $i < 20; $i++) {
            $this->shippedBuild('POST', '/api/auth/device-token', $token)->assertOk();
        }

        $this->shippedBuild('POST', '/api/auth/device-token', $token)->assertStatus(429);
        $this->shippedBuild('GET', '/api/me', $token)->assertOk();
    }

    public function test_cookie_sessions_are_not_rotated(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withHeaders(['X-Gocha-Token-Rotation' => '1'])
            ->postJson('/api/auth/token/rotate')
            ->assertOk()
            ->assertJsonPath('rotated', false);

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_a_retired_token_does_not_get_its_long_expiry_back_from_a_stale_model(): void
    {
        $user = User::factory()->create();
        $token = $this->expiringToken($user);

        $this->travel(2)->days();

        // Loaded by one request before a parallel request retired the token.
        $stale = PersonalAccessToken::findToken($token);
        $graceEnd = now()->addMinutes(10);
        PersonalAccessToken::query()->whereKey($stale->getKey())->update([
            'rotated_at' => now(),
            'expires_at' => $graceEnd,
        ]);

        app(DeviceTokenService::class)->recordUse($stale);

        $this->assertEqualsWithDelta(
            $graceEnd->timestamp,
            PersonalAccessToken::findToken($token)->expires_at->timestamp,
            2,
        );

        $this->travel(11)->minutes();
        $this->newBuild('GET', '/api/me', $token)->assertUnauthorized();
    }

    public function test_rotation_keeps_at_most_one_unconfirmed_successor(): void
    {
        $user = User::factory()->create();
        $old = $this->legacyToken($user);

        $first = $this->newBuild('POST', '/api/auth/token/rotate', $old)->json('deviceToken');
        $second = $this->newBuild('POST', '/api/auth/token/rotate', $old)->json('deviceToken');

        $this->assertNull(PersonalAccessToken::findToken($first));
        $this->assertNotNull(PersonalAccessToken::findToken($second));
        $this->assertSame(2, $user->tokens()->count());
    }

    public function test_an_unused_rotation_sibling_dies_when_one_successor_is_confirmed(): void
    {
        $user = User::factory()->create();
        $old = $this->legacyToken($user);

        $lost = $this->newBuild('POST', '/api/auth/token/rotate', $old)->json('deviceToken');
        // A second rotation successor of the same token, as two parallel
        // rotate requests can leave behind.
        $mine = $user->createToken('device:parallel', ['account:access'], now()->addDays(180));
        $mine->accessToken->forceFill([
            'rotated_from_id' => PersonalAccessToken::findToken($old)->getKey(),
            'rotated_via' => DeviceTokenService::VIA_ROTATE,
        ])->save();

        $this->newBuild('GET', '/api/me', $mine->plainTextToken)->assertOk();

        $this->assertNull(PersonalAccessToken::findToken($lost));
        $this->newBuild('GET', '/api/me', $mine->plainTextToken)->assertOk();
    }

    /** POST /auth/switch as a token client (no cookie session). */
    private function switchTo(string $token, bool $rotationCapable = false): string
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $issued = $this->withHeaders($rotationCapable ? ['X-Gocha-Token-Rotation' => '1'] : [])
            ->postJson('/api/auth/switch', ['deviceToken' => $token])
            ->assertOk()
            ->json('deviceToken');

        // Drop the cookie session the test kernel kept.
        auth('web')->logout();

        return $issued;
    }

    public function test_two_quick_switches_leave_both_issued_tokens_valid(): void
    {
        $user = User::factory()->create();
        $old = $this->legacyToken($user);

        // A double tap: two switch requests with the same token.
        $first = $this->switchTo($old);
        $second = $this->switchTo($old);

        // The first response is used, then the second one is stored and used.
        $this->shippedBuild('GET', '/api/me', $first)->assertOk();
        $this->shippedBuild('GET', '/api/me', $second)->assertOk();
        $this->shippedBuild('GET', '/api/me', $first)->assertOk();
        $this->shippedBuild('GET', '/api/me', $second)->assertOk();

        // The replaced token is retired all the same.
        $this->travel(11)->minutes();
        $this->shippedBuild('GET', '/api/me', $old)->assertUnauthorized();
        $this->shippedBuild('GET', '/api/me', $second)->assertOk();
    }

    public function test_a_rotation_does_not_delete_a_switch_successor_on_its_way_to_the_client(): void
    {
        $user = User::factory()->create();
        $old = $this->legacyToken($user);

        // The switch response is still in flight when the same token rotates.
        $switched = $this->switchTo($old, true);
        $rotated = $this->newBuild('POST', '/api/auth/token/rotate', $old)->json('deviceToken');
        $this->assertNotNull(PersonalAccessToken::findToken($switched));

        // The rotation is confirmed first; the switch token still works after.
        $this->newBuild('GET', '/api/me', $rotated)->assertOk();
        $this->newBuild('GET', '/api/me', $switched)->assertOk();
        $this->newBuild('GET', '/api/me', $rotated)->assertOk();
    }

    public function test_a_switch_does_not_disturb_a_rotation_in_progress(): void
    {
        $user = User::factory()->create();
        $old = $this->legacyToken($user);

        $rotated = $this->newBuild('POST', '/api/auth/token/rotate', $old)->json('deviceToken');
        $switched = $this->switchTo($old, true);

        // The switch token is used first; the rotation successor that the
        // client has already written to disk must survive that.
        $this->newBuild('GET', '/api/me', $switched)->assertOk();
        $this->newBuild('GET', '/api/me', $rotated)->assertOk();
        $this->newBuild('GET', '/api/me', $switched)->assertOk();
    }

    public function test_unused_switch_successors_are_pruned_only_after_another_one_took_over(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        // Double tap: one response is used, the other never reaches a request.
        $old = $this->legacyToken($user);
        $used = $this->switchTo($old);
        $orphan = $this->switchTo($old);
        $this->shippedBuild('GET', '/api/me', $used)->assertOk();

        // Stored by the client but not used yet (offline after the switch):
        // the token it replaces is still live, so it has to stay.
        $pending = $this->switchTo($this->legacyToken($other));

        $this->artisan('gocha:device-tokens-prune')->assertSuccessful();
        $this->assertNotNull(PersonalAccessToken::findToken($orphan));

        $this->travel(25)->hours();
        $this->artisan('gocha:device-tokens-prune')->assertSuccessful();

        $this->assertNull(PersonalAccessToken::findToken($orphan));
        $this->assertNotNull(PersonalAccessToken::findToken($pending));
        $this->shippedBuild('GET', '/api/me', $used)->assertOk();
        $this->shippedBuild('GET', '/api/me', $pending)->assertOk();
    }

    public function test_sign_out_revokes_unused_siblings_but_not_a_successor_in_use(): void
    {
        $user = User::factory()->create();
        $service = app(DeviceTokenService::class);

        $old = $this->legacyToken($user);
        $oldModel = PersonalAccessToken::findToken($old);
        $mine = $service->issue($user, null, $oldModel)->plainTextToken;
        $sibling = $service->issue($user, null, $oldModel)->plainTextToken;

        $service->revokeCurrent($mine);

        $this->assertNull(PersonalAccessToken::findToken($mine));
        $this->assertNull(PersonalAccessToken::findToken($sibling));
        $this->assertNull(PersonalAccessToken::findToken($old));

        // A successor that is in use belongs to a live session: revoking the
        // retired token it replaced must not take it down.
        $old = $this->legacyToken($user);
        $inUse = $service->issue($user, null, PersonalAccessToken::findToken($old))->plainTextToken;
        $this->shippedBuild('GET', '/api/me', $inUse)->assertOk();

        $service->revokeCurrent($old);

        $this->assertNull(PersonalAccessToken::findToken($old));
        $this->shippedBuild('GET', '/api/me', $inUse)->assertOk();
    }

    public function test_rotation_kill_switch_stops_hints_and_rotation_but_not_sliding(): void
    {
        config(['gocha.auth.device_tokens.rotation_enabled' => false]);

        $user = User::factory()->create();
        $legacy = $this->legacyToken($user);
        $expiring = $this->expiringToken($user);

        $this->newBuild('GET', '/api/me', $legacy)->assertOk()->assertHeaderMissing(self::HINT);
        $this->newBuild('POST', '/api/auth/token/rotate', $legacy)->assertOk()->assertJsonPath('rotated', false);

        $this->travel(100)->days();
        $this->newBuild('GET', '/api/me', $expiring)->assertOk()->assertHeaderMissing(self::HINT);
        $this->travel(100)->days();
        $this->newBuild('GET', '/api/me', $expiring)->assertOk();
        $this->newBuild('GET', '/api/me', $legacy)->assertOk();
        $this->assertSame(2, $user->tokens()->count());
    }
}
