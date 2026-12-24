<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Grpc\Fixtures\Tenancy;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenantRepository;

class TenancyGrpcTenantRepository extends TenantRepository
{
    public const string TENANT_KEY = '019c1234-5678-7abc-8def-0123456789ab';

    /** @var array<string, Tenant> */
    private array $tenants;

    public function __construct()
    {
        $this->tenants = [
            self::TENANT_KEY => $this->tenant(
                self::TENANT_KEY,
                'Tenant',
                'tenant',
            ),
            Tenant::LANDLORD_KEY => $this->tenant(
                Tenant::LANDLORD_KEY,
                'Landlord',
                Tenant::LANDLORD_SLUG,
            ),
        ];
    }

    /**
     * Find a tenant from the integration fixture.
     */
    protected function readByKey(string $key, bool $confirm): (TenantContract&Model)|null
    {
        return $this->tenants[$key] ?? null;
    }

    /**
     * Accept every landlord boundary in tests.
     */
    public function ensureLandlordDomainIsAvailable(
        string $registrableDomain,
    ): void {
    }

    /**
     * Create an active tenant fixture.
     */
    private function tenant(
        string $key,
        string $name,
        string $slug,
    ): Tenant {
        return (new Tenant)->setRawAttributes([
            'id' => $key,
            'name' => $name,
            'slug' => $slug,
            'status' => 'active',
            'settings' => [],
        ], true);
    }
}
