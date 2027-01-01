<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Concerns\HasUlids;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Redis\RedisConfig;
use Hypervel\Redis\RedisManager;
use Hypervel\Routing\UrlGenerator;
use Hypervel\Tenancy\Concerns\HasTenantAccessGrants;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\DnsResolver;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Contracts\TenantDiskConfigResolver;
use Hypervel\Tenancy\Contracts\UnresolvedTenantHandler;
use Hypervel\Tenancy\Enums\DnsValidationOutcome;
use Hypervel\Tenancy\Enums\DnsVerificationOutcome;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantAccessGrant;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Support\ConfigurationValidator;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use UnitEnum;

use function sys_get_temp_dir;

class ConfigurationValidatorTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Define the configuration validator test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('app.force_https', true);
    }

    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            DomainParserServiceProvider::class,
            TenancyServiceProvider::class,
        ];
    }

    /**
     * Assert the shipped configuration passes boot-safe validation.
     */
    public function testAcceptsDefaultConfiguration(): void
    {
        $this->expectNotToPerformAssertions();
        $this->validate();
    }

    /**
     * Assert optional framework configuration groups may be absent.
     */
    public function testAcceptsAbsentOptionalFrameworkConfigurationGroups(): void
    {
        $config = $this->app->make(Repository::class);
        $items = $config->all();

        // The repository has no public removal API; offsetUnset() writes null.
        unset($items['auth']['passwords'], $items['filesystems']['disks']);
        $config->replaceItems($items);

        $this->expectNotToPerformAssertions();
        $this->validate();
    }

    /**
     * Assert tenant origins require an HTTP application URL scheme.
     */
    public function testRejectsUnsupportedApplicationUrlScheme(): void
    {
        $this->app->make(UrlGenerator::class)->forceScheme('ftp');

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'application URL scheme must be [http] or [https]',
        );

        $this->validate();
    }

    /**
     * Assert the configured tenant model retains the package model contract.
     */
    public function testRejectsUnrelatedTenantModel(): void
    {
        $this->app->make('config')->set(
            'tenancy.tenant_model',
            stdClass::class,
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must extend');

        $this->validate();
    }

    /**
     * Assert the configured tenant model may declare the application default connection.
     */
    public function testAcceptsTenantModelDeclaringDefaultConnection(): void
    {
        config()->set([
            'database.default' => 'testing',
            'tenancy.tenant_model' => DefaultConnectionTenant::class,
        ]);

        $this->validate();

        $this->assertSame(
            config('database.default'),
            (new DefaultConnectionTenant)->getConnectionName(),
        );
    }

    /**
     * Assert the configured tenant model cannot split the tenancy schema connection.
     */
    #[Group('tenancy-security-invariant-configuration-preflight')]
    public function testRejectsTenantModelDeclaringDifferentConnection(): void
    {
        config()->set([
            'database.default' => 'testing',
            'tenancy.tenant_model' => DifferentConnectionTenant::class,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'effective connection [tenant-registry] must match database.default [testing]',
        );

        $this->validate();
    }

    /**
     * Assert path resolver structure fails at worker boot.
     *
     * @param array<string, mixed> $configuration
     */
    #[DataProvider('invalidPathConfigurationProvider')]
    public function testRejectsInvalidPathConfiguration(
        array $configuration,
        string $message,
    ): void {
        $this->app->make('config')->set($configuration);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->validate();
    }

    /**
     * Provide invalid path resolver structures.
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidPathConfigurationProvider(): iterable
    {
        yield 'empty parameter' => [[
            'tenancy.resolvers.path.parameter' => ' ',
        ], 'path.parameter'];

        yield 'empty binding field' => [[
            'tenancy.resolvers.path.binding_field' => '',
        ], 'path.binding_field'];

        yield 'empty allowlist' => [[
            'tenancy.resolvers.path.allowed_binding_fields' => [],
        ], 'path.allowed_binding_fields'];

        yield 'duplicate allowlist' => [[
            'tenancy.resolvers.path.allowed_binding_fields' => [
                'id',
                'slug',
                'slug',
            ],
        ], 'path.allowed_binding_fields'];

        yield 'default outside allowlist' => [[
            'tenancy.resolvers.path.binding_field' => 'vanity_code',
        ], 'must be listed'];
    }

    /**
     * Assert explicit default ports are rejected for the selected scheme.
     */
    public function testRejectsExplicitSchemeDefaultPort(): void
    {
        $this->app->make('config')->set(
            'tenancy.roles.app.port',
            443,
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('valid non-default port');

        $this->validate();
    }

    /**
     * Assert a role may use the other scheme's port intentionally.
     */
    public function testAcceptsConfiguredNonDefaultPort(): void
    {
        $this->app->make('config')->set(
            'tenancy.roles.app.port',
            80,
        );

        $this->expectNotToPerformAssertions();
        $this->validate();
    }

    /**
     * Assert CORS pair keys are semantic rather than order-dependent.
     */
    public function testAcceptsCorsPairInEitherKeyOrder(): void
    {
        $this->app->make('config')->set(
            'tenancy.cors.allowed_role_pairs',
            [[
                'target' => 'central',
                'origin' => 'app',
            ]],
        );

        $this->expectNotToPerformAssertions();
        $this->validate();
    }

    /**
     * Assert CORS pair entries cannot carry undeclared options.
     */
    public function testRejectsCorsPairWithAdditionalKeys(): void
    {
        $this->app->make('config')->set(
            'tenancy.cors.allowed_role_pairs',
            [[
                'origin' => 'app',
                'target' => 'central',
                'credentials' => true,
            ]],
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('contain only');

        $this->validate();
    }

    /**
     * Assert landlord origins use one canonical serialized form.
     */
    public function testRejectsNonCanonicalLandlordOrigin(): void
    {
        $this->app->make('config')->set(
            'tenancy.cors.landlord_origins',
            ['https://control.test:443'],
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('canonical HTTP(S) origins');

        $this->validate();
    }

    /**
     * Assert the landlord uses a separate registrable domain.
     */
    public function testRejectsLandlordRegistrableDomainOverlap(): void
    {
        $this->app->make('config')->set([
            'tenancy.surfaces.central' => ['app.example.com'],
            'tenancy.surfaces.landlord' => ['admin.example.com'],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('overlaps');

        $this->validate();
    }

    /**
     * Assert a shared cookie domain cannot cross the landlord boundary.
     */
    public function testRejectsPlatformCookieDomainOverlappingLandlord(): void
    {
        config()->set([
            'tenancy.session.mode' => 'shared',
            'tenancy.session.platform_cookie_domain' => '.example.com',
            'tenancy.surfaces.central' => ['app.customer.test'],
            'tenancy.surfaces.landlord' => ['admin.example.com'],
            'tenancy.domains.platform_domains' => [],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'landlord registrable domain [example.com] overlaps',
        );

        $this->validate();
    }

    /**
     * Assert normalized surface hostnames belong to only one role.
     */
    public function testRejectsSurfaceHostnameAssignedToMultipleRoles(): void
    {
        config()->set([
            'tenancy.surfaces.central' => ['EXAMPLE.TEST'],
            'tenancy.surfaces.landlord' => ['example.test.'],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'surface hostname [example.test] is assigned to both [central] and [landlord]',
        );

        $this->validate();
    }

    /**
     * Assert the landlord has at most one configured hostname.
     */
    public function testRejectsMultipleLandlordHostnames(): void
    {
        $this->app->make('config')->set(
            'tenancy.surfaces.landlord',
            ['admin.example.com', 'control.example.net'],
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('at most one hostname');

        $this->validate();
    }

    /**
     * Assert surface validation shares canonical hostname normalization.
     */
    public function testAcceptsIdnAndIpv6Surfaces(): void
    {
        $this->app->make('config')->set(
            'tenancy.surfaces.central',
            ['MÜNCHEN.test', '2001:db8::1'],
        );

        $this->expectNotToPerformAssertions();
        $this->validate();
    }

    /**
     * Assert IPv6 surface configuration uses a bare literal.
     */
    public function testRejectsBracketedIpv6SurfaceWithBareLiteralRemedy(): void
    {
        $this->app->make('config')->set(
            'tenancy.surfaces.central',
            ['[2001:db8::1]'],
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'configure the bare IPv6 literal [2001:db8::1] without brackets',
        );

        $this->validate();
    }

    /**
     * Assert role validation uses the runtime resolver registry.
     */
    public function testRejectsResolverAbsentFromRuntimeRegistry(): void
    {
        $this->app->make('config')->set(
            'tenancy.roles.app.resolver',
            'missing',
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'names unknown resolver [missing]',
        );

        $this->validate();
    }

    public function testRejectsNonDomainLandlordResolver(): void
    {
        config()->set('tenancy.roles.landlord.resolver', 'path');

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'role [landlord] resolves from its configured landlord surface and must use the [domain] resolver.',
        );

        $this->validate();
    }

    /**
     * Assert unresolved handlers are constructible through their configured path.
     */
    #[DataProvider('unboundUnresolvedHandlerProvider')]
    public function testRejectsUnboundUnresolvedHandler(
        string $handler,
    ): void {
        $this->app->make('config')->set(
            'tenancy.roles.app.on_unresolved',
            $handler,
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            "instantiable or bound in a provider's register() method",
        );

        $this->validate();
    }

    /**
     * Provide non-instantiable unresolved handlers.
     *
     * @return iterable<string, array{class-string<UnresolvedTenantHandler>}>
     */
    public static function unboundUnresolvedHandlerProvider(): iterable
    {
        yield 'interface' => [UnresolvedTenantHandler::class];
        yield 'abstract class' => [AbstractUnresolvedTenantHandler::class];
    }

    /**
     * Assert bound unresolved-handler abstractions are not constructed at boot.
     */
    public function testAcceptsBoundUnresolvedHandlerWithoutConstruction(): void
    {
        $this->app->bind(
            UnresolvedTenantHandler::class,
            static fn () => throw new RuntimeException(
                'must not be constructed during boot validation',
            ),
        );
        $this->app->make('config')->set(
            'tenancy.roles.app.on_unresolved',
            UnresolvedTenantHandler::class,
        );

        $this->expectNotToPerformAssertions();
        $this->validate();
    }

    /**
     * Assert platform bases remain globally unique.
     */
    public function testRejectsDuplicatePlatformDomainBases(): void
    {
        $this->app->make('config')->set(
            'tenancy.domains.platform_domains',
            [
                'app' => [
                    'base_domain' => 'example.com',
                    'role' => 'app',
                    'primary' => true,
                ],
                'portal' => [
                    'base_domain' => 'EXAMPLE.COM.',
                    'role' => 'central',
                    'primary' => true,
                ],
            ],
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('same normalized base');

        $this->validate();
    }

    /**
     * Assert platform domains cannot use the landlord role.
     */
    public function testRejectsLandlordPlatformDomainRole(): void
    {
        $this->app->make('config')->set(
            'tenancy.domains.platform_domains',
            [
                'control' => [
                    'base_domain' => 'example.net',
                    'role' => 'landlord',
                    'primary' => true,
                ],
            ],
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'cannot use the landlord role',
        );

        $this->validate();
    }

    /**
     * Assert invalid platform bases retain their keyed diagnostic.
     */
    public function testRejectsInvalidPlatformBaseBeforeLandlordComparison(): void
    {
        $this->app->make('config')->set([
            'tenancy.surfaces.landlord' => ['admin.example.net'],
            'tenancy.domains.platform_domains' => [
                'app' => [
                    'base_domain' => 'https://app.example.com',
                    'role' => 'app',
                    'primary' => true,
                ],
            ],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'platform domain [app] has an invalid base_domain',
        );

        $this->validate();
    }

    /**
     * Assert shared platform sessions require an explicit cookie domain.
     */
    public function testRejectsSharedSessionsWithoutCookieDomain(): void
    {
        $this->app->make('config')->set([
            'tenancy.session.mode' => 'shared',
            'tenancy.session.platform_cookie_domain' => null,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('platform_cookie_domain');

        $this->validate();
    }

    /**
     * Assert landlord roles never use the cross-surface platform session policy.
     */
    #[DataProvider('sessionModeProvider')]
    public function testRejectsLandlordPlatformSessions(string $mode): void
    {
        $this->app->make('config')->set([
            'tenancy.session.mode' => $mode,
            'tenancy.session.platform_cookie_domain' => '.example.test',
            'tenancy.roles.landlord.session' => 'platform',
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            '[tenancy.roles.landlord.session] must be [isolated] or null',
        );

        $this->validate();
    }

    /**
     * Provide every global session mode.
     *
     * @return iterable<string, array{string}>
     */
    public static function sessionModeProvider(): iterable
    {
        yield 'strict' => ['strict'];
        yield 'shared' => ['shared'];
    }

    /**
     * Assert access denial may deliberately use a forbidden response.
     */
    public function testAcceptsForbiddenAccessDenialStatus(): void
    {
        $this->app->make('config')->set(
            'tenancy.access_denial_status',
            403,
        );

        $this->expectNotToPerformAssertions();
        $this->validate();
    }

    /**
     * Assert access denial uses only the supported HTTP semantics.
     */
    public function testRejectsUnsupportedAccessDenialStatus(): void
    {
        $this->app->make('config')->set(
            'tenancy.access_denial_status',
            200,
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'access_denial_status must be [403] or [404]',
        );

        $this->validate();
    }

    /**
     * Assert one authenticatable cannot combine both identity shapes.
     */
    public function testRejectsMixedAuthenticatableIdentityShapes(): void
    {
        $this->app->make('config')->set([
            'auth.providers.mixed.model' => MixedIdentityAuthenticatable::class,
            'auth.guards.web.provider' => 'mixed',
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('never both');

        $this->validate();
    }

    /**
     * Assert shared platform sessions require a global authenticatable.
     */
    public function testRejectsSharedPlatformSessionsWithTenantOwnedAuthenticatable(): void
    {
        $this->app->make('config')->set([
            'auth.providers.tenant.model' => TenantOwnedAuthenticatable::class,
            'auth.guards.web.provider' => 'tenant',
            'tenancy.session.mode' => 'shared',
            'tenancy.session.platform_cookie_domain' => '.example.test',
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'shared platform sessions with tenant-owned authenticatable',
        );

        $this->validate();
    }

    /**
     * Assert token resolution cannot depend on a tenant-scoped identity.
     */
    public function testRejectsTenantScopedTokenRoleAuthenticatable(): void
    {
        $this->app->make('config')->set([
            'auth.providers.tenant.model' => TenantOwnedAuthenticatable::class,
            'auth.guards.web.provider' => 'tenant',
            'tenancy.roles.app.resolver' => 'token',
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'token resolution before tenant context',
        );

        $this->validate();
    }

    /**
     * Assert grant key inspection requires a constructible model.
     */
    public function testRejectsAbstractGrantBackedAuthenticatable(): void
    {
        $this->app->make('config')->set([
            'auth.providers.grants.model' => AbstractGrantAuthenticatable::class,
            'auth.guards.web.provider' => 'grants',
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must be an instantiable model class because tenancy constructs it',
        );

        $this->validate();
    }

    /**
     * Assert grant-backed authenticatables match the stock morph key layout.
     *
     * @param class-string<Model> $model
     */
    #[DataProvider('grantAuthenticatableKeyLayoutProvider')]
    public function testValidatesGrantBackedAuthenticatableKeyLayout(
        string $morphKeyType,
        string $model,
        ?string $expectedError,
    ): void {
        SchemaBuilder::defaultMorphKeyType($morphKeyType);
        $this->app->make('config')->set([
            'auth.providers.grants.model' => $model,
            'auth.guards.web.provider' => 'grants',
        ]);

        if ($expectedError !== null) {
            $this->expectException(MisconfigurationException::class);
            $this->expectExceptionMessage($expectedError);
        } else {
            $this->expectNotToPerformAssertions();
        }

        $this->validate();
    }

    /**
     * Provide stock grant-layout compatibility combinations.
     *
     * @return iterable<string, array{string, class-string<Model>, ?string}>
     */
    public static function grantAuthenticatableKeyLayoutProvider(): iterable
    {
        yield 'int model with int morphs' => ['int', IncrementingGrantAuthenticatable::class, null];
        yield 'int model with uuid morphs' => ['uuid', IncrementingGrantAuthenticatable::class, 'uses [int] primary keys, which conflicts with the configured [uuid] stock morph key layout'];
        yield 'int model with ulid morphs' => ['ulid', IncrementingGrantAuthenticatable::class, 'uses [int] primary keys, which conflicts with the configured [ulid] stock morph key layout'];
        yield 'uuid model with uuid morphs' => ['uuid', UuidGrantAuthenticatable::class, null];
        yield 'uuid model with int morphs' => ['int', UuidGrantAuthenticatable::class, 'Call Schema::morphUsingUuids()'];
        yield 'uuid model with ulid morphs' => ['ulid', UuidGrantAuthenticatable::class, 'Call Schema::morphUsingUuids()'];
        yield 'ulid model with ulid morphs' => ['ulid', UlidGrantAuthenticatable::class, null];
        yield 'ulid model with int morphs' => ['int', UlidGrantAuthenticatable::class, 'Call Schema::morphUsingUlids()'];
        yield 'ulid model with uuid morphs' => ['uuid', UlidGrantAuthenticatable::class, 'Call Schema::morphUsingUlids()'];
        yield 'secondary uuid column on int pk with int morphs' => ['int', SecondaryUuidGrantAuthenticatable::class, null];
        yield 'secondary uuid column on int pk with uuid morphs' => ['uuid', SecondaryUuidGrantAuthenticatable::class, 'uses [int] primary keys, which conflicts with the configured [uuid] stock morph key layout'];
        yield 'custom string key with int morphs' => ['int', CustomStringGrantAuthenticatable::class, null];
        yield 'custom string key with uuid morphs' => ['uuid', CustomStringGrantAuthenticatable::class, null];
    }

    /**
     * Assert an application-owned access-grants table skips stock morph-layout inference.
     */
    public function testSkipsStockGrantLayoutInferenceForCustomGrantsTable(): void
    {
        SchemaBuilder::morphUsingUuids();
        $this->app->make('config')->set([
            'tenancy.access_grants.model' => CustomTableTenantAccessGrant::class,
            'auth.providers.grants.model' => IncrementingGrantAuthenticatable::class,
            'auth.guards.web.provider' => 'grants',
        ]);

        $this->expectNotToPerformAssertions();
        $this->validate();
    }

    /**
     * Assert tenant-owned password resets use tenant-scoped cache keys.
     */
    #[TestWith(['users'])]
    #[TestWith(['5'])]
    public function testRejectsUnscopedTenantOwnedPasswordBroker(string $name): void
    {
        $brokers = config()->array('auth.passwords');
        $brokers[$name] = [
            'provider' => 'tenant',
            'driver' => 'database',
            'table' => 'password_reset_tokens',
        ];
        config([
            'auth.providers.tenant.model' => TenantOwnedAuthenticatable::class,
            'auth.guards.web.provider' => 'tenant',
            'auth.passwords' => $brokers,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must use the cache driver with a tenant-scoped cache store',
        );

        $this->validate();
    }

    public function testPasswordBrokerUsesTheEffectiveStoreDriver(): void
    {
        config()->set([
            'auth.providers.tenant.model' => TenantOwnedAuthenticatable::class,
            'auth.guards.web.provider' => 'tenant',
            'auth.passwords.users' => ['provider' => 'tenant', 'driver' => 'cache'],
            'cache.default' => 'reset_tokens',
            'cache.stores.reset_tokens' => ['driver' => 'tenant', 'store' => 'array'],
        ]);
        $this->validate();

        config()->set('auth.passwords.users.store', 'tenant');
        config()->set('cache.stores.tenant', ['driver' => 'array']);
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('tenant-scoped cache store');
        $this->validate();
    }

    /**
     * Assert header resolution requires a real provenance binding.
     */
    public function testRejectsDefaultDenyHeaderTrust(): void
    {
        $this->app->make('config')->set(
            'tenancy.roles.internal',
            [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'header',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('verifies the caller provenance');

        $this->validate();
    }

    /**
     * Assert the DNS resolver must implement the configured seam.
     */
    public function testRejectsInvalidDnsResolverClass(): void
    {
        $this->app->make('config')->set(
            'tenancy.domains.dns_resolver',
            stdClass::class,
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must name an implementation',
        );

        $this->validate();
    }

    /**
     * Assert an abstract DNS resolver is not a usable configured implementation.
     */
    public function testRejectsAbstractDnsResolverClass(): void
    {
        $this->app->make('config')->set(
            'tenancy.domains.dns_resolver',
            AbstractDnsResolver::class,
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            "instantiable or bound in a provider's register() method",
        );

        $this->validate();
    }

    /**
     * Assert a bound DNS resolver abstraction is not constructed at boot.
     */
    public function testAcceptsBoundDnsResolverWithoutConstruction(): void
    {
        $this->app->bind(
            AbstractDnsResolver::class,
            static fn () => throw new RuntimeException(
                'must not be constructed during boot validation',
            ),
        );
        $this->app->make('config')->set(
            'tenancy.domains.dns_resolver',
            AbstractDnsResolver::class,
        );

        $this->expectNotToPerformAssertions();
        $this->validate();
    }

    /**
     * Assert boot validation never constructs the configured DNS resolver.
     */
    public function testValidatesDnsResolverThroughReflectionOnly(): void
    {
        $this->app->make('config')->set(
            'tenancy.domains.dns_resolver',
            ConstructorThrowingDnsResolver::class,
        );

        $this->expectNotToPerformAssertions();
        $this->validate();
    }

    /**
     * Assert the resolution cache names a configured store.
     */
    public function testRejectsMissingResolutionCacheStore(): void
    {
        $this->app->make('config')->set(
            'tenancy.cache.store',
            'missing',
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'tenancy.cache.store [missing] does not name a configured cache store',
        );

        $this->validate();
    }

    /**
     * Assert the resolution cache owns the diagnostic for an absent store group.
     */
    public function testRejectsAbsentCacheStoreGroupThroughResolutionCacheDiagnostic(): void
    {
        $config = $this->app->make(Repository::class);
        $items = $config->all();

        // The repository has no public removal API; offsetUnset() writes null.
        unset($items['cache']['stores']);
        $config->replaceItems($items);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'tenancy.cache.store [stack] does not name a configured cache store',
        );

        $this->validate();
    }

    /**
     * Assert the resolution cache store has a usable driver declaration.
     */
    #[DataProvider('malformedResolutionCacheStoreProvider')]
    public function testRejectsMalformedResolutionCacheStore(mixed $store, string $exception, string $message): void
    {
        $this->app->make('config')->set([
            'cache.stores.malformed' => $store,
            'tenancy.cache.store' => 'malformed',
        ]);

        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        $this->validate();
    }

    /**
     * Provide malformed resolution cache stores.
     *
     * @return iterable<string, array{mixed, class-string, string}>
     */
    public static function malformedResolutionCacheStoreProvider(): iterable
    {
        $driverMessage = 'tenancy.cache.store [malformed] must name a cache.stores entry with a non-empty string driver.';

        yield 'scalar entry' => ['array', InvalidArgumentException::class, 'Configuration value for key [cache.stores.malformed] must be an array or null, string given.'];
        yield 'missing driver' => [[], MisconfigurationException::class, $driverMessage];
        yield 'empty driver' => [['driver' => ''], MisconfigurationException::class, $driverMessage];
    }

    /**
     * Assert cron expressions are validated at worker boot.
     */
    public function testRejectsInvalidScheduleCron(): void
    {
        $this->app->make('config')->set(
            'tenancy.credential_pruning.schedule',
            'not a cron',
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('not a valid cron expression');

        $this->validate();
    }

    /**
     * Assert every named tenant cache store uses an enumerable backing.
     */
    public function testRejectsInvalidBackingOnAnyTenantCacheStore(): void
    {
        $this->app->make('config')->set([
            'cache.stores.local' => [
                'driver' => 'file',
                'path' => storage_path('framework/cache/data'),
            ],
            'cache.stores.0' => [
                'driver' => 'tenant',
                'store' => 'local',
            ],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'tenant cache store [0] backing [local]',
        );

        $this->validate();
    }

    /**
     * Assert every tenant disk names an independently constructible base.
     *
     * @param array<string, array<string, mixed>> $disks
     */
    #[DataProvider('invalidTenantDiskConfigurationProvider')]
    public function testRejectsInvalidTenantDiskConfiguration(
        array $disks,
        string $message,
    ): void {
        $this->app->make('config')->set(
            'filesystems.disks',
            $disks,
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->validate();
    }

    /**
     * Provide invalid tenant disk configurations.
     *
     * @return iterable<string, array{array<string, array<string, mixed>>, string}>
     */
    public static function invalidTenantDiskConfigurationProvider(): iterable
    {
        $local = [
            'driver' => 'local',
            'root' => sys_get_temp_dir() . '/tenant-disk-test',
        ];

        yield 'missing base' => [[
            'tenant-media' => ['driver' => 'tenant'],
        ], 'name a configured base disk'];

        yield 'inline base' => [[
            'tenant-media' => [
                'driver' => 'tenant',
                'disk' => $local,
            ],
        ], 'name a configured base disk'];

        yield 'unknown base' => [[
            'tenant-media' => [
                'driver' => 'tenant',
                'disk' => 'missing',
            ],
        ], 'name a configured base disk'];

        yield 'tenant base' => [[
            'local' => $local,
            'base' => [
                'driver' => 'tenant',
                'disk' => 'local',
            ],
            'tenant-media' => [
                'driver' => 'tenant',
                'disk' => 'base',
            ],
        ], 'independently constructible disk'];

        yield 'outer pool options' => [[
            'base' => $local,
            'tenant-media' => [
                'driver' => 'tenant',
                'disk' => 'base',
                'pool' => ['max_connections' => 5],
            ],
        ], 'must configure [pool] on its base disk [base]'];

        yield 'outer construction options' => [[
            'base' => $local,
            'tenant-media' => [
                'driver' => 'tenant',
                'disk' => 'base',
                'visibility' => 'public',
                'read-only' => true,
            ],
        ], 'must configure [visibility, read-only] on its base disk [base]'];

        yield 'unrelated resolver' => [[
            'base' => $local,
            'tenant-media' => [
                'driver' => 'tenant',
                'disk' => 'base',
                'config' => stdClass::class,
            ],
        ], 'instantiable implementation'];

        yield 'abstract resolver' => [[
            'base' => $local,
            'tenant-media' => [
                'driver' => 'tenant',
                'disk' => 'base',
                'config' => AbstractTenantDiskConfigResolver::class,
            ],
        ], 'instantiable implementation'];
    }

    /**
     * Assert tenant disk validation performs no disk or resolver construction.
     */
    public function testValidatesTenantDisksFromConfigurationOnly(): void
    {
        $this->app->make('config')->set(
            'filesystems.disks',
            [
                'base' => [
                    'driver' => 'constructor-throwing',
                ],
                'tenant-media' => [
                    'driver' => 'tenant',
                    'disk' => 'base',
                    'config' => ConstructorThrowingTenantDiskConfigResolver::class,
                ],
            ],
        );

        $this->expectNotToPerformAssertions();
        $this->validate();
    }

    /**
     * Assert Redis purge connections name unique configured connections.
     */
    #[DataProvider('invalidRedisPurgeConnectionsProvider')]
    public function testRejectsInvalidRedisPurgeConnections(
        array $connections,
    ): void {
        $this->app->make('config')->set(
            'tenancy.redis.purge_connections',
            $connections,
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('redis.purge_connections');

        $this->validate();
    }

    /**
     * Provide invalid Redis purge connection lists.
     *
     * @return iterable<string, array{array<mixed>}>
     */
    public static function invalidRedisPurgeConnectionsProvider(): iterable
    {
        yield 'associative' => [['primary' => 'default']];
        yield 'duplicate' => [['default', 'default']];
        yield 'empty name' => [['']];
    }

    /**
     * Reject an unknown selected Redis connection with its framework cause.
     */
    public function testRejectsUnknownRedisPurgeConnection(): void
    {
        $this->app->make('config')->set(
            'tenancy.redis.purge_connections',
            ['missing'],
        );
        $caught = null;

        try {
            $this->validate();
        } catch (MisconfigurationException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(MisconfigurationException::class, $caught);
        $this->assertStringContainsString(
            'Redis connection [missing], which is not configured correctly',
            $caught->getMessage(),
        );
        $this->assertInstanceOf(InvalidArgumentException::class, $caught->getPrevious());
        $this->assertStringContainsString(
            'Redis connection [missing] has not been configured.',
            $caught->getPrevious()->getMessage(),
        );
    }

    /**
     * Assert applications without raw tenant Redis structures own no connections.
     */
    public function testAcceptsEmptyRedisPurgeConnections(): void
    {
        $this->app->make('config')->set(
            'tenancy.redis.purge_connections',
            [],
        );
        $redis = Double::for(RedisConfig::class)->strict();
        $redis->expects('connectionConfig')->never();
        $this->app->instance(RedisConfig::class, $redis);

        $this->validate();
    }

    /**
     * Reject malformed selected Redis topology with its framework cause.
     */
    public function testRejectsMalformedSelectedRedisTopologyWithoutResolvingAConnection(): void
    {
        $redis = $this->app->make(RedisManager::class);
        $connections = $redis->connections();
        $this->app->make('config')->set([
            'database.redis.purge-test' => [
                'cluster' => ['enabled' => true, 'seeds' => ['localhost:6379']],
                'sentinel' => ['enabled' => true],
            ],
            'tenancy.redis.purge_connections' => ['purge-test'],
        ]);
        $caught = null;

        try {
            $this->validate();
        } catch (MisconfigurationException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(MisconfigurationException::class, $caught);
        $this->assertStringContainsString(
            'Redis connection [purge-test], which is not configured correctly',
            $caught->getMessage(),
        );
        $this->assertInstanceOf(InvalidArgumentException::class, $caught->getPrevious());
        $this->assertStringContainsString(
            'cannot enable both cluster and sentinel',
            $caught->getPrevious()->getMessage(),
        );
        $this->assertSame($connections, $redis->connections());
    }

    /**
     * Ignore malformed Redis connections that tenant purge does not own.
     */
    public function testIgnoresMalformedUnselectedRedisConnections(): void
    {
        $this->app->make('config')->set([
            'database.redis.unrelated' => [
                'cluster' => ['enabled' => true, 'seeds' => []],
            ],
            'tenancy.redis.purge_connections' => ['default'],
        ]);

        $this->expectNotToPerformAssertions();
        $this->validate();
    }

    /**
     * Assert Redis connection validation does not resolve a connection proxy.
     */
    public function testValidatesRedisPurgeConnectionsFromConfigurationOnly(): void
    {
        $redis = $this->app->make(RedisManager::class);
        $connections = $redis->connections();
        $default = $this->app->make('config')->array(
            'database.redis.default',
        );

        $this->app->make('config')->set([
            'database.redis.purge-test' => $default,
            'tenancy.redis.purge_connections' => ['purge-test'],
        ]);

        $this->validate();

        $this->assertSame($connections, $redis->connections());
        $this->assertArrayNotHasKey(
            'purge-test',
            $redis->connections(),
        );
    }

    /**
     * Assert data operations use a distributed lock store.
     */
    public function testRejectsProcessLocalDataOperationLockStore(): void
    {
        $this->app->make('config')->set([
            'cache.stores.local' => [
                'driver' => 'array',
            ],
            'tenancy.data_operations.lock_store' => 'local',
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'distributed [redis] or [database]',
        );

        $this->validate();
    }

    /**
     * Assert the data-operation lock store names a configured cache store.
     */
    public function testRejectsMissingDataOperationLockStore(): void
    {
        $config = $this->app->make(Repository::class);
        $items = $config->all();

        // The repository has no public removal API; offsetUnset() writes null.
        unset($items['cache']['stores']['redis'], $items['cache']['stores']['tenant']);
        $config->replaceItems($items);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'data_operations.lock_store [redis] does not name a configured cache store',
        );

        $this->validate();
    }

    /**
     * Assert password broker errors name ['driver' => 'cache', 'store' => 'tenant'] and explain missing Redis backing.
     */
    public function testPasswordBrokerValidationExplainsDefaultTenantCacheStoreAndMissingRedisBacking(): void
    {
        $config = $this->app->make(Repository::class);
        $config->set([
            'auth.providers.users.model' => TenantOwnedAuthenticatable::class,
            'auth.passwords.users' => [
                'driver' => 'database',
                'provider' => 'users',
                'table' => 'password_reset_tokens',
            ],
        ]);

        try {
            $this->validate();
            $this->fail('Expected database password broker for tenant-owned user to fail.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString("['driver' => 'cache', 'store' => 'tenant']", $exception->getMessage());
        }

        $items = $config->all();
        unset($items['cache']['stores']['tenant']);
        $config->replaceItems($items);
        $config->set('auth.passwords.users', [
            'driver' => 'cache',
            'provider' => 'users',
            'store' => 'tenant',
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage("cache.stores.redis with driver 'redis'");

        $this->validate();
    }

    /**
     * Assert bounded data-operation settings are positive.
     */
    #[DataProvider('invalidPositiveDataOperationSettingProvider')]
    public function testRejectsInvalidPositiveDataOperationSetting(
        string $key,
    ): void {
        $this->app->make('config')->set($key, 0);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage("[{$key}] must be a positive integer");

        $this->validate();
    }

    /**
     * Provide bounded data-operation settings.
     *
     * @return iterable<string, array{string}>
     */
    public static function invalidPositiveDataOperationSettingProvider(): iterable
    {
        yield 'chunk size' => [
            'tenancy.data_operations.chunk_size',
        ];

        yield 'chunk bytes' => [
            'tenancy.data_operations.chunk_bytes',
        ];

        yield 'file concurrency' => [
            'tenancy.data_operations.file_concurrency',
        ];

        yield 'chunks per delivery' => [
            'tenancy.data_operations.chunks_per_delivery',
        ];

        yield 'tries' => [
            'tenancy.data_operations.tries',
        ];
    }

    public function testRejectsOverflowingDeliveryByteBudget(): void
    {
        config(['tenancy.data_operations.chunk_bytes' => PHP_INT_MAX]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('chunk_bytes multiplied by chunks_per_delivery');

        $this->validate();
    }

    /**
     * Assert RLS runtime and management connections remain separate.
     */
    public function testRejectsSharedRlsConnection(): void
    {
        $this->app->make('config')->set([
            'database.default' => 'pgsql',
            'database.connections.pgsql.driver' => 'pgsql',
            'tenancy.rls.enabled' => true,
            'tenancy.rls.management_connection' => 'pgsql',
            'tenancy.rls.owner_role' => 'tenancy_owner',
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must be distinct connection names',
        );

        $this->validate();
    }

    /**
     * Assert RLS uses the configured default PostgreSQL connection.
     */
    public function testAcceptsMatchingRlsTenantModelConnection(): void
    {
        $this->app->make('config')->set([
            'database.default' => 'pgsql',
            'database.connections.pgsql' => ['url' => 'postgresql://localhost/tenancy'],
            'database.connections.pgsql_management.driver' => 'pgsql',
            'tenancy.rls.enabled' => true,
            'tenancy.rls.management_connection' => 'pgsql_management',
            'tenancy.rls.owner_role' => 'tenancy_owner',
        ]);

        $this->expectNotToPerformAssertions();
        $this->validate();
    }

    /**
     * Assert RLS accepts distinct additional PostgreSQL runtime connections.
     */
    public function testAcceptsAdditionalRlsRuntimeConnections(): void
    {
        $this->app->make('config')->set([
            'database.default' => 'pgsql',
            'database.connections.pgsql.driver' => 'pgsql',
            'database.connections.pgsql_reporting.driver' => 'pgsql',
            'database.connections.pgsql_management.driver' => 'pgsql',
            'tenancy.rls.enabled' => true,
            'tenancy.rls.additional_connections' => ['pgsql_reporting'],
            'tenancy.rls.management_connection' => 'pgsql_management',
            'tenancy.rls.owner_role' => 'tenancy_owner',
        ]);

        $this->expectNotToPerformAssertions();
        $this->validate();
    }

    /**
     * Assert additional RLS runtime connections are a distinct name list.
     *
     * @param array<array-key, mixed> $connections
     */
    #[DataProvider('invalidAdditionalRlsConnectionProvider')]
    public function testRejectsInvalidAdditionalRlsConnectionLists(
        array $connections,
    ): void {
        $this->app->make('config')->set([
            'database.default' => 'pgsql',
            'database.connections.pgsql.driver' => 'pgsql',
            'database.connections.pgsql_management.driver' => 'pgsql',
            'tenancy.rls.enabled' => true,
            'tenancy.rls.additional_connections' => $connections,
            'tenancy.rls.management_connection' => 'pgsql_management',
            'tenancy.rls.owner_role' => 'tenancy_owner',
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('rls.additional_connections');

        $this->validate();
    }

    /**
     * Provide malformed additional RLS connection lists.
     *
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function invalidAdditionalRlsConnectionProvider(): iterable
    {
        yield 'associative' => [['reporting' => 'pgsql_reporting']];
        yield 'empty' => [['']];
        yield 'duplicate' => [['pgsql_reporting', 'pgsql_reporting']];
        yield 'primary' => [['pgsql']];
        yield 'management' => [['pgsql_management']];
    }

    /**
     * Assert every additional RLS runtime connection uses PostgreSQL.
     */
    public function testRejectsNonPostgresAdditionalRlsConnection(): void
    {
        $this->app->make('config')->set([
            'database.default' => 'pgsql',
            'database.connections.pgsql.driver' => 'pgsql',
            'database.connections.reporting.driver' => 'mysql',
            'database.connections.pgsql_management.driver' => 'pgsql',
            'tenancy.rls.enabled' => true,
            'tenancy.rls.additional_connections' => ['reporting'],
            'tenancy.rls.management_connection' => 'pgsql_management',
            'tenancy.rls.owner_role' => 'tenancy_owner',
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'RLS connection [reporting] must name a configured PostgreSQL connection.',
        );

        $this->validate();
    }

    /**
     * Assert RLS rejects a non-PostgreSQL default database connection.
     */
    public function testRejectsNonPostgresDefaultConnectionForRls(): void
    {
        $this->app->make('config')->set([
            'database.default' => 'testing',
            'database.connections.pgsql_management.driver' => 'pgsql',
            'tenancy.rls.enabled' => true,
            'tenancy.rls.management_connection' => 'pgsql_management',
            'tenancy.rls.owner_role' => 'tenancy_owner',
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'RLS connection [testing] must name a configured PostgreSQL connection.',
        );

        $this->validate();
    }

    /**
     * @param array<array-key, mixed> $connections
     */
    #[DataProvider('mismatchedFailoverCentralProvider')]
    public function testRejectsFailoverQueueConnectionWithMismatchedCentralSetting(
        array $connections,
        string $expectedTarget,
        string $failover = 'reporting-failover',
    ): void {
        config()->set('queue.connections', $connections + config()->array('queue.connections', []));

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            "failover queue connection [{$failover}] and target connection [{$expectedTarget}] must have the same [central] setting",
        );

        $this->validate();
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, string, string?}>
     */
    public static function mismatchedFailoverCentralProvider(): iterable
    {
        yield 'numeric connection name' => [
            ['5' => ['driver' => 'failover', 'central' => true, 'connections' => ['database']]],
            'database',
            '5',
        ];

        yield 'central on failover only' => [
            [
                'reporting-failover' => [
                    'driver' => 'failover',
                    'central' => true,
                    'connections' => ['database', 'deferred'],
                ],
            ],
            'database',
        ];

        yield 'central on targets only' => [
            [
                'central-primary' => ['driver' => 'sync', 'central' => true],
                'central-fallback' => ['driver' => 'deferred', 'central' => true],
                'reporting-failover' => [
                    'driver' => 'failover',
                    'connections' => ['central-primary', 'central-fallback'],
                ],
            ],
            'central-primary',
        ];

        yield 'mixed targets' => [
            [
                'central-primary' => ['driver' => 'sync', 'central' => true],
                'reporting-failover' => [
                    'driver' => 'failover',
                    'central' => true,
                    'connections' => ['central-primary', 'database'],
                ],
            ],
            'database',
        ];
    }

    public function testAcceptsFailoverQueueConnectionWithMatchingCentralSettings(): void
    {
        config()->set('queue.connections', [
            ...config()->array('queue.connections', []),
            'central-primary' => ['driver' => 'sync', 'central' => true],
            'central-fallback' => ['driver' => 'deferred', 'central' => true],
            'reporting-failover' => [
                'driver' => 'failover',
                'central' => true,
                'connections' => ['central-primary', 'central-fallback'],
            ],
        ]);

        $this->expectNotToPerformAssertions();
        $this->validate();
    }

    /**
     * Run boot-safe tenancy configuration validation.
     */
    protected function validate(): void
    {
        $this->app->forgetInstance(ConfigurationValidator::class);
        $this->app->forgetInstance(DomainRoleRegistry::class);
        $this->app->make(ConfigurationValidator::class)->validate();
    }
}

abstract class AbstractDnsResolver implements DnsResolver
{
}

abstract class AbstractTenantDiskConfigResolver implements TenantDiskConfigResolver
{
}

abstract class AbstractUnresolvedTenantHandler implements UnresolvedTenantHandler
{
}

abstract class TenantOwnedAuthenticatable extends Model implements HasTenantAccess
{
    use TenantScoped;
}

class MixedIdentityAuthenticatable extends TenantOwnedAuthenticatable
{
    use HasTenantAccessGrants;
}

class DefaultConnectionTenant extends Tenant
{
    protected UnitEnum|string|null $connection = 'testing';
}

class DifferentConnectionTenant extends Tenant
{
    protected UnitEnum|string|null $connection = 'tenant-registry';
}

abstract class AbstractGrantAuthenticatable extends Model implements HasTenantAccess
{
    use HasTenantAccessGrants;
}

class IncrementingGrantAuthenticatable extends Model implements HasTenantAccess
{
    use HasTenantAccessGrants;
}

class UuidGrantAuthenticatable extends Model implements HasTenantAccess
{
    use HasTenantAccessGrants;
    use HasUuids;
}

class UlidGrantAuthenticatable extends Model implements HasTenantAccess
{
    use HasTenantAccessGrants;
    use HasUlids;
}

class SecondaryUuidGrantAuthenticatable extends Model implements HasTenantAccess
{
    use HasTenantAccessGrants;
    use HasUuids;

    /**
     * Restrict UUID generation to a non-primary public identifier column.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }
}

class CustomStringGrantAuthenticatable extends Model implements HasTenantAccess
{
    use HasTenantAccessGrants;

    public bool $incrementing = false;

    protected string $keyType = 'string';
}

class CustomTableTenantAccessGrant extends TenantAccessGrant
{
    protected ?string $table = 'app_tenant_memberships';
}

class ConstructorThrowingDnsResolver implements DnsResolver
{
    /**
     * Create the DNS resolver.
     */
    public function __construct()
    {
        throw new RuntimeException('must not be constructed at boot');
    }

    /**
     * Verify domain ownership.
     */
    public function verify(string $hostname, string $token): DnsVerificationOutcome
    {
        return DnsVerificationOutcome::Verified;
    }

    /**
     * Validate domain routing.
     */
    public function validate(string $hostname, string $role): DnsValidationOutcome
    {
        return DnsValidationOutcome::Valid;
    }
}

class ConstructorThrowingTenantDiskConfigResolver implements TenantDiskConfigResolver
{
    /**
     * Create the tenant disk config resolver.
     */
    public function __construct()
    {
        throw new RuntimeException(
            'must not be constructed during boot validation',
        );
    }

    /**
     * Resolve the final disk configuration for the tenant.
     *
     * @param array<string, mixed> $baseConfig
     * @return array<string, mixed>
     */
    public function resolve(
        TenantContract $tenant,
        array $baseConfig,
    ): array {
        return $baseConfig;
    }
}
