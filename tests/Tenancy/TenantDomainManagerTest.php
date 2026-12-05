<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Support\Facades\DB;
use Hypervel\Tenancy\Contracts\DnsResolver;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\DomainAdded;
use Hypervel\Tenancy\Events\PrimaryDomainChanged;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantDomainManager;
use Hypervel\Tenancy\Testing\FakeDnsResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Swoole\Coroutine\CanceledException;

class TenantDomainManagerTest extends TestCase
{
    use DatabaseTruncation;

    /**
     * Prepare the domain-management configuration.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make(Repository::class)->set(
            'tenancy.domains.platform_domains',
            [
                'app' => [
                    'base_domain' => 'old.example.com',
                    'role' => 'app',
                    'primary' => true,
                ],
            ],
        );
    }

    /**
     * Install the fake DNS resolver.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(DnsResolver::class, new FakeDnsResolver);
    }

    /**
     * Assert malformed and alternate-spelling keys stop before SQL.
     */
    #[DataProvider('invalidOperatorDomainKeys')]
    public function testRejectsInvalidOperatorDomainKeysBeforeQuery(
        string $id,
    ): void {
        DB::enableQueryLog();

        $this->assertNull($this->manager()->find($id));
        $this->assertSame([], DB::getQueryLog());
    }

    /**
     * Invalid operator domain keys.
     *
     * @return array<string, array{string}>
     */
    public static function invalidOperatorDomainKeys(): array
    {
        return [
            'malformed' => ['not-a-uuid'],
            'uppercase' => ['550E8400-E29B-41D4-A716-446655440000'],
        ];
    }

    /**
     * Assert operator lookup accepts every lowercase UUID version.
     */
    public function testFindsDomainByVersionAgnosticUuid(): void
    {
        $domain = $this->manager()->add(
            $this->tenant('Acme', 'acme'),
            'custom.example.net',
            'app',
        );
        $id = '550e8400-e29b-41d4-a716-446655440000';

        DB::table('tenant_domains')
            ->where('id', $domain->id)
            ->update([
                'id' => $id,
                'primary_slot' => "domain:{$id}",
            ]);

        $found = $this->manager()->find($id);

        $this->assertNotNull($found);
        $this->assertSame($id, $found->id);
    }

    /**
     * Assert custom creation owns its target frame and restores the caller.
     */
    #[Group('tenancy-security-invariant-domain-serving-eligibility')]
    public function testAddsCustomDomainUnderItsExplicitTarget(): void
    {
        $target = $this->tenant('Target', 'target');
        $caller = $this->tenant('Caller', 'caller');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($caller);

        $domain = $this->manager()->add(
            $target,
            'TÉST.Example.COM.',
            'app',
        );

        $this->assertSame($target->id, $domain->tenant_id);
        $this->assertSame(
            'xn--tst-bma.example.com',
            $domain->domain,
        );
        $this->assertSame($caller->id, $tenancy->tenantKey());

        $tenancy->withoutTenantScope(function () use ($target): void {
            $domain = $this->manager()->add(
                $target,
                'bypass.example.com',
                'app',
            );

            $this->assertSame($target->id, $domain->tenant_id);
            $this->assertTrue(
                $this->app->make(TenancyManager::class)->isBypassed(),
            );
        });

        $this->assertSame($caller->id, $tenancy->tenantKey());
    }

    /**
     * Assert platform creation accepts an uncommitted tenant model.
     */
    #[Group('tenancy-security-invariant-domain-row-uniqueness')]
    public function testAddsConfiguredPlatformDomainForUncommittedTenant(): void
    {
        $tenant = new Tenant;
        $connection = $tenant->getConnection();

        $domain = $connection->transaction(function (): TenantDomain {
            $tenant = Tenant::create([
                'name' => 'Uncommitted',
                'slug' => 'uncommitted',
                'status' => TenantStatus::Active,
                'settings' => [],
            ]);

            return $this->manager()->addPlatform(
                $tenant,
                'app',
                'Acme',
            );
        });

        $this->assertSame('acme.old.example.com', $domain->domain);
        $this->assertSame('old.example.com', $domain->base_domain);
        $this->assertTrue($domain->is_primary);
        $this->assertTrue($domain->isServing());
        $this->assertSame(
            DomainCanonicalBehavior::Redirect,
            $domain->canonical_behavior,
        );
    }

