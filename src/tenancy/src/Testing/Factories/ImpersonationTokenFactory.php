<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Testing\Factories;

use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Database\Schema\Builder;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Models\ImpersonationToken;

use function hash;
use function strtolower;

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
            'source_actor_id' => $this->morphKeyValue(),
            'source_guard' => 'landlord',
            'source_host' => 'admin.example.com',
            'target_host' => fake()->unique()->uuid() . '.example.com',
            'target_guard' => 'web',
            'target_provider' => 'users',
            'user_id' => $this->morphKeyValue(),
            'return_path' => '/',
            'expires_at' => CarbonImmutable::now()->addMinutes(5),
        ];
    }

    /**
     * Return a default key matching the configured morph key type.
     */
    protected function morphKeyValue(): int|string
    {
        return match (Builder::$defaultMorphKeyType) {
            'uuid' => fake()->uuid(),
            'ulid' => strtolower((string) Str::ulid()),
            default => fake()->numberBetween(1, 1_000_000),
        };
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
