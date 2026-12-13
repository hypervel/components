<?php

declare(strict_types=1);

namespace Hypervel\Tests\Inertia;

use Hypervel\Container\Container;
use Hypervel\Contracts\Http\Kernel as HttpKernelContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Http\Request;
use Hypervel\Inertia\ComponentNotFoundException;
use Hypervel\Inertia\Inertia;
use Hypervel\Inertia\InertiaServiceProvider;
use Hypervel\Inertia\Middleware\EnsureDeferredCallbacksRun;
use Hypervel\Inertia\Middleware\EnsureGetOnRedirect;
use Hypervel\Inertia\Ssr\Gateway;
use Hypervel\Inertia\Ssr\HttpGateway;
use Hypervel\RateLimiter\Limit;
use Hypervel\Support\Facades\Blade;
use Hypervel\Support\Facades\Facade;
use Hypervel\Support\Facades\RateLimiter;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use Hypervel\Tests\Inertia\Fixtures\ExampleMiddleware;
use Hypervel\View\Compilers\BladeCompiler;
use Hypervel\View\ViewFinderInterface;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

use function base64_encode;
use function random_bytes;
use function range;
use function sys_get_temp_dir;

class InertiaServiceProviderTest extends TestCase
{
    use VerifiesDoubles;

    public function testBladeDirectiveIsRegistered(): void
    {
        $this->assertArrayHasKey('inertia', Blade::getCustomDirectives());
    }

    public function testBladeComponentNamespaceIsRegisteredOnTheResolvedCompiler(): void
    {
        $otherCompiler = new BladeCompiler($this->app->make('files'), sys_get_temp_dir());

        $otherContainer = new Container;
        $otherContainer->instance('blade.compiler', $otherCompiler);

        $facadeApplication = Facade::getFacadeApplication();

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($otherContainer);

        try {
            $this->app->forgetInstance('blade.compiler');

            $compiler = $this->app->make('blade.compiler');
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($facadeApplication);
        }

        $this->assertArrayHasKey('inertia', $compiler->getClassComponentNamespaces());
        $this->assertArrayNotHasKey('inertia', $otherCompiler->getClassComponentNamespaces());
    }

    public function testRequestMacroIsRegistered(): void
    {
        $request = Request::create('/user/123', 'GET');

        $this->assertFalse($request->inertia());

        $request->headers->add(['X-Inertia' => 'true']);

        $this->assertTrue($request->inertia());
    }

    public function testRouteMacroIsRegistered(): void
    {
        $route = Route::inertia('/', 'User/Edit', ['user' => ['name' => 'Jonathan']]);
        $routes = Route::getRoutes();

        $this->assertNotEmpty($routes->getRoutes());

        $inertiaRoute = collect($routes->getRoutes())->first(fn ($route) => $route->uri === '/');

        $this->assertEquals($route, $inertiaRoute);
        $this->assertEquals(['GET', 'HEAD'], $inertiaRoute->methods);
        $this->assertEquals('/', $inertiaRoute->uri);
        $this->assertEquals(['uses' => '\Hypervel\Inertia\Controller@__invoke', 'controller' => '\Hypervel\Inertia\Controller'], $inertiaRoute->action);
        $this->assertEquals(['component' => 'User/Edit', 'props' => ['user' => ['name' => 'Jonathan']]], $inertiaRoute->defaults);
    }

    public function testEnsureGetOnRedirectMiddlewareIsRegisteredGlobally(): void
    {
        $kernel = $this->app->make(HttpKernelContract::class);

        $this->assertTrue($kernel->hasMiddleware(EnsureGetOnRedirect::class));
    }

    public function testDeferredCallbacksMiddlewareWrapsTheGlobalMiddlewareStack(): void
    {
        $kernel = $this->app->make(HttpKernelContract::class);

        $this->assertTrue($kernel->hasMiddleware(EnsureDeferredCallbacksRun::class));
        $this->assertSame(EnsureDeferredCallbacksRun::class, $kernel->getGlobalMiddleware()[0]);
    }

    public function testGatewayContractResolvesTheConcreteWorkerInstance(): void
    {
        $this->assertSame(
            $this->app->make(HttpGateway::class),
            $this->app->make(Gateway::class),
        );
    }

    public function testInertiaViewFinderIsSharedAndCanBeRebound(): void
    {
        $finder = $this->app->make('inertia.view-finder');

        $this->assertSame($finder, $this->app->make('inertia.view-finder'));

        $replacement = Double::for(ViewFinderInterface::class)->strict();
        $this->app->bind('inertia.view-finder', fn () => $replacement);

        $this->assertSame($replacement, $this->app->make('inertia.view-finder'));
    }