    /**
     * Assert after-commit listeners use the event target after frame restore.
     */
    public function testDomainEventsCarryTheirTargetAfterCallerFrameRestores(): void
    {
        $target = $this->tenant('Target', 'target');
        $caller = $this->tenant('Caller', 'caller');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($caller);
        $seen = [];
        $this->app->make(Dispatcher::class)->listen(
            DomainAdded::class,
            function (DomainAdded $event) use (&$seen, $tenancy): void {
                $seen = [
                    $event->domain->tenant_id,
                    $tenancy->tenantKey(),
                ];
            },
        );

        (new TenantDomain)->getConnection()->transaction(
            function () use ($target): void {
                $this->manager()->add(
                    $target,
                    'event.example.com',
                    'app',
                );

                $this->assertSame(
                    'caller',
                    $this->app
                        ->make(TenancyManager::class)
                        ->tenant()?->getTenantIdentifier(),
                );
            },
        );

        $this->assertSame([$target->id, $caller->id], $seen);
    }

    /**
     * Assert custom and platform renames apply their distinct proof rules.
     */
    #[Group('tenancy-security-invariant-domain-serving-eligibility')]
    public function testRenamesCustomAndPlatformDomains(): void
    {
        $tenant = $this->tenant('Acme', 'acme');
        $custom = $this->manager()->add(
            $tenant,
            'custom.example.net',
            'app',
        );
        $custom = $this->manager()->verify($custom);
        $custom = $this->manager()->validate($custom);
        $custom = $this->manager()->activate($custom);
        $token = $custom->verificationToken();

        $custom = $this->manager()->rename(
            $custom,
            'renamed.example.net',
        );

        $this->assertNotSame($token, $custom->verificationToken());
        $this->assertFalse($custom->is_verified);
        $this->assertFalse($custom->is_validated);
        $this->assertNull($custom->activated_at);

        $platform = $this->manager()->addPlatform(
            $tenant,
            'app',
            'acme',
        );
        $platform = $this->manager()->disable($platform);
        $platform = $this->manager()->rename(
            $platform,
            'renamed.old.example.com',
        );

        $this->assertSame('renamed', $platform->subdomain);
        $this->assertTrue($platform->is_verified);
        $this->assertTrue($platform->is_validated);
        $this->assertNotNull($platform->disabled_at);
        $this->assertNull($platform->activated_at);

        $this->expectException(InvalidDomainException::class);
        $this->manager()->rename(
            $platform,
            'renamed.other.example.com',
        );
    }

    /**
     * Assert no-op platform mutations still require current keyed config.
     */
    #[DataProvider('platformMutationConfigurationMismatches')]
    public function testPlatformMutationsRequireCurrentKeyedConfiguration(
        string $operation,
        string $configurationKey,
        mixed $configurationValue,
        string $message,
    ): void {
        $domain = $this->manager()->addPlatform(
            $this->tenant('Acme', 'acme'),
            'app',
            'acme',
        );
        $config = $this->app->make(Repository::class);

        if ($configurationValue === null) {
            $config->set('tenancy.domains.platform_domains', []);
        } else {
            $config->set($configurationKey, $configurationValue);
        }

        $this->expectException(InvalidDomainException::class);
        $this->expectExceptionMessage($message);

        match ($operation) {
            'rename' => $this->manager()->rename(
                $domain,
                $domain->domain,
            ),
            'enable' => $this->manager()->enable($domain),
            'makePrimary' => $this->manager()->makePrimary($domain),
        };
    }

    /**
     * Platform mutation/config mismatches.
     *
     * @return array<string, array{string, string, mixed, string}>
     */
    public static function platformMutationConfigurationMismatches(): array
    {
        return [
            'rename rejects base drift before a no-op' => [
                'rename',
                'tenancy.domains.platform_domains.app.base_domain',
                'new.example.com',
                'expects base_domain [new.example.com]',
            ],
            'enable rejects role drift before a no-op' => [
                'enable',
                'tenancy.domains.platform_domains.app.role',
                'portal',
                'expects role [portal]',
            ],
            'make primary rejects a removed key before a no-op' => [
                'makePrimary',
                '',
                null,
                'Platform domain key [app] is not configured',
            ],
        ];
    }

