<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\TenantAuthCacheTest;

use Hypervel\Auth\Authenticatable;
use Hypervel\Auth\AuthManager;
use Hypervel\Auth\EloquentUserProvider;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\TestCase;

use function Hypervel\Coroutine\parallel;
use function ucfirst;
use function usleep;

#[WithConfig('database.default', 'testing')]
class TenantAuthCacheTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Define cached auth provider fixtures.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $providers = $config->array('auth.providers');
        $providers['tenant-cache-users'] = [
            'driver' => 'eloquent',
            'model' => TenantCachedUser::class,
            'cache' => [
                'enabled' => true,
                'store' => 'file',
                'ttl' => 300,
            ],
        ];
        $providers['global-cache-users'] = [
            'driver' => 'eloquent',
            'model' => GlobalCachedUser::class,
            'cache' => [
                'enabled' => true,
                'store' => 'file',
                'ttl' => 300,
            ],
        ];

        $config->set([
            'auth.providers' => $providers,
            'cache.default' => 'file',
            'cache.stores.file' => [
                'driver' => 'file',
                'path' => $app->storagePath('framework/cache/data'),
            ],
        ]);
    }

    /**
     * Prepare auth-cache fixture tables.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::create('tenant_cached_users', function (
            Blueprint $table,
        ): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('name');
        });

        Schema::create('global_cached_users', function (
            Blueprint $table,
        ): void {
            $table->uuid('id')->primary();
            $table->string('name');
        });
    }

    /**
     * Flush the auth cache.
     */
    protected function tearDownInCoroutine(): void
    {
        $this->app->make(CacheFactory::class)->store('file')->flush();
    }

    /**
     * Assert tenant-owned cache lookups are partitioned by ambient tenant.
     */
    public function testTenantOwnedLookupsUseTenantPartitions(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $provider = $this->provider('tenant-cache-users');
        $user = $tenancy->forTenant(
            $first,
            static fn (): TenantCachedUser => TenantCachedUser::create([
                'name' => 'Taylor',
            ]),
        );

        $firstResult = $tenancy->forTenant(
            $first,
            static fn () => $provider->retrieveById($user->id),
        );
        $secondResult = $tenancy->forTenant(
            $second,
            static fn () => $provider->retrieveById($user->id),
        );

        $this->assertInstanceOf(TenantCachedUser::class, $firstResult);
        $this->assertNull($secondResult);
    }

    /**
     * Assert model events invalidate the owning tenant's cache partition.
     */
    public function testTenantOwnedInvalidationUsesTheModelOwner(): void
    {
        $tenant = $this->tenant('acme');
        $otherTenant = $this->tenant('other');
        $tenancy = $this->app->make(TenancyManager::class);
        $provider = $this->provider('tenant-cache-users');
        $user = $tenancy->forTenant(
            $tenant,
            static fn (): TenantCachedUser => TenantCachedUser::create([
                'name' => 'Original',
            ]),
        );

        $tenancy->forTenant(
            $tenant,
            static fn () => $provider->retrieveById($user->id),
        );
        $tenancy->forTenant(
            $tenant,
            static function () use ($user): void {
                $user->update(['name' => 'Ordinary']);
            },
        );

        $ordinary = $tenancy->forTenant(
            $tenant,
            static fn () => $provider->retrieveById($user->id),
        );
        $this->assertSame('Ordinary', $ordinary?->name);

        $tenancy->forTenant(
            $otherTenant,
            static fn () => $provider->retrieveById($user->id),
        );
        $tenancy->forTenant(
            $otherTenant,
            static fn () => $tenancy->withoutTenantScope(
                static function () use ($user): void {
                    TenantCachedUser::query()
                        ->findOrFail($user->id)
                        ->update(['name' => 'Cross-tenant']);
                },
            ),
        );

        $crossTenant = $tenancy->forTenant(
            $tenant,
            static fn () => $provider->retrieveById($user->id),
        );
        $this->assertSame('Cross-tenant', $crossTenant?->name);

        $tenancy->forgetTenant();
        $tenancy->withoutTenantScope(
            static function () use ($user): void {
                TenantCachedUser::query()
                    ->findOrFail($user->id)
                    ->update(['name' => 'Bypassed']);
            },
        );

        $bypassed = $tenancy->forTenant(
            $tenant,
            static fn () => $provider->retrieveById($user->id),
        );
        $this->assertSame('Bypassed', $bypassed?->name);

        $tenancy->forgetTenant();
        $tenancy->withoutTenantScope(
            static function () use ($user): void {
                TenantCachedUser::query()
                    ->findOrFail($user->id)
                    ->delete();
            },
        );

        $deleted = $tenancy->forTenant(
            $tenant,
            static fn () => $provider->retrieveById($user->id),
        );
        $this->assertNull($deleted);
    }

    /**
     * Assert missing or changed owners fail before persistence or invalidation.
     */
    public function testMissingOrChangedOwnersFailBeforePersistence(): void
    {
        $tenant = $this->tenant('acme');
        $otherTenant = $this->tenant('other');
        $tenancy = $this->app->make(TenancyManager::class);
        $provider = $this->provider('tenant-cache-users');
        $user = $tenancy->forTenant(
            $tenant,
            static fn (): TenantCachedUser => TenantCachedUser::create([
                'name' => 'Original',
            ]),
        );
        $tenancy->forTenant(
            $tenant,
            static fn () => $provider->retrieveById($user->id),
        );

        $partial = $tenancy->forTenant(
            $tenant,
            static fn () => TenantCachedUser::query()
                ->select(['id', 'name'])
                ->findOrFail($user->id),
        );

        try {
            $tenancy->forTenant(
                $tenant,
                static fn () => $partial->update(['name' => 'Changed']),
            );

            $this->fail('A partial update should require the owner column.');
        } catch (TenancyException $exception) {
            $this->assertStringContainsString('eventful update', $exception->getMessage());
            $this->assertStringContainsString('[tenant_id]', $exception->getMessage());
        }

        try {
            $tenancy->withoutTenantScope(
                static function () use ($user): void {
                    TenantCachedUser::query()
                        ->select(['id', 'name'])
                        ->findOrFail($user->id)
                        ->update(['name' => 'Changed']);
                },
            );

            $this->fail('A bypassed partial update should require the owner column.');
        } catch (TenancyException $exception) {
            $this->assertStringContainsString('eventful update', $exception->getMessage());
            $this->assertStringContainsString('[tenant_id]', $exception->getMessage());
        }

        try {
            $tenancy->withoutTenantScope(
                static function () use ($user): void {
                    TenantCachedUser::query()
                        ->select(['id', 'name'])
                        ->findOrFail($user->id)
                        ->delete();
                },
            );

            $this->fail('A bypassed partial delete should require the owner column.');
        } catch (TenancyException $exception) {
            $this->assertStringContainsString('eventful delete', $exception->getMessage());
            $this->assertStringContainsString('[tenant_id]', $exception->getMessage());
        }

        foreach ([
            [$tenant, 'delete'],
            [$otherTenant, 'delete'],
            [$otherTenant, 'update'],
        ] as [$currentTenant, $operation]) {
            $changed = $tenancy->withoutTenantScope(
                static fn () => TenantCachedUser::query()->findOrFail($user->id),
            );
            $changed->tenant_id = $otherTenant->id;

            try {
                $tenancy->forTenant(
                    $currentTenant,
                    static fn () => $operation === 'delete'
                        ? $changed->delete()
                        : $changed->update(['name' => 'Changed']),
                );

                $this->fail('A changed owner must not misdirect an eventful write or its cache invalidation.');
            } catch (TenantMismatchException $exception) {
                $this->assertStringContainsString('ownership column [tenant_id]', $exception->getMessage());
            }
        }

        $persisted = $tenancy->withoutTenantScope(
            static fn () => TenantCachedUser::query()->findOrFail($user->id),
        );
        $cached = $tenancy->forTenant(
            $tenant,
            static fn () => $provider->retrieveById($user->id),
        );

        $this->assertSame('Original', $persisted->name);
        $this->assertSame('Original', $cached?->name);
        $this->assertSame($tenant->id, $persisted->tenant_id);
        $this->assertSame($tenant->id, $cached?->tenant_id);
    }

    /**
     * Assert tenant-owned lookups fail without tenant context.
     */
    public function testTenantOwnedLookupRequiresTenantContext(): void
    {
        $provider = $this->provider('tenant-cache-users');

        $this->expectException(TenantContextMissingException::class);
        $this->expectExceptionMessage(TenantCachedUser::class);

        $provider->retrieveById('018f89b4-8c37-7af8-a207-cc7ca9781391');
    }

    /**
     * Assert global identity cache keys stay independent of tenancy.
     */
    public function testGlobalLookupWorksWithoutTenantContext(): void
    {
        $user = GlobalCachedUser::create(['name' => 'Global']);
        $provider = $this->provider('global-cache-users');

        $result = $provider->retrieveById($user->id);

        $this->assertInstanceOf(GlobalCachedUser::class, $result);
        $this->assertSame('Global', $result->name);
    }

    /**
     * Assert concurrent tenant cache lookups do not share key context.
     */
    public function testConcurrentTenantLookupsRemainIsolated(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $provider = $this->provider('tenant-cache-users');
        $user = $tenancy->forTenant(
            $first,
            static fn (): TenantCachedUser => TenantCachedUser::create([
                'name' => 'Taylor',
            ]),
        );
        $tenancy->forTenant(
            $first,
            static fn () => $provider->retrieveById($user->id),
        );
        $tenancy->forTenant(
            $second,
            static fn () => $provider->retrieveById($user->id),
        );
        $tenancy->forgetTenant();

        [$firstResult, $secondResult] = parallel([
            static fn () => $tenancy->forTenant(
                $first,
                static function () use ($provider, $user): ?string {
                    usleep(5000);

                    return $provider->retrieveById($user->id)?->name;
                },
            ),
            static fn () => $tenancy->forTenant(
                $second,
                static function () use ($provider, $user): ?string {
                    usleep(5000);

                    return $provider->retrieveById($user->id)?->name;
                },
            ),
        ]);

        $this->assertSame('Taylor', $firstResult);
        $this->assertNull($secondResult);
    }

    public function testApplicationCacheKeyResolverComposesWithTenantPartition(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenantProvider = $this->provider('tenant-cache-users');
        $globalProvider = $this->provider('global-cache-users');

        // Register an application resolver after Tenancy has booted; tenant partitioning must remain intact
        // while the application's own segment still applies to both global and tenant-owned providers.
        EloquentUserProvider::resolveUserCacheKeyUsing(
            static fn (mixed $identifier, string $model, ?Model $user): string => 'custom:' . (string) $identifier,
        );

        $tenantUser = $tenancy->forTenant(
            $first,
            static fn (): TenantCachedUser => TenantCachedUser::create(['name' => 'Taylor']),
        );
        $globalUser = GlobalCachedUser::create(['name' => 'Global']);

        $store = $this->app->make(CacheFactory::class)->store('file');

        $loadedFirst = $tenancy->forTenant(
            $first,
            static fn () => $tenantProvider->retrieveById($tenantUser->id),
        );
        $loadedSecond = $tenancy->forTenant(
            $second,
            static fn () => $tenantProvider->retrieveById($tenantUser->id),
        );
        $loadedGlobal = $globalProvider->retrieveById($globalUser->id);

        $this->assertInstanceOf(TenantCachedUser::class, $loadedFirst);
        $this->assertNull($loadedSecond);
        $this->assertInstanceOf(GlobalCachedUser::class, $loadedGlobal);
        $this->assertTrue($store->has('auth_user:' . TenantCachedUser::class . ":{$first->id}:custom:{$tenantUser->id}"));
        $this->assertTrue($store->has('auth_user:' . GlobalCachedUser::class . ":custom:{$globalUser->id}"));

        // Saving the tenant-owned user invalidates the composed tenant + application key.
        $tenancy->forTenant(
            $first,
            static function () use ($tenantUser): void {
                $tenantUser->update(['name' => 'Updated']);
            },
        );
        $this->assertFalse($store->has('auth_user:' . TenantCachedUser::class . ":{$first->id}:custom:{$tenantUser->id}"));

        $this->expectException(TenantContextMissingException::class);
        $tenantProvider->retrieveById($tenantUser->id);
    }

    /**
     * Create a cached Eloquent user provider.
     */
    protected function provider(string $name): EloquentUserProvider
    {
        $provider = $this->app
            ->make(AuthManager::class)
            ->createUserProvider($name);

        $this->assertInstanceOf(EloquentUserProvider::class, $provider);

        return $provider;
    }

    /**
     * Create a tenant fixture.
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
}

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 */
class TenantCachedUser extends Model implements AuthenticatableContract, HasTenantAccess
{
    use Authenticatable;
    use HasUuids;
    use TenantScoped;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected array $fillable = [
        'name',
    ];

    public bool $timestamps = false;
}

/**
 * @property string $id
 * @property string $name
 */
class GlobalCachedUser extends Model implements AuthenticatableContract
{
    use Authenticatable;
    use HasUuids;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected array $fillable = [
        'name',
    ];

    public bool $timestamps = false;
}
