<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\DeviceTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AuthSessionSwitchTest extends TestCase
{
    use RefreshDatabase;

    public function test_switch_logs_the_session_in_as_the_token_owner(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $bobToken = app(DeviceTokenService::class)->issue($bob)->plainTextToken;

        // The browser session currently belongs to Alice.
        $this->actingAs($alice);

        $this->postJson('/api/auth/switch', ['deviceToken' => $bobToken])
            ->assertOk()
            ->assertJsonPath('user.id', $bob->id)
            ->assertJsonPath('account.id', $bob->id);

        $this->assertSame($bob->id, auth('web')->id());
    }

    public function test_messages_sent_after_switch_are_attributed_to_the_new_user(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $bobToken = app(DeviceTokenService::class)->issue($bob)->plainTextToken;

        $conversationId = $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $bob->id,
        ])->json('conversation.id');

        $rotatedToken = $this->postJson('/api/auth/switch', ['deviceToken' => $bobToken])
            ->assertOk()
            ->json('deviceToken');

        // Drop the actingAs override so the next request authenticates the
        // way a real client does after switching (with the rotated token).
        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$rotatedToken)
            ->postJson("/api/conversations/{$conversationId}/messages", [
                'text' => 'From Bob',
            ])->assertCreated()
            ->assertJsonPath('message.senderUserId', $bob->id)
            ->assertJsonPath('message.isOutgoing', true);
    }

    public function test_switch_rotates_the_device_token(): void
    {
        $bob = User::factory()->create();
        $bobToken = app(DeviceTokenService::class)->issue($bob)->plainTextToken;

        $response = $this->postJson('/api/auth/switch', ['deviceToken' => $bobToken])
            ->assertOk();

        $newToken = $response->json('deviceToken');
        $this->assertNotSame($bobToken, $newToken);
        $this->assertNotNull(PersonalAccessToken::findToken($newToken));

        // A token client whose switch response got lost still holds the old
        // token, so it stays valid until the new one is actually used.
        $this->assertNotNull(app(DeviceTokenService::class)->findValid($bobToken));

        // A token client has no cookie session; drop the one the test kernel kept.
        auth('web')->logout();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$newToken)->getJson('/api/me')->assertOk();

        $this->travel(11)->minutes();

        $this->assertNull(app(DeviceTokenService::class)->findValid($bobToken));
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$bobToken)->getJson('/api/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$newToken)->getJson('/api/me')->assertOk();
    }

    public function test_web_session_switch_revokes_the_presented_token_at_once(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $bobToken = app(DeviceTokenService::class)->issue($bob)->plainTextToken;

        $this->actingAs($alice)
            ->withHeaders(['Origin' => 'http://localhost', 'Referer' => 'http://localhost'])
            ->postJson('/api/auth/switch', ['deviceToken' => $bobToken])
            ->assertOk()
            ->assertJsonPath('user.id', $bob->id);

        $this->assertNull(PersonalAccessToken::findToken($bobToken));
    }

    public function test_switch_rejects_a_token_that_belongs_to_another_account(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $carol = User::factory()->create();
        app(\App\Services\Auth\AccountLinkService::class)->link($alice, $bob);
        $carolToken = app(DeviceTokenService::class)->issue($carol)->plainTextToken;

        $this->actingAs($alice)
            ->postJson('/api/auth/switch', ['userId' => $bob->id, 'deviceToken' => $carolToken])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_DEVICE_TOKEN');

        $this->assertSame($alice->id, auth('web')->id());
    }

    public function test_switch_rejects_an_expired_device_token(): void
    {
        $bob = User::factory()->create();
        $issued = app(DeviceTokenService::class)->issue($bob);
        $issued->accessToken->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->postJson('/api/auth/switch', ['deviceToken' => $issued->plainTextToken])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_DEVICE_TOKEN');
    }

    public function test_switch_to_own_account_needs_no_extra_token(): void
    {
        $alice = User::factory()->create();

        $this->actingAs($alice)
            ->postJson('/api/auth/switch', ['userId' => $alice->id])
            ->assertOk()
            ->assertJsonPath('user.id', $alice->id);
    }

    public function test_switch_by_user_id_without_any_proof_is_rejected(): void
    {
        $bob = User::factory()->create();

        $this->postJson('/api/auth/switch', ['userId' => $bob->id])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_switch_rejects_unknown_and_non_device_tokens(): void
    {
        $this->postJson('/api/auth/switch', ['deviceToken' => 'not-a-real-token'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_DEVICE_TOKEN');

        $bob = User::factory()->create();
        $plainToken = $bob->createToken('test')->plainTextToken;

        $this->postJson('/api/auth/switch', ['deviceToken' => $plainToken])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_DEVICE_TOKEN');
    }
}
