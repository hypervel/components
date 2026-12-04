<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Closure;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\StatusCode;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Events\TenantResolutionFailed;
use Hypervel\Tenancy\Events\TenantResolved;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Integrations\Grpc\Middleware\RequireTenant;
use Hypervel\Tenancy\Integrations\Grpc\Middleware\ResolveTenant;
use Hypervel\Tenancy\Integrations\Grpc\Middleware\ResolveTenantFromToken;
use Hypervel\Tenancy\Integrations\Grpc\Middleware\VerifyTenantAccess;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\HeaderResolver;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\Resolution\ResolverResult;
use Hypervel\Tenancy\Resolution\SurfaceMatch;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\Resolution\TokenResolver;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

class GrpcMiddlewareTest extends TestCase
{
    use VerifiesDoubles;

    private const string TENANT_A = '019c1234-5678-7abc-8def-0123456789ab';

    private const string TENANT_B = '019c9876-5432-7abc-8def-0123456789ab';

    /**
     * Assert a header role establishes the resolved tenant and guard.
     */
    #[Group('tenancy-security-invariant-grpc-metadata-tenancy')]
    public function testHeaderRoleEstablishesResolvedTenant(): void
    {
        $request = Request::create('http://service.test');
        $tenant = $this->tenant(self::TENANT_A);
        $role = $this->role();
        $roles = Double::for(DomainRoleRegistry::class)->strict();
        $roles->expects('get')->with('app')->returns($role);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')
            ->with('service.test')
            ->returns(null);
        $resolver = Double::for(HeaderResolver::class)->strict();
        $resolver->expects('resolve')
            ->with(Argument::same($request))
            ->returns(ResolverResult::resolved($tenant));
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('setRole')->with(Argument::same($role));
        $tenancy->expects('establish')
            ->with(Argument::satisfies(
                static fn (ResolutionOutcome $outcome): bool => $outcome->tenant === $tenant
                    && $outcome->role === $role
                    && $outcome->resolver === 'header',
            ));
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->expects('shouldUse')->times(2)->with('web');
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')
            ->with(TenantResolved::class)
            ->returns(true);
        $events->expects('dispatch')
            ->with(Argument::satisfies(
                static fn (TenantResolved $event): bool => $event->tenant === $tenant
                    && $event->resolution->role === $role,
            ));
        $middleware = new ResolveTenant(
            $roles,
            $surfaces,
            $resolver,
            $tenancy,
            Double::for(TenantRepository::class)->strict(),
            $auth,
            $events,
            Double::for(Repository::class)->strict(),
        );

        $this->assertSame(
            'next',
            $middleware->handle(
                $request,
                static fn (Request $request): string => 'next',
                'app',
            ),
        );
    }

    /**
     * Assert token roles defer tenant resolution until after authentication.
     */
    public function testTokenRoleSelectsGuardAndDefersResolution(): void
    {
        $request = Request::create('http://service.test');
        $role = $this->role(resolver: 'token');
        $roles = Double::for(DomainRoleRegistry::class)->strict();
        $roles->expects('get')->with('api')->returns($role);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')->returns(null);
        $resolver = Double::for(HeaderResolver::class)->strict();
        $resolver->expects('resolve')->never();
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('setRole')->with(Argument::same($role));
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->expects('shouldUse')->with('web');
        $middleware = new ResolveTenant(
            $roles,
            $surfaces,
            $resolver,
            $tenancy,
            Double::for(TenantRepository::class)->strict(),
            $auth,
            Double::for(Dispatcher::class)->strict(),
            Double::for(Repository::class)->strict(),
        );

        $this->assertSame(
            'next',
            $middleware->handle(
                $request,
                static fn (Request $request): string => 'next',
                'api',
            ),
        );
    }

