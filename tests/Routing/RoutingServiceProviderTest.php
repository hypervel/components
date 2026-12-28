<?php

declare(strict_types=1);

namespace Hypervel\Tests\Routing;

use Hypervel\Context\RequestContext;
use Hypervel\Http\Request;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;

class RoutingServiceProviderTest extends TestCase
{
    public function testUrlGeneratorUsesRequestSchemeWhenForceHttpsIsDisabled(): void
    {
        $this->app->instance('request', Request::create('http://example.com/'));

        $this->assertSame('http://example.com/foo', $this->app->make('url')->to('foo'));
    }

    public function testUrlGeneratorRequiresForceHttpsConfiguration(): void
    {
        $app = config()->array('app');
        unset($app['force_https']);
        config(['app' => $app]);

        $this->app->instance('request', Request::create('http://example.com/'));

        $this->expectExceptionObject(new InvalidArgumentException(
            'Configuration value for key [app.force_https] must be a boolean, NULL given.'
        ));

        $this->app->make('url');
    }

    #[WithConfig('app.force_https', true)]
    public function testUrlGeneratorForcesHttpsWhenConfigured(): void
    {
        $this->app->instance('request', Request::create('http://example.com/'));

        $this->assertSame('https://example.com/foo', $this->app->make('url')->to('foo'));
    }

    #[WithConfig('app.url', 'https://app.example')]
    public function testFirstRequestDoesNotBecomeTheUrlGeneratorFallback(): void
    {
        RequestContext::set(Request::create('https://tenant.example/orders'));
        $url = $this->app->make('url');
        $this->assertSame('https://tenant.example/foo', $url->to('foo'));

        RequestContext::forget();
        $this->assertSame('https://app.example/foo', $url->to('foo'));
    }

    public function testRebindingTheContainerRequestDoesNotMutateTheUrlGeneratorFallbackRequest(): void
    {
        $original = Request::create('http://original.example/');
        $replacement = Request::create('https://replacement.example/');
        $this->app->instance('request', $original);

        $url = $this->app->make('url');

        $this->app->instance('request', $replacement);

        $this->assertSame($original, $url->getRequest());
    }
}
