<?php

declare(strict_types=1);

namespace Hypervel\Tests\Reverb\Servers\Hypervel;

use Hypervel\Contracts\Http\Kernel as HttpKernel;
use Hypervel\Reverb\Servers\Hypervel\ReverbRouter;
use Hypervel\Reverb\Servers\Hypervel\WebSocketServer;
use Hypervel\Tests\Reverb\TestCase;
use ReflectionMethod;

class RouteIsolationTest extends TestCase
{
    public function testReverbRouterRejectsNonReverbPaths(): void
    {
        // Register a route on the global Router (simulates an app route)
        $this->app->make('router')->get('/api/users', fn () => 'app response');

        // Dispatch through the Reverb Router — should 404
        $response = $this->reverbGet('/api/users');

        $response->assertNotFound();
    }

    public function testReverbRouterServesReverbRoutes(): void
    {
        $response = $this->reverbGet('/up');

        $response->assertOk();
        $this->assertSame('{"health":"OK"}', $response->getContent());
    }

    public function testWebSocketServerUsesReverbRouter(): void
    {
        $wsServer = $this->app->make(WebSocketServer::class);

        // Use reflection to call the protected getRouter() method
        $method = new ReflectionMethod($wsServer, 'getRouter');

        $router = $method->invoke($wsServer);

        $this->assertInstanceOf(ReverbRouter::class, $router);
    }

    public function testWebSocketServerRunsNoApplicationGlobalMiddleware(): void
    {
        $wsServer = $this->app->make(WebSocketServer::class);

        $method = new ReflectionMethod($wsServer, 'getGlobalMiddleware');

        $this->assertNotEmpty($this->app->make(HttpKernel::class)->getGlobalMiddleware());
        $this->assertSame([], $method->invoke($wsServer));
    }
}