    /**
     * Assert a fleet rebase covers archived rows without DNS work.
     */
    #[Group('tenancy-security-invariant-domain-serving-eligibility')]
    public function testRebasesEveryPlatformRowAndReportsProgress(): void
    {
        $active = $this->tenant('Active', 'active');
        $archived = $this->tenant('Archived', 'archived');
        $activeDomain = $this->manager()->addPlatform(
            $active,
            'app',
            'active',
        );
        $archivedDomain = $this->manager()->addPlatform(
            $archived,
            'app',
            'archived',
        );
        $archived->status = TenantStatus::Archived;
        $archived->saveQuietly();

        $this->app->make(Repository::class)->set(
            'tenancy.domains.platform_domains.app.base_domain',
            'new.example.com',
        );

        $result = $this->manager()->rebasePlatform('app');

        $this->assertSame(2, $result->examined);
        $this->assertSame(2, $result->changed);
        $this->assertSame(0, $result->collisions);
        $this->assertSame(0, $result->failures);
        [$activeHostname, $archivedHostname] = $this->app
            ->make(TenancyManager::class)
            ->withoutTenantScope(
                static fn (): array => [
                    $activeDomain->fresh()?->domain,
                    $archivedDomain->fresh()?->domain,
                ],
            );
        $this->assertSame('active.new.example.com', $activeHostname);
        $this->assertSame('archived.new.example.com', $archivedHostname);
        $this->assertFalse(
            $this->app->make(TenancyManager::class)->isBypassed(),
        );
    }

    public function testCancellationStopsAPlatformDomainRebase(): void
    {
        $this->manager()->addPlatform($this->tenant('Acme', 'acme'), 'app', 'acme');
        $this->app->make(Repository::class)->set('tenancy.domains.platform_domains.app.base_domain', 'new.example.com');
        $cancelled = new CanceledException('Domain update cancelled');
        TenantDomain::updating(static fn () => throw $cancelled);

        $this->expectExceptionObject($cancelled);
        $this->manager()->rebasePlatform('app');
    }

    /**
     * Assert rebase repairs only base drift under the configured role.
     */
    public function testRebaseRejectsPlatformRoleDrift(): void
    {
        $domain = $this->manager()->addPlatform(
            $this->tenant('Acme', 'acme'),
            'app',
            'acme',
        );
        $config = $this->app->make(Repository::class);
        $config->set(
            'tenancy.domains.platform_domains.app.base_domain',
            'new.example.com',
        );
        $config->set(
            'tenancy.domains.platform_domains.app.role',
            'portal',
        );

        $result = $this->manager()->rebasePlatform('app');

        $this->assertSame(1, $result->examined);
        $this->assertSame(0, $result->changed);
        $this->assertSame(1, $result->failures);
        $this->assertSame(
            'acme.old.example.com',
            $this->app
                ->make(TenancyManager::class)
                ->withoutTenantScope(
                    static fn (): ?string => $domain->fresh()?->domain,
                ),
        );
    }

    /**
     * Assert the custom-domain lifecycle has separate proof and serving gates.
     */
    #[Group('tenancy-security-invariant-domain-serving-eligibility')]
    public function testAdvancesCustomDomainLifecycleExplicitly(): void
    {
        $tenant = $this->tenant('Acme', 'acme');
        $domain = $this->manager()->add(
            $tenant,
            'custom.example.net',
            'app',
        );

        $domain = $this->manager()->verify($domain);
        $domain = $this->manager()->validate($domain);

        $this->assertTrue($domain->is_verified);
        $this->assertTrue($domain->is_validated);
        $this->assertNull($domain->activated_at);

        $domain = $this->manager()->activate($domain);

        $this->assertTrue($domain->isServing());

        $domain = $this->manager()->disable($domain);

        $this->assertNull($domain->activated_at);
        $this->assertTrue($domain->is_verified);
        $this->assertTrue($domain->is_validated);

        $domain = $this->manager()->enable($domain);

        $this->assertNull($domain->disabled_at);
        $this->assertNull($domain->activated_at);
    }

