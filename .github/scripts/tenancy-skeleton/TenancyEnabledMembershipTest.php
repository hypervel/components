<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Tenancy\Actions\CreateTenant;
use Tests\TestCase;

class TenancyEnabledMembershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_integer_user_membership_and_authenticated_tenant_routing(): void
    {
        $createTenant = $this->app->make(CreateTenant::class);
        $acme = $createTenant->handle(['name' => 'Acme', 'slug' => 'acme']);
        $beta = $createTenant->handle(['name' => 'Beta', 'slug' => 'beta']);

        $user = User::factory()->create();
        $this->assertIsInt($user->getKey());

        $user->grantTenantAccess($acme);

        $this->assertTrue($user->belongsToTenant($acme));
        $this->assertFalse($user->belongsToTenant($beta));
        $this->assertSame(
            [$acme->getTenantKey()],
            $user->accessibleTenants()->getCollection()->modelKeys(),
        );

        $this->flushSession();
        $this->actingAs($user)
            ->get(tenant_route($acme, 'app', 'dashboard'))
            ->assertOk()
            ->assertSeeText('acme');

        $this->flushSession();
        $this->actingAs($user)
            ->get(tenant_route($beta, 'app', 'dashboard'))
            ->assertNotFound();

        $user->grantTenantAccess($beta);
        $user->revokeTenantAccess($acme);

        $this->flushSession();
        $this->actingAs($user)
            ->get(tenant_route($beta, 'app', 'dashboard'))
            ->assertOk()
            ->assertSeeText('beta');

        $this->flushSession();
        $this->actingAs($user)
            ->get(tenant_route($acme, 'app', 'dashboard'))
            ->assertNotFound();
    }
}
