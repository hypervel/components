<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Actions\CreateTenant;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantCreated;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;

class CreateTenantTest extends TestCase
{
    use DatabaseTruncation;

    /**
     * Assert creation provisions every configured platform surface atomically.
     */
    public function testCreatesTenantAndConfiguredPlatformDomains(): void
    {
        CarbonImmutable::setTestNow('2026-08-24 12:00:00.500000');
        $this->configurePlatformDomain();

        $tenant = $this->app->make(CreateTenant::class)->handle([
            'name' => 'Acme',
            'slug' => 'Acme',
        ]);

        $this->assertSame(TenantStatus::Active, $tenant->getTenantStatus());
        $this->assertSame('acme', $tenant->getTenantIdentifier());
        $this->assertSame(
            '2026-08-24 12:00:01',
            $tenant->getTenantActivatedAt()?->format('Y-m-d H:i:s'),
        );

        $domain = $this->app
            ->make(TenancyManager::class)
            ->forTenant(
                $tenant,
                static fn (): ?TenantDomain => TenantDomain::query()->first(),
            );

        $this->assertSame('acme.example.com', $domain?->domain);
        $this->assertTrue($domain?->is_primary);
        $this->assertTrue($domain?->isServing());
    }

    /**
     * Assert created and repository-hydrated tenants share one model identity.
     */
    public function testCreatedTenantMatchesRepositoryHydration(): void
    {
        $tenant = $this->app->make(CreateTenant::class)->handle([
            'name' => 'Acme',
            'slug' => 'acme',
        ]);
        $resolved = $this->app
            ->make(TenantRepository::class)
            ->findByKey($tenant->getTenantKey());

        $this->assertNotNull($resolved);
        $this->assertTrue($tenant->is($resolved));
    }

    /**
     * Assert creation accepts provisioning but rejects every later status.
     */
    public function testAcceptsOnlyInitialTenantStatuses(): void
    {
        $tenant = $this->app->make(CreateTenant::class)->handle(
            ['name' => 'Provisioning'],
            TenantStatus::Provisioning,
        );

        $this->assertSame(
            TenantStatus::Provisioning,
            $tenant->getTenantStatus(),
        );
        $this->assertNull($tenant->getTenantActivatedAt());

        $this->expectException(TenantLifecycleException::class);
        $this->app->make(CreateTenant::class)->handle(
            ['name' => 'Archived'],
            TenantStatus::Archived,
        );
    }

    /**
     * Assert the lifecycle owner derives the initial activation boundary.
     */
    public function testRejectsACallerSuppliedActivationBoundary(): void
    {
        $this->expectException(TenantLifecycleException::class);
        $this->expectExceptionMessage('Tenant column [activated_at]');

        $tenant = new Tenant([
            'name' => 'Acme',
            'slug' => 'acme',
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
        $tenant->activated_at = CarbonImmutable::now();
        $tenant->save();
    }

    /**
     * Assert an invalid platform label rolls back the tenant root.
     */
    public function testRollsBackCreationWhenPlatformProvisioningFails(): void
    {
        $this->configurePlatformDomain();

        try {
            $this->app->make(CreateTenant::class)->handle([
                'name' => 'Invalid',
                'slug' => 'invalid.slug',
            ]);

            $this->fail('Expected invalid platform composition.');
        } catch (InvalidDomainException) {
            $this->assertNull(
                Tenant::query()->where('name', 'Invalid')->first(),
            );
        }
    }

    /**
     * Assert the creation event uses its payload after caller-frame restoration.
     */
    public function testDispatchesCreationAfterTheOutermostCommit(): void
    {
        $caller = Tenant::create([
            'name' => 'Caller',
            'slug' => 'caller',
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($caller);
        $seen = [];
        $this->app->make(Dispatcher::class)->listen(
            TenantCreated::class,
            function (TenantCreated $event) use (&$seen, $tenancy): void {
                $seen = [
                    $event->tenant->getTenantIdentifier(),
                    $tenancy->tenantKey(),
                ];
            },
        );
        $model = new Tenant;

        $model->getConnection()->transaction(function (): void {
            $this->app->make(CreateTenant::class)->handle([
                'name' => 'Created',
                'slug' => 'created',
            ]);

            $this->assertSame(
                'caller',
                $this->app
                    ->make(TenancyManager::class)
                    ->tenant()?->getTenantIdentifier(),
            );
        });

        $this->assertSame(['created', $caller->id], $seen);
    }

    /**
     * Configure one primary platform domain.
     */
    protected function configurePlatformDomain(): void
    {
        $this->app->make(Repository::class)->set(
            'tenancy.domains.platform_domains',
            [
                'app' => [
                    'base_domain' => 'example.com',
                    'role' => 'app',
                    'primary' => true,
                ],
            ],
        );
    }
}
