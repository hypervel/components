<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Testing\Factories;

use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Models\TenantDomain;

/**
 * @extends Factory<TenantDomain>
 */
class TenantDomainFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'domain' => fake()->unique()->uuid() . '.example.com',
            'type' => 'app',
            'is_primary' => false,
        ];
    }

    /**
     * Indicate that the domain is verified after creation.
     *
     * This state uses an after-creating callback, so make() returns an unverified domain.
     */
    public function verified(): static
    {
        return $this->afterCreating(function (TenantDomain $domain): void {
            $domain->is_verified = true;
            $domain->verified_at = CarbonImmutable::now();
            $domain->save();
        });
    }

    /**
     * Indicate that the domain is unverified after creation.
     *
     * This state uses an after-creating callback, so make() returns an unverified domain.
     */
    public function unverified(): static
    {
        return $this->afterCreating(function (TenantDomain $domain): void {
            $domain->is_verified = false;
            $domain->verified_at = null;
            $domain->save();
        });
    }

    /**
     * Indicate that the domain is routing-valid after creation.
     *
     * This state uses an after-creating callback, so make() returns an unvalidated domain.
     */
    public function validated(): static
    {
        return $this->afterCreating(function (TenantDomain $domain): void {
            $domain->is_validated = true;
            $domain->validated_at = CarbonImmutable::now();
            $domain->save();
        });
    }

    /**
     * Indicate that the domain is activated after creation.
     *
     * This state uses an after-creating callback, so make() returns an unactivated domain.
     */
    public function activated(): static
    {
        return $this->afterCreating(function (TenantDomain $domain): void {
            $domain->activated_at = CarbonImmutable::now();
            $domain->save();
        });
    }

    /**
     * Indicate that the domain is primary.
     */
    public function primary(): static
    {
        return $this->state([
            'is_primary' => true,
        ]);
    }

    /**
     * Set the domain role.
     */
    public function type(string $type): static
    {
        return $this->state([
            'type' => $type,
        ]);
    }
}
