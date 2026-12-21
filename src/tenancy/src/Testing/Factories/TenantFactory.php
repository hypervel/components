<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Testing\Factories;

use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;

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

    /**
     * Provision a serving domain for the tenant after creation.
     *
     * This state uses an after-creating callback, so make() does not create a domain.
     */
    public function withDomain(
        ?string $domain = null,
        string $role = 'app',
        bool $primary = true,
    ): static {
        return $this->afterCreating(function (Tenant $tenant) use ($domain, $role, $primary): void {
            $attributes = ['tenant_id' => $tenant->getTenantKey()];

            if ($domain !== null) {
                $attributes['domain'] = $domain;
            }

            $factory = TenantDomain::factory()
                ->connection($tenant->getConnectionName())
                ->type($role)
                ->verified()
                ->validated()
                ->activated()
                ->state($attributes);

            if ($primary) {
                $factory = $factory->primary();
            }

            Container::getInstance()->make(TenancyManager::class)->withoutTenantScope(
                static fn (): TenantDomain => $factory->create(),
            );
        });
    }
}
