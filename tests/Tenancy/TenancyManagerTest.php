<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Support\Facades\Context;
use Hypervel\Support\LazyCollection;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Exceptions\TenantNotFoundException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainRecord;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use RuntimeException;
use Swoole\Coroutine\CanceledException;

use function array_column;
use function array_keys;
use function str_repeat;

class TenancyManagerTest extends TestCase
{
    use VerifiesDoubles;

    protected function setUp(): void
    {
        parent::setUp();

        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('dispatch')->never();

        // Context creates a coroutine-local repository through the container;
        // its constructor requires the dispatcher even though add/forget do not dispatch.
        Container::getInstance()->instance(
            Dispatcher::class,
            $events,
        );
    }

    /**
     * Assert tenant accessors are pure frame reads.
     */
    public function testTenantAccessorsReadTheEstablishedFrame(): void
    {
        $manager = $this->manager();
        $tenant = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781371');

        $this->assertNull($manager->tenant());
        $this->assertNull($manager->tenantKey());
        $this->assertFalse($manager->hasTenant());

        $manager->setTenant($tenant);

        $this->assertSame($tenant, $manager->tenant());
        $this->assertSame($tenant->id, $manager->tenantKey());
        $this->assertTrue($manager->hasTenant());
        $this->assertSame(
            $tenant->id,
            Context::get(TenancyManager::LOG_CONTEXT_KEY),
        );
    }

    /**
     * Assert resolving the current tenant fails without context.
     */
    public function testTenantOrFailRejectsMissingContext(): void
    {
        $this->expectException(TenantContextMissingException::class);

        $this->manager()->tenantOrFail();
    }

    /**
     * Assert key establishment resolves eagerly and fails immediately.
     */
    public function testSetTenantByKeyResolvesEagerly(): void
    {
        $repository = Double::for(TenantRepository::class)->strict();
        $manager = $this->manager($repository);
        $tenant = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781372');

        $repository->expects('findConfirmedByKey')
            ->with($tenant->id)
            ->returns($tenant);

        $manager->setTenantByKey($tenant->id);

        $this->assertSame($tenant, $manager->tenant());

        $repository->expects('findConfirmedByKey')
            ->with('missing')
            ->returns(null);

        $this->expectException(TenantNotFoundException::class);

        $manager->setTenantByKey('missing');
    }

    /**
     * Assert nested tenant callbacks restore one coherent frame.
     */
    public function testForTenantRestoresTenantRoleResolutionAndBypass(): void
    {
        $manager = $this->manager();
        $tenantA = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781373');
        $tenantB = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781374');
        $role = $this->role();
        $outcome = new ResolutionOutcome(
            $tenantA,
            'domain',
            $role,
            new DomainRecord(
                'acme.example.com',
                $tenantA->id,
                'app',
                true,
                DomainCanonicalBehavior::Serve,
            ),
        );

        $manager->establish($outcome);

        $result = $manager->withoutTenantScope(
            fn (): string => $manager->forTenant(
                $tenantB,
                function () use ($manager, $tenantB): string {
                    $this->assertSame($tenantB, $manager->tenant());
                    $this->assertFalse($manager->isBypassed());
                    $this->assertNull($manager->currentRole());
                    $this->assertNull($manager->resolution());

                    return 'complete';
                },
            ),
        );

        $this->assertSame('complete', $result);
        $this->assertSame($tenantA, $manager->tenant());
        $this->assertSame($role, $manager->currentRole());
        $this->assertSame($outcome, $manager->resolution());
        $this->assertFalse($manager->isBypassed());
        $this->assertSame(
            $tenantA->id,
            Context::get(TenancyManager::LOG_CONTEXT_KEY),
        );
    }

