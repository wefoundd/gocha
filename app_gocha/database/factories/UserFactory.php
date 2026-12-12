<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            // fake()->unique() only holds within one PHP process; the MariaDB
            // concurrency tests create users from several worker processes in
            // one database, so a random suffix keeps the address unique there too.
            'email' => Str::before(fake()->unique()->safeEmail(), '@').'.'.Str::lower(Str::random(10)).'@example.com',
            'email_verified_at' => now(),
            'primary_login_channel' => 'email',
            'language' => 'en',
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * The user opted in to AI features (translation, Catch Up, Gocha AI).
     */
    public function aiEnabled(): static
    {
        return $this->state(fn (array $attributes) => [
            'ai_features_enabled' => true,
            'ai_consent_decided_at' => now(),
            'ai_consent_version' => 1,
            'ai_consent_version_agreed_at' => now(),
        ]);
    }

    /**
     * The user agreed to the always-on AI wording (consent version 2, 4-02).
     */
    public function aiAlwaysOn(): static
    {
        return $this->state(fn (array $attributes) => [
            'ai_features_enabled' => true,
            'ai_consent_decided_at' => now(),
            'ai_consent_version' => 2,
            'ai_consent_version_agreed_at' => now(),
        ]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    public function phonePrimary(string $phone = '+15551234567'): static
    {
        return $this->state(fn (array $attributes) => [
            'email' => null,
            'email_verified_at' => null,
            'phone' => $phone,
            'phone_verified_at' => now(),
            'primary_login_channel' => 'phone',
        ]);
    }
}