    /**
     * Assert primary and role changes preserve the domain invariants.
     */
    #[Group('tenancy-security-invariant-domain-row-uniqueness')]
    public function testChangesPrimaryAndCustomRoleAtomically(): void
    {
        $this->addPortalRole();
        $tenant = $this->tenant('Acme', 'acme');
        $first = $this->manager()->add(
            $tenant,
            'first.example.net',
            'app',
        );
        $second = $this->manager()->add(
            $tenant,
            'second.example.net',
            'app',
        );
        $events = 0;
        $this->app->make(Dispatcher::class)->listen(
            PrimaryDomainChanged::class,
            function () use (&$events): void {
                ++$events;
            },
        );

        $first = $this->manager()->makePrimary($first);
        $second = $this->manager()->makePrimary($second);

        $firstIsPrimary = $this->app
            ->make(TenancyManager::class)
            ->withoutTenantScope(
                static fn (): ?bool => $first->fresh()?->is_primary,
            );
        $this->assertFalse($firstIsPrimary);
        $this->assertTrue($second->is_primary);
        $this->assertSame(
            DomainCanonicalBehavior::Redirect,
            $second->canonical_behavior,
        );
        $this->assertSame(2, $events);

        $second = $this->manager()->verify($second);
        $second = $this->manager()->validate($second);
        $second = $this->manager()->activate($second);
        $token = $second->verificationToken();
        $second = $this->manager()->changeType($second, 'portal');

        $this->assertSame($token, $second->verificationToken());
        $this->assertTrue($second->is_verified);
        $this->assertFalse($second->is_validated);
        $this->assertNull($second->activated_at);
        $this->assertSame('type:portal', $second->primary_slot);
    }

    /**
     * Assert platform-only workflows reject custom DNS operations.
     */
    public function testRejectsCustomWorkflowsForPlatformDomains(): void
    {
        $domain = $this->manager()->addPlatform(
            $this->tenant('Acme', 'acme'),
            'app',
            'acme',
        );

        $this->expectException(InvalidDomainException::class);
        $this->manager()->verify($domain);
    }

    /**
     * Assert removal uses the row's authoritative tenant frame.
     */
    public function testRemovesDomainAndRestoresCallerFrame(): void
    {
        $owner = $this->tenant('Owner', 'owner');
        $caller = $this->tenant('Caller', 'caller');
        $domain = $this->manager()->add(
            $owner,
            'remove.example.net',
            'app',
        );
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($caller);

        $this->manager()->remove($domain);

        $this->assertNull(
            $tenancy->withoutTenantScope(
                static fn (): ?TenantDomain => TenantDomain::find(
                    $domain->id,
                ),
            ),
        );
        $this->assertSame($caller->id, $tenancy->tenantKey());
    }

    /**
     * Assert stale platform config cannot block disable or removal.
     */
    public function testRemediatesPlatformDomainAfterConfigurationRemoval(): void
    {
        $domain = $this->manager()->addPlatform(
            $this->tenant('Acme', 'acme'),
            'app',
            'acme',
        );
        $this->app->make(Repository::class)->set(
            'tenancy.domains.platform_domains',
            [],
        );

        $domain = $this->manager()->disable($domain);

        $this->assertNotNull($domain->disabled_at);

        $this->manager()->remove($domain);

        $this->assertNull(
            $this->app
                ->make(TenancyManager::class)
                ->withoutTenantScope(
                    static fn (): ?TenantDomain => TenantDomain::find(
                        $domain->id,
                    ),
                ),
        );
    }

    /**
     * Return the domain manager.
     */
    protected function manager(): TenantDomainManager
    {
        return $this->app->make(TenantDomainManager::class);
    }

    /**
     * Create a tenant.
     */
    protected function tenant(string $name, string $slug): Tenant
    {
        return Tenant::create([
            'name' => $name,
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
    }

    /**
     * Add the portal role.
     */
    protected function addPortalRole(): void
    {
        $this->app->make(Repository::class)->set(
            'tenancy.roles.portal',
            [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => 'isolated',
                'resolver' => 'domain',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'redirect',
            ],
        );
    }
}
