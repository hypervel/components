<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\QueryException;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;

class TenantDomainTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The tenant used by the current test.
     */
    protected ?Tenant $tenant = null;

    /**
     * Assert custom domains are normalized and start untrusted.
     */
    public function testCreatesCustomDomainWithFreshProofState(): void
    {
        $domain = $this->forTenant(function (): TenantDomain {
            return TenantDomain::create([
                'domain' => 'TÉST.Example.COM.',
                'type' => 'app',
                'is_primary' => false,
            ]);
        });

        $this->assertSame(
            'xn--tst-bma.example.com',
            $domain->domain,
        );
        $this->assertSame('example.com', $domain->registrable_domain);
        $this->assertFalse($domain->isPlatformManaged());
        $this->assertFalse($domain->isServing());
        $this->assertNotNull($domain->verificationToken());
        $this->assertSame(
            'domain:' . $domain->id,
            $domain->primary_slot,
        );
        $this->assertArrayNotHasKey(
            'verification_token',
            $domain->toArray(),
        );
    }

    /**
     * Assert domain ownership uses the configured tenant model.
     */
    public function testTenantRelationUsesConfiguredTenantModel(): void
    {
        config([
            'tenancy.tenant_model' => ConfiguredTenantDomainOwner::class,
            'tenancy.models.hydrate_tenant_relation' => false,
        ]);
        $tenant = ConfiguredTenantDomainOwner::create([
            'name' => 'Configured',
            'slug' => 'configured',
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);

        $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            function () use ($tenant): void {
                $created = TenantDomain::create([
                    'domain' => 'configured.example.com',
                    'type' => 'app',
                ]);
                $domain = TenantDomain::query()->findOrFail($created->id);

                $this->assertFalse($domain->relationLoaded('tenant'));
                $this->assertInstanceOf(
                    ConfiguredTenantDomainOwner::class,
                    $domain->tenant()->getRelated(),
                );
                $this->assertInstanceOf(
                    ConfiguredTenantDomainOwner::class,
                    $domain->tenant,
                );
                $this->assertSame($tenant->id, $domain->tenant->id);
                $this->assertTrue($tenant->domains()->sole()->is($domain));
            },
        );
    }

    /**
     * Assert protected proof state cannot be forced into a new domain.
     */
    public function testRejectsForcedInitialProofState(): void
    {
        $this->expectException(InvalidDomainException::class);
        $this->expectExceptionMessage(
            'protected proof state [is_verified, activated_at]',
        );

        $this->forTenant(function (): void {
            $domain = new TenantDomain;
            $domain->forceFill([
                'domain' => 'forced.example.com',
                'type' => 'app',
                'is_verified' => true,
                'activated_at' => CarbonImmutable::now(),
            ]);
            $domain->save();
        });
    }

    /**
     * Assert platform domains are composed and trusted from configuration.
     */
    public function testCreatesPlatformDomainFromComposition(): void
    {
        $this->configurePlatformDomain('EU.Example.COM.');

        $domain = $this->forTenant(function (): TenantDomain {
            return TenantDomain::create([
                'platform_domain_key' => 'app',
                'subdomain' => 'Acme',
                'base_domain' => 'EU.Example.COM.',
                'type' => 'app',
                'is_primary' => true,
            ]);
        });

        $this->assertSame('acme.eu.example.com', $domain->domain);
        $this->assertSame('eu.example.com', $domain->base_domain);
        $this->assertTrue($domain->isPlatformManaged());
        $this->assertTrue($domain->is_verified);
        $this->assertTrue($domain->is_validated);
        $this->assertTrue($domain->isServing());
        $this->assertNull($domain->verificationToken());
        $this->assertSame('type:app', $domain->primary_slot);
        $this->assertSame(
            DomainCanonicalBehavior::Redirect,
            $domain->canonical_behavior,
        );
    }

    /**
     * Assert partial platform identity is rejected.
     */
    public function testRejectsPartialPlatformComposition(): void
    {
        $this->expectException(InvalidDomainException::class);

        $this->forTenant(function (): void {
            TenantDomain::create([
                'platform_domain_key' => 'app',
                'subdomain' => 'acme',
                'type' => 'app',
            ]);
        });
    }

    /**
     * Assert custom hostname changes rotate and clear proof state.
     */
    public function testCustomRenameResetsProofState(): void
    {
        $domain = $this->forTenant(function (): TenantDomain {
            $domain = TenantDomain::create([
                'domain' => 'old.example.com',
                'type' => 'app',
            ]);
            $domain->setAttribute('is_verified', true);
            $domain->setAttribute('is_validated', true);
            $domain->setAttribute('activated_at', CarbonImmutable::now());
            $domain->save();

            return $domain;
        });
        $token = $domain->verificationToken();

        $this->forTenant(function () use ($domain, $token): void {
            $domain->domain = 'old.example.com.';
            $domain->save();

            $this->assertSame($token, $domain->verificationToken());
            $this->assertNotNull($domain->activated_at);

            $domain->domain = 'new.example.com';
            $domain->save();
        });

        $this->assertSame('new.example.com', $domain->domain);
        $this->assertNotSame($token, $domain->verificationToken());
        $this->assertFalse($domain->is_verified);
        $this->assertFalse($domain->is_validated);
        $this->assertNull($domain->activated_at);
    }

    /**
     * Assert platform identity cannot drift through direct writes.
     */
    public function testRejectsDirectPlatformRecomposition(): void
    {
        $this->configurePlatformDomain();

        $domain = $this->forTenant(function (): TenantDomain {
            return TenantDomain::create([
                'platform_domain_key' => 'app',
                'subdomain' => 'acme',
                'base_domain' => 'example.com',
                'type' => 'app',
            ]);
        });

        $this->expectException(InvalidDomainException::class);

        $this->forTenant(function () use ($domain): void {
            $domain->base_domain = 'new.example.com';
            $domain->save();
        });
    }

    /**
     * Assert a domain cannot inherit proof state across tenant ownership.
     */
    public function testRejectsDirectTenantTransfer(): void
    {
        $domain = $this->forTenant(function (): TenantDomain {
            return TenantDomain::create([
                'domain' => 'customer.example.com',
                'type' => 'app',
            ]);
        });
        $otherTenant = Tenant::create([
            'name' => 'Other',
            'slug' => 'other',
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);

        $this->expectException(TenantMismatchException::class);
        $this->expectExceptionMessage('Cannot write ownership column [tenant_id]');

        $this->forTenant(function () use ($domain, $otherTenant): void {
            $domain->tenant_id = $otherTenant->id;
            $domain->save();
        });
    }

    /**
     * Assert one primary per role is enforced by the database.
     */
    public function testDatabaseEnforcesOnePrimaryPerRole(): void
    {
        $this->expectException(QueryException::class);

        $this->forTenant(function (): void {
            TenantDomain::create([
                'domain' => 'one.example.com',
                'type' => 'app',
                'is_primary' => true,
            ]);
            TenantDomain::create([
                'domain' => 'two.example.com',
                'type' => 'app',
                'is_primary' => true,
            ]);
        });
    }

    /**
     * Assert one platform surface per tenant is enforced by the database.
     */
    public function testDatabaseEnforcesOnePlatformDomainKeyPerTenant(): void
    {
        $this->configurePlatformDomain();

        $this->expectException(QueryException::class);

        $this->forTenant(function (): void {
            TenantDomain::create([
                'platform_domain_key' => 'app',
                'subdomain' => 'one',
                'base_domain' => 'example.com',
                'type' => 'app',
            ]);
            TenantDomain::create([
                'platform_domain_key' => 'app',
                'subdomain' => 'two',
                'base_domain' => 'example.com',
                'type' => 'app',
            ]);
        });
    }

    /**
     * Assert the landlord tenant cannot own a tenant-domain row.
     */
    public function testRejectsLandlordDomainOwnership(): void
    {
        $this->app->make(TenancyManager::class)->actAsLandlord();

        $this->expectException(InvalidDomainException::class);
        $this->expectExceptionMessage(
            'The landlord tenant cannot own a tenant-domain row.',
        );

        TenantDomain::create([
            'domain' => 'landlord.example.com',
            'type' => 'app',
        ]);
    }

    /**
     * Assert a tenant-domain row cannot use the landlord role.
     */
    public function testRejectsLandlordRoleOnCreateAndUpdate(): void
    {
        try {
            $this->forTenant(function (): void {
                TenantDomain::create([
                    'domain' => 'landlord-role.example.com',
                    'type' => 'landlord',
                ]);
            });

            $this->fail('Creating a landlord-role tenant domain did not fail.');
        } catch (InvalidDomainException $exception) {
            $this->assertStringContainsString(
                'cannot use the landlord role',
                $exception->getMessage(),
            );
        }

        $domain = $this->forTenant(function (): TenantDomain {
            return TenantDomain::create([
                'domain' => 'app-role.example.com',
                'type' => 'app',
            ]);
        });

        $this->expectException(InvalidDomainException::class);
        $this->expectExceptionMessage('cannot use the landlord role');

        $this->forTenant(function () use ($domain): void {
            $domain->type = 'landlord';
            $domain->save();
        });
    }

    /**
     * Assert platform trust requires the current keyed configuration.
     */
    public function testRejectsPlatformConfigurationDriftOnCreate(): void
    {
        $this->configurePlatformDomain();

        try {
            $this->forTenant(function (): void {
                TenantDomain::create([
                    'platform_domain_key' => 'app',
                    'subdomain' => 'acme',
                    'base_domain' => 'old.example.com',
                    'type' => 'app',
                ]);
            });

            $this->fail('Creating a platform domain with a stale base did not fail.');
        } catch (InvalidDomainException $exception) {
            $this->assertStringContainsString(
                'expects base_domain [example.com]',
                $exception->getMessage(),
            );
        }

        $this->configurePlatformDomain(role: 'members');

        $this->expectException(InvalidDomainException::class);
        $this->expectExceptionMessage('expects role [members]');

        $this->forTenant(function (): void {
            TenantDomain::create([
                'platform_domain_key' => 'app',
                'subdomain' => 'acme',
                'base_domain' => 'example.com',
                'type' => 'app',
            ]);
        });
    }

    /**
     * Configure one platform-domain surface.
     */
    protected function configurePlatformDomain(
        string $baseDomain = 'example.com',
        string $role = 'app',
    ): void {
        $this->app->make(Repository::class)->set(
            'tenancy.domains.platform_domains',
            [
                'app' => [
                    'base_domain' => $baseDomain,
                    'role' => $role,
                    'primary' => true,
                ],
            ],
        );
    }

    /**
     * Run a callback with a fresh customer tenant.
     */
    protected function forTenant(Closure $callback): mixed
    {
        $this->tenant ??= Tenant::create([
            'name' => 'Acme',
            'slug' => 'acme',
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);

        return $this->app
            ->make(TenancyManager::class)
            ->forTenant($this->tenant, $callback);
    }
}

class ConfiguredTenantDomainOwner extends Tenant
{
    protected ?string $table = 'tenants';
}
