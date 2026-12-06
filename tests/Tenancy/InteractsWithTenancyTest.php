<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\Testing\InteractsWithTenancy;

class InteractsWithTenancyTest extends TestCase
{
    use InteractsWithTenancy;
    use RefreshDatabase;

    /**
     * Assert trait setup leaves the landlord invariant established.
     */
    public function testEnsuresLandlordExists(): void
    {
        $this->assertTrue(
            Tenant::query()->whereKey(Tenant::LANDLORD_KEY)->exists(),
        );
        $this->assertNoCurrentTenant();
    }

    /**
     * Assert a customer tenant can be established and asserted fluently.
     */
    public function testActsAsTenant(): void
    {
        $tenant = Tenant::factory()->create();

        $this->assertSame($this, $this->actingAsTenant($tenant));
        $this->assertCurrentTenant($tenant)
            ->assertCurrentTenant($tenant->id);
    }

    /**
     * Assert the landlord can be established through the same manager.
     */
    public function testActsAsLandlord(): void
    {
        $this->assertSame($this, $this->actingAsLandlord());
        $this->assertCurrentTenant(Tenant::LANDLORD_KEY);
        $this->assertTrue(
            $this->app->make(TenancyManager::class)->isLandlord(),
        );
    }

    /**
     * Assert the empty-context assertion follows manager state.
     */
    public function testAssertsNoCurrentTenant(): void
    {
        $tenant = Tenant::factory()->create();

        $this->actingAsTenant($tenant);
        $this->app->make(TenancyManager::class)->forgetTenant();

        $this->assertNoCurrentTenant();
    }
}
