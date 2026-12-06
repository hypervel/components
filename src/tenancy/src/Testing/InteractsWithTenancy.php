<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Testing;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Database\Seeders\LandlordSeeder;
use Hypervel\Tenancy\TenancyManager;

use function is_string;

trait InteractsWithTenancy
{
    /**
     * Ensure the landlord tenant exists.
     */
    protected function setUpInteractsWithTenancy(): void
    {
        $this->app
            ->make(LandlordSeeder::class)
            ->ensureLandlordExists();
    }

    /**
     * Set the current tenant for the test.
     */
    public function actingAsTenant(Tenant&Model $tenant): static
    {
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        return $this;
    }

    /**
     * Set the landlord as the current tenant for the test.
     */
    public function actingAsLandlord(): static
    {
        $this->app->make(TenancyManager::class)->actAsLandlord();

        return $this;
    }

    /**
     * Assert that the given tenant is current.
     */
    public function assertCurrentTenant(Tenant|string $tenant): static
    {
        $expected = is_string($tenant)
            ? $tenant
            : $tenant->getTenantKey();

        $this->assertSame(
            $expected,
            $this->app->make(TenancyManager::class)->tenantKey(),
            'The current tenant is not who was expected.',
        );

        return $this;
    }

    /**
     * Assert that no tenant is current.
     */
    public function assertNoCurrentTenant(): static
    {
        $this->assertNull(
            $this->app->make(TenancyManager::class)->tenant(),
            'A tenant is currently established.',
        );

        return $this;
    }
}
