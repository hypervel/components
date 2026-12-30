<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sanctum\Tenancy;

use Hypervel\Auth\Authenticatable;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\Sanctum\Events\TokenAuthenticated;
use Hypervel\Sanctum\HasApiTokens;
use Hypervel\Sanctum\Integrations\Tenancy\Concerns\TenantBoundToken;
use Hypervel\Sanctum\NewAccessToken;
use Hypervel\Sanctum\PersonalAccessToken;
use Hypervel\Sanctum\Sanctum;
use Hypervel\Sanctum\SanctumGuard;
use Hypervel\Sanctum\SanctumServiceProvider;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\CrossTenantSessionAttempt;
use Hypervel\Tenancy\Events\CrossTenantTokenAttempt;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

#[WithConfig('database.default', 'testing')]
class SanctumAuthenticationFlowTest extends TestCase
{
    use RefreshDatabase;

    protected int $applicationCallbackCalls = 0;

    protected int $crossTenantEvents = 0;

    protected int $authenticatedEvents = 0;

    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            SanctumServiceProvider::class,
        ];
    }

    /**
     * Define the cached Sanctum authentication environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $guards = $config->array('auth.guards');
        $providers = $config->array('auth.providers');
        $guards['tenant-sanctum'] = [
            'driver' => 'sanctum',
            'provider' => 'tenant-sanctum-users',
            'session_guards' => [],
        ];
        $guards['global-sanctum'] = [
            'driver' => 'sanctum',
            'provider' => 'global-sanctum-users',
            'session_guards' => [],
        ];
        $providers['tenant-sanctum-users'] = [
            'driver' => 'eloquent',
            'model' => SanctumTenantScopedUser::class,
        ];
        $providers['global-sanctum-users'] = [
            'driver' => 'eloquent',
            'model' => SanctumGlobalUser::class,
        ];

        $config->set([
            'app.force_https' => true,
            'auth.guards' => $guards,
            'auth.providers' => $providers,
            'cache.default' => 'file',
            'cache.stores.file' => [
                'driver' => 'file',
                'path' => $app->storagePath('framework/cache/data/sanctum-authentication'),
            ],
            'sanctum.cache.enabled' => true,
            'sanctum.cache.store' => 'file',
            'sanctum.last_used_at' => true,
            'tenancy.roles.api-token' => [
                'guard' => 'global-sanctum',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'token',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
        ]);

        Sanctum::usePersonalAccessTokenModel(
            SanctumAuthenticationToken::class,
        );
        Sanctum::authenticateAccessTokensUsing(
            function (
                PersonalAccessToken $token,
                bool $isValid,
            ): bool {
                ++$this->applicationCallbackCalls;

                return $isValid;
            },
        );
    }

    /**
     * Prepare Sanctum authentication fixture tables.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::create('sanctum_tenant_scoped_users', function (
            Blueprint $table,
        ): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('name');
        });

        Schema::create('sanctum_global_users', function (
            Blueprint $table,
        ): void {
            $table->uuid('id')->primary();
            $table->string('name');
        });

        Schema::create('sanctum_authentication_tokens', function (
            Blueprint $table,
        ): void {
            $table->id();
            $table->uuidMorphs('tokenable');
            $table->uuid('tenant_id')->index();
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            CrossTenantTokenAttempt::class,
            function (): void {
                ++$this->crossTenantEvents;
            },
        );
        $events->listen(
            TokenAuthenticated::class,
            function (): void {
                ++$this->authenticatedEvents;
            },
        );
    }

    /**
     * Flush the Sanctum authentication cache.
     */
    protected function tearDownInCoroutine(): void
    {
        $this->app->make('files')->deleteDirectory($this->app->storagePath('framework/cache/data/sanctum-authentication'));
    }

    /**
     * Assert a scoped tokenable miss is not cached across tenants.
     */
    public function testScopedTokenableMissDoesNotPoisonItsOwner(): void
    {
        $owner = $this->tenant('owner');
        $other = $this->tenant('other');
        $user = $this->tenantUser($owner);
        $issued = $this->issue($owner, $user);
        $guard = $this->guard('tenant-sanctum');

        $this->bearer($issued->plainTextToken);
        $this->app->make(TenancyManager::class)->setTenant($other);
        $this->assertNull($guard->user());
        $this->assertSame(1, $this->crossTenantEvents);

        $guard->forgetUser();
        $this->app->make(TenancyManager::class)->setTenant($owner);

        $resolved = $guard->user();

        $this->assertInstanceOf(SanctumTenantScopedUser::class, $resolved);
        $this->assertSame($user->id, $resolved->getAuthIdentifier());
    }

    /**
     * Assert a warm positive tokenable cannot bypass tenant binding.
     */
    public function testWarmTokenableStillRequiresTheAmbientTenant(): void
    {
        $owner = $this->tenant('owner');
        $other = $this->tenant('other');
        $user = $this->tenantUser($owner);
        $issued = $this->issue($owner, $user);
        $guard = $this->guard('tenant-sanctum');

        $this->bearer($issued->plainTextToken);
        $this->app->make(TenancyManager::class)->setTenant($owner);
        $this->assertInstanceOf(
            SanctumTenantScopedUser::class,
            $guard->user(),
        );

        $guard->forgetUser();
        $this->app->make(TenancyManager::class)->setTenant($other);

        $this->assertNull($guard->user());
        $this->assertSame(1, $this->crossTenantEvents);
    }

    /**
     * Assert an unknown credential never reaches tenancy token policy.
     */
    public function testUnknownCredentialsDoNotReachTheTenancyCallback(): void
    {
        $this->bearer('999|unknown-token');

        $this->assertNull($this->guard('global-sanctum')->user());
        $this->assertSame(0, $this->applicationCallbackCalls);
        $this->assertSame(0, $this->crossTenantEvents);
    }

    /**
     * Assert an expired cross-tenant credential remains observable.
     */
    public function testExpiredCrossTenantCredentialsRemainObservable(): void
    {
        $owner = $this->tenant('owner');
        $other = $this->tenant('other');
        $user = $this->globalUser();
        $issued = $this->issue(
            $owner,
            $user,
            CarbonImmutable::now()->subMinute(),
        );

        $this->bearer($issued->plainTextToken);
        $this->app->make(TenancyManager::class)->setTenant($other);

        $this->assertNull($this->guard('global-sanctum')->user());
        $this->assertSame(1, $this->applicationCallbackCalls);
        $this->assertSame(1, $this->crossTenantEvents);
        $this->assertSame(0, $this->authenticatedEvents);
        $this->assertNull($issued->accessToken->fresh()?->last_used_at);
    }

    /**
     * Assert a tenantless landlord credential has no success side effects.
     */
    public function testTenantlessLandlordDenialPrecedesSuccessSideEffects(): void
    {
        $user = $this->globalUser();
        $issued = $this->issue(
            $this->inMemoryTenant(Tenant::LANDLORD_KEY),
            $user,
        );
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->forgetTenant();
        $tenancy->setRole(
            $this->app
                ->make(DomainRoleRegistry::class)
                ->get('api-token'),
        );
        $this->bearer($issued->plainTextToken);

        $this->assertNull($this->guard('global-sanctum')->user());
        $this->assertSame(1, $this->crossTenantEvents);
        $this->assertSame(0, $this->authenticatedEvents);
        $this->assertNull($issued->accessToken->fresh()?->last_used_at);
    }

    #[DataProvider('credentialCacheModes')]
    public function testTenantScopedTokenRelationsPreserveAuthenticationPolicy(bool $cached): void
    {
        config(['sanctum.cache.enabled' => $cached]);
        $owner = $this->tenant('owner');
        $other = $this->tenant('other');
        $user = $this->globalUser();
        $first = $this->issue($owner, $user);
        $second = $this->issue($other, $user);
        $tenancy = $this->app->make(TenancyManager::class);

        $this->assertCount(2, $user->tokens()->get());
        $this->assertNotNull(SanctumAuthenticationToken::findToken($first->plainTextToken));
        $this->assertNotNull(SanctumAuthenticationToken::findToken($second->plainTextToken));
        $tenancy->setTenant($owner);

        $this->assertSame([$first->accessToken->id], $user->tokens()->pluck('id')->all());
        $this->bearer($second->plainTextToken);
        $this->assertNull($this->guard('global-sanctum')->user());
        $this->assertSame(1, $this->crossTenantEvents);

        $this->assertSame(1, $user->tokens()->delete());
        $this->assertNull(SanctumAuthenticationToken::findToken($first->plainTextToken));
        $this->assertNotNull(SanctumAuthenticationToken::findToken($second->plainTextToken));
    }

    /**
     * Provide both credential lookup modes.
     */
    public static function credentialCacheModes(): array
    {
        return [[false], [true]];
    }

    public function testTokenDerivedAuthenticationRecordsUsageBeforeTenantResolution(): void
    {
        $tenant = $this->tenant('owner');
        $user = $this->globalUser();
        $issued = $this->issue($tenant, $user);
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setRole($this->app->make(DomainRoleRegistry::class)->get('api-token'));
        $this->bearer($issued->plainTextToken);

        $resolved = $this->guard('global-sanctum')->user();

        $this->assertSame($user->id, $resolved?->getAuthIdentifier());
        $this->assertNull($tenancy->tenantKey());
        $this->assertNotNull($issued->accessToken->fresh()?->last_used_at);
        $this->assertSame(1, $this->authenticatedEvents);
    }

    public function testDiscoverySeedsOwnerTenantScopeWithoutSecondLookupAndIsolatesOtherTenants(): void
    {
        config(['sanctum.cache.enabled' => false]);
        $owner = $this->tenant('owner');
        $other = $this->tenant('other');
        $user = $this->globalUser();
        $issued = $this->issue($owner, $user);
        $tenancy = $this->app->make(TenancyManager::class);
        $guard = $this->guard('global-sanctum');

        $tenancy->setRole($this->app->make(DomainRoleRegistry::class)->get('api-token'));
        $this->bearer($issued->plainTextToken);

        $discovered = $guard->user();
        $this->assertSame($user->id, $discovered?->getAuthIdentifier());
        $this->assertSame(1, $this->authenticatedEvents);

        // Transitioning to the discovered owner hits the seeded scope entry with zero queries or duplicate events.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $tenancy->setTenant($owner);
        $afterResolution = $guard->user();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame($discovered, $afterResolution);
        $this->assertSame([], $queries);
        $this->assertSame(1, $this->authenticatedEvents);

        // Switching to a different tenant without calling forgetUser() still fails closed.
        $this->assertNull($tenancy->forTenant($other, static fn () => $guard->user()));
        $this->assertSame(1, $this->crossTenantEvents);

        // Calling forgetUser() under the owner scope clears every cached scope for the token atomically.
        $guard->forgetUser();
        $this->assertFalse($guard->hasUser());
        $tenancy->forgetTenant();
        $tenancy->setRole($this->app->make(DomainRoleRegistry::class)->get('api-token'));
        $this->assertFalse($guard->hasUser());
    }

    public function testDirectlyConstructedSanctumGuardStillEnforcesTenantBinding(): void
    {
        $owner = $this->tenant('owner');
        $other = $this->tenant('other');
        $user = $this->globalUser();
        $issued = $this->issue($owner, $user);
        $provider = $this->app->make('auth')->createUserProvider('global-sanctum-users');
        $this->assertNotNull($provider);
        $directGuard = new SanctumGuard('global-sanctum', $provider, $this->app, []);

        $this->bearer($issued->plainTextToken);
        $this->app->make(TenancyManager::class)->setTenant($other);

        $this->assertNull($directGuard->user());
        $this->assertSame(1, $this->crossTenantEvents);
    }

    public function testCsrfCookieRouteResolvesTenantSessionAndCookiesAcrossHosts(): void
    {
        $route = Route::getRoutes()->getByName('sanctum.csrf-cookie');
        $this->assertNotNull($route);
        $this->assertSame(['web', 'tenancy.resolve-domain:optional', 'tenancy.session'], $route->middleware());

        config([
            'tenancy.surfaces.central' => ['central.example.test'],
            'tenancy.session.mode' => 'strict',
            'tenancy.session.platform_cookie_domain' => '.example.test',
        ]);

        $active = $this->tenant('active');
        $other = $this->tenant('other');
        $suspended = $this->tenant('suspended');
        $suspended->status = TenantStatus::Suspended;
        $suspended->withLifecycleMutation(static fn (): bool => $suspended->save());

        $tenancy = $this->app->make(TenancyManager::class);
        foreach ([
            [$active, 'active.example.test'],
            [$other, 'other.example.test'],
            [$suspended, 'suspended.example.test'],
        ] as [$tenant, $host]) {
            $tenancy->forTenant($tenant, static fn () => TenantDomain::factory()
                ->type('app')->primary()->verified()->validated()->activated()
                ->create(['domain' => $host]));
        }

        // Isolated tenant host issues host-only session and XSRF-TOKEN cookies.
        $sessionCookieName = config()->string('session.cookie');
        $isolated = $this->get('https://active.example.test/sanctum/csrf-cookie');
        $isolated->assertNoContent();
        $isolatedCookies = collect($isolated->headers->getCookies())->keyBy(static fn ($cookie) => $cookie->getName());
        $this->assertTrue($isolatedCookies->has($sessionCookieName));
        $this->assertTrue($isolatedCookies->has('XSRF-TOKEN'));
        $this->assertSame('', (string) $isolatedCookies->get($sessionCookieName)?->getDomain());
        $this->assertSame('', (string) $isolatedCookies->get('XSRF-TOKEN')?->getDomain());

        // Shared platform mode issues shared platform cookie domain on both session and XSRF-TOKEN.
        config(['tenancy.session.mode' => 'shared']);
        $shared = $this->get('https://active.example.test/sanctum/csrf-cookie');
        $shared->assertNoContent();
        $sharedCookies = collect($shared->headers->getCookies())->keyBy(static fn ($cookie) => $cookie->getName());
        $this->assertSame('.example.test', $sharedCookies->get($sessionCookieName)?->getDomain());
        $this->assertSame('.example.test', $sharedCookies->get('XSRF-TOKEN')?->getDomain());

        // Central host remains unresolved and still succeeds.
        $central = $this->get('https://central.example.test/sanctum/csrf-cookie');
        $central->assertNoContent();
        $this->assertNull($tenancy->tenantKey());

        // Suspended tenant host is rejected rather than treated as central.
        $this->get('https://suspended.example.test/sanctum/csrf-cookie')
            ->assertNotFound();

        // Stale cross-tenant session on a strict bound role is terminated.
        config(['tenancy.session.mode' => 'strict']);
        $sessionEvents = 0;
        $this->app->make(Dispatcher::class)->listen(
            CrossTenantSessionAttempt::class,
            static function () use (&$sessionEvents): void {
                ++$sessionEvents;
            },
        );
        $user = $this->globalUser();
        $this->actingAs($user, 'web')
            ->withSession(['_tenancy.binding.v1.web' => $other->id])
            ->get('https://active.example.test/sanctum/csrf-cookie')
            ->assertStatus(500);
        $this->assertSame(1, $sessionEvents);
    }

    /**
     * Resolve a configured Sanctum guard.
     */
    protected function guard(string $name): SanctumGuard
    {
        $guard = $this->app->make('auth')->guard($name);

        $this->assertInstanceOf(SanctumGuard::class, $guard);

        return $guard;
    }

    /**
     * Install a bearer token into request context.
     */
    protected function bearer(string $token): void
    {
        $request = Request::create('/');
        $request->headers->set('Authorization', "Bearer {$token}");
        RequestContext::set($request);
    }

    /**
     * Issue a token inside one tenant context.
     */
    protected function issue(
        Tenant $tenant,
        SanctumTenantScopedUser|SanctumGlobalUser $user,
        ?CarbonImmutable $expiresAt = null,
    ): NewAccessToken {
        return $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): NewAccessToken => $user->createToken(
                'test',
                expiresAt: $expiresAt,
            ),
        );
    }

    /**
     * Create a tenant-owned Sanctum user.
     */
    protected function tenantUser(
        Tenant $tenant,
    ): SanctumTenantScopedUser {
        return $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            static fn (): SanctumTenantScopedUser => SanctumTenantScopedUser::create(['name' => 'Taylor']),
        );
    }

    /**
     * Create a global Sanctum user.
     */
    protected function globalUser(): SanctumGlobalUser
    {
        return SanctumGlobalUser::create(['name' => 'Taylor']);
    }

    /**
     * Create a persisted tenant.
     */
    protected function tenant(string $slug): Tenant
    {
        return Tenant::factory()->create(['slug' => $slug]);
    }

    /**
     * Create an in-memory tenant with a stable key.
     */
    protected function inMemoryTenant(string $key): Tenant
    {
        return (new Tenant)->forceFill([
            'id' => $key,
            'status' => TenantStatus::Active,
        ]);
    }
}

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 */
class SanctumTenantScopedUser extends Model implements AuthenticatableContract, HasTenantAccess
{
    use Authenticatable;
    use HasApiTokens;
    use HasUuids;
    use TenantScoped;

    protected ?string $table = 'sanctum_tenant_scoped_users';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected array $fillable = ['name'];

    public bool $timestamps = false;
}

/**
 * @property string $id
 * @property string $name
 */
class SanctumGlobalUser extends Model implements AuthenticatableContract
{
    use Authenticatable;
    use HasApiTokens;
    use HasUuids;

    protected ?string $table = 'sanctum_global_users';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected array $fillable = ['name'];

    public bool $timestamps = false;
}

class SanctumAuthenticationToken extends PersonalAccessToken implements HasTenantAccess
{
    use TenantBoundToken;

    protected ?string $table = 'sanctum_authentication_tokens';
}
