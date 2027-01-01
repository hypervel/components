<?php

declare(strict_types=1);

namespace Hypervel\Tests\Jwt\Tenancy;

use Hypervel\Auth\Access\AuthorizationException;
use Hypervel\Auth\Authenticatable;
use Hypervel\Auth\Events\Authenticated;
use Hypervel\Auth\Events\Failed;
use Hypervel\Auth\Events\Logout;
use Hypervel\Auth\Events\Validated;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Auth\Guard;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\Jwt\ClaimFactory;
use Hypervel\Jwt\Contracts\JwtSubject;
use Hypervel\Jwt\Exceptions\JwtException;
use Hypervel\Jwt\Exceptions\TokenBlacklistedException;
use Hypervel\Jwt\Exceptions\TokenInvalidException;
use Hypervel\Jwt\Http\Parser\Parser;
use Hypervel\Jwt\Integrations\Tenancy\JwtTokenTenantSource;
use Hypervel\Jwt\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Jwt\JwtGuard;
use Hypervel\Jwt\JwtManager;
use Hypervel\Jwt\JwtServiceProvider;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Hash;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\CrossTenantTokenAttempt;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

use function array_any;
use function hash;
use function in_array;

#[WithConfig('database.default', 'testing')]
class JwtTenancyIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    /** @var list<CrossTenantTokenAttempt> */
    protected array $crossTenantEvents = [];

    protected int $authenticatedEvents = 0;

    protected int $validatedEvents = 0;

    protected int $failedEvents = 0;

    protected int $logoutEvents = 0;

    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            JwtServiceProvider::class,
        ];
    }

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $guards = $config->array('auth.guards');
        $providers = $config->array('auth.providers');

        $guards['jwt'] = [
            'driver' => 'jwt',
            'provider' => 'jwt-global-users',
        ];
        $guards['other-jwt'] = [
            'driver' => 'jwt',
            'provider' => 'jwt-global-users',
        ];
        $guards['jwt-no-access'] = [
            'driver' => 'jwt',
            'provider' => 'jwt-no-access-users',
        ];
        $guards['jwt-tenant-users'] = [
            'driver' => 'jwt',
            'provider' => 'jwt-tenant-scoped-users',
        ];
        $providers['jwt-global-users'] = [
            'driver' => 'eloquent',
            'model' => JwtGlobalMemberUser::class,
        ];
        $providers['jwt-no-access-users'] = [
            'driver' => 'eloquent',
            'model' => JwtUserWithoutTenantAccess::class,
        ];
        $providers['jwt-tenant-scoped-users'] = [
            'driver' => 'eloquent',
            'model' => JwtTenantScopedUser::class,
        ];

        $config->set([
            'auth.guards' => $guards,
            'auth.providers' => $providers,
            'cache.default' => 'array',
            'jwt.secret' => '0123456789abcdef0123456789abcdef',
            'jwt.blacklist_enabled' => true,
            'jwt.blacklist_store' => 'array',
            'tenancy.roles.jwt-api' => [
                'guard' => 'jwt',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'token',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
        ]);
    }

    protected function setUpInCoroutine(): void
    {
        Schema::create('jwt_global_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('email');
            $table->string('password');
            $table->json('tenant_ids')->nullable();
        });

        Schema::create('jwt_tenant_scoped_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('email');
            $table->string('password');
        });

        $events = $this->app->make(Dispatcher::class);
        $events->listen(CrossTenantTokenAttempt::class, function (CrossTenantTokenAttempt $event): void {
            $this->crossTenantEvents[] = $event;
        });
        $events->listen(Authenticated::class, function (): void {
            ++$this->authenticatedEvents;
        });
        $events->listen(Validated::class, function (): void {
            ++$this->validatedEvents;
        });
        $events->listen(Failed::class, function (): void {
            ++$this->failedEvents;
        });
        $events->listen(Logout::class, function (): void {
            ++$this->logoutEvents;
        });
    }

    protected function tearDownInCoroutine(): void
    {
        Date::setTestNow();
    }

    #[TestWith(['tenant-blacklist'])]
    #[TestWith(['credentials.stack'])]
    public function testTagsJwtTokenTenantSourceAndRejectsTenantBlacklistStore(string $store): void
    {
        $this->assertFalse($this->app->bound(TokenTenantSource::class));
        $sources = [...$this->app->tagged(TokenTenantSource::TAG)];
        $this->assertTrue(array_any(
            $sources,
            static fn (object $source): bool => $source instanceof JwtTokenTenantSource,
        ));

        config([
            'jwt.blacklist_enabled' => true,
            'jwt.blacklist_store' => $store,
            'cache.stores' => [
                ...config()->array('cache.stores'),
                'tenant-blacklist' => ['driver' => 'tenant', 'store' => 'array'],
                'credentials.stack' => ['driver' => 'stack', 'stores' => ['tenant-blacklist']],
            ],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage("jwt.blacklist_store [{$store}] cannot use the [tenant] driver");

        $this->app->make(TenancyIntegration::class)->boot();
    }

    #[Group('tenancy-security-invariant-token-tenant-binding')]
    public function testIssuanceEnforcesMembershipAndTenantContextRules(): void
    {
        $tenantA = $this->tenant('alpha');
        $tenantB = $this->tenant('beta');
        $member = $this->globalUser('member@example.test', [$tenantA->id]);
        $noAccessUser = JwtUserWithoutTenantAccess::create([
            'email' => 'plain@example.test',
            'password' => Hash::make('secret'),
        ]);
        $tenancy = $this->app->make(TenancyManager::class);
        $guard = $this->jwtGuard('jwt');

        // Active tenant member receives token stamped with tid.
        $token = $tenancy->forTenant($tenantA, static fn (): string => $guard->fromUser($member));
        $payload = $this->app->make('jwt')->decode($token);
        $this->assertSame($tenantA->id, $payload['tid'] ?? null);

        // Non-member denied via AuthorizationException on direct fromUser, login, and tokenById.
        foreach ([
            static fn () => $guard->fromUser($member),
            static fn () => $guard->login($member),
            static fn () => $guard->tokenById($member->id),
        ] as $call) {
            try {
                $tenancy->forTenant($tenantB, $call);
                $this->fail('Expected non-member JWT issuance to throw AuthorizationException.');
            } catch (AuthorizationException) {
                // Expected.
            }
        }

        // Denied direct issuance clears staged custom claims so they cannot leak onto the next token.
        try {
            $tenancy->forTenant($tenantB, static fn () => $guard->claims(['role' => 'leaked'])->fromUser($member));
            $this->fail('Expected denied issuance with staged claims to throw AuthorizationException.');
        } catch (AuthorizationException) {
            // Expected.
        }

        $cleanToken = $tenancy->forTenant($tenantA, static fn (): string => $guard->fromUser($member));
        $this->assertArrayNotHasKey('role', $this->app->make('jwt')->decode($cleanToken));

        // User lacking HasTenantAccess fails closed under an active tenant.
        $noAccessGuard = $this->jwtGuard('jwt-no-access');
        try {
            $tenancy->forTenant($tenantA, static fn () => $noAccessGuard->fromUser($noAccessUser));
            $this->fail('Expected model without HasTenantAccess to be rejected.');
        } catch (AuthorizationException) {
            // Expected.
        }

        // attempt(), validate(), and once() fire Validated + Failed without logging in.
        $this->validatedEvents = 0;
        $this->failedEvents = 0;
        $this->assertFalse($tenancy->forTenant($tenantB, static fn () => $guard->attempt([
            'email' => 'member@example.test',
            'password' => 'secret',
        ])));
        $this->assertSame(1, $this->validatedEvents);
        $this->assertSame(1, $this->failedEvents);
        $this->assertFalse($tenancy->forTenant($tenantB, static fn () => $guard->once([
            'email' => 'member@example.test',
            'password' => 'secret',
        ])));
        $this->assertNull($guard->getUser());

        // Central issuance omits tid for global users, and rejects TenantScoped users.
        $centralToken = $guard->fromUser($member);
        $centralPayload = $this->app->make('jwt')->decode($centralToken);
        $this->assertArrayNotHasKey('tid', $centralPayload);

        $scopedUser = $tenancy->forTenant($tenantA, static fn (): JwtTenantScopedUser => JwtTenantScopedUser::create([
            'email' => 'scoped@example.test',
            'password' => Hash::make('secret'),
        ]));
        $scopedGuard = $this->jwtGuard('jwt-tenant-users');

        $this->expectException(TenantContextMissingException::class);
        $scopedGuard->fromUser($scopedUser);
    }

    public function testTenantClaimIsReservedAndPreservedAcrossRefreshResetAndRawJwtManagerWorks(): void
    {
        $tenantA = $this->tenant('alpha');
        $member = $this->globalUser('member@example.test', [$tenantA->id]);
        $tenancy = $this->app->make(TenancyManager::class);
        $guard = $this->jwtGuard('jwt');

        // Custom claims cannot override reserved tid.
        try {
            $tenancy->forTenant($tenantA, static fn () => $guard->claims(['tid' => 'other'])->fromUser($member));
            $this->fail('Expected reserved tid custom claim rejection.');
        } catch (JwtException $exception) {
            $this->assertStringContainsString('tid', $exception->getMessage());
        }

        // JwtSubject::getJwtCustomClaims() cannot override reserved tid either.
        $member->customClaims = ['tid' => 'other'];
        try {
            $tenancy->forTenant($tenantA, static fn () => $guard->fromUser($member));
            $this->fail('Expected reserved tid subject claim rejection.');
        } catch (JwtException $exception) {
            $this->assertStringContainsString('tid', $exception->getMessage());
        }
        $member->customClaims = ['role' => 'editor'];

        // Refresh preserves tid even with resetClaims = true.
        $token = $tenancy->forTenant($tenantA, static fn (): string => $guard->fromUser($member));
        $guard->setToken($token);
        $refreshed = $tenancy->forTenant($tenantA, static fn (): ?string => $guard->refresh(resetClaims: true));
        $this->assertNotNull($refreshed);
        $refreshedPayload = $this->app->make('jwt')->decode($refreshed);
        $this->assertSame($tenantA->id, $refreshedPayload['tid'] ?? null);
        $this->assertArrayNotHasKey('role', $refreshedPayload);

        // Raw JwtManager::encode()/decode() stays untouched for arbitrary payloads.
        $rawManager = $this->app->make(JwtManager::class);
        $raw = $rawManager->encode(['sub' => 'custom', 'iat' => Date::now()->getTimestamp(), 'foo' => 'bar']);
        $this->assertSame('bar', $rawManager->decode($raw)['foo'] ?? null);
    }

    #[Group('tenancy-security-invariant-token-tenant-binding')]
    public function testAuthenticationEnforcesExactTenantClaimAndCrossTenantEvents(): void
    {
        $tenantA = $this->tenant('alpha');
        $tenantB = $this->tenant('beta');
        $member = $this->globalUser('member@example.test', [$tenantA->id, $tenantB->id]);
        $tenancy = $this->app->make(TenancyManager::class);
        $guard = $this->jwtGuard('jwt');
        $manager = $this->app->make('jwt');

        $tokenA = $tenancy->forTenant($tenantA, static fn (): string => $guard->fromUser($member));
        $centralToken = $guard->fromUser($member);
        $malformedTidToken = $manager->encode([
            'sub' => $member->id,
            'prv' => hash('xxh128', JwtGlobalMemberUser::class),
            'iat' => Date::now()->getTimestamp(),
            'exp' => Date::now()->addHour()->getTimestamp(),
            'tid' => 'not-a-uuid',
        ]);

        // Matching tenant accepts user() and getUserId().
        $this->bearer($tokenA);
        $tenancy->setTenant($tenantA);
        $this->assertSame($member->id, $guard->getUserId());
        $this->assertSame($member->id, $guard->user()?->getAuthIdentifier());

        // Foreign tenant rejects both user() and getUserId() without calling forgetUser() and dispatches CrossTenantTokenAttempt.
        $this->assertNull($tenancy->forTenant($tenantB, static fn () => $guard->user()));
        $this->assertNull($tenancy->forTenant($tenantB, static fn () => $guard->getUserId()));
        $this->assertCount(2, $this->crossTenantEvents);
        $this->assertSame($tenantA->id, $this->crossTenantEvents[0]->tokenTenantKey);
        $this->assertSame($tenantB->id, $this->crossTenantEvents[0]->currentTenantKey);

        // Missing or malformed tid under active tenant fails closed quietly (no CrossTenantTokenAttempt).
        $this->crossTenantEvents = [];
        $this->bearer($centralToken);
        $this->assertNull($guard->user());
        $this->assertNull($guard->getUserId());
        $this->bearer($malformedTidToken);
        $this->assertNull($guard->user());
        $this->assertNull($guard->getUserId());
        $this->assertSame([], $this->crossTenantEvents);

        // Central route accepts central token, rejects tenant-bound token quietly.
        $tenancy->forgetTenant();
        $this->bearer($centralToken);
        $this->assertSame($member->id, $guard->user()?->getAuthIdentifier());
        $this->bearer($tokenA);
        $this->assertNull($guard->user());
        $this->assertSame([], $this->crossTenantEvents);

        // Non-matching guard on a token-resolver role rejects quietly.
        $tenancy->setRole($this->app->make(DomainRoleRegistry::class)->get('jwt-api'));
        $this->assertNull($this->jwtGuard('other-jwt')->user());
        $this->assertSame([], $this->crossTenantEvents);

        // Landlord token on a token-resolver role dispatches CrossTenantTokenAttempt($landlord, null).
        $landlord = (new Tenant)->forceFill(['id' => Tenant::LANDLORD_KEY, 'status' => TenantStatus::Active]);
        $landlordMember = $this->globalUser('landlord@example.test', [Tenant::LANDLORD_KEY]);
        $landlordToken = $tenancy->forTenant($landlord, static fn (): string => $guard->fromUser($landlordMember));
        $tenancy->forgetTenant();
        $tenancy->setRole($this->app->make(DomainRoleRegistry::class)->get('jwt-api'));
        $this->bearer($landlordToken);
        $this->assertNull($guard->user());
        $this->assertCount(1, $this->crossTenantEvents);
        $this->assertSame(Tenant::LANDLORD_KEY, $this->crossTenantEvents[0]->tokenTenantKey);
        $this->assertNull($this->crossTenantEvents[0]->currentTenantKey);
    }

    public function testDiscoverySeedsOwnerScopeWithoutSecondLookupAndClearsAtomicallyOnForget(): void
    {
        $tenantA = $this->tenant('alpha');
        $tenantB = $this->tenant('beta');
        $member = $this->globalUser('member@example.test', [$tenantA->id]);
        $tenancy = $this->app->make(TenancyManager::class);
        $guard = $this->jwtGuard('jwt');

        $tokenA = $tenancy->forTenant($tenantA, static fn (): string => $guard->fromUser($member));
        $tenancy->forgetTenant();
        $tenancy->setRole($this->app->make(DomainRoleRegistry::class)->get('jwt-api'));
        $this->bearer($tokenA);
        $this->authenticatedEvents = 0;

        $discovered = $guard->user();
        $this->assertSame($member->id, $discovered?->getAuthIdentifier());
        $this->assertSame(1, $this->authenticatedEvents);

        // Transitioning to the discovered tenant hits cache: zero DB queries, no second Authenticated event.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $tenancy->setTenant($tenantA);
        $resolved = $guard->user();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame($discovered, $resolved);
        $this->assertSame([], $queries);
        $this->assertSame(1, $this->authenticatedEvents);

        // Switching to tenant B fails closed without forgetUser().
        $this->assertNull($tenancy->forTenant($tenantB, static fn () => $guard->user()));

        // forgetUser() clears both tenant:<owner> and token-role scopes atomically.
        $guard->forgetUser();
        $this->assertFalse($guard->hasUser());
        $tenancy->forgetTenant();
        $tenancy->setRole($this->app->make(DomainRoleRegistry::class)->get('jwt-api'));
        $this->assertFalse($guard->hasUser());
    }

    #[Group('tenancy-security-invariant-token-tenant-binding')]
    public function testRefreshInvalidateAndLogoutProtectForeignTokensAndSupportExpiredRefresh(): void
    {
        $tenantA = $this->tenant('alpha');
        $tenantB = $this->tenant('beta');
        $member = $this->globalUser('member@example.test', [$tenantA->id]);
        $tenancy = $this->app->make(TenancyManager::class);
        $guard = $this->jwtGuard('jwt');

        $now = CarbonImmutable::create(2026, 12, 15, 12, 0, 0);
        Date::setTestNow($now);
        $tokenA = $tenancy->forTenant($tenantA, static fn (): string => $guard->setTTL(1)->fromUser($member));

        // Foreign refresh fails without blacklisting tokenA.
        $this->bearer($tokenA);
        try {
            $tenancy->forTenant($tenantB, static fn () => $guard->refresh());
            $this->fail('Expected foreign refresh rejection.');
        } catch (TokenInvalidException) {
            // Expected.
        }
        $this->assertSame($member->id, $tenancy->forTenant($tenantA, static fn () => $guard->user()?->getAuthIdentifier()));

        // Foreign invalidate fails without blacklisting tokenA.
        try {
            $tenancy->forTenant($tenantB, static fn () => $guard->invalidate());
            $this->fail('Expected foreign invalidate rejection.');
        } catch (TokenInvalidException) {
            // Expected.
        }
        $this->assertSame($member->id, $tenancy->forTenant($tenantA, static fn () => $guard->user()?->getAuthIdentifier()));

        // Foreign logout performs local cleanup without blacklisting tokenA.
        $this->crossTenantEvents = [];
        $this->logoutEvents = 0;
        $tenancy->forTenant($tenantB, static fn () => $guard->logout());
        $this->assertNotEmpty($this->crossTenantEvents);
        $this->assertSame(1, $this->logoutEvents);
        $this->assertNull($guard->getToken());

        // tokenA still works on tenantA (was not blacklisted by tenantB logout).
        $guard->setToken($tokenA);
        $this->assertSame($member->id, $tenancy->forTenant($tenantA, static fn () => $guard->user()?->getAuthIdentifier()));

        // Expired-but-still-refreshable token refreshes cleanly under its owning tenant.
        Date::setTestNow($now->addMinutes(5));
        $guard->forgetUser();
        $this->bearer($tokenA);
        $guard->setToken($tokenA);
        $this->assertNull($tenancy->forTenant($tenantA, static fn () => $guard->user()));
        $refreshed = $tenancy->forTenant($tenantA, static fn (): ?string => $guard->refresh());
        $this->assertNotNull($refreshed);
        $this->assertSame($member->id, $tenancy->forTenant($tenantA, static fn () => $guard->user()?->getAuthIdentifier()));

        // Owner logout blacklists its own tenant-bound token.
        $tenancy->forTenant($tenantA, static fn () => $guard->logout());
        $this->assertThrows(
            fn () => $this->app->make('jwt')->decode($refreshed),
            TokenBlacklistedException::class,
        );
    }

    #[Group('tenancy-security-invariant-token-tenant-binding')]
    public function testRefreshRechecksTenantMembershipAndSupportsExpiredTokenRoleRoute(): void
    {
        $tenantA = $this->tenant('alpha');
        $member = $this->globalUser('member@example.test', [$tenantA->id]);
        $tenancy = $this->app->make(TenancyManager::class);
        $guard = $this->jwtGuard('jwt');

        $now = CarbonImmutable::create(2026, 12, 15, 12, 0, 0);
        Date::setTestNow($now);
        $tokenA = $tenancy->forTenant($tenantA, static fn (): string => $guard->setTTL(1)->fromUser($member));

        // Revoked membership is denied on an active-tenant refresh without blacklisting the token.
        $member->update(['tenant_ids' => []]);
        $guard->setToken($tokenA);
        $this->assertThrows(
            static fn () => $tenancy->forTenant($tenantA, static fn () => $guard->refresh()),
            AuthorizationException::class,
        );
        $this->assertSame($tenantA->id, $this->app->make('jwt')->decode($tokenA)['tid'] ?? null);

        // Revoked membership is also denied on a token-resolver role refresh.
        Route::middleware('tenancy.resolve:jwt-api')->post('/jwt-refresh', static function () {
            $token = app('auth')->guard('jwt')->refresh();

            return ['token' => $token];
        });

        $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->postJson('/jwt-refresh')
            ->assertForbidden();

        // Restored membership allows refreshing an expired token on the token-resolver role route.
        $member->update(['tenant_ids' => [$tenantA->id]]);
        Date::setTestNow($now->addMinutes(5));
        $response = $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->postJson('/jwt-refresh')
            ->assertOk();
        $refreshed = $response->json('token');
        $this->assertIsString($refreshed);
        $this->assertSame($tenantA->id, $this->app->make('jwt')->decode($refreshed)['tid'] ?? null);

        // Deleted subject is rejected on refresh.
        $member->delete();
        $guard->setToken($refreshed);
        $this->assertThrows(
            static fn () => $tenancy->forTenant($tenantA, static fn () => $guard->refresh()),
            TokenInvalidException::class,
        );

        // Mismatched provider subject is rejected on refresh.
        $scopedUser = $tenancy->forTenant($tenantA, static fn (): JwtTenantScopedUser => JwtTenantScopedUser::create([
            'email' => 'scoped-refresh@example.test',
            'password' => Hash::make('secret'),
        ]));
        $scopedToken = $tenancy->forTenant($tenantA, fn (): string => $this->jwtGuard('jwt-tenant-users')->fromUser($scopedUser));
        $guard->setToken($scopedToken);
        $this->assertThrows(
            static fn () => $tenancy->forTenant($tenantA, static fn () => $guard->refresh()),
            TokenInvalidException::class,
        );
    }

    public function testJwtTokenTenantSourceResolvesTenantOnTokenRoleRouteAndIgnoresOtherGuards(): void
    {
        $otherGuard = Double::for(Guard::class)->strict();
        $otherGuard->expects('user')->never();
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->allows('guard')->with()->returns($otherGuard);
        $this->assertNull((new JwtTokenTenantSource($auth))->tenantKeyFromRequest(Request::create('/')));

        $tenantA = $this->tenant('alpha');
        $member = $this->globalUser('member@example.test', [$tenantA->id]);
        $tenancy = $this->app->make(TenancyManager::class);
        $tokenA = $tenancy->forTenant($tenantA, fn (): string => $this->jwtGuard('jwt')->fromUser($member));

        Route::middleware(['tenant.jwt-api', 'auth:jwt'])->get('/jwt-whoami', static fn () => [
            'tenant' => app(TenancyManager::class)->tenantKey(),
            'user' => request()->user()?->getAuthIdentifier(),
        ]);

        $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->getJson('/jwt-whoami')
            ->assertOk()
            ->assertExactJson([
                'tenant' => $tenantA->id,
                'user' => $member->id,
            ]);
    }

    public function testDirectlyConstructedJwtGuardStillEnforcesTenantBinding(): void
    {
        $tenantA = $this->tenant('alpha');
        $tenantB = $this->tenant('beta');
        $member = $this->globalUser('member@example.test', [$tenantA->id]);
        $tenancy = $this->app->make(TenancyManager::class);
        $tokenA = $tenancy->forTenant($tenantA, fn (): string => $this->jwtGuard('jwt')->fromUser($member));

        $provider = $this->app->make('auth')->createUserProvider('jwt-global-users');
        $this->assertNotNull($provider);
        $directGuard = new JwtGuard(
            name: 'jwt',
            provider: $provider,
            jwtManager: $this->app->make('jwt'),
            claimFactory: $this->app->make(ClaimFactory::class),
            parser: $this->app->make(Parser::class),
            app: $this->app,
            rehashOnLogin: false,
            timeboxDuration: 0,
        );

        $this->bearer($tokenA);
        $tenancy->setTenant($tenantB);
        $this->assertNull($directGuard->user());
    }

    protected function jwtGuard(string $name): JwtGuard
    {
        $guard = $this->app->make('auth')->guard($name);
        $this->assertInstanceOf(JwtGuard::class, $guard);

        return $guard;
    }

    protected function bearer(string $token): void
    {
        $request = Request::create('/');
        $request->headers->set('Authorization', "Bearer {$token}");
        RequestContext::set($request);
    }

    protected function tenant(string $slug): Tenant
    {
        return Tenant::factory()->create(['slug' => $slug]);
    }

    /**
     * @param list<string> $tenantIds
     */
    protected function globalUser(string $email, array $tenantIds): JwtGlobalMemberUser
    {
        return JwtGlobalMemberUser::create([
            'email' => $email,
            'password' => Hash::make('secret'),
            'tenant_ids' => $tenantIds,
        ]);
    }
}

/**
 * @property string $id
 * @property string $email
 * @property string $password
 * @property array<int, string> $tenant_ids
 */
class JwtGlobalMemberUser extends Model implements AuthenticatableContract, HasTenantAccess, JwtSubject
{
    use Authenticatable;
    use HasUuids;

    protected ?string $table = 'jwt_global_users';

    protected array $fillable = ['email', 'password', 'tenant_ids'];

    protected array $casts = ['tenant_ids' => 'array'];

    public bool $timestamps = false;

    /** @var array<string, mixed> */
    public array $customClaims = [];

    public function belongsToTenant(TenantContract|string $tenant): bool
    {
        $key = $tenant instanceof TenantContract ? $tenant->getTenantKey() : $tenant;

        return in_array($key, $this->tenant_ids ?? [], true);
    }

    public function getJwtIdentifier(): mixed
    {
        return $this->getKey();
    }

    /**
     * @return array<string, mixed>
     */
    public function getJwtCustomClaims(): array
    {
        return $this->customClaims;
    }
}

class JwtUserWithoutTenantAccess extends Model implements AuthenticatableContract
{
    use Authenticatable;
    use HasUuids;

    protected ?string $table = 'jwt_global_users';

    protected array $fillable = ['email', 'password'];

    public bool $timestamps = false;
}

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $email
 * @property string $password
 */
class JwtTenantScopedUser extends Model implements AuthenticatableContract, HasTenantAccess
{
    use Authenticatable;
    use HasUuids;
    use TenantScoped;

    protected ?string $table = 'jwt_tenant_scoped_users';

    protected array $fillable = ['email', 'password'];

    public bool $timestamps = false;
}
