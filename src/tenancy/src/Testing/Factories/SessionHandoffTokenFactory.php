<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Testing\Factories;

use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Database\Schema\Builder;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Models\SessionHandoffToken;

use function hash;
use function strtolower;

/**
 * @extends Factory<SessionHandoffToken>
 */
class SessionHandoffTokenFactory extends Factory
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
            'source_host' => fake()->unique()->uuid() . '.example.com',
            'target_host' => fake()->unique()->uuid() . '.example.com',
            'guard' => 'web',
            'provider' => 'users',
            'user_id' => $this->morphKeyValue(),
            'return_path' => '/',
            'expires_at' => CarbonImmutable::now()->addMinute(),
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
     * Indicate that the handoff token has expired.
     */
    public function expired(): static
    {
        return $this->state([
            'expires_at' => CarbonImmutable::now()->subSecond(),
        ]);
    }

    /**
     * Indicate that the handoff token was consumed.
     */
    public function consumed(): static
    {
        return $this->state([
            'consumed_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * Indicate that the handoff token was revoked.
     */
    public function revoked(): static
    {
        return $this->state([
            'revoked_at' => CarbonImmutable::now(),
        ]);
    }
}
