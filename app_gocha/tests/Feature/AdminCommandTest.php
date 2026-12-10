<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_grant_and_revoke_admin_by_email(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com', 'is_admin' => false]);

        $this->artisan('gocha:admin', ['email' => '  Owner@Example.com '])
            ->expectsOutput('Granted admin to owner@example.com (id '.$user->id.').')
            ->assertSuccessful();
        $this->assertTrue($user->fresh()->is_admin);

        $this->artisan('gocha:admin', ['email' => 'owner@example.com'])
            ->expectsOutput('owner@example.com (id '.$user->id.') is already an admin. Nothing changed.')
            ->assertSuccessful();

        $this->artisan('gocha:admin', ['email' => 'owner@example.com', '--revoke' => true])
            ->expectsOutput('Revoked admin from owner@example.com (id '.$user->id.').')
            ->assertSuccessful();
        $this->assertFalse($user->fresh()->is_admin);
    }

    public function test_unknown_email_fails_without_changes(): void
    {
        $other = User::factory()->create(['is_admin' => false]);

        $this->artisan('gocha:admin', ['email' => 'nobody@example.com'])
            ->expectsOutput('No user found with email nobody@example.com. Nothing changed.')
            ->assertFailed();

        $this->artisan('gocha:admin', ['email' => 'nobody@example.com', '--revoke' => true])
            ->assertFailed();

        $this->assertFalse($other->fresh()->is_admin);
    }
}
