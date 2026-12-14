<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\TenantImpersonationTest;

use Hypervel\Auth\SessionGuard;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable;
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
use Hypervel\Routing\Router;
use Hypervel\Routing\UrlGenerator;
use Hypervel\Session\ArraySessionHandler;
use Hypervel\Session\Store;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Events\ImpersonationEnded;
use Hypervel\Tenancy\Events\ImpersonationRejected;
use Hypervel\Tenancy\Events\ImpersonationStarted;
use Hypervel\Tenancy\Exceptions\ImpersonationException;
use Hypervel\Tenancy\Http\Controllers\ConsumeImpersonation;
use Hypervel\Tenancy\ImpersonationContext;
use Hypervel\Tenancy\Models\ImpersonationToken;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Resolution\DomainNormalizer;
use Hypervel\Tenancy\Resolution\DomainRecord;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\Resolution\SurfaceMatch;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\Support\RelativePathValidator;
use Hypervel\Tenancy\Support\StatefulGuardResolver;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantImpersonation;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tenancy\Urls\TenantOriginGenerator;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function basename;
use function bin2hex;
use function compact;
use function dirname;
use function hash;
use function in_array;
use function is_string;
use function parse_url;
use function random_bytes;

class TenantImpersonationTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    /**
     * Assert issuance records a hash-only audit row without starting impersonation.
     */
    #[Group('tenancy-security-invariant-handoff-token-discipline')]
    public function testIssuesHashOnlyAuditCredentialWithoutStartingImpersonation(): void
    {
        Date::setTestNow('2026-08-01 12:00:00');
        $targetTenant = Tenant::factory()->create();
        $targetDomain = $this->servingDomain(
            $targetTenant,
            'tenant.example.com',
        );
        $landlordRole = $this->landlordRole();
        $targetRole = $this->customerRole(port: 8443);
        $landlord = $this->establishLandlord($landlordRole);
        $request = $this->requestWithSession(
            'https://admin.example.com/support',
        );
        $this->registerConsumeRoute('/support-login/{token}');
        $actor = $this->user([$landlord->id], Str::uuid()->toString());
        $targetUser = $this->user(
            [$targetTenant->id],
            Str::uuid7()->toString(),
        );
        $resolvedUser = $this->user(
            [$targetTenant->id],
            $targetUser->id,
        );
        $sourceGuard = Double::for(StatefulGuard::class)->strict();
        $sourceGuard->expects('user')->returns($actor);
        $targetGuard = Double::for(StatefulGuard::class)->strict();
        $sourceUsers = Double::for(UserProvider::class)->strict();
        $targetUsers = Double::for(UserProvider::class)->strict();
        $targetUsers->expects('retrieveById')
            ->with($targetUser->id)
            ->returns($resolvedUser);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')
            ->with('landlord')
            ->returns([
                'guard' => $sourceGuard,
                'provider' => 'staff',
                'users' => $sourceUsers,
            ]);
        $guards->expects('resolve')
            ->with('web')
            ->returns([
                'guard' => $targetGuard,
                'provider' => 'users',
                'users' => $targetUsers,
            ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')
            ->with('app')
            ->returns($targetRole);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')
            ->with('admin.example.com')
            ->returns(new SurfaceMatch('admin.example.com', $landlordRole));
        $origins = Double::for(TenantOriginGenerator::class)->strict();
        $origins->expects('generate')
            ->with($targetDomain->hostname, Argument::same($targetRole))
            ->returns('https://tenant.example.com:8443');
        $started = 0;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            ImpersonationStarted::class,
            static function () use (&$started): void {
                ++$started;
            },
        );

        $tenancy = $this->app->make(TenancyManager::class);
        ImpersonationToken::creating(function (ImpersonationToken $token) use ($tenancy): void {
            $this->assertSame($token->tenant_id, $tenancy->tenantKey());
        });
        $url = $this->service(
            $guards,
            $roles,
            $surfaces,
            $origins,
            $events,
        )->issue(
            'TENANT.EXAMPLE.COM.',
            $targetUser,
            '/support/tickets/123',
        );
        $token = basename((string) parse_url($url, PHP_URL_PATH));
        $this->assertTrue($tenancy->isLandlord());
        $row = $tenancy->forTenant($targetTenant, static fn () => ImpersonationToken::query()->sole());

        $this->assertSame(
            "https://tenant.example.com:8443/support-login/{$token}",
            $url,
        );
        $this->assertSame(hash('sha256', $token), $row->token_hash);
        $this->assertNotContains($token, $row->getAttributes());
        $this->assertSame($targetTenant->id, $row->tenant_id);
        $this->assertSame($actor->getMorphClass(), $row->source_actor_type);
        $this->assertSame($actor->id, $row->source_actor_id);
        $this->assertSame('admin.example.com', $row->source_host);
        $this->assertSame('tenant.example.com', $row->target_host);
        $this->assertSame($targetUser->id, $row->user_id);
        $this->assertSame('/support/tickets/123', $row->return_path);
        $this->assertSame(
            Date::now()->addSeconds(300)->getTimestamp(),
            $row->expires_at->getTimestamp(),
        );
        $this->assertSame(0, $started);
        $this->assertFalse($request->session()->has(
            '_tenancy.impersonation.v1',
        ));
    }

    /**
     * Assert a domain-bound consume route is refused before any row is stored.
     */
    public function testRefusesDomainBoundRouteBeforeInsert(): void
    {
        $targetTenant = Tenant::factory()->create();
        $this->servingDomain($targetTenant, 'tenant.example.com');
        $landlordRole = $this->landlordRole();
        $targetRole = $this->customerRole();
        $landlord = $this->establishLandlord($landlordRole);
        $this->requestWithSession('https://admin.example.com');
        $this->registerConsumeRoute('/support-login/{token}');
        $this->app->make(Router::class)
            ->getRoutes()
            ->getByName(TenantImpersonation::ROUTE_NAME)
            ?->domain('fixed.example.com');
        $actor = $this->user([$landlord->id], Str::uuid()->toString());
        $targetUser = $this->user(
            [$targetTenant->id],
            Str::uuid()->toString(),
        );
        $sourceGuard = Double::for(StatefulGuard::class)->strict();
        $sourceGuard->expects('user')->returns($actor);
        $targetUsers = Double::for(UserProvider::class)->strict();
        $targetUsers->expects('retrieveById')
            ->with($targetUser->id)
            ->returns($targetUser);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->with('landlord')->returns([
            'guard' => $sourceGuard,
            'provider' => 'staff',
            'users' => Double::for(UserProvider::class)->strict(),
        ]);
        $guards->expects('resolve')->with('web')->returns([
            'guard' => Double::for(StatefulGuard::class)->strict(),
            'provider' => 'users',
            'users' => $targetUsers,
        ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')->with('app')->returns($targetRole);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')
            ->with('admin.example.com')
            ->returns(new SurfaceMatch('admin.example.com', $landlordRole));
        $origins = Double::for(TenantOriginGenerator::class)->strict();
        $origins->expects('generate')->never();

        try {
            $this->service(
                $guards,
                $roles,
                $surfaces,
                $origins,
            )->issue('tenant.example.com', $targetUser);
            $this->fail('Expected the domain-bound route to be refused.');
        } catch (ImpersonationException $exception) {
            $this->assertStringContainsString(
                'must be host-neutral',
                $exception->getMessage(),
            );
        }

        $this->assertSame(0, ImpersonationToken::query()->count());
    }

    /**
     * Assert application authorization runs after package invariants and denies safely.
     */
    public function testApplicationAuthorizationDenialEmitsSecurityEventWithoutRow(): void
    {
        $targetTenant = Tenant::factory()->create();
        $this->servingDomain($targetTenant, 'tenant.example.com');
        $landlordRole = $this->landlordRole();
        $targetRole = $this->customerRole();
        $landlord = $this->establishLandlord($landlordRole);
        $this->requestWithSession('https://admin.example.com');
        $actor = $this->user([$landlord->id], Str::uuid()->toString());
        $targetUser = $this->user(
            [$targetTenant->id],
            Str::uuid()->toString(),
        );
        $sourceGuard = Double::for(StatefulGuard::class)->strict();
        $sourceGuard->expects('user')->returns($actor);
        $sourceUsers = Double::for(UserProvider::class)->strict();
        $targetGuard = Double::for(StatefulGuard::class)->strict();
        $targetUsers = Double::for(UserProvider::class)->strict();
        $targetUsers->expects('retrieveById')
            ->resolves(function () use ($targetTenant, $targetUser) {
                $this->assertSame($targetTenant->id, $this->app->make(TenancyManager::class)->tenantKey());

                return $targetUser;
            });
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->with('landlord')->returns([
            'guard' => $sourceGuard,
            'provider' => 'staff',
            'users' => $sourceUsers,
        ]);
        $guards->expects('resolve')->with('web')->returns([
            'guard' => $targetGuard,
            'provider' => 'users',
            'users' => $targetUsers,
        ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')->returns($targetRole);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')
            ->with('admin.example.com')
            ->returns(new SurfaceMatch('admin.example.com', $landlordRole));
        $reason = null;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            ImpersonationRejected::class,
            static function (ImpersonationRejected $event) use (&$reason): void {
                $reason = $event->reason;
            },
        );

        try {
            $this->service(
                $guards,
                $roles,
                $surfaces,
                Double::for(TenantOriginGenerator::class)->strict(),
                $events,
                DenyingTenantImpersonation::class,
            )->issue('tenant.example.com', $targetUser);
            $this->fail('Expected application authorization to deny issuance.');
        } catch (ImpersonationException $exception) {
            $this->assertStringContainsString(
                'application denied',
                $exception->getMessage(),
            );
        }

        $this->assertSame($landlord->id, $this->app->make(TenancyManager::class)->tenantKey());
        $this->assertSame('authorization_denied', $reason);
        $this->assertSame(0, ImpersonationToken::query()->count());
    }

    public function testAuthorizeUsingCallbackRestrictsStockImpersonationAndFlushesState(): void
    {
        $targetTenant = Tenant::factory()->create();
        $this->servingDomain($targetTenant, 'tenant.example.com');
        $landlordRole = $this->landlordRole();
        $targetRole = $this->customerRole();
        $landlord = $this->establishLandlord($landlordRole);
        $this->requestWithSession('https://admin.example.com');
        $this->registerConsumeRoute('/support-login/{token}');

        $actor = $this->user([$landlord->id], Str::uuid()->toString());
        $targetUser = $this->user([$targetTenant->id], Str::uuid()->toString());

        $observed = [];
        TenantImpersonation::authorizeUsing(
            static function (Authenticatable $givenActor, Authenticatable&HasTenantAccess $givenTarget, TenantContract $givenTenant) use (&$observed): bool {
                $observed = [$givenActor, $givenTarget, $givenTenant];

                return false;
            },
        );

        $sourceGuard = Double::for(StatefulGuard::class)->strict();
        $sourceGuard->expects('user')->times(2)->returns($actor);
        $targetUsers = Double::for(UserProvider::class)->strict();
        $targetUsers->expects('retrieveById')->times(2)->with($targetUser->id)->returns($targetUser);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->times(2)->with('landlord')->returns([
            'guard' => $sourceGuard,
            'provider' => 'staff',
            'users' => Double::for(UserProvider::class)->strict(),
        ]);
        $guards->expects('resolve')->times(2)->with('web')->returns([
            'guard' => Double::for(StatefulGuard::class)->strict(),
            'provider' => 'users',
            'users' => $targetUsers,
        ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')->times(2)->returns($targetRole);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')->times(2)->with('admin.example.com')->returns(new SurfaceMatch('admin.example.com', $landlordRole));
        $origins = Double::for(TenantOriginGenerator::class)->strict();
        $origins->expects('generate')->with('tenant.example.com', Argument::same($targetRole))->returns('https://tenant.example.com');
        $service = $this->service($guards, $roles, $surfaces, $origins);

        try {
            $service->issue('tenant.example.com', $targetUser);
            $this->fail('Expected authorizeUsing() callback to deny issuance.');
        } catch (ImpersonationException $exception) {
            $this->assertStringContainsString('application denied', $exception->getMessage());
        }

        $this->assertSame([$actor, $targetUser], [$observed[0], $observed[1]]);
        $this->assertSame($targetTenant->id, $observed[2]->getTenantKey());
        $this->assertSame(0, ImpersonationToken::query()->count());

        // flushState() clears the callback so subsequent stock issuance succeeds.
        TenantImpersonation::flushState();
        $url = $service->issue('tenant.example.com', $targetUser);
        $this->assertStringStartsWith('https://tenant.example.com/support-login/', $url);
        $this->assertSame(1, ImpersonationToken::query()->count());
    }

    public function testAuthorizeUsingDoesNotBypassStockChecks(): void
    {
        $targetTenant = Tenant::factory()->create();
        $this->servingDomain($targetTenant, 'tenant.example.com');
        $landlordRole = $this->landlordRole();
        $targetRole = $this->customerRole();
        $landlord = $this->establishLandlord($landlordRole);
        $this->requestWithSession('https://admin.example.com');

        $actor = $this->user([$landlord->id], Str::uuid()->toString());
        $unauthorizedTarget = $this->user([], Str::uuid()->toString());
        $called = false;
        TenantImpersonation::authorizeUsing(static function () use (&$called): bool {
            $called = true;

            return true;
        });

        $sourceGuard = Double::for(StatefulGuard::class)->strict();
        $sourceGuard->expects('user')->returns($actor);
        $targetUsers = Double::for(UserProvider::class)->strict();
        $targetUsers->expects('retrieveById')->with($unauthorizedTarget->id)->returns($unauthorizedTarget);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->with('landlord')->returns([
            'guard' => $sourceGuard,
            'provider' => 'staff',
            'users' => Double::for(UserProvider::class)->strict(),
        ]);
        $guards->expects('resolve')->with('web')->returns([
            'guard' => Double::for(StatefulGuard::class)->strict(),
            'provider' => 'users',
            'users' => $targetUsers,
        ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')->returns($targetRole);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')->with('admin.example.com')->returns(new SurfaceMatch('admin.example.com', $landlordRole));

        try {
            $this->service($guards, $roles, $surfaces, Double::for(TenantOriginGenerator::class)->strict())
                ->issue('tenant.example.com', $unauthorizedTarget);
            $this->fail('Expected stock membership check to fail before authorizeUsing().');
        } catch (ImpersonationException) {
        }

        $this->assertFalse($called);
    }

    public function testIssuesReloadsAndConsumesIntegerImpersonationWithDistinctActorAuthIdentifier(): void
    {
        Schema::create('impersonation_distinct_actors', static function (Blueprint $table): void {
            $table->id();
            $table->string('login_id');
        });

        $targetTenant = Tenant::factory()->create();
        $targetDomain = $this->servingDomain($targetTenant, 'tenant.example.com');
        $landlordRole = $this->landlordRole();
        $targetRole = $this->customerRole();
        $landlord = $this->establishLandlord($landlordRole);
        $this->requestWithSession('https://admin.example.com/support');
        $this->registerConsumeRoute('/support-login/{token}');

        $actor = ImpersonationDistinctActor::create([
            'login_id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
        ]);
        $actor->tenantKeys = [$landlord->id];
        $this->assertNotSame($actor->getKey(), $actor->getAuthIdentifier());

        $targetUser = $this->nativeUser([$targetTenant->id], 99);
        $sourceGuard = Double::for(StatefulGuard::class)->strict();
        $sourceGuard->expects('user')->returns($actor);
        $targetUsers = Double::for(UserProvider::class)->strict();
        $targetUsers->expects('retrieveById')->times(2)->with(99)->returns($targetUser);
        $targetGuard = Double::for(StatefulGuard::class)->strict();
        $targetGuard->expects('login')->with(Argument::same($targetUser));
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->with('landlord')->returns([
            'guard' => $sourceGuard,
            'provider' => 'staff',
            'users' => Double::for(UserProvider::class)->strict(),
        ]);
        $guards->expects('resolve')->with('web')->returns([
            'guard' => $targetGuard,
            'provider' => 'users',
            'users' => $targetUsers,
        ]);
        $guards->expects('resolve')->with('web', 'users')->returns([
            'guard' => $targetGuard,
            'provider' => 'users',
            'users' => $targetUsers,
        ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')->with('app')->returns($targetRole);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')->with('admin.example.com')->returns(new SurfaceMatch('admin.example.com', $landlordRole));
        $origins = Double::for(TenantOriginGenerator::class)->strict();
        $origins->expects('generate')->with($targetDomain->hostname, Argument::same($targetRole))->returns('https://tenant.example.com');
        $started = null;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(ImpersonationStarted::class, static function (ImpersonationStarted $event) use (&$started): void {
            $started = $event;
        });

        $service = $this->service($guards, $roles, $surfaces, $origins, $events);
        $url = $service->issue($targetDomain->hostname, $targetUser, '/support/return');
        $token = basename((string) parse_url($url, PHP_URL_PATH));
        $row = ImpersonationToken::query()->sole();

        // Source actor stores getKey() (primary key), not getAuthIdentifier(), so the morph relation resolves.
        $this->assertSame($actor->id, $row->source_actor_id);
        $this->assertSame(99, $row->user_id);
        $this->assertInstanceOf(ImpersonationDistinctActor::class, $row->sourceActor);
        $this->assertSame($actor->id, $row->sourceActor->getKey());

        $this->establish($targetTenant, $targetRole, $targetDomain);
        $consumeRequest = $this->requestWithSession('https://tenant.example.com/support-login/' . $token);
        $service->consume($consumeRequest, $token);

        $context = $service->current();
        $this->assertInstanceOf(ImpersonationContext::class, $context);
        $this->assertSame((string) $actor->id, $context->sourceActorId);
        $this->assertInstanceOf(ImpersonationStarted::class, $started);
        $this->assertSame((string) $actor->id, $started->sourceActorId);
        $this->assertSame('99', $started->userId);
    }

    public function testIssuesAndConsumesUlidImpersonation(): void
    {
        $targetTenant = Tenant::factory()->create();
        $targetDomain = $this->servingDomain($targetTenant, 'tenant.example.com');
        $landlordRole = $this->landlordRole();
        $targetRole = $this->customerRole();
        $landlord = $this->establishLandlord($landlordRole);
        $this->requestWithSession('https://admin.example.com/support');
        $this->registerConsumeRoute('/support-login/{token}');

        $actorId = '01ar3n5ek4tsvxr7x0s8k2d9m1';
        $targetId = '01ar3n5ek4tsvxr7x0s8k2d9m2';
        $actor = $this->nativeUser([$landlord->id], $actorId);
        $targetUser = $this->nativeUser([$targetTenant->id], $targetId);

        $sourceGuard = Double::for(StatefulGuard::class)->strict();
        $sourceGuard->expects('user')->returns($actor);
        $targetUsers = Double::for(UserProvider::class)->strict();
        $targetUsers->expects('retrieveById')->times(2)->with($targetId)->returns($targetUser);
        $targetGuard = Double::for(StatefulGuard::class)->strict();
        $targetGuard->expects('login')->with(Argument::same($targetUser));
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->with('landlord')->returns([
            'guard' => $sourceGuard,
            'provider' => 'staff',
            'users' => Double::for(UserProvider::class)->strict(),
        ]);
        $guards->expects('resolve')->with('web')->returns([
            'guard' => $targetGuard,
            'provider' => 'users',
            'users' => $targetUsers,
        ]);
        $guards->expects('resolve')->with('web', 'users')->returns([
            'guard' => $targetGuard,
            'provider' => 'users',
            'users' => $targetUsers,
        ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')->with('app')->returns($targetRole);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')->with('admin.example.com')->returns(new SurfaceMatch('admin.example.com', $landlordRole));
        $origins = Double::for(TenantOriginGenerator::class)->strict();
        $origins->expects('generate')->with($targetDomain->hostname, Argument::same($targetRole))->returns('https://tenant.example.com');

        $service = $this->service($guards, $roles, $surfaces, $origins);
        $url = $service->issue($targetDomain->hostname, $targetUser);
        $token = basename((string) parse_url($url, PHP_URL_PATH));
        $row = ImpersonationToken::query()->sole();

        $this->assertSame($actorId, $row->source_actor_id);
        $this->assertSame($targetId, $row->user_id);

        $this->establish($targetTenant, $targetRole, $targetDomain);
        $consumeRequest = $this->requestWithSession('https://tenant.example.com/support-login/' . $token);
        $service->consume($consumeRequest, $token);

        $this->assertSame($actorId, $service->current()?->sourceActorId);
    }

    /**
     * Assert a landlord actor whose access was revoked cannot impersonate.
     */
    public function testIssueRejectsLandlordActorWithoutAccess(): void
    {
        $landlordRole = $this->landlordRole();
        $this->establishLandlord($landlordRole);
        $this->requestWithSession('https://admin.example.com');
        $actor = $this->user([], Str::uuid()->toString());
        $sourceGuard = Double::for(StatefulGuard::class)->strict();
        $sourceGuard->expects('user')->returns($actor);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->with('landlord')->returns([
            'guard' => $sourceGuard,
            'provider' => 'staff',
            'users' => Double::for(UserProvider::class)->strict(),
        ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')->never();
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')
            ->with('admin.example.com')
            ->returns(new SurfaceMatch('admin.example.com', $landlordRole));

        try {
            $this->service(
                $guards,
                $roles,
                $surfaces,
                Double::for(TenantOriginGenerator::class)->strict(),
            )->issue(
                'tenant.example.com',
                $this->user([], Str::uuid()->toString()),
            );
            $this->fail('Expected revoked landlord access to refuse issuance.');
        } catch (ImpersonationException $exception) {
            $this->assertStringContainsString(
                'landlord guard must authenticate',
                $exception->getMessage(),
            );
        }

        $this->assertSame(0, ImpersonationToken::query()->count());
    }

    /**
     * Assert target identity and access are proven before authorization.
     */
    #[DataProvider('invalidIssueTargets')]
    public function testIssueRejectsAnInvalidTargetBeforeAuthorization(
        string $failure,
    ): void {
        $targetTenant = Tenant::factory()->create();
        $this->servingDomain($targetTenant, 'tenant.example.com');
        $landlordRole = $this->landlordRole();
        $targetRole = $this->customerRole();
        $landlord = $this->establishLandlord($landlordRole);
        $this->requestWithSession('https://admin.example.com');
        $actor = $this->user([$landlord->id], Str::uuid()->toString());
        $targetUser = $this->user(
            $failure === 'supplied_access' ? [] : [$targetTenant->id],
            Str::uuid()->toString(),
        );
        $resolvedUser = $this->user(
            $failure === 'resolved_access' ? [] : [$targetTenant->id],
            $targetUser->id,
        );
        $sourceGuard = Double::for(StatefulGuard::class)->strict();
        $sourceGuard->expects('user')->returns($actor);
        $targetUsers = Double::for(UserProvider::class)->strict();
        $targetUsers->expects('retrieveById')
            ->with($targetUser->id)
            ->returns($failure === 'missing' ? null : $resolvedUser);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->with('landlord')->returns([
            'guard' => $sourceGuard,
            'provider' => 'staff',
            'users' => Double::for(UserProvider::class)->strict(),
        ]);
        $guards->expects('resolve')->with('web')->returns([
            'guard' => Double::for(StatefulGuard::class)->strict(),
            'provider' => 'users',
            'users' => $targetUsers,
        ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')->returns($targetRole);
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')
            ->returns(new SurfaceMatch('admin.example.com', $landlordRole));
        $service = $this->service(
            $guards,
            $roles,
            $surfaces,
            Double::for(TenantOriginGenerator::class)->strict(),
            service: TrackingTenantImpersonation::class,
        );

        try {
            $service->issue('tenant.example.com', $targetUser);
            $this->fail('Expected an unresolvable target to be refused.');
        } catch (ImpersonationException $exception) {
            $this->assertStringContainsString(
                'target provider must resolve the same tenant-accessible user',
                $exception->getMessage(),
            );
        }

        $this->assertInstanceOf(TrackingTenantImpersonation::class, $service);
        $this->assertFalse($service->authorizationCalled);
        $this->assertSame(0, ImpersonationToken::query()->count());
    }

    /**
     * Provide invalid issue-side target identities.
     *
     * @return iterable<string, array{string}>
     */
    public static function invalidIssueTargets(): iterable
    {
        yield 'provider user missing' => ['missing'];
        yield 'supplied target access revoked' => ['supplied_access'];
        yield 'provider target access revoked' => ['resolved_access'];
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
        $targetTenant = Tenant::factory()->create();
        $this->servingDomain($targetTenant, 'tenant.example.com');
        $landlordRole = $this->landlordRole();
        $landlord = $this->establishLandlord($landlordRole);
        $this->requestWithSession('https://admin.example.com');
        $actor = $this->user([$landlord->id], Str::uuid()->toString());
        $targetUser = $this->user(
            [$targetTenant->id],
            Str::uuid()->toString(),
        );
        $sourceGuard = Double::for(StatefulGuard::class)->strict();
        $sourceGuard->expects('user')->returns($actor);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->with('landlord')->returns([
            'guard' => $sourceGuard,
            'provider' => 'staff',
            'users' => Double::for(UserProvider::class)->strict(),
        ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')
            ->returns($this->customerRole(session: $session));
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')
            ->returns(new SurfaceMatch('admin.example.com', $landlordRole));

        try {
            $this->service(
                $guards,
                $roles,
                $surfaces,
                Double::for(TenantOriginGenerator::class)->strict(),
            )->issue('tenant.example.com', $targetUser);
            $this->fail('Expected an unbound target role to be refused.');
        } catch (ImpersonationException $exception) {
            $this->assertStringContainsString(
                'must use an isolated session',
                $exception->getMessage(),
            );
        }

        $this->assertSame(0, ImpersonationToken::query()->count());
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
     * Assert impersonation can only be issued from the landlord surface.
     */
    public function testIssueRequiresResolvedLandlordSource(): void
    {
        $tenant = Tenant::factory()->create();
        $domain = $this->servingDomain($tenant, 'tenant.example.com');
        $this->establish($tenant, $this->customerRole(), $domain);
        $this->requestWithSession('https://tenant.example.com');
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->never();

        try {
            $this->service(
                $guards,
                $this->roleRegistry(),
                Double::for(SurfaceMatcher::class)->strict(),
                Double::for(TenantOriginGenerator::class)->strict(),
            )->issue(
                'other.example.com',
                $this->user([$tenant->id], Str::uuid()->toString()),
            );
            $this->fail('Expected the customer surface to refuse issuance.');
        } catch (ImpersonationException $exception) {
            $this->assertStringContainsString(
                'source must be the active landlord tenant resolved on the landlord surface',
                $exception->getMessage(),
            );
        }

        $this->assertSame(0, ImpersonationToken::query()->count());
    }

    /**
     * Assert a landlord frame cannot issue from another request host.
     */
    public function testIssueRequiresTheExactLandlordSurfaceHost(): void
    {
        $landlordRole = $this->landlordRole();
        $landlord = $this->establishLandlord($landlordRole);
        $this->requestWithSession('https://central.example.com/support');
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->never();
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('match')
            ->with('central.example.com')
            ->returns(null);

        try {
            $this->service(
                $guards,
                $this->roleRegistry(),
                $surfaces,
                Double::for(TenantOriginGenerator::class)->strict(),
            )->issue(
                'tenant.example.com',
                $this->user([$landlord->id], Str::uuid()->toString()),
            );
            $this->fail('Expected the non-landlord host to refuse issuance.');
        } catch (ImpersonationException $exception) {
            $this->assertStringContainsString(
                'resolved on the landlord surface',
                $exception->getMessage(),
            );
        }

        $this->assertSame(0, ImpersonationToken::query()->count());
    }

    public function testFailedLoginClearsTheImpersonationSession(): void
    {
        $tenant = Tenant::factory()->create();
        $domain = $this->servingDomain($tenant, 'tenant.example.com');
        $this->establish($tenant, $this->customerRole(), $domain);
        $request = $this->requestWithSession('https://tenant.example.com');
        $user = $this->user([$tenant->id], (string) Str::uuid7());
        $token = bin2hex(random_bytes(32));
        $row = ImpersonationToken::factory()->create([
            'token_hash' => hash('sha256', $token),
            'tenant_id' => $tenant->id,
            'target_host' => $domain->hostname,
            'target_guard' => 'web',
            'target_provider' => 'users',
            'user_id' => $user->id,
        ]);

        $guard = Double::for(StatefulGuard::class)->strict();
        $failure = new RuntimeException('Login listener failed.');
        $guard->expects('login')->resolves(function () use ($request, $row, $failure): never {
            $this->assertSame($row->id, $request->session()->get('_tenancy.impersonation.v1.token_id'));
            throw $failure;
        });
        $guard->expects('logoutCurrentDevice');
        $users = Double::for(UserProvider::class)->strict();
        $users->expects('retrieveById')->with($user->id)->returns($user);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->with('web', 'users')->returns(compact('guard', 'users') + ['provider' => 'users']);
        $service = $this->service($guards, $this->roleRegistry(), Double::for(SurfaceMatcher::class)->strict(), Double::for(TenantOriginGenerator::class)->strict());
        $previousSession = $request->session()->getId();

        try {
            $service->consume($request, $token);
            $this->fail('A failed login was reported as a successful impersonation.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
        $this->assertNull($service->current());
        $this->assertNotSame($previousSession, $request->session()->getId());
    }

    /**
     * Assert consume and end expose a typed marker and complete teardown.
     */
    public function testConsumesAndEndsImpersonationWithTypedContext(): void
    {
        $tenant = Tenant::factory()->create();
        $domain = $this->servingDomain($tenant, 'tenant.example.com');
        $targetRole = $this->customerRole();
        $this->establish($tenant, $targetRole, $domain);
        $request = $this->requestWithSession('https://tenant.example.com');
        $request->session()->regenerateToken();
        $initialToken = $request->session()->token();
        $token = bin2hex(random_bytes(32));
        $sourceActorId = Str::uuid()->toString();
        $targetUser = $this->user([$tenant->id], Str::uuid7()->toString());
        $row = ImpersonationToken::factory()->create([
            'token_hash' => hash('sha256', $token),
            'tenant_id' => $tenant->id,
            'source_actor_type' => 'staff',
            'source_actor_id' => $sourceActorId,
            'source_host' => 'admin.example.com',
            'target_host' => $domain->hostname,
            'target_guard' => 'web',
            'target_provider' => 'users',
            'user_id' => $targetUser->id,
            'return_path' => '/support/tickets/123',
        ]);
        $targetUser->setRememberToken('customer-remember-token');
        $users = Double::for(UserProvider::class)->strict();
        $guard = new SessionGuard('web', $users, $request->session(), $this->app);
        $guard->setCookieJar($this->app->make('cookie'));
        $users->expects('retrieveById')
            ->with($targetUser->id)
            ->returns($targetUser);
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')
            ->with('web', 'users')
            ->returns([
                'guard' => $guard,
                'provider' => 'users',
                'users' => $users,
            ]);
        $guards->expects('resolve')
            ->with('web')
            ->returns([
                'guard' => $guard,
                'provider' => 'users',
                'users' => $users,
            ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')
            ->with(DomainRole::LANDLORD_NAME)
            ->returns($this->landlordRole());
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('landlordHostname')
            ->returns('admin.example.com');
        $origins = Double::for(TenantOriginGenerator::class)->strict();
        $origins->expects('generate')
            ->with('admin.example.com', Argument::type(DomainRole::class))
            ->returns('https://admin.example.com');
        $events = $this->app->make(Dispatcher::class);
        $started = null;
        $ended = null;
        $events->listen(
            ImpersonationStarted::class,
            static function (ImpersonationStarted $event) use (&$started): void {
                $started = $event;
            },
        );
        $events->listen(
            ImpersonationEnded::class,
            static function (ImpersonationEnded $event) use (&$ended): void {
                $ended = $event;
            },
        );
        $service = $this->service(
            $guards,
            $roles,
            $surfaces,
            $origins,
            $events,
        );

        $consumeResponse = $service->consume($request, $token);
        $context = $service->current();

        $this->assertSame('tenant.example.com', parse_url(
            $consumeResponse->getTargetUrl(),
            PHP_URL_HOST,
        ));
        $this->assertNull(parse_url(
            $consumeResponse->getTargetUrl(),
            PHP_URL_PATH,
        ));
        $this->assertInstanceOf(ImpersonationContext::class, $context);
        $this->assertSame($sourceActorId, $context->sourceActorId);
        $this->assertSame($row->id, $context->tokenId);
        $this->assertInstanceOf(ImpersonationStarted::class, $started);
        $this->assertNotNull($row->fresh()?->consumed_at);
        $sessionId = $request->session()->getId();

        $endResponse = $service->end();

        $this->assertSame('customer-remember-token', $targetUser->getRememberToken());

        $this->assertSame(
            'https://admin.example.com/support/tickets/123',
            $endResponse->getTargetUrl(),
        );
        $this->assertNotSame($sessionId, $request->session()->getId());
        $this->assertNotSame($initialToken, $request->session()->token());
        $this->assertNull($service->current());
        $this->assertInstanceOf(ImpersonationEnded::class, $ended);
        $this->assertSame($row->id, $ended->tokenId);
    }

    /**
     * Assert a missing audit row cannot prevent fail-safe session termination.
     */
    #[DataProvider('unusableAuditRows')]
    public function testEndTerminatesWhenAuditStateCannotSupplyReturnPath(
        bool $invalidRow,
    ): void {
        $tenant = Tenant::factory()->create();
        $domain = $this->servingDomain($tenant, 'tenant.example.com');
        $this->establish($tenant, $this->customerRole(), $domain);
        $request = $this->requestWithSession('https://tenant.example.com');
        $tokenId = Str::uuid7()->toString();

        if ($invalidRow) {
            $row = ImpersonationToken::factory()->create([
                'tenant_id' => $tenant->id,
                'return_path' => '//evil.example',
            ]);
            $tokenId = $row->id;
        }

        $request->session()->put('_tenancy.impersonation.v1', [
            'source_actor_type' => 'staff',
            'source_actor_id' => Str::uuid()->toString(),
            'token_id' => $tokenId,
        ]);
        $request->session()->regenerateToken();
        $sessionId = $request->session()->getId();
        $csrfToken = $request->session()->token();
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->with('web')->returns(null);
        $roles = $this->roleRegistry();
        $roles->expects('get')
            ->with(DomainRole::LANDLORD_NAME)
            ->returns($this->landlordRole());
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('landlordHostname')
            ->returns('admin.example.com');
        $origins = Double::for(TenantOriginGenerator::class)->strict();
        $origins->expects('generate')
            ->returns('https://admin.example.com');
        $service = $this->service($guards, $roles, $surfaces, $origins);

        $response = $service->end();

        $this->assertSame(
            'https://admin.example.com/',
            $response->getTargetUrl(),
        );
        $this->assertNotSame($sessionId, $request->session()->getId());
        $this->assertNotSame($csrfToken, $request->session()->token());
        $this->assertNull($service->current());
    }

    /**
     * Provide audit-row states that cannot supply a return path.
     *
     * @return iterable<string, array{bool}>
     */
    public static function unusableAuditRows(): iterable
    {
        yield 'missing row' => [false];
        yield 'invalid return path' => [true];
    }

    /**
     * Assert guard hydration failure cannot prevent session termination.
     */
    public function testEndTerminatesWhenAColdSessionGuardCannotLoadItsUser(): void
    {
        $tenant = Tenant::factory()->create();
        $domain = $this->servingDomain($tenant, 'tenant.example.com');
        $this->establish($tenant, $this->customerRole(), $domain);
        $request = $this->requestWithSession('https://tenant.example.com');
        $row = ImpersonationToken::factory()->create([
            'tenant_id' => $tenant->id,
            'return_path' => '/support',
        ]);
        $request->session()->put('_tenancy.impersonation.v1', [
            'source_actor_type' => 'staff',
            'source_actor_id' => Str::uuid()->toString(),
            'token_id' => $row->id,
        ]);
        $request->session()->regenerateToken();
        $sessionId = $request->session()->getId();
        $csrfToken = $request->session()->token();
        $users = Double::for(UserProvider::class)->strict();
        $users->expects('retrieveById')
            ->with('user-id')
            ->throws(new RuntimeException('user provider unavailable'));
        $guard = new SessionGuard(
            'web',
            $users,
            $request->session(),
            $this->app,
        );
        $request->session()->put($guard->getName(), 'user-id');
        $guards = Double::for(StatefulGuardResolver::class)->strict();
        $guards->expects('resolve')->with('web')->returns([
            'guard' => $guard,
            'provider' => 'users',
            'users' => $users,
        ]);
        $roles = $this->roleRegistry();
        $roles->expects('get')->never();
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('landlordHostname')->never();
        $origins = Double::for(TenantOriginGenerator::class)->strict();
        $origins->expects('generate')->never();
        $ended = false;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            ImpersonationEnded::class,
            static function () use (&$ended): void {
                $ended = true;
            },
        );
        $service = $this->service(
            $guards,
            $roles,
            $surfaces,
            $origins,
            $events,
        );

        try {
            $service->end();
            $this->fail('Expected guard hydration to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('user provider unavailable', $exception->getMessage());
        }

        $this->assertNotSame($sessionId, $request->session()->getId());
        $this->assertNotSame($csrfToken, $request->session()->token());
        $this->assertFalse($request->session()->has($guard->getName()));
        $this->assertNull($service->current());
        $this->assertFalse($ended);
    }

    /**
     * Assert a wrong-host claim burns the token before validation.
     */
    #[Group('tenancy-security-invariant-handoff-token-discipline')]
    public function testClaimsBeforeHostValidationAndRejectsReplay(): void
    {
        $tenant = Tenant::factory()->create();
        $targetDomain = $this->servingDomain(
            $tenant,
            'tenant.example.com',
        );
        $wrongDomain = $this->servingDomain(
            $tenant,
            'other.example.com',
        );
        $this->establish($tenant, $this->customerRole(), $wrongDomain);
        $token = bin2hex(random_bytes(32));
        $row = ImpersonationToken::factory()->create([
            'token_hash' => hash('sha256', $token),
            'tenant_id' => $tenant->id,
            'target_host' => $targetDomain->hostname,
        ]);
        $reasons = [];
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            ImpersonationRejected::class,
            static function (ImpersonationRejected $event) use (&$reasons): void {
                $reasons[] = $event->reason;
            },
        );
        $service = $this->service(
            Double::for(StatefulGuardResolver::class)->strict(),
            $this->roleRegistry(),
            Double::for(SurfaceMatcher::class)->strict(),
            Double::for(TenantOriginGenerator::class)->strict(),
            $events,
        );

        try {
            $service->consume(
                Request::create('https://other.example.com'),
                $token,
            );
            $this->fail('Expected the wrong host to reject the token.');
        } catch (NotFoundHttpException) {
        }

        $this->assertNotNull($row->fresh()?->consumed_at);
        $this->establish($tenant, $this->customerRole(), $targetDomain);

        try {
            $service->consume(
                Request::create('https://tenant.example.com'),
                $token,
            );
            $this->fail('Expected the burned token to reject replay.');
        } catch (NotFoundHttpException) {
        }

        $this->assertSame(['host_mismatch', 'token_unavailable'], $reasons);
    }

    /**
     * Assert application-owned revocation prevents impersonation consumption.
     */
    public function testConsumeHonorsApplicationOwnedRevocation(): void
    {
        $tenant = Tenant::factory()->create();
        $domain = $this->servingDomain($tenant, 'tenant.example.com');
        $this->establish($tenant, $this->customerRole(), $domain);
        $token = bin2hex(random_bytes(32));
        ImpersonationToken::factory()->revoked()->create([
            'token_hash' => hash('sha256', $token),
            'tenant_id' => $tenant->id,
            'target_host' => $domain->hostname,
        ]);
        $reason = null;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            ImpersonationRejected::class,
            static function (ImpersonationRejected $event) use (&$reason): void {
                $reason = $event->reason;
            },
        );

        try {
            $this->service(
                Double::for(StatefulGuardResolver::class)->strict(),
                $this->roleRegistry(),
                Double::for(SurfaceMatcher::class)->strict(),
                Double::for(TenantOriginGenerator::class)->strict(),
                $events,
            )->consume(
                Request::create('https://tenant.example.com'),
                $token,
            );
            $this->fail('Expected the revoked token to be rejected.');
        } catch (NotFoundHttpException) {
        }

        $this->assertSame('token_unavailable', $reason);
    }

    /**
     * Assert every remaining post-claim validation failure burns the token.
     */
    #[DataProvider('postClaimRejections')]
    public function testRejectsEveryPostClaimFailure(
        string $failure,
        string $expectedReason,
    ): void {
        $targetTenant = Tenant::factory()->create();
        $targetDomain = $this->servingDomain(
            $targetTenant,
            'tenant.example.com',
        );
        $currentTenant = $targetTenant;
        $currentDomain = $targetDomain;

        if ($failure === 'tenant') {
            $currentTenant = Tenant::factory()->create();
            $currentDomain = $this->servingDomain(
                $currentTenant,
                'other.example.com',
            );
        }

        $currentRole = match ($failure) {
            'role_guard' => $this->customerRole(guard: 'members'),
            'role_session' => $this->customerRole(session: null),
            'role_session_shared' => $this->customerRole(
                session: 'platform',
            ),
            default => $this->customerRole(),
        };

        if ($failure === 'role_session_shared') {
            config(['tenancy.session.mode' => 'shared']);
        }

        $this->establish($currentTenant, $currentRole, $currentDomain);
        $token = bin2hex(random_bytes(32));
        $targetUser = $this->user(
            [$targetTenant->id],
            Str::uuid()->toString(),
        );
        $row = ImpersonationToken::factory()->create([
            'token_hash' => hash('sha256', $token),
            'tenant_id' => $targetTenant->id,
            'target_host' => $targetDomain->hostname,
            'target_guard' => 'web',
            'target_provider' => 'users',
            'user_id' => $targetUser->id,
        ]);
        $guards = Double::for(StatefulGuardResolver::class)->strict();

        if (in_array(
            $failure,
            [
                'tenant',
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
                ->with($targetUser->id)
                ->returns(
                    $failure === 'access'
                        ? $this->user([], $targetUser->id)
                        : null,
                );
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
            ImpersonationRejected::class,
            static function (ImpersonationRejected $event) use (&$reason): void {
                $reason = $event->reason;
            },
        );

        try {
            $this->service(
                $guards,
                $this->roleRegistry(),
                Double::for(SurfaceMatcher::class)->strict(),
                Double::for(TenantOriginGenerator::class)->strict(),
                $events,
            )->consume(
                Request::create("https://{$currentDomain->hostname}"),
                $token,
            );
            $this->fail("Expected {$failure} validation to reject the token.");
        } catch (NotFoundHttpException) {
        }

        $this->assertSame($expectedReason, $reason);
        $this->assertNotNull($row->fresh()?->consumed_at);
    }

    /**
     * Provide post-claim validation failures.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function postClaimRejections(): iterable
    {
        yield 'wrong tenant' => ['tenant', 'tenant_mismatch'];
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
    }

    /**
     * Assert the shipped route is named, host-neutral, and session-bound.
     */
    public function testShippedRouteOwnsItsSessionMiddleware(): void
    {
        require dirname(__DIR__, 2) . '/src/tenancy/routes/impersonation.php';

        $routes = $this->app->make(Router::class)->getRoutes();
        $routes->refreshNameLookups();
        $route = $routes->getByName(TenantImpersonation::ROUTE_NAME);

        $this->assertNotNull($route);
        $this->assertNull($route->getDomain());
        $this->assertSame(['tenancy.session'], $route->middleware());
        $this->assertSame(ConsumeImpersonation::class, $route->getActionName());
    }

    /**
     * Create a partially mocked role registry with real session policy.
     */
    protected function roleRegistry(): DomainRoleRegistry
    {
        return Double::for(new DomainRoleRegistry($this->app->make(Repository::class)))->passthru();
    }

    /**
     * Create the impersonation service.
     *
     * @param class-string<TenantImpersonation> $service
     */
    protected function service(
        StatefulGuardResolver $guards,
        DomainRoleRegistry $roles,
        SurfaceMatcher $surfaces,
        TenantOriginGenerator $origins,
        ?Dispatcher $events = null,
        string $service = TenantImpersonation::class,
    ): TenantImpersonation {
        return new $service(
            $this->app->make(TenancyManager::class),
            $this->app->make(TenantRepository::class),
            $this->app->make(DomainNormalizer::class),
            $roles,
            $surfaces,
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
     * Establish a domain-resolved customer frame.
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
     * Establish the landlord tenant and role.
     */
    protected function establishLandlord(DomainRole $role): Tenant
    {
        $landlord = $this->app->make(TenancyManager::class)->landlord();

        if (! $landlord instanceof Tenant) {
            throw new RuntimeException('The configured landlord is not the package tenant model.');
        }

        $this->app->make(TenancyManager::class)->setTenant($landlord);
        $this->app->make(TenancyManager::class)->setRole($role);

        return $landlord;
    }

    /**
     * Create and establish a request carrying a started session.
     */
    protected function requestWithSession(string $uri): Request
    {
        $request = Request::create($uri);
        $session = new Store('tenancy', new ArraySessionHandler(60));
        $session->start();
        $request->setHypervelSession($session);
        RequestContext::set($request);

        return $request;
    }

    /**
     * Register the named consume route.
     */
    protected function registerConsumeRoute(string $uri): void
    {
        $this->app->make(Router::class)
            ->get($uri, static fn (): string => 'consume')
            ->name(TenantImpersonation::ROUTE_NAME);
        $this->app->make(Router::class)
            ->getRoutes()
            ->refreshNameLookups();
    }

    /**
     * Create the landlord domain role.
     */
    protected function landlordRole(): DomainRole
    {
        return new DomainRole(
            name: DomainRole::LANDLORD_NAME,
            guard: 'landlord',
            requiresTenant: true,
            session: 'isolated',
            resolver: 'domain',
            port: null,
            onUnresolved: 'abort',
            canonicalDefault: DomainCanonicalBehavior::Serve,
        );
    }

    /**
     * Create a customer domain role.
     */
    protected function customerRole(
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
    protected function user(
        array $tenantKeys,
        string $id,
    ): ImpersonationUser {
        $user = new ImpersonationUser;
        $user->tenantKeys = $tenantKeys;
        $user->setRawAttributes(['id' => $id], true);

        return $user;
    }

    /**
     * Create an authenticatable with an arbitrary native identifier.
     *
     * @param list<string> $tenantKeys
     */
    protected function nativeUser(
        array $tenantKeys,
        int|string $id,
    ): NativeImpersonationUser {
        $user = new NativeImpersonationUser;
        $user->tenantKeys = $tenantKeys;
        $user->setRawAttributes(['id' => $id], true);

        return $user;
    }
}

class NativeImpersonationUser extends User implements HasTenantAccess
{
    public bool $incrementing = false;

    /** @var list<string> */
    public array $tenantKeys = [];

    /**
     * Get the primary key for the user.
     */
    public function getKey(): int|string
    {
        return $this->attributes['id'];
    }

    /**
     * Get the unique identifier for the user.
     */
    public function getAuthIdentifier(): int|string
    {
        return $this->attributes['id'];
    }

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

class ImpersonationDistinctActor extends User implements HasTenantAccess
{
    public bool $timestamps = false;

    protected ?string $table = 'impersonation_distinct_actors';

    /** @var list<string> */
    protected array $fillable = ['login_id'];

    /** @var list<string> */
    public array $tenantKeys = [];

    /**
     * Get the name of the unique identifier for the user.
     */
    public function getAuthIdentifierName(): string
    {
        return 'login_id';
    }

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

class ImpersonationUser extends User implements HasTenantAccess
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

class DenyingTenantImpersonation extends TenantImpersonation
{
    /**
     * Deny every otherwise valid test impersonation.
     */
    protected function authorize(
        Authenticatable $actor,
        Authenticatable&HasTenantAccess $target,
        TenantContract $tenant,
    ): bool {
        return false;
    }
}

class TrackingTenantImpersonation extends TenantImpersonation
{
    public bool $authorizationCalled = false;

    /**
     * Record whether application authorization was reached.
     */
    protected function authorize(
        Authenticatable $actor,
        Authenticatable&HasTenantAccess $target,
        TenantContract $tenant,
    ): bool {
        $this->authorizationCalled = true;

        return true;
    }
}
