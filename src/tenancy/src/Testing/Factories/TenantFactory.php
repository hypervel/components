<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Testing\Factories;

use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;

/**
 * @extends Factory<Tenant>
 */
class TenantFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'status' => TenantStatus::Active,
            'settings' => [],
        ];
    }

    /**
     * Indicate that the tenant is suspended after creation.
     *
     * This state uses an after-creating callback, so make() returns an active tenant.
     */
    public function suspended(): static
    {
        return $this->afterCreating(function (Tenant $tenant): void {
            $tenant->status = TenantStatus::Suspended;
            $tenant->archived_at = null;
            $tenant->purge_eligible_at = null;
            $tenant->withLifecycleMutation(
                static fn (): bool => $tenant->save(),
            );
        });
    }

    /**
     * Indicate that the tenant is archived after creation.
     *
     * This state uses an after-creating callback, so make() returns an active tenant.
     */
    public function archived(): static
    {
        return $this->afterCreating(function (Tenant $tenant): void {
            $now = CarbonImmutable::now();
            $graceDays = Container::getInstance()
                ->make(Repository::class)
                ->integer('tenancy.purge.grace_days');

            $tenant->status = TenantStatus::Archived;
            $tenant->archived_at = $now;
            $tenant->purge_eligible_at = $now->addDays($graceDays);
            $tenant->withLifecycleMutation(
                static fn (): bool => $tenant->save(),
            );
        });
    }
}
