<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\TenantSessionHandoffTest;

use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Auth\User;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\Routing\Redirector;
use Hypervel\Routing\RouteCollection;
use Hypervel\Routing\Router;
use Hypervel\Routing\UrlGenerator;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Events\SessionHandoffConsumed;
use Hypervel\Tenancy\Events\SessionHandoffIssued;
use Hypervel\Tenancy\Events\SessionHandoffRejected;
use Hypervel\Tenancy\Exceptions\SessionHandoffException;
use Hypervel\Tenancy\Http\Controllers\ConsumeSessionHandoff;
use Hypervel\Tenancy\Models\SessionHandoffToken;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Resolution\DomainNormalizer;
use Hypervel\Tenancy\Resolution\DomainRecord;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\Support\RelativePathValidator;
use Hypervel\Tenancy\Support\StatefulGuardResolver;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantImpersonation;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tenancy\TenantSessionHandoff;
use Hypervel\Tenancy\Urls\TenantOriginGenerator;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function basename;
use function bin2hex;
use function hash;
use function in_array;
use function is_string;
use function parse_url;
use function random_bytes;

class TenantSessionHandoffTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    /**
     * Assert issuance stores only the digest after composing the exact target URL.
     */
    #[Group('tenancy-security-invariant-handoff-token-discipline')]
    public function testIssuesHashOnlyCredentialAfterBuildingExactTargetUrl(): void
    {
        Date::setTestNow('2026-08-01 12:00:00');
        $tenant = Tenant::factory()->create();
        $source = $this->servingDomain($tenant, 'source.example.com');
        $target = $this->servingDomain($tenant, 'target.example.com');
        $role = $this->role(port: 8443);
        $this->establish($tenant, $role, $source);
        $this->setRequest('https://source.example.com/dashboard');
        $this->registerConsumeRoute('/custom-handoff/{token}');
        $user = $this->user([$tenant->id], Str::uuid()->toString());
        $resolvedUser = $this->user([$tenant->id], $user->id);
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('user')->returns($user);
        $users = Double::for(UserProvider::class)->strict();
        $users->expects('retrieveById')
            ->with($user->id)
            ->returns($resolvedUser);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')
            ->times(2)
            ->with('web')
            ->returns([
                'guard' => $guard,
                'provider' => 'users',
                'users' => $users,
            ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')->with('app')->returns($role);
        $origins = Double::for(TenantOriginGenerator::class)->strict();
        $origins->expects('generate')
            ->with($target->hostname, Argument::same($role))
            ->returns('https://target.example.com:8443');
        $issued = null;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            SessionHandoffIssued::class,
            static function (SessionHandoffIssued $event) use (&$issued): void {
                $issued = $event;
            },
        );

        $url = $this->service($guards, $roles, $origins, $events)->issue(
            'TARGET.EXAMPLE.COM.',
            '/billing?tab=invoices',
        );
        $token = basename((string) parse_url($url, PHP_URL_PATH));
        $handoff = SessionHandoffToken::query()->sole();

        $this->assertSame(
            "https://target.example.com:8443/custom-handoff/{$token}",
            $url,
        );
        $this->assertSame(hash('sha256', $token), $handoff->token_hash);
        $this->assertNotSame($token, $handoff->token_hash);
        $this->assertNotContains($token, $handoff->getAttributes());
        $this->assertSame($tenant->id, $handoff->tenant_id);
        $this->assertSame('source.example.com', $handoff->source_host);
        $this->assertSame('target.example.com', $handoff->target_host);
        $this->assertSame('/billing?tab=invoices', $handoff->return_path);
        $this->assertSame(
            Date::now()->addSeconds(60)->getTimestamp(),
            $handoff->expires_at->getTimestamp(),
        );
        $this->assertInstanceOf(SessionHandoffIssued::class, $issued);
        $this->assertSame($handoff->id, $issued->tokenId);
    }

    public function testImpersonatedSessionCannotIssueAHandoff(): void
    {
        $tenant = Tenant::factory()->create();
        $source = $this->servingDomain($tenant, 'source.example.com');
        $this->establish($tenant, $this->role(), $source);
        $request = Request::create('https://source.example.com');
        $request->setHypervelSession($this->app->make('session')->driver());
        $request->session()->put('_tenancy.impersonation.v1', [
            'source_actor_type' => 'staff',
            'source_actor_id' => (string) Str::uuid7(),
            'token_id' => (string) Str::uuid7(),
        ]);
        RequestContext::set($request);

        $this->expectException(SessionHandoffException::class);
        $this->expectExceptionMessage('an impersonated session cannot issue a handoff');
        $this->app->make(TenantSessionHandoff::class)->issue('target.example.com');
    }

    /**
     * Assert a domain-bound consume route is refused before any row is stored.
     */
    public function testRefusesDomainBoundRouteBeforeInsert(): void
    {
        $tenant = Tenant::factory()->create();
        $source = $this->servingDomain($tenant, 'source.example.com');
        $target = $this->servingDomain($tenant, 'target.example.com');
        $role = $this->role();
        $this->establish($tenant, $role, $source);
        $this->setRequest('https://source.example.com');
        $this->registerConsumeRoute(
            '/handoff/{token}',
            'fixed.example.com',
        );
        $user = $this->user([$tenant->id], Str::uuid7()->toString());
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('user')->returns($user);
        $users = Double::for(UserProvider::class)->strict();
        $users->expects('retrieveById')
            ->returns($user);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->times(2)->returns([
            'guard' => $guard,
            'provider' => 'users',
            'users' => $users,
        ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')->returns($role);
        $origins = Double::for(TenantOriginGenerator::class)->strict();
        $origins->expects('generate')->never();

        try {
            $this->service($guards, $roles, $origins)->issue(
                $target->hostname,
            );
            $this->fail('Expected the domain-bound route to be refused.');
        } catch (SessionHandoffException $exception) {
            $this->assertStringContainsString(
                'must be host-neutral',
                $exception->getMessage(),
            );
        }

        $this->assertSame(0, SessionHandoffToken::query()->count());
    }

    /**
     * Assert issue-side guard failures provide one actionable diagnosis.
     */
    public function testIssueRejectsUnresolvableStatefulGuard(): void
    {
        $tenant = Tenant::factory()->create();
        $source = $this->servingDomain($tenant, 'source.example.com');
        $this->establish($tenant, $this->role(), $source);
        $this->setRequest('https://source.example.com');
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->with('web')->returns(null);

        try {
            $this->service(
                $guards,
                $this->roleRegistry(),
                Double::for(TenantOriginGenerator::class)->strict(),
            )->issue('target.example.com');
            $this->fail('Expected the unavailable guard to refuse issuance.');
        } catch (SessionHandoffException $exception) {
            $this->assertStringContainsString(
                'guard [web] must exist in [auth.guards], implement StatefulGuard, and declare a configured provider',
                $exception->getMessage(),
            );
        }

        $this->assertSame(0, SessionHandoffToken::query()->count());
    }

    /**
     * Assert issuance refuses a target owned by another tenant before target auth work.
     */
    public function testIssueRejectsACrossTenantTargetBeforeResolvingItsGuard(): void
    {
        $sourceTenant = Tenant::factory()->create();
        $targetTenant = Tenant::factory()->create();
        $source = $this->servingDomain(
            $sourceTenant,
            'source.example.com',
        );
        $target = $this->servingDomain(
            $targetTenant,
            'target.example.com',
        );
        $this->establish($sourceTenant, $this->role(), $source);
        $this->setRequest('https://source.example.com');
        $user = $this->user(
            [$sourceTenant->id],
            Str::uuid()->toString(),
        );
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('user')->returns($user);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->with('web')->returns([
            'guard' => $guard,
            'provider' => 'users',
            'users' => Double::for(UserProvider::class)->strict(),
        ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')->never();

        try {
            $this->service(
                $guards,
                $roles,
                Double::for(TenantOriginGenerator::class)->strict(),
            )->issue($target->hostname);
            $this->fail('Expected a cross-tenant target to be refused.');
        } catch (SessionHandoffException $exception) {
            $this->assertStringContainsString(
                'serving domain of the current tenant',
                $exception->getMessage(),
            );
        }

        $this->assertSame(0, SessionHandoffToken::query()->count());
    }

    /**
     * Assert issuance rechecks tenant access on both resolved identities.
     */
    #[DataProvider('issueAccessFailures')]
    public function testIssueRejectsRevokedTenantAccess(
        string $failure,
        string $expectedMessage,
    ): void {
        $tenant = Tenant::factory()->create();
        $source = $this->servingDomain($tenant, 'source.example.com');
        $target = $this->servingDomain($tenant, 'target.example.com');
        $this->establish($tenant, $this->role(), $source);
        $user = $this->user(
            $failure === 'source' ? [] : [$tenant->id],
            Str::uuid()->toString(),
        );
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('user')->returns($user);
        $sourceTuple = [
            'guard' => $guard,
            'provider' => 'users',
            'users' => Double::for(UserProvider::class)->strict(),
        ];
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $roles = $this->roleRegistry();

        if ($failure === 'source') {
            $guards->expects('resolve')
                ->with('web')
                ->returns($sourceTuple);
            $roles->expects('get')->never();
        } else {
            $resolvedUser = $this->user([], $user->id);
            $users = Double::for(UserProvider::class)->strict();
            $users->expects('retrieveById')
                ->with($user->id)
                ->returns($resolvedUser);
            $guards->expects('resolve')
                ->times(2)
                ->with('web')
                ->returns($sourceTuple, [
                    'guard' => Double::for(StatefulGuard::class)->strict(),
                    'provider' => 'users',
                    'users' => $users,
                ]);
            $roles->expects('get')
                ->with('app')
                ->returns($this->role());
        }

        try {
            $this->service(
                $guards,
                $roles,
                Double::for(TenantOriginGenerator::class)->strict(),
            )->issue($target->hostname);
            $this->fail("Expected {$failure} access revocation to refuse issuance.");
        } catch (SessionHandoffException $exception) {
            $this->assertStringContainsString(
                $expectedMessage,
                $exception->getMessage(),
            );
        }

        $this->assertSame(0, SessionHandoffToken::query()->count());
    }

    /**
     * Provide issue-side tenant access failures.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function issueAccessFailures(): iterable
    {
        yield 'source access revoked' => [
            'source',
            'source guard must authenticate',
        ];
        yield 'target provider access revoked' => [
            'target',
            'target provider must resolve the same tenant-accessible user',
        ];
    }

    /**
     * Assert issuance preserves the source guard and provider at the target.
     */
    #[DataProvider('handoffIdentityDrift')]
    public function testIssueRejectsGuardOrProviderDrift(string $drift): void
    {
        $tenant = Tenant::factory()->create();
        $source = $this->servingDomain($tenant, 'source.example.com');
        $target = $this->servingDomain($tenant, 'target.example.com');
        $this->establish($tenant, $this->role(), $source);
        $this->setRequest('https://source.example.com');
        $user = $this->user([$tenant->id], Str::uuid()->toString());
        $sourceGuard = Double::for(StatefulGuard::class)->strict();
        $sourceGuard->expects('user')->returns($user);
        $targetGuard = Double::for(StatefulGuard::class)->strict();
        $sourceTuple = [
            'guard' => $sourceGuard,
            'provider' => 'users',
            'users' => Double::for(UserProvider::class)->strict(),
        ];
        $targetTuple = [
            'guard' => $targetGuard,
            'provider' => $drift === 'provider' ? 'admins' : 'users',
            'users' => Double::for(UserProvider::class)->strict(),
        ];
        $guards = Double::for(StatefulGuardResolver::class)->strict();

        if ($drift === 'guard') {
            $guards->expects('resolve')
                ->with('web')
                ->returns($sourceTuple);
            $guards->expects('resolve')
                ->with('members')
                ->returns($targetTuple);
        } else {
            $guards->expects('resolve')
                ->times(2)
                ->with('web')
                ->returns($sourceTuple, $targetTuple);
        }

        $targetRole = $this->role(
            guard: $drift === 'guard' ? 'members' : 'web',
        );
        $roles = $this->roleRegistry();
        $roles->expects('get')->returns($targetRole);

        try {
            $this->service(
                $guards,
                $roles,
                Double::for(TenantOriginGenerator::class)->strict(),
            )->issue($target->hostname);
            $this->fail("Expected {$drift} drift to be refused.");
        } catch (SessionHandoffException $exception) {
            $this->assertStringContainsString(
                'same guard and provider',
                $exception->getMessage(),
            );
        }

        $this->assertSame(0, SessionHandoffToken::query()->count());
    }

    /**
     * Provide handoff identity drift cases.
     *
     * @return iterable<string, array{string}>
     */
    public static function handoffIdentityDrift(): iterable
    {
        yield 'guard drift' => ['guard'];
        yield 'provider drift' => ['provider'];
    }

    /**
     * Assert issuance requires the target role to persist a bound session.
     */
    #[DataProvider('unboundTargetRoles')]
    public function testIssueRejectsAnUnboundTargetRole(
        ?string $session,
        string $sessionMode,
    ): void {
        config(['tenancy.session.mode' => $sessionMode]);
        $tenant = Tenant::factory()->create();
        $source = $this->servingDomain($tenant, 'source.example.com');
        $target = $this->servingDomain($tenant, 'target.example.com');
        $this->establish($tenant, $this->role(), $source);
        $this->setRequest('https://source.example.com');
        $user = $this->user([$tenant->id], Str::uuid()->toString());
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('user')->returns($user);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->with('web')->returns([
            'guard' => $guard,
            'provider' => 'users',
            'users' => Double::for(UserProvider::class)->strict(),
        ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')
            ->returns($this->role(session: $session));

        try {
            $this->service(
                $guards,
                $roles,
                Double::for(TenantOriginGenerator::class)->strict(),
            )->issue($target->hostname);
            $this->fail('Expected an unbound target role to be refused.');
        } catch (SessionHandoffException $exception) {
            $this->assertStringContainsString(
                'must use an isolated session',
                $exception->getMessage(),
            );
        }

        $this->assertSame(0, SessionHandoffToken::query()->count());
    }

    /**
     * Provide target roles that do not bind sessions to one tenant.
     *
     * @return iterable<string, array{?string, string}>
     */
    public static function unboundTargetRoles(): iterable
    {
        yield 'session disabled' => [null, 'strict'];
        yield 'shared platform session' => ['platform', 'shared'];
    }

    /**
     * Assert a successful claim logs in without remember-me and deep-links.
     */
    public function testConsumesOnceWithoutRememberMeAndDispatchesLifecycleEvent(): void
    {
        $tenant = Tenant::factory()->create();
        $domain = $this->servingDomain($tenant, 'target.example.com');
        $role = $this->role();
        $this->establish($tenant, $role, $domain);
        $token = bin2hex(random_bytes(32));
        $user = $this->user([$tenant->id], Str::uuid()->toString());
        $handoff = SessionHandoffToken::factory()->create([
            'token_hash' => hash('sha256', $token),
            'tenant_id' => $tenant->id,
            'target_host' => $domain->hostname,
            'guard' => 'web',
            'provider' => 'users',
            'user_id' => $user->id,
            'return_path' => '/billing',
        ]);
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('login')->with(Argument::same($user));
        $users = Double::for(UserProvider::class)->strict();
        $users->expects('retrieveById')
            ->with($user->id)
            ->returns($user);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')
            ->with('web', 'users')
            ->returns([
                'guard' => $guard,
                'provider' => 'users',
                'users' => $users,
            ]);
        $events = $this->app->make(Dispatcher::class);
        $consumed = null;
        $events->listen(
            SessionHandoffConsumed::class,
            static function (SessionHandoffConsumed $event) use (&$consumed): void {
                $consumed = $event;
            },
        );
        $request = Request::create('https://target.example.com');
        RequestContext::set($request);

        $response = $this->service(
            $guards,
            $this->roleRegistry(),
            Double::for(TenantOriginGenerator::class)->strict(),
            $events,
        )->consume($request, $token);

        $this->assertSame(
            'target.example.com',
            parse_url($response->getTargetUrl(), PHP_URL_HOST),
        );
        $this->assertSame(
            '/billing',
            parse_url($response->getTargetUrl(), PHP_URL_PATH),
        );
        $this->assertNotNull($handoff->fresh()?->consumed_at);
        $this->assertInstanceOf(SessionHandoffConsumed::class, $consumed);
        $this->assertSame($handoff->id, $consumed->tokenId);
    }

    /**
     * Assert handoff issues, reloads, and consumes native integer and ULID IDs strictly.
     */
    #[DataProvider('nativeIdentifierProvider')]
    public function testIssuesAndConsumesAcrossNativeIdentifierFamilies(int|string $userId, int|string $hydratedId, string $expectedEventUserId): void
    {
        Date::setTestNow('2026-08-01 12:00:00');
        $tenant = Tenant::factory()->create();
        $source = $this->servingDomain($tenant, 'source.example.com');
        $target = $this->servingDomain($tenant, 'target.example.com');
        $role = $this->role();
        $this->establish($tenant, $role, $source);
        $this->setRequest('https://source.example.com/dashboard');
        $this->registerConsumeRoute('/handoff/{token}');

        $user = $this->userWithId([$tenant->id], $userId);
        $resolvedUser = $this->userWithId([$tenant->id], $userId);
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('user')->returns($user);
        $guard->expects('login')->with(Argument::same($resolvedUser));
        $users = Double::for(UserProvider::class)->strict();
        if ($userId === $hydratedId) {
            $users->expects('retrieveById')
                ->times(2)
                ->with($userId)
                ->returns($resolvedUser);
        } else {
            $users->expects('retrieveById')
                ->with($userId)
                ->returns($resolvedUser);
            $users->expects('retrieveById')
                ->with($hydratedId)
                ->returns($resolvedUser);
        }
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')
            ->times(3)
            ->returns([
                'guard' => $guard,
                'provider' => 'users',
                'users' => $users,
            ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')->with('app')->returns($role);
        $origins = Double::for(TenantOriginGenerator::class)->strict();
        $origins->expects('generate')
            ->with($target->hostname, Argument::same($role))
            ->returns('https://target.example.com');
        $issued = null;
        $consumed = null;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(SessionHandoffIssued::class, static function (SessionHandoffIssued $event) use (&$issued): void {
            $issued = $event;
        });
        $events->listen(SessionHandoffConsumed::class, static function (SessionHandoffConsumed $event) use (&$consumed): void {
            $consumed = $event;
        });

        $service = $this->service($guards, $roles, $origins, $events);
        $url = $service->issue($target->hostname, '/billing');
        $token = basename((string) parse_url($url, PHP_URL_PATH));
        $handoff = SessionHandoffToken::query()->sole();

        $this->assertSame($hydratedId, $handoff->user_id);
        $this->assertInstanceOf(SessionHandoffIssued::class, $issued);
        $this->assertSame($expectedEventUserId, $issued->userId);

        $this->establish($tenant, $role, $target);
        $consumeRequest = Request::create('https://target.example.com/handoff/' . $token);
        RequestContext::set($consumeRequest);
        $service->consume($consumeRequest, $token);

        $this->assertInstanceOf(SessionHandoffConsumed::class, $consumed);
        $this->assertSame($expectedEventUserId, $consumed->userId);
    }

    /**
     * Provide valid native user identifiers across supported families.
     *
     * @return iterable<string, array{int|string, int|string, string}>
     */
    public static function nativeIdentifierProvider(): iterable
    {
        yield 'integer' => [42, 42, '42'];
        yield 'zero integer' => [0, 0, '0'];
        yield 'canonical decimal string' => ['42', 42, '42'];
        yield 'lowercase ulid' => ['01ar3n5ek4tsvxr7x0s8k2d9m1', '01ar3n5ek4tsvxr7x0s8k2d9m1', '01ar3n5ek4tsvxr7x0s8k2d9m1'];
    }

    /**
     * Assert unsigned 64-bit decimal identifiers above PHP_INT_MAX are preserved without lossy narrowing.
     */
    public function testPreservesOutOfRangeUnsignedDecimalIdentifierWithoutNarrowing(): void
    {
        Schema::table('session_handoff_tokens', static function (Blueprint $table): void {
            $table->string('user_id')->change();
        });

        $uint64 = '18446744073709551615';
        $tenant = Tenant::factory()->create();
        $source = $this->servingDomain($tenant, 'source.example.com');
        $target = $this->servingDomain($tenant, 'target.example.com');
        $role = $this->role();
        $this->establish($tenant, $role, $source);
        $this->setRequest('https://source.example.com/dashboard');
        $this->registerConsumeRoute('/handoff/{token}');

        $user = $this->userWithId([$tenant->id], $uint64);
        $resolvedUser = $this->userWithId([$tenant->id], $uint64);
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('user')->returns($user);
        $guard->expects('login')->with(Argument::same($resolvedUser));
        $users = Double::for(UserProvider::class)->strict();
        $users->expects('retrieveById')
            ->times(2)
            ->with($uint64)
            ->returns($resolvedUser);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')
            ->times(3)
            ->returns([
                'guard' => $guard,
                'provider' => 'users',
                'users' => $users,
            ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')->with('app')->returns($role);
        $origins = Double::for(TenantOriginGenerator::class)->strict();
        $origins->expects('generate')
            ->with($target->hostname, Argument::same($role))
            ->returns('https://target.example.com');

        $service = $this->service($guards, $roles, $origins);
        $url = $service->issue($target->hostname, '/billing');
        $token = basename((string) parse_url($url, PHP_URL_PATH));
        $handoff = SessionHandoffToken::query()->sole();

        $this->assertSame($uint64, $handoff->user_id);

        $this->establish($tenant, $role, $target);
        $consumeRequest = Request::create('https://target.example.com/handoff/' . $token);
        RequestContext::set($consumeRequest);
        $service->consume($consumeRequest, $token);

        $this->assertNotNull($handoff->fresh()?->consumed_at);
    }

    /**
     * Assert non-canonical identifiers (uppercase ULID, leading zeros, negatives, trailing newline) are rejected.
     */
    #[DataProvider('malformedIdentifierProvider')]
    public function testIssueRejectsNonCanonicalIdentifiers(int|string $invalidId): void
    {
        $tenant = Tenant::factory()->create();
        $source = $this->servingDomain($tenant, 'source.example.com');
        $this->establish($tenant, $this->role(), $source);
        $this->setRequest('https://source.example.com/dashboard');
        $user = $this->userWithId([$tenant->id], $invalidId);
        $guard = Double::for(StatefulGuard::class)->strict();
        $guard->expects('user')->returns($user);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->with('web')->returns([
            'guard' => $guard,
            'provider' => 'users',
            'users' => Double::for(UserProvider::class)->strict(),
        ]);

        $this->expectException(SessionHandoffException::class);
        $this->expectExceptionMessage('canonical integer, lowercase UUID, or lowercase ULID');

        $this->service(
            $guards,
            $this->roleRegistry(),
            Double::for(TenantOriginGenerator::class)->strict(),
        )->issue('target.example.com');
    }

    /**
     * Provide malformed identifiers that must be rejected strictly.
     *
     * @return iterable<string, array{int|string}>
     */
    public static function malformedIdentifierProvider(): iterable
    {
        yield 'negative int' => [-1];
        yield 'negative decimal string' => ['-1'];
        yield 'leading zero decimal' => ['01'];
        yield 'trailing newline' => ["42\n"];
        yield 'uppercase ulid' => ['01AR3N5EK4TSVXR7X0S8K2D9M1'];
    }

    public function testClaimRequiresAnIndependentCommitBeforeChangingSessionState(): void
    {
        $connection = (new SessionHandoffToken)->getConnection();
        $connection->beginTransaction();
        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('cannot be consumed inside an application transaction');
            SessionHandoffToken::claim('unused');
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * Assert the committed claim permanently burns a wrong-tenant attempt.
     */
    #[Group('tenancy-security-invariant-handoff-token-discipline')]
    public function testClaimsBeforeValidationAndPermanentlyBurnsMismatch(): void
    {
        $targetTenant = Tenant::factory()->create();
        $wrongTenant = Tenant::factory()->create();
        $targetDomain = $this->servingDomain(
            $targetTenant,
            'target.example.com',
        );
        $wrongDomain = $this->servingDomain(
            $wrongTenant,
            'wrong.example.com',
        );
        $token = bin2hex(random_bytes(32));
        $handoff = SessionHandoffToken::factory()->create([
            'token_hash' => hash('sha256', $token),
            'tenant_id' => $targetTenant->id,
            'target_host' => $targetDomain->hostname,
        ]);
        $events = $this->app->make(Dispatcher::class);
        $reasons = [];
        $events->listen(
            SessionHandoffRejected::class,
            static function (SessionHandoffRejected $event) use (&$reasons): void {
                $reasons[] = $event->reason;
            },
        );
        $service = $this->service(
            Double::for(StatefulGuardResolver::class)->strict(),
            $this->roleRegistry(),
            Double::for(TenantOriginGenerator::class)->strict(),
            $events,
        );
        $this->establish($wrongTenant, $this->role(), $wrongDomain);

        try {
            $service->consume(
                Request::create('https://wrong.example.com'),
                $token,
            );
            $this->fail('Expected the wrong tenant to reject the token.');
        } catch (NotFoundHttpException) {
        }

        $this->assertNotNull($handoff->fresh()?->consumed_at);
        $this->establish($targetTenant, $this->role(), $targetDomain);

        try {
            $service->consume(
                Request::create('https://target.example.com'),
                $token,
            );
            $this->fail('Expected the burned token to reject replay.');
        } catch (NotFoundHttpException) {
        }

        $this->assertSame(
            ['tenant_mismatch', 'token_unavailable'],
            $reasons,
        );
    }

    /**
     * Assert consume revalidates that the stored target is not the landlord.
     */
    public function testConsumeRejectsALandlordTargetBeforeResolvingTheGuard(): void
    {
        $landlord = $this->app->make(TenancyManager::class)->landlord();

        if (! $landlord instanceof Tenant) {
            throw new RuntimeException('The configured landlord is not the package tenant model.');
        }

        $role = new DomainRole(
            name: DomainRole::LANDLORD_NAME,
            guard: 'landlord',
            requiresTenant: true,
            session: 'isolated',
            resolver: 'domain',
            port: null,
            onUnresolved: 'abort',
            canonicalDefault: DomainCanonicalBehavior::Serve,
        );
        $domain = new DomainRecord(
            hostname: 'admin.example.com',
            tenantKey: $landlord->id,
            role: DomainRole::LANDLORD_NAME,
            isPrimary: true,
            canonicalBehavior: DomainCanonicalBehavior::Serve,
        );
        $this->establish($landlord, $role, $domain);
        $token = bin2hex(random_bytes(32));
        $handoff = SessionHandoffToken::factory()->create([
            'token_hash' => hash('sha256', $token),
            'tenant_id' => $landlord->id,
            'target_host' => $domain->hostname,
        ]);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->never();
        $reason = null;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            SessionHandoffRejected::class,
            static function (SessionHandoffRejected $event) use (&$reason): void {
                $reason = $event->reason;
            },
        );

        try {
            $this->service(
                $guards,
                $this->roleRegistry(),
                Double::for(TenantOriginGenerator::class)->strict(),
                $events,
            )->consume(
                Request::create('https://admin.example.com'),
                $token,
            );
            $this->fail('Expected the landlord target to be rejected.');
        } catch (NotFoundHttpException) {
        }

        $this->assertSame('tenant_mismatch', $reason);
        $this->assertNotNull($handoff->fresh()?->consumed_at);
    }

    /**
     * Assert unusable credentials all take the uniform rejection path.
     */
    #[DataProvider('unavailableStates')]
    public function testRejectsUnavailableCredentials(string $state): void
    {
        $tenant = Tenant::factory()->create();
        $domain = $this->servingDomain($tenant, 'target.example.com');
        $this->establish($tenant, $this->role(), $domain);
        $token = bin2hex(random_bytes(32));
        $factory = SessionHandoffToken::factory();
        $factory = match ($state) {
            'expired' => $factory->expired(),
            'consumed' => $factory->consumed(),
            'revoked' => $factory->revoked(),
        };
        $factory->create([
            'token_hash' => hash('sha256', $token),
            'tenant_id' => $tenant->id,
            'target_host' => $domain->hostname,
        ]);
        $reason = null;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            SessionHandoffRejected::class,
            static function (SessionHandoffRejected $event) use (&$reason): void {
                $reason = $event->reason;
            },
        );

        try {
            $this->service(
                Double::for(StatefulGuardResolver::class)->strict(),
                $this->roleRegistry(),
                Double::for(TenantOriginGenerator::class)->strict(),
                $events,
            )->consume(
                Request::create('https://target.example.com'),
                $token,
            );
            $this->fail("Expected {$state} credential to be rejected.");
        } catch (NotFoundHttpException) {
        }

        $this->assertSame('token_unavailable', $reason);
    }

    /**
     * Provide unavailable credential states.
     *
     * @return iterable<string, array{string}>
     */
    public static function unavailableStates(): iterable
    {
        yield 'expired' => ['expired'];
        yield 'consumed' => ['consumed'];
        yield 'revoked' => ['revoked'];
    }

    /**
     * Assert every post-claim validation failure burns and rejects the token.
     */
    #[DataProvider('postClaimRejections')]
    public function testRejectsEveryPostClaimFailure(
        string $failure,
        string $expectedReason,
    ): void {
        $tenant = Tenant::factory()->create();
        $targetDomain = $this->servingDomain(
            $tenant,
            'target.example.com',
        );
        $currentDomain = $failure === 'host'
            ? $this->servingDomain($tenant, 'other.example.com')
            : $targetDomain;
        $currentRole = match ($failure) {
            'role_guard' => $this->role(guard: 'members'),
            'role_session' => $this->role(session: null),
            'role_session_shared' => $this->role(session: 'platform'),
            default => $this->role(),
        };

        if ($failure === 'role_session_shared') {
            config(['tenancy.session.mode' => 'shared']);
        }

        $this->establish($tenant, $currentRole, $currentDomain);
        $token = bin2hex(random_bytes(32));
        $user = $this->user([$tenant->id], Str::uuid()->toString());
        $handoff = SessionHandoffToken::factory()->create([
            'token_hash' => hash('sha256', $token),
            'tenant_id' => $tenant->id,
            'target_host' => $targetDomain->hostname,
            'guard' => 'web',
            'provider' => 'users',
            'user_id' => $user->id,
            'return_path' => $failure === 'path' ? '//evil.example' : '/',
        ]);
        $guards = Double::for(StatefulGuardResolver::class)->strict();

        if (in_array(
            $failure,
            [
                'impersonation',
                'host',
                'role_guard',
                'role_session',
                'role_session_shared',
            ],
            true,
        )) {
            $guards->expects('resolve')->never();
        } elseif ($failure === 'guard') {
            $guards->expects('resolve')
                ->with('web', 'users')
                ->returns(null);
        } else {
            $guard = Double::for(StatefulGuard::class)->strict();
            $guard->expects('login')->never();
            $users = Double::for(UserProvider::class)->strict();
            $users->expects('retrieveById')
                ->with($user->id)
                ->returns(match ($failure) {
                    'user' => null,
                    'access' => $this->user([], $user->id),
                    default => $user,
                });
            $guards->expects('resolve')
                ->with('web', 'users')
                ->returns([
                    'guard' => $guard,
                    'provider' => 'users',
                    'users' => $users,
                ]);
        }

        $reason = null;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            SessionHandoffRejected::class,
            static function (SessionHandoffRejected $event) use (&$reason): void {
                $reason = $event->reason;
            },
        );

        $request = Request::create("https://{$currentDomain->hostname}");
        if ($failure === 'impersonation') {
            $request->setHypervelSession($this->app->make('session')->driver());
            $request->session()->put('_tenancy.impersonation.v1', [
                'source_actor_type' => 'staff',
                'source_actor_id' => (string) Str::uuid7(),
                'token_id' => (string) Str::uuid7(),
            ]);
            RequestContext::set($request);
        }

        try {
            $this->service(
                $guards,
                $this->roleRegistry(),
                Double::for(TenantOriginGenerator::class)->strict(),
                $events,
            )->consume(
                $request,
                $token,
            );
            $this->fail("Expected {$failure} validation to reject the token.");
        } catch (NotFoundHttpException) {
        }

        $this->assertSame($expectedReason, $reason);
        $this->assertNotNull($handoff->fresh()?->consumed_at);
    }

    /**
     * Provide post-claim validation failures.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function postClaimRejections(): iterable
    {
        yield 'impersonated destination' => ['impersonation', 'impersonation_active'];
        yield 'wrong host' => ['host', 'host_mismatch'];
        yield 'current role guard drift' => [
            'role_guard',
            'role_guard_mismatch',
        ];
        yield 'current role session disabled' => [
            'role_session',
            'role_session_unbound',
        ];
        yield 'current role shared platform session' => [
            'role_session_shared',
            'role_session_unbound',
        ];
        yield 'unavailable guard' => ['guard', 'guard_unavailable'];
        yield 'missing user' => ['user', 'user_unavailable'];
        yield 'revoked user access' => ['access', 'user_unavailable'];
        yield 'invalid return path' => ['path', 'return_path_invalid'];
    }

    /**
     * Assert the shipped consume route is named, host-neutral, and session-bound.
     */
    public function testShippedRouteOwnsItsSessionMiddleware(): void
    {
        $routes = $this->app->make(Router::class)->getRoutes();
        $routes->refreshNameLookups();
        $route = $routes->getByName(TenantSessionHandoff::ROUTE_NAME);

        $this->assertNotNull($route);
        $this->assertNull($route->getDomain());
        $this->assertSame(
            ['web', 'tenancy.resolve-domain', 'tenancy.session'],
            $route->middleware(),
        );
        $this->assertSame(
            ConsumeSessionHandoff::class,
            $route->getActionName(),
        );
    }

    /**
     * Create a partially mocked role registry with real session policy.
     */
    protected function roleRegistry(): DomainRoleRegistry
    {
        return Double::for(new DomainRoleRegistry($this->app->make(Repository::class)))->passthru();
    }

    /**
     * Create the session-handoff service.
     */
    protected function service(
        StatefulGuardResolver $guards,
        DomainRoleRegistry $roles,
        TenantOriginGenerator $origins,
        ?Dispatcher $events = null,
    ): TenantSessionHandoff {
        return new TenantSessionHandoff(
            $this->app->make(TenancyManager::class),
            $this->app->make(TenantImpersonation::class),
            $this->app->make(TenantRepository::class),
            $this->app->make(DomainNormalizer::class),
            $roles,
            $guards,
            new RelativePathValidator,
            $origins,
            $this->app->make(Router::class),
            $this->app->make(UrlGenerator::class),
            $this->app->make(Redirector::class),
            $this->app->make(Repository::class),
            $events ?? $this->app->make(Dispatcher::class),
        );
    }

    /**
     * Create and cache a serving tenant domain.
     */
    protected function servingDomain(
        Tenant $tenant,
        string $hostname,
    ): DomainRecord {
        $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            static fn (): TenantDomain => TenantDomain::factory()
                ->state(['domain' => $hostname, 'canonical_behavior' => 'serve'])
                ->verified()
                ->validated()
                ->activated()
                ->create(),
        );

        return $this->app->make(TenantRepository::class)
            ->findByHostname($hostname)
            ?? throw new RuntimeException(
                "Serving domain [{$hostname}] did not resolve.",
            );
    }

    /**
     * Establish a domain-resolved tenant request frame.
     */
    protected function establish(
        Tenant $tenant,
        DomainRole $role,
        DomainRecord $domain,
    ): void {
        $this->app->make(TenancyManager::class)->establish(
            new ResolutionOutcome(
                tenant: $tenant,
                resolver: 'domain',
                role: $role,
                domain: $domain,
            ),
        );
    }

    /**
     * Set the current HTTP request.
     */
    protected function setRequest(string $uri): void
    {
        RequestContext::set(Request::create($uri));
    }

    /**
     * Register the named consume route.
     */
    protected function registerConsumeRoute(
        string $uri,
        ?string $domain = null,
    ): void {
        $router = $this->app->make(Router::class);
        $router->setRoutes(new RouteCollection);

        $route = $router
            ->get($uri, static fn (): string => 'consume')
            ->name(TenantSessionHandoff::ROUTE_NAME);

        if ($domain !== null) {
            $route->domain($domain);
        }

        $router->getRoutes()->refreshNameLookups();
    }

    /**
     * Create a customer domain role.
     */
    protected function role(
        ?int $port = null,
        string $guard = 'web',
        ?string $session = 'isolated',
    ): DomainRole {
        return new DomainRole(
            name: 'app',
            guard: $guard,
            requiresTenant: true,
            session: $session,
            resolver: 'domain',
            port: $port,
            onUnresolved: 'abort',
            canonicalDefault: DomainCanonicalBehavior::Serve,
        );
    }

    /**
     * Create an authenticatable with explicit tenant access.
     *
     * @param list<string> $tenantKeys
     */
    protected function user(array $tenantKeys, string $id): HandoffUser
    {
        $user = new HandoffUser;
        $user->tenantKeys = $tenantKeys;
        $user->setRawAttributes(['id' => $id], true);

        return $user;
    }

    /**
     * Create an authenticatable with an arbitrary native identifier.
     *
     * @param list<string> $tenantKeys
     */
    protected function userWithId(array $tenantKeys, int|string $id): NativeIdHandoffUser
    {
        $user = new NativeIdHandoffUser;
        $user->tenantKeys = $tenantKeys;
        $user->setRawAttributes(['id' => $id], true);

        return $user;
    }
}

class HandoffUser extends User implements HasTenantAccess
{
    use HasUuids;

    /** @var list<string> */
    public array $tenantKeys = [];

    /**
     * Determine whether this user may access a tenant.
     */
    public function belongsToTenant(TenantContract|string $tenant): bool
    {
        $tenantKey = is_string($tenant)
            ? $tenant
            : $tenant->getTenantKey();

        return in_array($tenantKey, $this->tenantKeys, true);
    }
}

class NativeIdHandoffUser extends User implements HasTenantAccess
{
    public bool $incrementing = false;

    /** @var list<string> */
    public array $tenantKeys = [];

    public function getAuthIdentifier(): int|string
    {
        return $this->attributes['id'];
    }

    public function belongsToTenant(TenantContract|string $tenant): bool
    {
        $tenantKey = is_string($tenant)
            ? $tenant
            : $tenant->getTenantKey();

        return in_array($tenantKey, $this->tenantKeys, true);
    }
}
