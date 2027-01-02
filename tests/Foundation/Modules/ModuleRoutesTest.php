<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Modules;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Configuration\Routing;
use Hypervel\Routing\Router;
use Hypervel\Support\Facades\Route;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Foundation\Modules\Concerns\UsesFixtureModules;

use function file_put_contents;

class ModuleRoutesTest extends TestCase
{
    use UsesFixtureModules;

    /**
     * Give the application a catch-all route.
     */
    protected function useApplicationCatchAllRoute(ApplicationContract $app): void
    {
        $app->make(Routing::class)->configure(static function (Router $router): void {
            $router->any('{path}', fn () => 'application')->where('path', '.*');
        });
    }

    /**
     * Treat the application's routes as cached.
     */
    protected function useCachedRoutes(ApplicationContract $app): void
    {
        $path = $app->getCachedRoutesPath();
        file_put_contents($path, '<?php');
        $this->beforeApplicationDestroyed(static fn () => unlink($path));
    }

    /**
     * Use a custom prefix for the application's API routes.
     */
    protected function useCustomApiPrefix(ApplicationContract $app): void
    {
        $app->make(Routing::class)->configure(null, 'v1');
    }

    public function testWebRoutesUseTheWebMiddlewareGroup(): void
    {
        $this->get('blog')->assertOk()->assertContent('blog home');

        $this->assertSame(['web'], Route::getRoutes()->getByName('blog.home')->gatherMiddleware());
        $this->assertSame('blog', Route::getRoutes()->getByName('blog.home')->getAction('_module'));
    }

    public function testApiRoutesUseTheApiMiddlewareGroupAndPrefix(): void
    {
        $this->getJson('api/blog/posts')->assertOk()->assertExactJson(['posts' => []]);

        $this->assertSame(['api'], Route::getRoutes()->getByName('blog.api.posts.index')->gatherMiddleware());
        $this->assertSame('blog', Route::getRoutes()->getByName('blog.api.posts.index')->getAction('_module'));
    }

    #[DefineEnvironment('useCustomApiPrefix')]
    public function testApiRoutesUseTheApplicationsApiPrefix(): void
    {
        $this->getJson('v1/blog/posts')->assertOk();
        $this->getJson('api/blog/posts')->assertNotFound();
    }

    #[DefineEnvironment('useApplicationCatchAllRoute')]
    public function testModuleRoutesMatchBeforeAnApplicationCatchAllRoute(): void
    {
        $this->get('blog')->assertOk()->assertContent('blog home');
        $this->get('api/blog/posts')->assertOk()->assertExactJson(['posts' => []]);
        $this->get('about')->assertOk()->assertContent('application');
    }

    public function testRoutePatternsRegisteredByProvidersApply(): void
    {
        $this->get('blog/posts/12')->assertOk()->assertContent('post 12');
        $this->get('blog/posts/latest')->assertNotFound();
    }

    #[WithConfig('modules.disabled', ['reports'])]
    public function testDisabledModuleHasNoRoutes(): void
    {
        $this->assertFalse(Route::has('reports.home'));
        $this->assertTrue(Route::has('billing.home'));
    }

    #[DefineEnvironment('useCachedRoutes')]
    public function testRouteFilesAreNotLoadedOnTopOfCachedRoutes(): void
    {
        $this->assertCount(0, Route::getRoutes());
    }
}