    public function testInertiaViewFinderReusesSuccessfulLookupsWithConfiguredPathsAndExtensions(): void
    {
        config()->set('inertia.pages.paths', ['/inertia-pages']);
        config()->set('inertia.pages.extensions', ['vue']);

        $files = Double::for(Filesystem::class)->strict();
        $files->expects('exists')->with('/inertia-pages/Dashboard.vue')->returns(true);
        $this->app->instance('files', $files);

        $finder = $this->app->make('inertia.view-finder');

        $this->assertSame('/inertia-pages/Dashboard.vue', $finder->find('Dashboard'));
        $this->assertSame('/inertia-pages/Dashboard.vue', $finder->find('Dashboard'));
    }

    public function testInertiaViewFinderDoesNotCacheMisses(): void
    {
        config()->set('inertia.pages.paths', ['/inertia-pages']);
        config()->set('inertia.pages.extensions', ['vue']);

        $files = Double::for(Filesystem::class)->strict();
        $files->expects('exists')->times(2)->with('/inertia-pages/Missing.vue')->returns(false);
        $this->app->instance('files', $files);

        $finder = $this->app->make('inertia.view-finder');

        foreach (range(1, 2) as $_) {
            try {
                $finder->find('Missing');
                $this->fail('Expected the missing component lookup to fail.');
            } catch (InvalidArgumentException) {
                // A failed lookup must query the filesystem again next time.
            }
        }
    }

    public function testRedirectMiddlewareRegistersThroughTheKernelContract(): void
    {
        $kernel = Double::for(HttpKernelContract::class)->strict();
        $kernel->expects('pushMiddleware')
            ->with(EnsureGetOnRedirect::class);
        $kernel->expects('prependMiddleware')
            ->with(EnsureDeferredCallbacksRun::class);
        $this->app->instance(HttpKernelContract::class, $kernel);

        (new InspectableInertiaServiceProvider($this->app))
            ->registerRedirectMiddlewareForTest();
    }

    public function testRedirectResponseFromRateLimiterIsConvertedTo303(): void
    {
        RateLimiter::for('api', fn () => Limit::perMinute(1)->response(fn () => back()));

        // Needed for the web middleware
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);

        Route::middleware(['web', ExampleMiddleware::class, 'throttle:api'])
            ->delete('/foo', fn () => 'ok');

        $this
            ->from('/bar')
            ->delete('/foo', [], ['X-Inertia' => 'true'])
            ->assertOk();

        $this
            ->from('/bar')
            ->delete('/foo', [], ['X-Inertia' => 'true'])
            ->assertRedirect('/bar')
            ->assertStatus(303);
    }

    public function testRedirectsFromQueryRequestsOutsideTheInertiaMiddlewareAreConvertedTo303(): void
    {
        Route::match(['QUERY'], '/foo', fn () => redirect('/bar'));

        $this->json('QUERY', '/foo', ['search' => 'foo'], ['X-Inertia' => 'true'])
            ->assertRedirect('/bar')
            ->assertStatus(303);
    }

    public function testRegistersEnabledModulePagesOnInertiaViewFinder(): void
    {
        config()->set('inertia.pages.ensure_pages_exist', true);
        config()->set('inertia.pages.extensions', ['tsx']);

        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog', 'reports']));
        $this->app->forgetInstance('inertia.view-finder');
        (new InspectableInertiaServiceProvider($this->app))->registerModulePagesForTest();

        Inertia::render('blog::posts/index');

        $this->assertSame(
            ModuleFixtures::path('blog', 'resources/js/pages/posts/index.tsx'),
            $this->app->make('inertia.view-finder')->find('blog::posts/index'),
        );
    }

    public function testDoesNotRegisterDisabledModulePagesOnInertiaViewFinder(): void
    {
        config()->set('inertia.pages.ensure_pages_exist', true);
        config()->set('inertia.pages.extensions', ['tsx']);

        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog'], disabled: ['blog']));
        $this->app->forgetInstance('inertia.view-finder');
        (new InspectableInertiaServiceProvider($this->app))->registerModulePagesForTest();

        $this->expectException(ComponentNotFoundException::class);

        Inertia::render('blog::posts/index');
    }
}

class InspectableInertiaServiceProvider extends InertiaServiceProvider
{
    /**
     * Register redirect middleware for inspection.
     */
    public function registerRedirectMiddlewareForTest(): void
    {
        $this->registerRedirectMiddleware();
    }

    /**
     * Register module page namespaces for inspection.
     */
    public function registerModulePagesForTest(): void
    {
        $this->registerModulePages();
    }
}
