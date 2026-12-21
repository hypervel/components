<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantDomainManager;
use Hypervel\Tenancy\TenantDomainRebaseResult;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

class TenantDomainCommandsTest extends TestCase
{
    use DatabaseTruncation;
    use VerifiesDoubles;

    /**
     * Assert add and list commands expose stable domain identities.
     */
    public function testAddsAndListsCustomAndPlatformDomains(): void
    {
        $this->app->make('config')->set(
            'tenancy.domains.platform_domains.app',
            [
                'base_domain' => 'example.com',
                'role' => 'app',
                'primary' => true,
            ],
        );
        $tenant = Tenant::factory()->create(['slug' => 'acme']);

        $this->artisan('tenants:domains:add', [
            'tenant' => 'acme',
            'hostname' => 'custom.test',
            '--type' => 'app',
        ])->assertSuccessful();
        $this->artisan('tenants:domains:add', [
            'tenant' => 'acme',
            'hostname' => 'acme',
            '--platform-domain' => 'app',
        ])->assertSuccessful();

        [$custom, $platform] = $this->app
            ->make(TenancyManager::class)
            ->withoutTenantScope(static fn (): array => [
                TenantDomain::query()
                    ->where('domain', 'custom.test')
                    ->sole(),
                TenantDomain::query()
                    ->where('domain', 'acme.example.com')
                    ->sole(),
            ]);

        $this->assertSame($tenant->id, $custom->tenant_id);
        $this->assertSame($tenant->id, $platform->tenant_id);

        $this->artisan('tenants:domains:list', [
            'tenant' => 'acme',
        ])
            ->expectsTable(
                [
                    'ID',
                    'Hostname',
                    'Type',
                    'Platform Key',
                    'Primary',
                    'Canonical',
                    'Verified',
                    'Validated',
                    'Activated At',
                    'Disabled At',
                ],
                collect([$custom, $platform])
                    ->sortBy('id')
                    ->map(
                        static fn (TenantDomain $domain): array => [
                            $domain->id,
                            $domain->domain,
                            $domain->type,
                            $domain->platform_domain_key ?? '',
                            $domain->is_primary ? 'yes' : 'no',
                            $domain->is_primary ? 'serve' : $domain->canonical_behavior->value,
                            $domain->is_verified ? 'yes' : 'no',
                            $domain->is_validated ? 'yes' : 'no',
                            $domain->activated_at?->toDateTimeString() ?? '',
                            $domain->disabled_at?->toDateTimeString() ?? '',
                        ],
                    )
                    ->values()
                    ->all(),
            )
            ->assertSuccessful();
    }

    /**
     * Assert add rejects ambiguous domain input.
     */
    public function testRejectsAmbiguousDomainCreationOptions(): void
    {
        Tenant::factory()->create(['slug' => 'acme']);

        $this->artisan('tenants:domains:add', [
            'tenant' => 'acme',
            'hostname' => 'acme',
            '--type' => 'app',
            '--platform-domain' => 'app',
        ])
            ->expectsOutputToContain(
                'The --type and --platform-domain options are mutually exclusive.',
            )
            ->assertFailed();
    }

    /**
     * Assert stable-ID mutation commands delegate to the domain manager.
     */
    public function testRunsStableIdDomainMutations(): void
    {
        $domain = (new TenantDomain)->newInstance([], true);
        $domain->setRawAttributes([
            'id' => '019bf92f-b6dc-789d-a287-124a68b10538',
            'tenant_id' => '019bf92f-b6dc-789d-a287-124a68b10539',
            'domain' => 'acme.example.com',
            'type' => 'app',
            'canonical_behavior' => DomainCanonicalBehavior::Serve->value,
            'is_primary' => true,
            'is_verified' => true,
            'is_validated' => true,
            'disabled_at' => null,
        ], true);
        $domains = Double::for(TenantDomainManager::class, override: true)->strict();
        $domains->expects('find')
            ->times(9)
            ->with($domain->id)
            ->returns($domain);
        $domains->expects('rename')->returns($domain);
        $domains->expects('verify')->returns($domain);
        $domains->expects('validate')->returns($domain);
        $domains->expects('activate')->returns($domain);
        $domains->expects('enable')->returns($domain);
        $domains->expects('makePrimary')->returns($domain);
        $domains->expects('changeType')->returns($domain);
        $domains->expects('disable')->returns($domain);
        $domains->expects('remove');
        $this->app->instance(TenantDomainManager::class, $domains->instance());

        foreach ([
            ['tenants:domains:rename', ['domain' => $domain->id, 'hostname' => 'renamed.test']],
            ['tenants:domains:verify', ['domain' => $domain->id]],
            ['tenants:domains:validate', ['domain' => $domain->id]],
            ['tenants:domains:activate', ['domain' => $domain->id]],
            ['tenants:domains:enable', ['domain' => $domain->id]],
            ['tenants:domains:make-primary', ['domain' => $domain->id]],
            ['tenants:domains:change-type', ['domain' => $domain->id, 'type' => 'portal']],
            ['tenants:domains:disable', ['domain' => $domain->id]],
            ['tenants:domains:remove', ['domain' => $domain->id]],
        ] as [$command, $arguments]) {
            $this->artisan($command, $arguments)->assertSuccessful();
        }
    }

