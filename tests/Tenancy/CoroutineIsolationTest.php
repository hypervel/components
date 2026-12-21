<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\Context;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyState;
use PHPUnit\Framework\Attributes\Group;

use function Hypervel\Coroutine\parallel;
use function spl_object_id;
use function ucfirst;
use function usleep;

class CoroutineIsolationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Define the coroutine-isolation test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('cache.default', 'array');
    }

    /**
     * Assert child coroutines inherit identity through a fresh safe frame.
     */
    #[Group('tenancy-security-invariant-bypass-not-inherited')]
    public function testChildInheritsFreshTenantWithoutHttpProvenanceOrBypass(): void
    {
        $tenant = $this->tenant('parent');
        $tenant->setConnection('tenant-parent');
        $tenancy = $this->app->make(TenancyManager::class);
        $role = $this->role();
        $tenancy->establish(new ResolutionOutcome(
            $tenant,
            'domain',
            $role,
        ));
        $parentObjectId = spl_object_id($tenant);

        [$child] = $tenancy->withoutTenantScope(
            fn (): array => parallel([
                function () use ($tenancy): array {
                    return [
                        'tenant_key' => $tenancy->tenantKey(),
                        'recently_created' => $tenancy->tenantOrFail()->wasRecentlyCreated,
                        'tenant_object' => spl_object_id(
                            $tenancy->tenantOrFail(),
                        ),
                        'tenant_connection' => $tenancy
                            ->tenantOrFail()
                            ->getConnectionName(),
                        'bypassed' => $tenancy->isBypassed(),
                        'role' => $tenancy->currentRole(),
                        'resolution' => $tenancy->resolution(),
                        'log_key' => Context::get(
                            TenancyManager::LOG_CONTEXT_KEY,
                        ),
                    ];
                },
            ]),
        );

        $this->assertSame($tenant->id, $child['tenant_key']);
        $this->assertTrue($child['recently_created']);
        $this->assertNotSame($parentObjectId, $child['tenant_object']);
        $this->assertSame(
            $tenant->getConnectionName(),
            $child['tenant_connection'],
        );
        $this->assertFalse($child['bypassed']);
        $this->assertNull($child['role']);
        $this->assertNull($child['resolution']);
        $this->assertSame($tenant->id, $child['log_key']);
        $this->assertSame($role, $tenancy->currentRole());
        $this->assertFalse($tenancy->isBypassed());
    }

    /**
     * Assert the purger's Archived-write capability is not inherited.
     */
    #[Group('tenancy-security-invariant-bypass-not-inherited')]
    public function testChildDoesNotInheritExternalStateCleanup(): void
    {
        $tenant = $this->tenant('parent');
        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->status = TenantStatus::Archived;
            $tenant->archived_at = now();
            $tenant->purge_eligible_at = now();
            $tenant->save();
        });
        $tenancy = $this->app->make(TenancyManager::class);

        $childRejected = $tenancy->forTenant(
            $tenant,
            fn (): bool => $tenancy->withExternalStateCleanup(
                function () use ($tenancy): bool {
                    $tenancy->ensureTenantWriteAllowed(Tenant::class);

                    [$rejected] = parallel([
                        static function () use ($tenancy): bool {
                            try {
                                $tenancy->ensureTenantWriteAllowed(Tenant::class);
                            } catch (TenantArchivedException) {
                                return true;
                            }

                            return false;
                        },
                    ]);

                    return $rejected;
                },
            ),
        );

        $this->assertTrue($childRejected);
    }

    /**
     * Assert a child of a tenantless parent remains tenantless.
     */
    public function testChildOfTenantlessParentHasNoTenantFrame(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);

        [$child] = parallel([
            static function () use ($tenancy): array {
                return [
                    'tenant_key' => $tenancy->tenantKey(),
                    'tenant' => $tenancy->tenant(),
                    'bypassed' => $tenancy->isBypassed(),
                    'role' => $tenancy->currentRole(),
                    'resolution' => $tenancy->resolution(),
                    'log_key' => Context::get(
                        TenancyManager::LOG_CONTEXT_KEY,
                    ),
                ];
            },
        ]);

        $this->assertSame([
            'tenant_key' => null,
            'tenant' => null,
            'bypassed' => false,
            'role' => null,
            'resolution' => null,
            'log_key' => null,
        ], $child);
    }

    /**
     * Assert sibling coroutines cannot observe each other's tenant changes.
     */
    public function testSiblingTenantFramesRemainIsolated(): void
    {
        $tenantA = $this->tenant('tenant-a');
        $tenantB = $this->tenant('tenant-b');
        $tenancy = $this->app->make(TenancyManager::class);

        [$first, $second] = parallel([
            function () use ($tenancy, $tenantA): string {
                $tenancy->setTenant($tenantA);
                usleep(5000);

                return (string) $tenancy->tenantKey();
            },
            function () use ($tenancy, $tenantB): string {
                $tenancy->setTenant($tenantB);
                usleep(5000);

                return (string) $tenancy->tenantKey();
            },
        ]);

        $this->assertSame($tenantA->id, $first);
        $this->assertSame($tenantB->id, $second);
        $this->assertNull($tenancy->tenantKey());
    }

    /**
     * Assert nested children inherit their immediate parent's snapshot.
     */
    public function testNestedChildInheritsImmediateParentTenant(): void
    {
        $tenantA = $this->tenant('tenant-a');
        $tenantB = $this->tenant('tenant-b');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenantA);

        [$nested] = parallel([
            function () use ($tenancy, $tenantB): string {
                $tenancy->setTenant($tenantB);

                [$tenantKey] = parallel([
                    fn (): ?string => $tenancy->tenantKey(),
                ]);

                return (string) $tenantKey;
            },
        ]);

        $this->assertSame($tenantB->id, $nested);
        $this->assertSame($tenantA->id, $tenancy->tenantKey());
    }

    public function testDetachedChildStartsTenantlessAndItsChildrenInheritItsOwnTenant(): void
    {
        $parent = $this->tenant('parent');
        $child = $this->tenant('child');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($parent);
        $observed = [];
        $coroutineId = Coroutine::createOwned(function () use ($tenancy, $child, &$observed): void {
            $observed['initial'] = $tenancy->tenantKey();
            $observed['log'] = Context::get(TenancyManager::LOG_CONTEXT_KEY);
            $tenancy->forTenant($child, function () use ($tenancy, &$observed): void {
                [$observed['descendant']] = parallel([fn (): ?string => $tenancy->tenantKey()]);
                $forked = Coroutine::fork(function () use ($tenancy, &$observed): void {
                    $observed['forked'] = $tenancy->tenantKey();
                });
                Coroutine::join([$forked]);
            });
            $observed['restored'] = $tenancy->tenantKey();
        }, static function (Closure $runner): void {
            $runner();
        }, detached: true);

        Coroutine::join([$coroutineId]);

        $this->assertSame([
            'initial' => null,
            'log' => null,
            'descendant' => $child->id,
            'forked' => $child->id,
            'restored' => null,
        ], $observed);
        $this->assertSame($parent->id, $tenancy->tenantKey());
        $this->assertSame($parent->id, Context::get(TenancyManager::LOG_CONTEXT_KEY));
    }

    public function testDetachedStartupPreservesAnExplicitChildFrame(): void
    {
        $parent = $this->tenant('parent');
        $child = $this->tenant('child');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($parent);
        $frame = new TenancyState(tenantKey: $child->id, tenant: $child);
        $observed = null;
        $coroutineId = Coroutine::createOwned(function () use ($tenancy, &$observed): void {
            $observed = $tenancy->captureState();
        }, static function (Closure $runner) use ($frame): void {
            CoroutineContext::set(TenancyState::CONTEXT_KEY, $frame);
            $runner();
        }, detached: true);

        Coroutine::join([$coroutineId]);

        $this->assertSame($frame, $observed);
        $this->assertSame($parent->id, $tenancy->tenantKey());
    }

    /**
     * Create an active tenant.
     */
    protected function tenant(string $slug): Tenant
    {
        return Tenant::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
    }

    /**
     * Create the application domain role.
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