    public function testWithoutTenantClearsAndRestoresTheWholeFrame(): void
    {
        $manager = $this->manager();
        $tenant = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781373');

        $manager->forTenant($tenant, function () use ($manager, $tenant): void {
            $manager->setRole($this->role());
            $manager->withoutTenantScope(function () use ($manager, $tenant): void {
                $frame = $manager->captureState();
                $result = $manager->withoutTenant(function () use ($manager): string {
                    $this->assertNull($manager->captureState());
                    $this->assertNull(Context::get(TenancyManager::LOG_CONTEXT_KEY));

                    return 'central';
                });
                $this->assertSame('central', $result);
                $this->assertSame($frame, $manager->captureState());
                $failure = new RuntimeException('central operation failed');

                try {
                    $manager->withoutTenant(static fn () => throw $failure);
                    $this->fail('The callback exception did not propagate.');
                } catch (RuntimeException $exception) {
                    $this->assertSame($failure, $exception);
                }

                $this->assertSame($frame, $manager->captureState());
                $this->assertSame($tenant->id, Context::get(TenancyManager::LOG_CONTEXT_KEY));
            });
        });
    }

    /**
     * Assert tenant callbacks restore state after an exception.
     */
    public function testForTenantRestoresStateAfterException(): void
    {
        $manager = $this->manager();
        $tenantA = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781375');
        $tenantB = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781376');
        $manager->setTenant($tenantA);
        $expectedException = new RuntimeException('failed');
        $caughtException = null;

        try {
            $manager->forTenant($tenantB, static fn (): never => throw $expectedException);
        } catch (RuntimeException $exception) {
            $caughtException = $exception;
        }

        $this->assertSame($expectedException, $caughtException);
        $this->assertSame($tenantA, $manager->tenant());
        $this->assertSame($tenantA->id, $manager->tenantKey());
    }