    /**
     * Assert optional header roles may proceed when no header applies.
     */
    public function testOptionalHeaderRoleAllowsAbsentMetadata(): void
    {
        $request = Request::create('http://service.test');
        $role = $this->role(requiresTenant: false);
        $roles = Double::for(DomainRoleRegistry::class)->strict();
        $roles->expects('get')->returns($role);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')->returns(null);
        $resolver = Double::for(HeaderResolver::class)->strict();
        $resolver->expects('resolve')
            ->returns(ResolverResult::notApplicable());
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('setRole')->with(Argument::same($role));
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->expects('shouldUse')->with('web');
        $middleware = new ResolveTenant(
            $roles,
            $surfaces,
            $resolver,
            $tenancy,
            Double::for(TenantRepository::class)->strict(),
            $auth,
            Double::for(Dispatcher::class)->strict(),
            Double::for(Repository::class)->strict(),
        );

        $this->assertSame(
            'next',
            $middleware->handle(
                $request,
                static fn (Request $request): string => 'next',
                'app',
            ),
        );
    }

    /**
     * Assert invalid or required-missing header resolution maps to NotFound.
     */
    #[DataProvider('deniedHeaderResults')]
    public function testHeaderResolutionDeniesInvalidOrRequiredMissingInput(
        ResolverResult $result,
    ): void {
        $request = Request::create('http://service.test');
        $role = $this->role();
        $roles = Double::for(DomainRoleRegistry::class)->strict();
        $roles->expects('get')->returns($role);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')->returns(null);
        $resolver = Double::for(HeaderResolver::class)->strict();
        $resolver->expects('resolve')->returns($result);
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('setRole')->with(Argument::same($role));
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->expects('shouldUse')->with('web');
        $middleware = new ResolveTenant(
            $roles,
            $surfaces,
            $resolver,
            $tenancy,
            Double::for(TenantRepository::class)->strict(),
            $auth,
            $this->denialEvents($request, 'header'),
            Double::for(Repository::class)->strict(),
        );

        $this->assertRpcStatus(
            fn (): mixed => $middleware->handle(
                $request,
                static fn (Request $request): string => 'unreachable',
                'app',
            ),
            StatusCode::NotFound,
        );
    }

    /**
     * Return denied header resolver results.
     *
     * @return iterable<string, array{ResolverResult}>
     */
    public static function deniedHeaderResults(): iterable
    {
        yield 'invalid' => [ResolverResult::invalid()];
        yield 'required missing' => [ResolverResult::notApplicable()];
    }

