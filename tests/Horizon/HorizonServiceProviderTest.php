<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Doctor\Support\RedisConnections;
use Hypervel\Horizon\Horizon;
use Hypervel\Http\Middleware\TrustProxies;
use Hypervel\Http\Request;
use Hypervel\Sentinel\Http\Middleware\SentinelMiddleware;

use function is_file;

class HorizonServiceProviderTest extends TestCase
{
    /**
     * Define the test environment.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set('horizon.middleware', ['web', 'auth']);
    }

    public function testPublishesHorizonConfiguration(): void
    {
        $path = $this->app->configPath('horizon.php');
        $this->assertFileDoesNotExist($path);
        try {
            $this->artisan('vendor:publish', ['--tag' => 'horizon-config'])->assertSuccessful();
            $this->assertFileEquals(__DIR__ . '/../../src/horizon/config/horizon.php', $path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testDefaultAuthorizationOnlyAllowsLocalAccess(): void
    {
        $request = Request::create('/horizon');
        $this->assertFalse(Horizon::check($request));
        $this->app->instance('env', 'local');
        $this->assertTrue(Horizon::check($request));
    }

    public function testDoctorChecksTheReservedHorizonConnection(): void
    {
        $this->assertContains('horizon', $this->app->make(RedisConnections::class)->names());
    }

    public function testDashboardRoutesRunSentinelBeforeTheConfiguredMiddleware(): void
    {
        $this->assertSame(
            [SentinelMiddleware::class . ':horizon', 'web', 'auth'],
            $this->app->make('router')->getMiddlewareGroups()['horizon'],
        );
    }

    public function testLocalDashboardRejectsRequestsForwardedForPublicIps(): void
    {
        $this->app->instance('env', 'local');
        TrustProxies::at('*');

        $this->withHeaders(['X-Forwarded-For' => '202.168.65.217'])
            ->get('/horizon')
            ->assertUnauthorized();
    }
}