    public function testForLandlordEstablishesLandlordAndRestoresCallerOnReturnAndException(): void
    {
        $repository = Double::for(TenantRepository::class)->strict();
        $manager = $this->manager($repository);
        $landlord = $this->tenant(Tenant::LANDLORD_KEY, 'Landlord');
        $customer = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781399');

        $repository->expects('findConfirmedByKey')
            ->times(3)
            ->with(Tenant::LANDLORD_KEY)
            ->returns($landlord);

        $fromCentral = $manager->forLandlord(function () use ($manager, $landlord): string {
            $this->assertSame($landlord, $manager->tenant());
            $this->assertTrue($manager->isLandlord());

            return 'central-to-landlord';
        });

        $this->assertSame('central-to-landlord', $fromCentral);
        $this->assertNull($manager->tenant());

        $manager->setTenant($customer);

        $fromCustomer = $manager->forLandlord(function () use ($manager, $landlord): string {
            $this->assertSame($landlord, $manager->tenant());
            $this->assertTrue($manager->isLandlord());
            $this->assertSame(Tenant::LANDLORD_KEY, Context::get(TenancyManager::LOG_CONTEXT_KEY));

            return 'customer-to-landlord';
        });

        $this->assertSame('customer-to-landlord', $fromCustomer);
        $this->assertSame($customer, $manager->tenant());
        $this->assertFalse($manager->isLandlord());
        $this->assertSame($customer->id, Context::get(TenancyManager::LOG_CONTEXT_KEY));

        $failure = new RuntimeException('landlord failed');

        try {
            $manager->forLandlord(static fn (): never => throw $failure);
            $this->fail('Expected landlord callback exception to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame($customer, $manager->tenant());
        $this->assertSame($customer->id, Context::get(TenancyManager::LOG_CONTEXT_KEY));
    }

    public function testEnsureTenantWriteAllowedEnforcesCapturedLifecycle(): void
    {
        $manager = $this->manager();

        // No established tenant or active/suspended tenants allow writes.
        $manager->ensureTenantWriteAllowed('documents');
        $manager->setTenant($this->tenant('018f89b4-8c37-7af8-a207-cc7ca978139a'));
        $manager->ensureTenantWriteAllowed('documents');
        $manager->setTenant($this->tenant('018f89b4-8c37-7af8-a207-cc7ca978139b', status: TenantStatus::Suspended));
        $manager->ensureTenantWriteAllowed('documents');

        // Archived tenants block ordinary writes, including inside withoutTenantScope(),
        // while permitting purger external-state cleanup.
        $archived = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca978139c', status: TenantStatus::Archived);
        $manager->setTenant($archived);

        try {
            $manager->ensureTenantWriteAllowed('documents');
            $this->fail('Expected archived tenant write to be rejected.');
        } catch (TenantArchivedException $exception) {
            $this->assertStringContainsString('documents', $exception->getMessage());
        }

        try {
            $manager->withoutTenantScope(static function () use ($manager): void {
                $manager->ensureTenantWriteAllowed(Tenant::class);
            });
            $this->fail('Expected archived tenant write to remain blocked inside withoutTenantScope().');
        } catch (TenantArchivedException $exception) {
            $this->assertStringContainsString(Tenant::class, $exception->getMessage());
        }

        $manager->withExternalStateCleanup(static function () use ($manager): void {
            $manager->ensureTenantWriteAllowed('documents');
        });

        // The marker alone cannot authorize writes, even for the same tenant.
        $importShell = $this->tenant(
            '018f89b4-8c37-7af8-a207-cc7ca978139d',
            status: TenantStatus::Provisioning,
            importedManifestHash: str_repeat('a', 32),
        );
        $manager->setTenant($importShell);
        $importShell->import_finalization = ['skipped_rows' => []];
        $manager->withImportFinalization($importShell, $importShell->imported_manifest_hash, function () use ($manager, $importShell): void {
            $manager->setRole($this->role());
            $manager->ensureTenantWriteAllowed('documents');
            $write = static fn () => $manager->ensureTenantWriteAllowed('documents');
            foreach ([fn () => $manager->forTenant($importShell, $write), fn () => $manager->withoutTenantScope($write)] as $nested) {
                try {
                    $nested();
                    $this->fail('Nested context inherited import permission.');
                } catch (TenantLifecycleException $exception) {
                    $this->assertStringContainsString('documents', $exception->getMessage());
                }
            }
        });

        try {
            $manager->ensureTenantWriteAllowed('documents');
            $this->fail('Expected import-shell write to be rejected.');
        } catch (TenantLifecycleException $exception) {
            $this->assertStringContainsString('documents', $exception->getMessage());
        }
    }

    /**
     * Assert bypass preserves and restores the complete resolution frame.
     */
    public function testWithoutTenantScopeRestoresStateAfterException(): void
    {
        $manager = $this->manager();
        $tenant = $this->tenant(
            '018f89b4-8c37-7af8-a207-cc7ca9781377',
        );
        $role = $this->role();
        $outcome = new ResolutionOutcome(
            $tenant,
            'domain',
            $role,
            new DomainRecord(
                'acme.example.com',
                $tenant->id,
                'app',
                true,
                DomainCanonicalBehavior::Serve,
            ),
        );
        $manager->establish($outcome);

        try {
            $manager->withoutTenantScope(function () use (
                $manager,
                $tenant,
                $role,
                $outcome,
            ): never {
                $this->assertSame($tenant, $manager->tenant());
                $this->assertSame($tenant->id, $manager->tenantKey());
                $this->assertSame($role, $manager->currentRole());
                $this->assertSame($outcome, $manager->resolution());
                $this->assertTrue($manager->isBypassed());

                throw new RuntimeException('failed');
            });

            $this->fail('The bypass callback should have thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('failed', $exception->getMessage());
        }

        $this->assertSame($tenant, $manager->tenant());
        $this->assertSame($tenant->id, $manager->tenantKey());
        $this->assertSame($role, $manager->currentRole());
        $this->assertSame($outcome, $manager->resolution());
        $this->assertFalse($manager->isBypassed());
        $this->assertSame(
            $tenant->id,
            Context::get(TenancyManager::LOG_CONTEXT_KEY),
        );
    }

    /**
     * Assert a manual tenant change clears HTTP provenance.
     */
    public function testSetTenantClearsHttpProvenance(): void
    {
        $manager = $this->manager();
        $tenantA = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781377');
        $tenantB = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781378');
        $role = $this->role();
        $manager->establish(new ResolutionOutcome($tenantA, 'domain', $role));

        $manager->setTenant($tenantB);

        $this->assertSame($tenantB, $manager->tenant());
        $this->assertNull($manager->currentRole());
        $this->assertNull($manager->resolution());
    }

    /**
     * Assert refreshing the current snapshot never switches tenants.
     */
    public function testRefreshTenantUpdatesOnlyMatchingCurrentAndSavedFrames(): void
    {
        $manager = $this->manager();
        $tenant = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781379');
        $replacement = $this->tenant($tenant->id, 'Renamed');
        $other = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781380');
        $manager->setTenant($tenant);

        $manager->refreshTenant($other);
        $this->assertSame($tenant, $manager->tenant());

        $manager->forTenant($other, function () use ($manager, $other, $replacement): void {
            $manager->withoutTenant(function () use ($manager, $replacement): void {
                $manager->refreshTenant($replacement);
                $this->assertNull($manager->tenant());
            });
            $this->assertSame($other, $manager->tenant());
        });
        $this->assertSame($replacement, $manager->tenant());
    }

    /**
     * Assert tenant-scoped resource keys support ambient and explicit tenants.
     */
    public function testTenantScopedKeyUsesStableTenantIdentity(): void
    {
        $config = Double::for(Repository::class)->strict();
        $config->expects('string')
            ->times(3)
            ->with('tenancy.redis.prefix')
            ->returns('tenant');

        $manager = $this->manager(config: $config);
        $tenant = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781381');
        $manager->setTenant($tenant);

        $this->assertSame(
            "tenant:{$tenant->id}:deploys",
            $manager->tenantScopedKey('deploys'),
        );
        $this->assertSame(
            'tenant:018f89b4-8c37-7af8-a207-cc7ca9781382:deploys',
            $manager->tenantScopedKey(
                'deploys',
                '018f89b4-8c37-7af8-a207-cc7ca9781382',
            ),
        );
        $this->assertSame(
            "tenant:{$tenant->id}:deploys",
            $manager->tenantScopedKey('deploys', $tenant),
        );
    }

    /**
     * Assert ambient raw Redis keys fail before reading configuration.
     */
    public function testTenantScopedKeyRejectsMissingContextBeforeReadingConfiguration(): void
    {
        $config = Double::for(Repository::class)->strict();
        $config->expects('string')->never();

        $this->expectException(TenantContextMissingException::class);

        $this->manager(config: $config)->tenantScopedKey('deploys');
    }

    /**
     * Assert null batch selections delegate landlord policy to the repository.
     */
    public function testRunForEachDelegatesNullSelectionsToTheRepository(): void
    {
        $repository = Double::for(TenantRepository::class)->strict();
        $manager = $this->manager($repository);
        $customer = $this->tenant(
            '018f89b4-8c37-7af8-a207-cc7ca9781383',
        );
        $landlord = $this->tenant(Tenant::LANDLORD_KEY, 'Landlord');
        $customerBuilder = Double::for(Builder::class)->strict();
        $customerBuilder->expects('lazyById')
            ->returns(LazyCollection::make([$customer]));
        $allBuilder = Double::for(Builder::class)->strict();
        $allBuilder->expects('lazyById')
            ->returns(LazyCollection::make([$customer, $landlord]));
        $repository->expects('tenantSelection')
            ->with(false)
            ->returns($customerBuilder);
        $repository->expects('tenantSelection')
            ->with(true)
            ->returns($allBuilder);
        $visited = [];

        $customerResult = $manager->runForEach(
            null,
            static function (Tenant $tenant) use (&$visited): void {
                $visited[] = $tenant->id;
            },
        );
        $allResult = $manager->runForEach(
            null,
            static function (Tenant $tenant) use (&$visited): void {
                $visited[] = $tenant->id;
            },
            includeLandlord: true,
        );

        $this->assertSame(
            [$customer->id, $customer->id, $landlord->id],
            $visited,
        );
        $this->assertSame(1, $customerResult->attempted);
        $this->assertSame(2, $allResult->attempted);
    }

    /**
     * Assert an explicit iterable supplies the batch tenants.
     */
    public function testRunForEachUsesAnExplicitIterableInOrder(): void
    {
        $repository = Double::for(TenantRepository::class)->strict();
        $repository->expects('tenantSelection')->never();
        $manager = $this->manager($repository);
        $fromIterable = $this->tenant(
            '018f89b4-8c37-7af8-a207-cc7ca9781385',
        );
        $visited = [];
        $manager->runForEach(
            [$fromIterable],
            static function (Tenant $tenant) use (&$visited): void {
                $visited[] = $tenant->id;
            },
            includeLandlord: true,
        );

        $this->assertSame(
            [$fromIterable->id],
            $visited,
        );
    }

    /**
     * Assert batch callbacks restore state and continue after failures.
     */
    public function testRunForEachRestoresStateAndSummarizesFailures(): void
    {
        $manager = $this->manager();
        $caller = $this->tenant(
            '018f89b4-8c37-7af8-a207-cc7ca9781386',
        );
        $first = $this->tenant(
            '018f89b4-8c37-7af8-a207-cc7ca9781387',
        );
        $failing = $this->tenant(
            '018f89b4-8c37-7af8-a207-cc7ca9781388',
        );
        $last = $this->tenant(
            '018f89b4-8c37-7af8-a207-cc7ca9781389',
        );
        $manager->setTenant($caller);
        $visited = [];

        $result = $manager->runForEach(
            [$first, $failing, $last],
            static function (Tenant $tenant) use (
                $manager,
                $failing,
                &$visited,
            ): void {
                $visited[] = [
                    $tenant->id,
                    $manager->tenant(),
                    $manager->tenantKey(),
                ];

                if ($tenant->is($failing)) {
                    throw new RuntimeException('Tenant failed.');
                }
            },
        );

        $this->assertSame(3, $result->attempted);
        $this->assertSame(2, $result->succeeded);
        $this->assertFalse($result->successful());
        $this->assertSame(
            [$failing->id],
            array_keys($result->failures),
        );
        $this->assertInstanceOf(
            RuntimeException::class,
            $result->failures[$failing->id],
        );
        $this->assertSame(
            [$first->id, $failing->id, $last->id],
            array_column($visited, 0),
        );

        foreach ($visited as [$key, $established, $establishedKey]) {
            $this->assertInstanceOf(Tenant::class, $established);
            $this->assertSame($key, $established->id);
            $this->assertSame($key, $establishedKey);
        }

        $this->assertSame($caller, $manager->tenant());
        $this->assertSame($caller->id, $manager->tenantKey());
        $this->assertSame(
            $caller->id,
            Context::get(TenancyManager::LOG_CONTEXT_KEY),
        );
    }

    public function testCancellationStopsTheTenantBatch(): void
    {
        $manager = $this->manager();
        $first = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781390');
        $second = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781391');
        $cancelled = new CanceledException('Batch cancelled');
        $visited = [];

        try {
            $manager->runForEach([$first, $second], static function (Tenant $tenant) use (&$visited, $cancelled): void {
                $visited[] = $tenant;
                throw $cancelled;
            });
            $this->fail('The batch swallowed the cancellation.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancelled, $exception);
        }

        $this->assertSame([$first], $visited);
        $this->assertNull($manager->tenant());
    }

    /**
     * Assert batch selections contain tenant models.
     */
    public function testRunForEachRejectsNonTenantElements(): void
    {
        $this->expectException(TenancyException::class);
        $this->expectExceptionMessage(
            'Tenant batches must contain Eloquent models implementing the Tenant contract.',
        );

        $this->manager()->runForEach(
            ['018f89b4-8c37-7af8-a207-cc7ca9781390'],
            static fn (): null => null,
        );
    }

    /**
     * Create a tenancy manager with isolated dependencies.
     */
    protected function manager(
        ?TenantRepository $repository = null,
        ?Repository $config = null,
    ): TenancyManager {
        return new TenancyManager(
            $repository ?? Double::for(TenantRepository::class)->strict(),
            $config ?? Double::for(Repository::class)->strict(),
            new Container,
        );
    }

    /**
     * Create a hydrated tenant fixture.
     */
    protected function tenant(
        string $id,
        string $name = 'Acme',
        TenantStatus $status = TenantStatus::Active,
        ?string $importedManifestHash = null,
    ): Tenant {
        return (new Tenant)
            ->newInstance([], true)
            ->setRawAttributes([
                'id' => $id,
                'name' => $name,
                'slug' => 'acme',
                'status' => $status->value,
                'imported_manifest_hash' => $importedManifestHash,
                'settings' => '{}',
            ], true);
    }

    /**
     * Create the application domain role fixture.
     */
    protected function role(): DomainRole
    {
        return new DomainRole(
            name: 'app',
            guard: 'web',
            requiresTenant: true,
            session: 'platform',
            resolver: 'domain',
            port: null,
            onUnresolved: 'abort',
            canonicalDefault: DomainCanonicalBehavior::Redirect,
        );
    }
}
