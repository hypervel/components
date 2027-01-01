<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sanctum\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Hypervel\Sanctum\Integrations\Tenancy\Concerns\TenantBoundToken;
use Hypervel\Sanctum\Integrations\Tenancy\SanctumTokenTenantSource;
use Hypervel\Sanctum\Integrations\Tenancy\StatefulRequestResolver;
use Hypervel\Sanctum\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Sanctum\Integrations\Tenancy\TenantPersonalAccessToken;
use Hypervel\Sanctum\PersonalAccessToken;
use Hypervel\Sanctum\Sanctum;
use Hypervel\Sanctum\SanctumServiceProvider;
use Hypervel\Support\Arr;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\CrossTenantTokenAttempt;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Resolution\DomainNormalizer;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\Resolution\TokenTenantBinding;
use Hypervel\Tenancy\Support\ConfigurationValidator;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tenancy\Urls\TenantOriginGenerator;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

use function array_any;
use function is_callable;

class SanctumIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    protected int $applicationCallbackCalls = 0;

    protected ?bool $applicationCallbackResult = null;

    /**
     * Cross-tenant events observed during the current test.
     *
     * @var list<CrossTenantTokenAttempt>
     */
    protected array $crossTenantEvents = [];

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
     * Define the Sanctum integration environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'app.force_https' => true,
            'cache.default' => 'array',
            'tenancy.surfaces.central' => [
                'central.test',
                '2001:0db8:0000:0000:0000:0000:0000:0001',
            ],
            'tenancy.surfaces.landlord' => [],
            'tenancy.surfaces.spa' => ['spa.test'],
            'tenancy.roles.api-token' => [
                'guard' => 'sanctum',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'token',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
            'tenancy.roles.spa' => [
                'guard' => 'sanctum',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'domain',
                'port' => 8443,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
        ]);

        if ($this->name() !== 'testSelectsTenantPersonalAccessTokenAutomaticallyWhenStockModelIsUsed') {
            Sanctum::usePersonalAccessTokenModel(
                SanctumIntegrationPersonalAccessToken::class,
            );
        }
        Sanctum::authenticateAccessTokensUsing(
            function (
                PersonalAccessToken $token,
                bool $isValid,
            ): bool {
                ++$this->applicationCallbackCalls;

                return $this->applicationCallbackResult ?? $isValid;
            },
        );
    }

    /**
     * Assert Sanctum registers a tagged token tenant source without occupying the explicit override slot.
     */
    public function testTagsTheSanctumTokenTenantSource(): void
    {
        $this->assertFalse($this->app->bound(TokenTenantSource::class));
        $sources = [...$this->app->tagged(TokenTenantSource::TAG)];

        $this->assertContainsOnlyInstancesOf(TokenTenantSource::class, $sources);
        $this->assertTrue(array_any(
            $sources,
            static fn (object $source): bool => $source instanceof SanctumTokenTenantSource,
        ));
    }

    /**
     * Assert application token policy remains authoritative within one tenant.
     */
    public function testComposesTheApplicationAuthenticationCallback(): void
    {
        $tenant = $this->inMemoryTenant(
            '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
        );
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $token = $this->token($tenant->id);

        $this->applicationCallbackResult = true;
        $this->assertTrue($this->authenticate($token, false));

        $this->applicationCallbackResult = false;
        $this->assertFalse($this->authenticate($token, true));
        $this->assertSame(2, $this->applicationCallbackCalls);
    }

    #[TestWith(['tenant-credentials'])]
    #[TestWith(['credentials.stack'])]
    public function testRejectsATenantScopedCredentialCache(string $store): void
    {
        config([
            'sanctum.cache.enabled' => true,
            'sanctum.cache.store' => $store,
            'cache.stores' => [
                ...config()->array('cache.stores'),
                'tenant-credentials' => ['driver' => 'tenant', 'store' => 'array'],
                'credentials.stack' => ['driver' => 'stack', 'stores' => ['tenant-credentials']],
            ],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage("sanctum.cache.store [{$store}] cannot use the [tenant] driver");

        $this->app->make(TenancyIntegration::class)->initialize();
    }

    #[DefineEnvironment('useStoreOnlyCredentialCache')]
    public function testBootsWithAStoreOnlyCredentialCache(): void
    {
        $this->assertArrayHasKey(
            'sanctum_integration_tokens',
            $this->app->make(TenantTablePolicyRegistrar::class)->policies(),
        );
    }

    /**
     * Name a tenant cache store without enabling credential caching.
     */
    protected function useStoreOnlyCredentialCache(Application $app): void
    {
        $app->make('config')->set([
            'sanctum.cache' => ['store' => 'tenant-credentials'],
            'cache.stores.tenant-credentials' => ['driver' => 'tenant', 'store' => 'array'],
        ]);
    }

    /**
     * Assert a mismatch remains observable when ordinary validity fails.
     */
    #[Group('tenancy-security-invariant-token-tenant-binding')]
    public function testRecordsCrossTenantCredentialsBeforeDenyingThem(): void
    {
        $this->app->make(TenancyManager::class)->setTenant(
            $this->inMemoryTenant(
                '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
            ),
        );
        $this->recordCrossTenantEvents();
        $this->applicationCallbackResult = false;

        $this->assertFalse($this->authenticate(
            $this->token('019bf7ad-4dbc-7a5c-b971-ea427aa542da'),
            false,
        ));

        $this->assertSame(1, $this->applicationCallbackCalls);
        $this->assertCount(1, $this->crossTenantEvents);
        $this->assertSame(
            '019bf7ad-4dbc-7a5c-b971-ea427aa542da',
            $this->crossTenantEvents[0]->tokenTenantKey,
        );
        $this->assertSame(
            '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
            $this->crossTenantEvents[0]->currentTenantKey,
        );
        $this->assertSame([
            'token_tenant_key' => '019bf7ad-4dbc-7a5c-b971-ea427aa542da',
            'current_tenant_key' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
        ], Arr::only($this->crossTenantEvents[0]->logContext(), ['token_tenant_key', 'current_tenant_key']));
    }

    /**
     * Assert a token surface accepts only eligible ordinary tenants.
     */
    #[Group('tenancy-security-invariant-token-tenant-binding')]
    public function testAcceptsOnlyEligibleOrdinaryTenantsWithoutContext(): void
    {
        $active = $this->tenant('active');
        $suspended = $this->tenant(
            'suspended',
            TenantStatus::Suspended,
        );
        $this->setTokenRole();

        $this->assertTrue(
            $this->authenticate($this->token($active->id), true),
        );
        $this->assertFalse(
            $this->authenticate($this->token($suspended->id), true),
        );
        $this->assertSame(2, $this->applicationCallbackCalls);
    }

    /**
     * Assert tenantless credentials require the token resolver role.
     */
    #[Group('tenancy-security-invariant-token-tenant-binding')]
    public function testRejectsCredentialsOutsideATokenResolverRole(): void
    {
        $tenant = $this->tenant('active');

        $this->assertFalse(
            $this->authenticate($this->token($tenant->id), true),
        );
        $this->assertSame(1, $this->applicationCallbackCalls);
    }

    /**
     * Assert malformed token tenant attributes deny quietly.
     */
    #[DataProvider('malformedTokenTenantKeyProvider')]
    #[Group('tenancy-security-invariant-token-tenant-binding')]
    public function testRejectsMalformedTokenTenantKeys(mixed $tenantKey): void
    {
        $this->setTokenRole();

        $this->assertFalse(
            $this->authenticate($this->token($tenantKey), true),
        );
    }

    /**
     * Provide malformed token tenant keys.
     *
     * @return iterable<string, array{mixed}>
     */
    public static function malformedTokenTenantKeyProvider(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'integer' => [123];
    }

    /**
     * Assert a tenantless token role cannot select the landlord.
     */
    public function testRejectsAndRecordsATenantlessLandlordToken(): void
    {
        $this->recordCrossTenantEvents();
        $this->setTokenRole();
        $this->applicationCallbackResult = true;

        $this->assertFalse(
            $this->authenticate(
                $this->token(Tenant::LANDLORD_KEY),
                false,
            ),
        );

        $this->assertCount(1, $this->crossTenantEvents);
        $this->assertSame(
            Tenant::LANDLORD_KEY,
            $this->crossTenantEvents[0]->tokenTenantKey,
        );
        $this->assertNull(
            $this->crossTenantEvents[0]->currentTenantKey,
        );
    }

    /**
     * Assert landlord context follows the same exact-match rule.
     */
    public function testAllowsOnlyTheLandlordTokenInLandlordContext(): void
    {
        $this->app->make(TenancyManager::class)->setTenant(
            $this->inMemoryTenant(Tenant::LANDLORD_KEY),
        );
        $this->recordCrossTenantEvents();

        $this->assertTrue(
            $this->authenticate(
                $this->token(Tenant::LANDLORD_KEY),
                true,
            ),
        );
        $this->assertFalse(
            $this->authenticate(
                $this->token(
                    '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
                ),
                true,
            ),
        );
        $this->assertCount(1, $this->crossTenantEvents);
    }

    /**
     * Assert landlord refusal stops before tenant repository lookup.
     */
    public function testRejectsTenantlessLandlordBeforeRepositoryLookup(): void
    {
        $repository = Double::for(TenantRepository::class)->strict();
        $repository->expects('findByKey')->never();
        $policies = Double::for(TenantTablePolicyRegistrar::class)->strict();
        $policies->expects('register')
            ->with(
                TenancyIntegration::class,
                Argument::satisfies(
                    static fn (TenantTablePolicy $policy): bool => $policy->table === 'sanctum_integration_tokens',
                ),
            );
        $integration = $this->integration($repository, $policies);
        $integration->initialize();
        $this->setTokenRole();

        $this->assertFalse(
            $integration->validateAccessToken(
                $this->token(Tenant::LANDLORD_KEY),
                true,
                'sanctum',
            ),
        );
    }

    /**
     * Assert invalid token models fail before policy registration.
     *
     * @param class-string $model
     */
    #[DataProvider('invalidPersonalAccessTokenModelProvider')]
    public function testRejectsInvalidPersonalAccessTokenModelsBeforePolicy(
        string $model,
        string $message,
    ): void {
        Sanctum::usePersonalAccessTokenModel($model);
        $policies = $this->app
            ->make(TenantTablePolicyRegistrar::class)
            ->policies();

        try {
            $this->app->make(TenancyIntegration::class)->initialize();
            $this->fail('Expected invalid Sanctum token model rejection.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString(
                $message,
                $exception->getMessage(),
            );
        }

        $this->assertSame(
            $policies,
            $this->app
                ->make(TenantTablePolicyRegistrar::class)
                ->policies(),
        );
    }

    /**
     * Provide invalid personal access token model shapes.
     *
     * @return iterable<string, array{class-string, string}>
     */
    public static function invalidPersonalAccessTokenModelProvider(): iterable
    {
        yield 'wrong base' => [
            SanctumWrongBaseToken::class,
            'must extend',
        ];
        yield 'missing access contract' => [
            SanctumTokenWithoutTenantAccess::class,
            'must implement',
        ];
        yield 'missing binding concern' => [
            SanctumTokenWithoutBinding::class,
            'must use',
        ];
        yield 'tenant scoped' => [
            SanctumScopedPersonalAccessToken::class,
            'must not use',
        ];
    }

    /**
     * Assert fixed application surfaces are accepted by exact origin.
     */
    public function testRecognizesConfiguredStatefulSurfaces(): void
    {
        $this->assertStateful('https://central.test/dashboard');
        $this->assertStateful(
            'https://central.test/dashboard',
            header: 'Origin',
        );
        $this->assertStateful('https://spa.test:8443/path');
        $this->assertStateful('https://[2001:db8::1]/path');
        $this->assertStateful(
            'https://[2001:0DB8:0000:0000:0000:0000:0000:0001]/path',
        );
        $this->assertStateful('https://CENTRAL.test/path');
        $this->assertStateful('https://central.test:443/path');

        $this->assertNotStateful('https://spa.test/path');
        $this->assertNotStateful('http://central.test:443/path');
    }

    /**
     * Assert only an authoritative HTTP origin is treated as stateful.
     */
    public function testRejectsNonAuthoritativeStatefulOriginHeaders(): void
    {
        foreach ([
            'central.test',
            '/relative',
            'ftp://central.test/path',
            'https://user@central.test/path',
            'https://unknown.test/path',
        ] as $url) {
            $this->assertNotStateful($url);
        }

        $request = Request::create('/');
        $request->headers->set('Referer', 'not-a-url');
        $request->headers->set('Origin', 'https://central.test');

        $this->assertFalse(
            EnsureFrontendRequestsAreStateful::fromFrontend($request),
        );
    }

    /**
     * Assert only serving domains for eligible tenants are stateful.
     */
    public function testRecognizesOnlyServingEligibleTenantDomains(): void
    {
        $active = $this->tenant('active');
        $suspended = $this->tenant(
            'suspended',
            TenantStatus::Suspended,
        );
        $this->domain($active, 'active.example.test');
        $this->domain($suspended, 'suspended.example.test');
        $this->domain(
            $active,
            'unverified.example.test',
            serving: false,
        );

        $this->assertStateful('https://active.example.test/dashboard');
        $this->assertNotStateful(
            'https://suspended.example.test/dashboard',
        );
        $this->assertNotStateful(
            'https://unverified.example.test/dashboard',
        );
    }

    public function testRejectsTokenOnTokenResolverRoleForDifferentGuard(): void
    {
        $active = $this->tenant('active');
        $this->setTokenRole();

        $this->assertFalse(
            $this->authenticate($this->token($active->id), true, guardName: 'other-sanctum'),
        );
    }

    public function testApplicationStatefulResolversTakePrecedenceOverTenancyDefault(): void
    {
        $request = Request::create('/');
        $request->headers->set('Origin', 'https://custom-app.test');

        $this->assertFalse(EnsureFrontendRequestsAreStateful::fromFrontend($request));

        EnsureFrontendRequestsAreStateful::resolveStatefulDomainsUsing(
            static fn (): array => ['custom-app.test'],
        );
        $this->assertTrue(EnsureFrontendRequestsAreStateful::fromFrontend($request));

        EnsureFrontendRequestsAreStateful::resolveStatefulRequestsUsing(
            static fn (): bool => false,
        );
        $this->assertFalse(EnsureFrontendRequestsAreStateful::fromFrontend($request));
    }

    public function testSelectsTenantPersonalAccessTokenAutomaticallyWhenStockModelIsUsed(): void
    {
        $this->assertSame(TenantPersonalAccessToken::class, Sanctum::personalAccessTokenModel());
        $policies = $this->app->make(TenantTablePolicyRegistrar::class)->policies();
        $this->assertArrayHasKey('personal_access_tokens', $policies);
        $this->assertSame(TenantPersonalAccessToken::class, $policies['personal_access_tokens']->purgeModel);
    }

    /**
     * Invoke the application callback and tenancy token validation.
     */
    protected function authenticate(
        PersonalAccessToken $token,
        bool $isValid,
        string $guardName = 'sanctum',
    ): bool {
        if (is_callable(Sanctum::$accessTokenAuthenticationCallback)) {
            $isValid = (bool) (Sanctum::$accessTokenAuthenticationCallback)($token, $isValid);
        }

        return $this->app
            ->make(TenancyIntegration::class)
            ->validateAccessToken($token, $isValid, $guardName);
    }

    /**
     * Create a token carrying one tenant attribute.
     */
    protected function token(mixed $tenantKey): PersonalAccessToken
    {
        return (new SanctumIntegrationPersonalAccessToken)->forceFill([
            'tenant_id' => $tenantKey,
        ]);
    }

    /**
     * Establish the configured token resolver role.
     */
    protected function setTokenRole(): void
    {
        $this->app->make(TenancyManager::class)->setRole(
            $this->app
                ->make(DomainRoleRegistry::class)
                ->get('api-token'),
        );
    }

    /**
     * Record cross-tenant token events.
     */
    protected function recordCrossTenantEvents(): void
    {
        $this->app->make(Dispatcher::class)->listen(
            CrossTenantTokenAttempt::class,
            function (
                CrossTenantTokenAttempt $event,
            ): void {
                $this->crossTenantEvents[] = $event;
            },
        );
    }

    /**
     * Create an active or ineligible persisted tenant.
     */
    protected function tenant(
        string $slug,
        TenantStatus $status = TenantStatus::Active,
    ): Tenant {
        $tenant = Tenant::factory()->create(['slug' => $slug]);

        if ($status !== TenantStatus::Active) {
            $tenant->status = $status;
            $tenant->withLifecycleMutation(
                static fn (): bool => $tenant->save(),
            );
        }

        return $tenant;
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

    /**
     * Create a custom tenant-domain fixture.
     */
    protected function domain(
        Tenant $tenant,
        string $hostname,
        bool $serving = true,
    ): TenantDomain {
        return $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            function () use (
                $hostname,
                $serving,
            ): TenantDomain {
                $factory = TenantDomain::factory()->type('app');

                if ($serving) {
                    $factory = $factory
                        ->primary()
                        ->verified()
                        ->validated()
                        ->activated();
                }

                return $factory->create(['domain' => $hostname]);
            },
        );
    }

    /**
     * Assert a Referer or Origin value is stateful.
     */
    protected function assertStateful(
        string $url,
        string $header = 'Referer',
    ): void {
        $request = Request::create('/');
        $request->headers->set($header, $url);

        $this->assertTrue(
            EnsureFrontendRequestsAreStateful::fromFrontend($request),
            $url,
        );
    }

    /**
     * Assert a Referer value is not stateful.
     */
    protected function assertNotStateful(string $url): void
    {
        $request = Request::create('/');
        $request->headers->set('Referer', $url);

        $this->assertFalse(
            EnsureFrontendRequestsAreStateful::fromFrontend($request),
            $url,
        );
    }

    /**
     * Create an integration with replaceable review dependencies.
     */
    protected function integration(
        TenantRepository $repository,
        TenantTablePolicyRegistrar $policies,
    ): TenancyIntegration {
        return new TenancyIntegration(
            $this->app,
            $this->app->make(Repository::class),
            $policies,
            new TokenTenantBinding(
                $this->app->make(TenancyManager::class),
                $repository,
                $this->app->make(Dispatcher::class),
            ),
            new StatefulRequestResolver(
                $this->app->make(DomainNormalizer::class),
                $this->app->make(DomainRoleRegistry::class),
                $this->app->make(SurfaceMatcher::class),
                $repository,
                $this->app->make(TenantOriginGenerator::class),
            ),
            $this->app->make(ConfigurationValidator::class),
        );
    }
}

class SanctumIntegrationPersonalAccessToken extends PersonalAccessToken implements HasTenantAccess
{
    use TenantBoundToken;

    protected ?string $table = 'sanctum_integration_tokens';
}

class SanctumWrongBaseToken extends Model implements HasTenantAccess
{
    use TenantBoundToken;
}

class SanctumTokenWithoutTenantAccess extends PersonalAccessToken
{
    use TenantBoundToken;
}

class SanctumTokenWithoutBinding extends PersonalAccessToken implements HasTenantAccess
{
    /**
     * Determine whether the token belongs to a tenant.
     */
    public function belongsToTenant(
        \Hypervel\Tenancy\Contracts\Tenant|string $tenant,
    ): bool {
        return false;
    }
}

class SanctumScopedPersonalAccessToken extends PersonalAccessToken implements HasTenantAccess
{
    use TenantBoundToken;
    use TenantScoped {
        TenantBoundToken::belongsToTenant insteadof TenantScoped;
        TenantBoundToken::newEloquentBuilder insteadof TenantScoped;
    }
}