    /**
     * Assert unsupported gRPC resolvers fail as configuration errors.
     */
    public function testRejectsUnsupportedGrpcResolver(): void
    {
        $request = Request::create('http://service.test');
        $role = $this->role(resolver: 'domain');
        $roles = Double::for(DomainRoleRegistry::class)->strict();
        $roles->expects('get')->returns($role);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')->returns(null);
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('setRole')->with(Argument::same($role));
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->expects('shouldUse')->with('web');
        $middleware = new ResolveTenant(
            $roles,
            $surfaces,
            Double::for(HeaderResolver::class)->strict(),
            $tenancy,
            Double::for(TenantRepository::class)->strict(),
            $auth,
            Double::for(Dispatcher::class)->strict(),
            Double::for(Repository::class)->strict(),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('unsupported resolver [domain]');

        $middleware->handle(
            $request,
            static fn (Request $request): string => 'unreachable',
            'app',
        );
    }

    /**
     * Assert a landlord surface establishes the landlord with optional matching metadata.
     *
     * @param list<string> $metadata
     */
    #[DataProvider('landlordMetadata')]
    public function testLandlordSurfaceEstablishesLandlord(array $metadata): void
    {
        $request = Request::create('http://admin.test');

        if ($metadata !== []) {
            $request->headers->set('x-tenant', $metadata);
        }

        $landlord = $this->tenant(Tenant::LANDLORD_KEY);
        $role = $this->role(
            name: DomainRole::LANDLORD_NAME,
            resolver: 'domain',
        );
        $roles = Double::for(DomainRoleRegistry::class)->strict();
        $roles->expects('get')->returns($role);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')
            ->with('admin.test')
            ->returns(new SurfaceMatch('admin.test', $role));
        $surfaces->expects('landlordRegistrableDomain')
            ->returns('admin.test');
        $repository = Double::for(TenantRepository::class)->strict();
        $repository
            ->expects('ensureLandlordDomainIsAvailable')
            ->with('admin.test')
            ->returns(null);
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('landlord')->returns($landlord);
        $tenancy->expects('establish')
            ->with(Argument::satisfies(
                static fn (ResolutionOutcome $outcome): bool => $outcome->tenant === $landlord
                    && $outcome->role === $role
                    && $outcome->resolver === 'surface',
            ));
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->expects('shouldUse')->with('web');
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')
            ->with(TenantResolved::class)
            ->returns(false);
        $config = Double::for(Repository::class)->strict();
        $config->expects('string')
            ->with('tenancy.resolvers.header.name')
            ->returns('x-tenant');
        $middleware = new ResolveTenant(
            $roles,
            $surfaces,
            Double::for(HeaderResolver::class)->strict(),
            $tenancy,
            $repository,
            $auth,
            $events,
            $config,
        );

        $this->assertSame(
            'next',
            $middleware->handle(
                $request,
                static fn (Request $request): string => 'next',
                DomainRole::LANDLORD_NAME,
            ),
        );
    }

    /**
     * Return valid optional landlord metadata.
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function landlordMetadata(): iterable
    {
        yield 'absent' => [[]];
        yield 'matching' => [[Tenant::LANDLORD_KEY]];
    }

    /**
     * Assert landlord resolution requires both the route role and surface.
     */
    #[DataProvider('landlordAuthorityMismatches')]
    public function testLandlordRequiresMatchingRoleAndSurface(
        bool $landlordRole,
        bool $landlordSurface,
    ): void {
        $request = Request::create('http://service.test');
        $role = $this->role(
            name: $landlordRole
                ? DomainRole::LANDLORD_NAME
                : 'app',
            resolver: $landlordRole ? 'domain' : 'header',
        );
        $surfaceRole = $this->role(
            name: $landlordSurface
                ? DomainRole::LANDLORD_NAME
                : 'app',
            resolver: $landlordSurface ? 'domain' : 'header',
        );
        $roles = Double::for(DomainRoleRegistry::class)->strict();
        $roles->expects('get')->returns($role);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')
            ->returns(
                $landlordSurface
                    ? new SurfaceMatch('service.test', $surfaceRole)
                    : null,
            );
        $middleware = new ResolveTenant(
            $roles,
            $surfaces,
            Double::for(HeaderResolver::class)->strict(),
            Double::for(TenancyManager::class)->strict(),
            Double::for(TenantRepository::class)->strict(),
            Double::for(AuthFactory::class)->strict(),
            $this->denialEvents($request, 'surface'),
            Double::for(Repository::class)->strict(),
        );

        $this->assertRpcStatus(
            fn (): mixed => $middleware->handle(
                $request,
                static fn (Request $request): string => 'unreachable',
                $role->name,
            ),
            StatusCode::NotFound,
        );
    }

    /**
     * Return landlord role/surface mismatches.
     *
     * @return iterable<string, array{bool, bool}>
     */
    public static function landlordAuthorityMismatches(): iterable
    {
        yield 'landlord role off landlord surface' => [true, false];
        yield 'ordinary role on landlord surface' => [false, true];
    }

    /**
     * Assert conflicting or repeated landlord metadata is denied.
     *
     * @param list<string> $metadata
     */
    #[DataProvider('invalidLandlordMetadata')]
    public function testLandlordRejectsInvalidMetadata(array $metadata): void
    {
        $request = Request::create('http://admin.test');
        $request->headers->set('x-tenant', $metadata);
        $role = $this->role(
            name: DomainRole::LANDLORD_NAME,
            resolver: 'domain',
        );
        $roles = Double::for(DomainRoleRegistry::class)->strict();
        $roles->expects('get')->returns($role);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')
            ->returns(new SurfaceMatch('admin.test', $role));
        $config = Double::for(Repository::class)->strict();
        $config->expects('string')
            ->with('tenancy.resolvers.header.name')
            ->returns('x-tenant');
        $middleware = new ResolveTenant(
            $roles,
            $surfaces,
            Double::for(HeaderResolver::class)->strict(),
            Double::for(TenancyManager::class)->strict(),
            Double::for(TenantRepository::class)->strict(),
            Double::for(AuthFactory::class)->strict(),
            $this->denialEvents($request, 'surface'),
            $config,
        );

        $this->assertRpcStatus(
            fn (): mixed => $middleware->handle(
                $request,
                static fn (Request $request): string => 'unreachable',
                DomainRole::LANDLORD_NAME,
            ),
            StatusCode::NotFound,
        );
    }

    /**
     * Return invalid landlord metadata.
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function invalidLandlordMetadata(): iterable
    {
        yield 'ordinary tenant' => [[self::TENANT_A]];
        yield 'multiple values' => [[
            Tenant::LANDLORD_KEY,
            Tenant::LANDLORD_KEY,
        ]];
    }

    /**
     * Assert a landlord-domain collision fails loud through the shared boundary.
     */
    public function testRejectsLandlordRegistrableDomainCollision(): void
    {
        $request = Request::create('http://admin.test');
        $role = $this->role(
            name: DomainRole::LANDLORD_NAME,
            resolver: 'domain',
        );
        $roles = Double::for(DomainRoleRegistry::class)->strict();
        $roles->expects('get')->returns($role);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')
            ->returns(new SurfaceMatch('admin.test', $role));
        $surfaces->expects('landlordRegistrableDomain')
            ->returns('example.test');
        $repository = Double::for(TenantRepository::class)->strict();
        $repository
            ->expects('ensureLandlordDomainIsAvailable')
            ->with('example.test')
            ->throws(MisconfigurationException::because(
                'the landlord surface registrable domain is occupied.',
            ));

        $config = Double::for(Repository::class)->strict();
        $config->expects('string')
            ->returns('x-tenant');
        $middleware = new ResolveTenant(
            $roles,
            $surfaces,
            Double::for(HeaderResolver::class)->strict(),
            Double::for(TenancyManager::class)->strict(),
            $repository,
            Double::for(AuthFactory::class)->strict(),
            Double::for(Dispatcher::class)->strict(),
            $config,
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('landlord surface');

        $middleware->handle(
            $request,
            static fn (Request $request): string => 'unreachable',
            DomainRole::LANDLORD_NAME,
        );
    }

    /**
     * Assert token resolution accepts absent or exactly matching metadata.
     *
     * @param list<string> $metadata
     */
    #[DataProvider('validTokenMetadata')]
    public function testTokenResolutionEstablishesCredentialTenant(
        array $metadata,
    ): void {
        $request = Request::create('http://service.test');

        if ($metadata !== []) {
            $request->headers->set('x-tenant', $metadata);
        }

        $tenant = $this->tenant(self::TENANT_A);
        $role = $this->role(resolver: 'token');
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('currentRole')->returns($role);
        $tenancy->expects('establish')
            ->with(Argument::satisfies(
                static fn (ResolutionOutcome $outcome): bool => $outcome->tenant === $tenant
                    && $outcome->role === $role
                    && $outcome->resolver === 'token',
            ));
        $resolver = Double::for(TokenResolver::class)->strict();
        $resolver->expects('resolve')
            ->with(Argument::same($request))
            ->returns(ResolverResult::resolved($tenant));
        $config = Double::for(Repository::class)->strict();
        $config->expects('string')
            ->with('tenancy.resolvers.header.name')
            ->returns('x-tenant');
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->expects('shouldUse')->with('web');
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')
            ->with(TenantResolved::class)
            ->returns(true);
        $events->expects('dispatch')
            ->with(Argument::type(TenantResolved::class));
        $middleware = new ResolveTenantFromToken(
            $tenancy,
            $resolver,
            $config,
            $auth,
            $events,
        );

        $this->assertSame(
            'next',
            $middleware->handle(
                $request,
                static fn (Request $request): string => 'next',
            ),
        );
    }

    /**
     * Return valid optional token metadata.
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function validTokenMetadata(): iterable
    {
        yield 'absent' => [[]];
        yield 'matching' => [[self::TENANT_A]];
    }

    /**
     * Assert optional token roles stay tenantless only with no credential or metadata.
     *
     * @param list<string> $metadata
     */
    #[DataProvider('notApplicableTokenCases')]
    public function testTokenNotApplicablePolicy(
        bool $requiresTenant,
        array $metadata,
        bool $allowed,
    ): void {
        $request = Request::create('http://service.test');

        if ($metadata !== []) {
            $request->headers->set('x-tenant', $metadata);
        }

        $role = $this->role(
            resolver: 'token',
            requiresTenant: $requiresTenant,
        );
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('currentRole')->returns($role);
        $resolver = Double::for(TokenResolver::class)->strict();
        $resolver->expects('resolve')
            ->returns(ResolverResult::notApplicable());
        $config = Double::for(Repository::class)->strict();
        $config->expects('string')
            ->returns('x-tenant');
        $events = $allowed
            ? Double::for(Dispatcher::class)->strict()
            : $this->denialEvents($request, 'token');
        $middleware = new ResolveTenantFromToken(
            $tenancy,
            $resolver,
            $config,
            Double::for(AuthFactory::class)->strict(),
            $events,
        );

        if ($allowed) {
            $this->assertSame(
                'next',
                $middleware->handle(
                    $request,
                    static fn (Request $request): string => 'next',
                ),
            );

            return;
        }

        $this->assertRpcStatus(
            fn (): mixed => $middleware->handle(
                $request,
                static fn (Request $request): string => 'unreachable',
            ),
            StatusCode::NotFound,
        );
    }

    /**
     * Return token resolver not-applicable policy cases.
     *
     * @return iterable<string, array{bool, list<string>, bool}>
     */
    public static function notApplicableTokenCases(): iterable
    {
        yield 'optional and absent' => [false, [], true];
        yield 'optional but supplied' => [false, [self::TENANT_A], false];
        yield 'required and absent' => [true, [], false];
        yield 'required and supplied' => [true, [self::TENANT_A], false];
    }

    /**
     * Assert mismatching or repeated token metadata is denied.
     *
     * @param list<string> $metadata
     */
    #[DataProvider('invalidTokenMetadata')]
    public function testTokenResolutionRejectsInvalidMetadata(
        array $metadata,
    ): void {
        $request = Request::create('http://service.test');
        $request->headers->set('x-tenant', $metadata);
        $tenant = $this->tenant(self::TENANT_A);
        $role = $this->role(resolver: 'token');
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('currentRole')->returns($role);
        $resolver = Double::for(TokenResolver::class)->strict();
        $resolver->expects('resolve')
            ->returns(ResolverResult::resolved($tenant));
        $config = Double::for(Repository::class)->strict();
        $config->expects('string')
            ->returns('x-tenant');
        $middleware = new ResolveTenantFromToken(
            $tenancy,
            $resolver,
            $config,
            Double::for(AuthFactory::class)->strict(),
            $this->denialEvents($request, 'token'),
        );

        $this->assertRpcStatus(
            fn (): mixed => $middleware->handle(
                $request,
                static fn (Request $request): string => 'unreachable',
            ),
            StatusCode::NotFound,
        );
    }

    /**
     * Return invalid token metadata.
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function invalidTokenMetadata(): iterable
    {
        yield 'mismatch' => [[self::TENANT_B]];
        yield 'multiple' => [[self::TENANT_A, self::TENANT_A]];
    }

    /**
     * Assert token resolution rejects invalid credentials.
     */
    public function testTokenResolutionRejectsInvalidCredentialTenant(): void
    {
        $request = Request::create('http://service.test');
        $role = $this->role(resolver: 'token');
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('currentRole')->returns($role);
        $resolver = Double::for(TokenResolver::class)->strict();
        $resolver->expects('resolve')
            ->returns(ResolverResult::invalid());
        $config = Double::for(Repository::class)->strict();
        $config->expects('string')
            ->returns('x-tenant');
        $middleware = new ResolveTenantFromToken(
            $tenancy,
            $resolver,
            $config,
            Double::for(AuthFactory::class)->strict(),
            $this->denialEvents($request, 'token'),
        );

        $this->assertRpcStatus(
            fn (): mixed => $middleware->handle(
                $request,
                static fn (Request $request): string => 'unreachable',
            ),
            StatusCode::NotFound,
        );
    }

    /**
     * Assert token resolution rejects missing or non-token role state.
     */
    #[DataProvider('invalidTokenRoles')]
    public function testTokenResolutionRequiresSelectedTokenRole(
        ?DomainRole $role,
    ): void {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('currentRole')->returns($role);
        $middleware = new ResolveTenantFromToken(
            $tenancy,
            Double::for(TokenResolver::class)->strict(),
            Double::for(Repository::class)->strict(),
            Double::for(AuthFactory::class)->strict(),
            Double::for(Dispatcher::class)->strict(),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must run only after tenancy.grpc.resolve',
        );

        $middleware->handle(
            Request::create('http://service.test'),
            static fn (Request $request): string => 'unreachable',
        );
    }

    /**
     * Return invalid pre-token-resolution role states.
     *
     * @return iterable<string, array{null|DomainRole}>
     */
    public static function invalidTokenRoles(): iterable
    {
        yield 'missing' => [null];
        yield 'header role' => [new DomainRole(
            'app',
            'web',
            true,
            null,
            'header',
            null,
            '404',
            DomainCanonicalBehavior::Serve,
        )];
    }

    /**
     * Assert tenant-required middleware maps presence to the gRPC protocol.
     */
    #[DataProvider('tenantRequirementCases')]
    public function testTenantRequirement(bool $present): void
    {
        $request = Request::create('http://service.test');
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('hasTenant')->returns($present);
        $middleware = new RequireTenant($tenancy);

        if ($present) {
            $this->assertSame(
                'next',
                $middleware->handle(
                    $request,
                    static fn (Request $request): string => 'next',
                ),
            );

            return;
        }

        $this->assertRpcStatus(
            fn (): mixed => $middleware->handle(
                $request,
                static fn (Request $request): string => 'unreachable',
            ),
            StatusCode::NotFound,
        );
    }

    /**
     * Return tenant requirement states.
     *
     * @return iterable<string, array{bool}>
     */
    public static function tenantRequirementCases(): iterable
    {
        yield 'present' => [true];
        yield 'missing' => [false];
    }

    /**
     * Assert access verification passes a tenant with no subject.
     */
    public function testAccessAllowsEstablishedTenantWithoutSubject(): void
    {
        $tenant = $this->tenant(self::TENANT_A);
        $request = Request::create('http://service.test');
        $request->setUserResolver(static fn (): null => null);
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenant')->returns($tenant);
        $middleware = new VerifyTenantAccess(
            $tenancy,
            Double::for(Repository::class)->strict(),
        );

        $this->assertSame(
            'next',
            $middleware->handle(
                $request,
                static fn (Request $request): string => 'next',
            ),
        );
    }

    /**
     * Assert access verification accepts an authorized subject.
     */
    public function testAccessAllowsAuthorizedSubject(): void
    {
        $tenant = $this->tenant(self::TENANT_A);
        $subject = Double::for(HasTenantAccess::class)->strict();
        $subject->expects('belongsToTenant')
            ->with(Argument::same($tenant))
            ->returns(true);
        $request = Request::create('http://service.test');
        $request->setUserResolver(
            static fn (): HasTenantAccess => $subject,
        );
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenant')->returns($tenant);
        $middleware = new VerifyTenantAccess(
            $tenancy,
            Double::for(Repository::class)->strict(),
        );

        $this->assertSame(
            'next',
            $middleware->handle(
                $request,
                static fn (Request $request): string => 'next',
            ),
        );
    }

    /**
     * Assert access denial maps configured HTTP concealment to gRPC status.
     */
    #[DataProvider('accessDenialCases')]
    public function testAccessDenialStatus(
        int $configuredStatus,
        StatusCode $expected,
        bool $hasTenant,
        bool $implementsAccess,
    ): void {
        $tenant = $hasTenant ? $this->tenant(self::TENANT_A) : null;
        $request = Request::create('http://service.test');

        if ($hasTenant) {
            if ($implementsAccess) {
                $subject = Double::for(HasTenantAccess::class)->strict();
                $subject->expects('belongsToTenant')
                    ->with(Argument::same($tenant))
                    ->returns(false);
            } else {
                $subject = new class {
                };
            }

            $request->setUserResolver(static fn (): object => $subject);
        }

        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('tenant')->returns($tenant);
        $config = Double::for(Repository::class)->strict();
        $config->expects('integer')
            ->with('tenancy.access_denial_status')
            ->returns($configuredStatus);
        $middleware = new VerifyTenantAccess($tenancy, $config);

        $this->assertRpcStatus(
            fn (): mixed => $middleware->handle(
                $request,
                static fn (Request $request): string => 'unreachable',
            ),
            $expected,
        );
    }

    /**
     * Return access denial cases.
     *
     * @return iterable<string, array{int, StatusCode, bool, bool}>
     */
    public static function accessDenialCases(): iterable
    {
        yield 'missing tenant' => [
            404,
            StatusCode::NotFound,
            false,
            false,
        ];
        yield 'subject lacks contract' => [
            404,
            StatusCode::NotFound,
            true,
            false,
        ];
        yield 'subject lacks access' => [
            403,
            StatusCode::PermissionDenied,
            true,
            true,
        ];
    }

    /**
     * Create a domain role.
     */
    private function role(
        string $name = 'app',
        string $resolver = 'header',
        bool $requiresTenant = true,
    ): DomainRole {
        return new DomainRole(
            $name,
            'web',
            $requiresTenant,
            null,
            $resolver,
            null,
            '404',
            DomainCanonicalBehavior::Serve,
        );
    }

    /**
     * Create a tenant fixture.
     */
    private function tenant(string $key): Tenant
    {
        $tenant = new Tenant;
        $tenant->setRawAttributes([
            'id' => $key,
            'name' => 'Tenant',
            'slug' => 'tenant',
            'status' => 'active',
            'settings' => [],
        ], true);

        return $tenant;
    }

    /**
     * Create an event dispatcher expecting one resolution denial.
     */
    private function denialEvents(
        Request $request,
        string $resolver,
    ): Dispatcher {
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')
            ->with(TenantResolutionFailed::class)
            ->returns(true);
        $events->expects('dispatch')
            ->with(Argument::satisfies(
                static fn (TenantResolutionFailed $event): bool => $event->request === $request
                    && $event->resolver === $resolver,
            ));

        return $events;
    }

    /**
     * Assert a callback throws one gRPC status.
     *
     * @param Closure(): mixed $callback
     */
    private function assertRpcStatus(
        Closure $callback,
        StatusCode $status,
    ): void {
        try {
            $callback();
            $this->fail(
                "Expected gRPC status [{$status->name}] to be thrown.",
            );
        } catch (RpcException $exception) {
            $this->assertSame($status, $exception->status()->code());
        }
    }
}
