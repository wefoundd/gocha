<?php

namespace Tests\Feature;

use App\Models\DevicePushToken;
use App\Models\User;
use App\Services\Auth\AccountLinkService;
use App\Services\Auth\DeviceTokenService;
use App\Services\Push\PushTokenRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Push token lifecycle (docs/design/push.md, section 3): register, refresh,
 * several accounts on one device, and every way a token is removed.
 */
class PushTokenTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = 'device-phone-0001';

    private const TABLET = 'device-tablet-0002';

    public function test_an_account_registers_and_refreshes_its_token_for_a_device(): void
    {
        $alice = User::factory()->create();

        $this->travelTo(now()->subDay());
        $this->register($alice, self::PHONE, 'fcm-token-first-0001', 'android', '1.0.2')
            ->assertOk()
            ->assertJsonPath('pushToken.deviceId', self::PHONE)
            ->assertJsonPath('pushToken.platform', 'android')
            ->assertJsonPath('pushToken.appVersion', '1.0.2')
            ->assertJsonPath('pushEnabled', false)
            ->assertJsonMissingPath('pushToken.token');
        $this->travelBack();

        // Refresh: same device and account, new token and version. Still one row.
        $this->register($alice, self::PHONE, 'fcm-token-second-0002', 'android', '1.0.3')->assertOk();

        $this->assertDatabaseCount('device_push_tokens', 1);
        $row = DevicePushToken::query()->firstOrFail();
        $this->assertSame('fcm-token-second-0002', $row->token);
        $this->assertSame('1.0.3', $row->app_version);
        $this->assertTrue($row->last_seen_at->greaterThan(now()->subMinute()));
    }

    public function test_registration_needs_a_session_and_valid_fields(): void
    {
        $this->putJson('/api/me/push-token', [
            'deviceId' => self::PHONE, 'platform' => 'ios', 'token' => 'fcm-token-first-0001',
        ])->assertUnauthorized();

        $alice = User::factory()->create();
        $this->register($alice, self::PHONE, 'fcm-token-first-0001', 'windows')->assertStatus(422);
        $this->register($alice, 'bad id!', 'fcm-token-first-0001', 'ios')->assertStatus(422);
        $this->assertDatabaseCount('device_push_tokens', 0);
    }

    public function test_several_accounts_on_one_device_each_keep_their_own_row(): void
    {
        $alice = User::factory()->create();
        $work = User::factory()->create();

        // One install has one FCM token: both accounts register the same one.
        $this->register($alice, self::PHONE, 'fcm-token-shared-0001', 'ios')->assertOk();
        $this->register($work, self::PHONE, 'fcm-token-shared-0001', 'ios')->assertOk();
        $this->register($alice, self::TABLET, 'fcm-token-tablet-0002', 'android')->assertOk();

        $this->assertDatabaseCount('device_push_tokens', 3);

        // Removing one account from the phone leaves the other account and the tablet alone.
        $this->actingAs($alice)->deleteJson('/api/me/push-token', ['deviceId' => self::PHONE])
            ->assertOk()->assertJsonPath('ok', true);

        $this->assertSame([], $this->devicesOf($alice, self::PHONE));
        $this->assertSame([self::PHONE], $this->devicesOf($work));
        $this->assertSame([self::TABLET], $this->devicesOf($alice));

        // Idempotent, and the device id may come as a header.
        $this->actingAs($alice)->deleteJson('/api/me/push-token', [], ['X-Gocha-Device-Id' => self::PHONE])->assertOk();
        $this->actingAs($alice)->deleteJson('/api/me/push-token')->assertStatus(422);
    }

    public function test_a_token_that_arrives_under_a_new_device_id_drops_every_older_row_with_it(): void
    {
        $alice = User::factory()->create();
        $work = User::factory()->create();
        $newOwner = User::factory()->create();
        $this->register($alice, self::PHONE, 'fcm-token-shared-0001', 'ios');
        $this->register($work, self::PHONE, 'fcm-token-shared-0001', 'ios');
        $this->register($alice, self::TABLET, 'fcm-token-tablet-0002', 'android');

        // The app data was wiped: new device id, same FCM token, somebody else signs in.
        // Alice and her work account must stop getting notifications on that phone.
        $this->register($newOwner, 'device-phone-wiped', 'fcm-token-shared-0001', 'ios')->assertOk();

        $this->assertSame(['device-phone-wiped'], $this->devicesOf($newOwner));
        $this->assertSame([], $this->devicesOf($work));
        $this->assertSame([self::TABLET], $this->devicesOf($alice));
    }

    public function test_signing_out_removes_the_tokens_registered_with_that_sign_in_even_without_a_device_id(): void
    {
        $alice = User::factory()->create();
        $phone = app(DeviceTokenService::class)->issue($alice);
        $tablet = app(DeviceTokenService::class)->issue($alice);
        $this->registerWith($phone->plainTextToken, self::PHONE, 'fcm-token-phone-00001');
        $this->registerWith($tablet->plainTextToken, self::TABLET, 'fcm-token-tablet-0002');

        $this->assertSame(
            (int) $phone->accessToken->id,
            (int) DevicePushToken::query()->where('device_id', self::PHONE)->value('personal_access_token_id'),
        );

        // An old build: no device id anywhere in the request.
        $this->app['auth']->forgetGuards();
        $this->withToken($phone->plainTextToken)->postJson('/api/auth/logout', ['device_only' => true])->assertOk();

        $this->assertSame([self::TABLET], $this->devicesOf($alice));

        // Revoked or pruned by any other path: the row goes with the Sanctum token.
        $tablet->accessToken->delete();
        $this->assertSame([], $this->devicesOf($alice));
    }

    public function test_a_rotated_sign_in_keeps_its_push_token(): void
    {
        $alice = User::factory()->create();
        $tokens = app(DeviceTokenService::class);
        $old = $tokens->issue($alice);
        $this->registerWith($old->plainTextToken, self::PHONE, 'fcm-token-phone-00001');

        $new = $tokens->rotate($old->accessToken->fresh());
        $this->assertNotNull($new);
        // First use of the successor confirms the rotation and takes the push row along.
        $this->app['auth']->forgetGuards();
        $this->withToken($new->plainTextToken)->getJson('/api/me')->assertOk();

        $this->assertSame(
            (int) $new->accessToken->id,
            (int) DevicePushToken::query()->where('device_id', self::PHONE)->value('personal_access_token_id'),
        );

        // The retired token is deleted later: the row must survive it.
        $old->accessToken->delete();
        $this->assertSame([self::PHONE], $this->devicesOf($alice));
    }

    public function test_an_account_keeps_a_limited_number_of_devices(): void
    {
        $alice = User::factory()->create();
        $registry = app(PushTokenRegistry::class);
        $max = PushTokenRegistry::MAX_DEVICES_PER_USER;

        for ($i = 1; $i <= $max; $i++) {
            $this->travelTo(now()->addMinute());
            $registry->register($alice, sprintf('device-number-%04d', $i), 'android', sprintf('fcm-token-number-%04d', $i), null);
        }
        $this->travelTo(now()->addMinute());
        $registry->register($alice, 'device-number-new1', 'android', 'fcm-token-number-new1', null);

        $devices = $this->devicesOf($alice);
        $this->assertCount($max, $devices);
        // The longest unseen device made room.
        $this->assertNotContains('device-number-0001', $devices);
        $this->assertContains('device-number-new1', $devices);
    }

    public function test_sign_out_removes_only_that_account_on_that_device(): void
    {
        $alice = User::factory()->create();
        $work = User::factory()->create();
        $this->register($alice, self::PHONE, 'fcm-token-shared-0001', 'ios');
        $this->register($work, self::PHONE, 'fcm-token-shared-0001', 'ios');
        $this->register($alice, self::TABLET, 'fcm-token-tablet-0002', 'android');
        $this->app['auth']->forgetGuards();

        $bearer = app(DeviceTokenService::class)->issue($alice)->plainTextToken;

        $this->withToken($bearer)
            ->postJson('/api/auth/logout', ['device_only' => true, 'deviceId' => self::PHONE])
            ->assertOk();

        $this->assertSame([self::TABLET], $this->devicesOf($alice));
        $this->assertSame([self::PHONE], $this->devicesOf($work));

        // The clear-session route does the same, with the device id as a header.
        $this->app['auth']->forgetGuards();
        $bearer = app(DeviceTokenService::class)->issue($work)->plainTextToken;
        $this->withToken($bearer)
            ->withHeaders(['X-Gocha-Device-Id' => self::PHONE])
            ->getJson('/api/auth/clear-session')
            ->assertOk();

        $this->assertSame([], $this->devicesOf($work));
        $this->assertSame([self::TABLET], $this->devicesOf($alice));
    }

    public function test_sign_out_without_a_device_id_still_signs_out(): void
    {
        $alice = User::factory()->create();
        $this->register($alice, self::PHONE, 'fcm-token-shared-0001', 'ios');
        $this->app['auth']->forgetGuards();

        $bearer = app(DeviceTokenService::class)->issue($alice)->plainTextToken;
        $this->withToken($bearer)->postJson('/api/auth/logout', ['device_only' => true])
            ->assertOk()->assertJsonPath('message', 'Signed out.');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_deleting_the_account_removes_all_its_tokens(): void
    {
        $alice = User::factory()->create();
        $work = User::factory()->create();
        $this->register($alice, self::PHONE, 'fcm-token-shared-0001', 'ios');
        $this->register($alice, self::TABLET, 'fcm-token-tablet-0002', 'android');
        $this->register($work, self::PHONE, 'fcm-token-shared-0001', 'ios');

        $this->actingAs($alice)->postJson('/api/account/delete', ['confirm' => 'DELETE'])->assertOk();

        $this->assertSame(0, DevicePushToken::query()->where('user_id', $alice->id)->count());
        $this->assertSame([self::PHONE], $this->devicesOf($work));
    }

    public function test_unlinking_removes_the_other_account_from_this_device_only(): void
    {
        $alice = User::factory()->create();
        $work = User::factory()->create();
        $stranger = User::factory()->create();
        app(AccountLinkService::class)->link($alice, $work);
        $this->register($alice, self::PHONE, 'fcm-token-shared-0001', 'ios');
        $this->register($work, self::PHONE, 'fcm-token-shared-0001', 'ios');
        $this->register($work, self::TABLET, 'fcm-token-tablet-0002', 'android');
        $this->register($stranger, self::PHONE, 'fcm-token-shared-0001', 'ios');

        // Not linked: an unlink call cannot be used to drop someone else's token.
        $this->actingAs($alice)
            ->postJson('/api/accounts/unlink', ['userId' => $stranger->id, 'deviceId' => self::PHONE])
            ->assertOk();
        $this->assertSame([self::PHONE], $this->devicesOf($stranger));

        $this->actingAs($alice)
            ->postJson('/api/accounts/unlink', ['userId' => $work->id, 'deviceId' => self::PHONE])
            ->assertOk();

        $this->assertSame([self::TABLET], $this->devicesOf($work));
        $this->assertSame([self::PHONE], $this->devicesOf($alice));
    }

    private function register(User $user, string $deviceId, string $token, string $platform, ?string $appVersion = null)
    {
        return $this->actingAs($user)->putJson('/api/me/push-token', array_filter([
            'deviceId' => $deviceId,
            'platform' => $platform,
            'token' => $token,
            'appVersion' => $appVersion,
        ]));
    }

    private function registerWith(string $bearer, string $deviceId, string $token): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($bearer)->putJson('/api/me/push-token', [
            'deviceId' => $deviceId,
            'platform' => 'ios',
            'token' => $token,
        ])->assertOk();
    }

    /** @return list<string> */
    private function devicesOf(User $user, ?string $deviceId = null): array
    {
        return DevicePushToken::query()
            ->where('user_id', $user->id)
            ->when($deviceId, fn ($query) => $query->where('device_id', $deviceId))
            ->orderBy('device_id')
            ->pluck('device_id')
            ->all();
    }
}