    /**
     * Assert proof commands report unsuccessful checks through their exit status.
     */
    public function testReportsUnsuccessfulDomainProofChecks(): void
    {
        $domain = (new TenantDomain)->newInstance([], true);
        $domain->setRawAttributes([
            'id' => '019bf92f-b6dc-789d-a287-124a68b10538',
            'disabled_at' => '2026-01-01 00:00:00',
            'is_verified' => false,
            'is_validated' => false,
        ], true);
        $domains = Double::for(TenantDomainManager::class, override: true)->strict();
        $domains->expects('find')
            ->times(3)
            ->with($domain->id)
            ->returns($domain);
        $domains->expects('enable')->returns($domain);
        $domains->expects('verify')->returns($domain);
        $domains->expects('validate')->returns($domain);
        $this->app->instance(TenantDomainManager::class, $domains->instance());

        $this->artisan('tenants:domains:enable', ['domain' => $domain->id])
            ->expectsOutputToContain("Domain [{$domain->id}] remains disabled")
            ->assertFailed();
        $this->artisan('tenants:domains:verify', [
            'domain' => $domain->id,
        ])
            ->expectsOutputToContain(
                "Domain [{$domain->id}] is not verified.",
            )
            ->assertFailed();
        $this->artisan('tenants:domains:validate', [
            'domain' => $domain->id,
        ])
            ->expectsOutputToContain(
                "Domain [{$domain->id}] is not routing-valid.",
            )
            ->assertFailed();
    }

    /**
     * Assert stable-ID commands fail cleanly for an unknown domain.
     */
    public function testRejectsAnUnknownDomain(): void
    {
        $domains = Double::for(TenantDomainManager::class, override: true)->strict();
        $domains->expects('find')
            ->with('019bf92f-b6dc-789d-a287-124a68b10538')
            ->returns(null);
        $this->app->instance(TenantDomainManager::class, $domains->instance());

        $this->artisan('tenants:domains:verify', [
            'domain' => '019bf92f-b6dc-789d-a287-124a68b10538',
        ])
            ->expectsOutputToContain(
                'Domain [019bf92f-b6dc-789d-a287-124a68b10538] was not found.',
            )
            ->assertFailed();
    }

    /**
     * Assert rebase reports partial fleet failures through its exit status.
     */
    public function testReportsPlatformRebaseFailures(): void
    {
        $domains = Double::for(TenantDomainManager::class, override: true)->strict();
        $domains->expects('rebasePlatform')
            ->with('app', null, true)
            ->returns(new TenantDomainRebaseResult(
                examined: 2,
                changed: 1,
                collisions: 1,
                failures: 0,
                cursor: '019bf92f-b6dc-789d-a287-124a68b10538',
                collisionSamples: [[
                    'domain' => 'acme.example.com',
                    'error' => 'already exists',
                ]],
                failureSamples: [],
            ));
        $this->app->instance(TenantDomainManager::class, $domains->instance());

        $this->artisan('tenants:domains:rebase', [
            'platform-domain' => 'app',
            '--dry-run' => true,
        ])
            ->expectsOutputToContain(
                'Collision [acme.example.com]: already exists',
            )
            ->expectsOutputToContain(
                'Resuming with --after skips collided or failed rows. Re-run without --after to retry them.',
            )
            ->assertFailed();
    }
}
