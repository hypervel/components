<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Exceptions\ThrottleRequestsException;
use Hypervel\Http\Request;
use Hypervel\Queue\Middleware\RateLimited;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Routing\Middleware\ThrottleRequests;
use Hypervel\Routing\Route;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use PHPUnit\Framework\Attributes\Group;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

use function is_string;
use function ucfirst;

class TenantRateLimiterTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Define the test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('rate-limiter.default', 'worker-array');
        $app->make(RateLimiter::class)->resolveKeyScopeUsing(
            static function (): ?string {
                $scope = CoroutineContext::get('tenancy.testing.rate_limiter_scope');

                return is_string($scope) ? $scope : null;
            },
        );
    }

    /**
     * Assert named rate limits partition by tenant unless marked global.
     */
    #[Group('tenancy-security-invariant-limit-and-lease-partitioning')]
    public function testNamedRateLimitsAreAutomaticallyTenantScoped(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $limiter = $this->app->make(RateLimiter::class)->store();
        $limit = Limit::perMinute(1)->by('user-1');

        $tenancy->setTenant($first);

        $this->assertTrue($limiter->consume($limit, 'uploads')->allowed());
        $this->assertTrue($limiter->inspect($limit, 'uploads')->denied());

        $tenancy->setTenant($second);

        $this->assertTrue($limiter->consume($limit, 'uploads')->allowed());
        $this->assertTrue($limiter->inspect($limit, 'uploads')->denied());

        $tenancy->setTenant($first);
        $this->assertTrue($limiter->clear($limit, 'uploads'));
        $this->assertTrue($limiter->inspect($limit, 'uploads')->allowed());

        $tenancy->setTenant($second);
        $this->assertTrue($limiter->inspect($limit, 'uploads')->denied());

        $tenancy->forgetTenant();

        $this->assertTrue($limiter->consume($limit, 'uploads')->allowed());
        $this->assertTrue($limiter->inspect($limit, 'uploads')->denied());

        $global = Limit::perMinute(1)->by('network')->globally();

        $tenancy->setTenant($first);

        $this->assertTrue($limiter->consume($global, 'uploads')->allowed());

        $tenancy->setTenant($second);

        $this->assertTrue($limiter->inspect($global, 'uploads')->denied());
    }

    /**
     * Assert tenant scope composes with an application-provided scope.
     */
    #[Group('tenancy-security-invariant-limit-and-lease-partitioning')]
    public function testTenantScopeComposesWithApplicationScope(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $limiter = $this->app->make(RateLimiter::class)->store();
        $limit = Limit::perMinute(1)->by('user-1');

        $tenancy->setTenant($first);
        CoroutineContext::set('tenancy.testing.rate_limiter_scope', 'workspace:1');

        $this->assertTrue($limiter->consume($limit, 'uploads')->allowed());

        CoroutineContext::set('tenancy.testing.rate_limiter_scope', 'workspace:2');

        $this->assertTrue($limiter->consume($limit, 'uploads')->allowed());

        CoroutineContext::set('tenancy.testing.rate_limiter_scope', 'workspace:1');

        $this->assertTrue($limiter->inspect($limit, 'uploads')->denied());

        $tenancy->setTenant($second);

        $this->assertTrue($limiter->consume($limit, 'uploads')->allowed());
        $this->assertTrue($limiter->inspect($limit, 'uploads')->denied());
    }

    /**
     * Assert HTTP and queue middleware share each tenant's named partition.
     */
    #[Group('tenancy-security-invariant-limit-and-lease-partitioning')]
    public function testHttpAndQueueRateLimitsAreIsolatedByTenant(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $manager = $this->app->make(RateLimiter::class);
        $limit = Limit::perMinute(2)->by('user-1');
        $manager->for('uploads', static fn (): Limit => $limit);
        $http = new ThrottleRequests($manager);
        $queue = new RateLimited('uploads');

        foreach ([$first, $second] as $tenant) {
            $tenancy->setTenant($tenant);

            $response = $http->handle(
                Request::create('/uploads'),
                static fn (): Response => new Response('ok'),
                'uploads',
            );

            $this->assertSame('ok', $response->getContent());
            $this->assertNull(
                $queue->handle(new stdClass, static fn (): null => null),
            );
            $this->assertTrue(
                $manager->store()->inspect($limit, 'uploads')->denied(),
            );
        }
    }

    /**
     * Assert unnamed HTTP throttles remain shared across tenant frames.
     */
    #[Group('tenancy-security-invariant-limit-and-lease-partitioning')]
    public function testUnnamedHttpRateLimitIsSharedAcrossTenantFrames(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        $http = new ThrottleRequests($this->app->make(RateLimiter::class));
        $request = Request::create(
            '/uploads',
            server: ['REMOTE_ADDR' => '127.0.0.1'],
        );
        $route = new Route(
            ['GET'],
            '/uploads',
            ['uses' => static fn (): null => null],
        );
        $request->setRouteResolver(static fn (): Route => $route);

        $tenancy->setTenant($first);

        $response = $http->handle(
            $request,
            static fn (): Response => new Response('ok'),
            1,
            1,
        );

        $this->assertSame('ok', $response->getContent());

        $tenancy->setTenant($second);

        $this->expectException(ThrottleRequestsException::class);

        $http->handle(
            $request,
            static fn (): Response => new Response('ok'),
            1,
            1,
        );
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
