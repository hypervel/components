<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Testing\Factories;

use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Models\ImpersonationToken;

use function hash;

/**
 * @extends Factory<ImpersonationToken>
 */
class ImpersonationTokenFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'token_hash' => hash('sha256', fake()->unique()->uuid()),
            'source_actor_type' => 'user',
            'source_actor_id' => fake()->uuid(),
            'source_guard' => 'landlord',
            'source_host' => 'admin.example.com',
            'target_host' => fake()->unique()->uuid() . '.example.com',
            'target_guard' => 'web',
            'target_provider' => 'users',
            'user_id' => fake()->uuid(),
            'return_path' => '/',
            'expires_at' => CarbonImmutable::now()->addMinutes(5),
        ];
    }

    /**
     * Indicate that the impersonation token has expired.
     */
    public function expired(): static
    {
        return $this->state([
            'expires_at' => CarbonImmutable::now()->subSecond(),
        ]);
    }

    /**
     * Indicate that the impersonation token was consumed.
     */
    public function consumed(): static
    {
        return $this->state([
            'consumed_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * Indicate that the impersonation token was revoked.
     */
    public function revoked(): static
    {
        return $this->state([
            'revoked_at' => CarbonImmutable::now(),
        ]);
    }
}
