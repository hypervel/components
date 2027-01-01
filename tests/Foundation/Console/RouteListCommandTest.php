<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Console;

use Hypervel\Console\Application;
use Hypervel\Contracts\Routing\ResponseFactory;
use Hypervel\Events\Dispatcher;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application as FoundationApplication;
use Hypervel\Foundation\Console\RouteListCommand;
use Hypervel\Foundation\Http\Kernel;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Routing\Router;
use Hypervel\Support\Facades\Facade;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Http\Controllers\PostController;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

use function array_column;
use function array_filter;
use function array_values;
use function explode;
use function json_decode;
use function mb_strwidth;
use function str_contains;
use function str_repeat;
use function trim;

class RouteListCommandTest extends TestCase
{
    use VerifiesDoubles;

    protected Application $consoleApp;

    protected Router $router;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->consoleApp = new Application(
            $hypervel = new FoundationApplication(__DIR__),
            new Dispatcher($hypervel),
            'testing',
        );

        $router = $this->router = new Router(new Dispatcher($hypervel));

        $kernel = new class($hypervel, $router) extends Kernel {
            protected array $middlewareGroups = [
                'web' => ['Middleware 1', 'Middleware 2', 'Middleware 5'],
                'auth' => ['Middleware 3', 'Middleware 4'],
            ];

            protected array $middlewarePriority = [
                'Middleware 1',
                'Middleware 4',
                'Middleware 2',
                'Middleware 3',
            ];
        };

        $kernel->prependToMiddlewarePriority('Middleware 5');

        $hypervel->instance(Kernel::class, $kernel);

        $router->get('/example', function (): string {
            return 'Hello World';
        })->middleware('exampleMiddleware');

        $router->get('/sub-example', function (): string {
            return 'Hello World';
        })->domain('sub')
            ->middleware('exampleMiddleware');

        $router->get('/example-group', function (): string {
            return 'Hello Group';
        })->middleware(['web', 'auth']);

        $command = new RouteListCommand($router);
        $command->setHypervel($hypervel);

        $this->consoleApp->addCommands([$command]);
    }

    #[DataProvider('outputDecoration')]
    public function testJsonOutputPreservesLiteralRouteNames(bool $decorated): void
    {
        $name = '<info>Route\name</info> \<error>literal</error>';
        $this->router->get('/literal-name', fn (): string => 'ok')->name($name);
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, $decorated);

        $this->consoleApp->call('route:list', ['--json' => true, '--path' => 'literal-name'], $output);

        $routes = json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($name, $routes[0]['name']);
    }

    /**
     * Provide terminal and redirected output modes.
     */
    public static function outputDecoration(): array
    {
        return [[false], [true]];
    }

    public function testNoMiddlewareIfNotVerbose(): void
    {
        $this->consoleApp->call('route:list');
        $output = $this->consoleApp->output();

        $this->assertStringNotContainsString('exampleMiddleware', $output);
    }

    public function testSortRouteListAsc(): void
    {
        $this->consoleApp->call('route:list', ['--json' => true, '--sort' => 'domain,uri']);
        $output = $this->consoleApp->output();

        $routes = json_decode($output, true);

        $this->assertCount(3, $routes);
        $this->assertSame('example', $routes[0]['uri']);
        $this->assertSame('example-group', $routes[1]['uri']);
        $this->assertSame('sub-example', $routes[2]['uri']);

        foreach ($routes as $route) {
            $this->assertArrayHasKey('path', $route);
            $this->assertStringContainsString('RouteListCommandTest.php:', $route['path']);
        }
    }

    public function testSortRouteListDesc(): void
    {
        $this->consoleApp->call('route:list', ['--json' => true, '--sort' => 'domain,uri', '--reverse' => true]);
        $output = $this->consoleApp->output();

        $routes = json_decode($output, true);

        $this->assertCount(3, $routes);
        $this->assertSame('sub-example', $routes[0]['uri']);
        $this->assertSame('example-group', $routes[1]['uri']);
        $this->assertSame('example', $routes[2]['uri']);

        foreach ($routes as $route) {
            $this->assertArrayHasKey('path', $route);
            $this->assertStringContainsString('RouteListCommandTest.php:', $route['path']);
        }
    }

    public function testSortRouteListDefault(): void
    {
        $this->consoleApp->call('route:list', ['--json' => true]);
        $output = $this->consoleApp->output();

        $routes = json_decode($output, true);

        $this->assertCount(3, $routes);
        $this->assertSame('example', $routes[0]['uri']);
        $this->assertSame('example-group', $routes[1]['uri']);
        $this->assertSame('sub-example', $routes[2]['uri']);

        foreach ($routes as $route) {
            $this->assertArrayHasKey('path', $route);
            $this->assertStringContainsString('RouteListCommandTest.php:', $route['path']);
        }
    }

    public function testSortRouteListPrecedence(): void
    {
        $this->consoleApp->call('route:list', ['--json' => true, '--sort' => 'definition']);
        $output = $this->consoleApp->output();

        $routes = json_decode($output, true);

        $this->assertCount(3, $routes);
        $this->assertSame('sub-example', $routes[0]['uri']);
        $this->assertSame('example', $routes[1]['uri']);
        $this->assertSame('example-group', $routes[2]['uri']);

        foreach ($routes as $route) {
            $this->assertArrayHasKey('path', $route);
            $this->assertStringContainsString('RouteListCommandTest.php:', $route['path']);
        }
    }

    public function testMiddlewareGroupsAssignmentInCli(): void
    {
        $this->consoleApp->call('route:list', ['-v' => true]);
        $output = $this->consoleApp->output();

        $this->assertStringContainsString('exampleMiddleware', $output);
        $this->assertStringContainsString('web', $output);
        $this->assertStringContainsString('auth', $output);

        $this->assertStringNotContainsString('Middleware 1', $output);
        $this->assertStringNotContainsString('Middleware 2', $output);
        $this->assertStringNotContainsString('Middleware 3', $output);
        $this->assertStringNotContainsString('Middleware 4', $output);
        $this->assertStringNotContainsString('Middleware 5', $output);
    }

    public function testMiddlewareGroupsExpandInCliIfVeryVerbose(): void
    {
        $this->consoleApp->call('route:list', ['-vv' => true]);
        $output = $this->consoleApp->output();

        $this->assertStringContainsString('exampleMiddleware', $output);
        $this->assertStringContainsString('Middleware 1', $output);
        $this->assertStringContainsString('Middleware 2', $output);
        $this->assertStringContainsString('Middleware 3', $output);
        $this->assertStringContainsString('Middleware 4', $output);
        $this->assertStringContainsString('Middleware 5', $output);

        $this->assertStringNotContainsString('web', $output);
        $this->assertStringNotContainsString('auth', $output);
    }

    public function testMiddlewareGroupsAssignmentInJson(): void
    {
        $this->consoleApp->call('route:list', ['--json' => true, '-v' => true]);
        $output = $this->consoleApp->output();

        $this->assertStringContainsString('exampleMiddleware', $output);
        $this->assertStringContainsString('web', $output);
        $this->assertStringContainsString('auth', $output);

        $this->assertStringNotContainsString('Middleware 1', $output);
        $this->assertStringNotContainsString('Middleware 2', $output);
        $this->assertStringNotContainsString('Middleware 3', $output);
        $this->assertStringNotContainsString('Middleware 4', $output);
        $this->assertStringNotContainsString('Middleware 5', $output);
    }

    public function testMiddlewareGroupsExpandInJsonIfVeryVerbose(): void
    {
        $this->consoleApp->call('route:list', ['--json' => true, '-vv' => true]);
        $output = $this->consoleApp->output();

        $this->assertStringContainsString('exampleMiddleware', $output);
        $this->assertStringContainsString('Middleware 1', $output);
        $this->assertStringContainsString('Middleware 2', $output);
        $this->assertStringContainsString('Middleware 3', $output);
        $this->assertStringContainsString('Middleware 4', $output);
        $this->assertStringContainsString('Middleware 5', $output);

        $this->assertStringNotContainsString('web', $output);
        $this->assertStringNotContainsString('auth', $output);
    }

    public function testMiddlewareGroupsExpandCorrectlySortedIfVeryVerbose(): void
    {
        $this->consoleApp->call('route:list', ['--json' => true, '-vv' => true]);
        $output = $this->consoleApp->output();

        $routes = json_decode($output, true);

        $this->assertCount(3, $routes);
        $this->assertSame('example', $routes[0]['uri']);
        $this->assertSame(['exampleMiddleware'], $routes[0]['middleware']);
        $this->assertSame('example-group', $routes[1]['uri']);
        $this->assertSame(['Middleware 5', 'Middleware 1', 'Middleware 4', 'Middleware 2', 'Middleware 3'], $routes[1]['middleware']);
        $this->assertSame('sub-example', $routes[2]['uri']);
        $this->assertSame(['exampleMiddleware'], $routes[2]['middleware']);
    }

    public function testFilterByMiddleware(): void
    {
        $this->consoleApp->call('route:list', ['--json' => true, '-v' => true, '--middleware' => 'auth']);
        $output = $this->consoleApp->output();

        $routes = json_decode($output, true);

        $this->assertCount(1, $routes);
        $this->assertSame('example-group', $routes[0]['uri']);
        $this->assertSame(['web', 'auth'], $routes[0]['middleware']);
        $this->assertStringContainsString('RouteListCommandTest.php:', $routes[0]['path']);
    }

    public function testScopedResourceRoutesOnlyShowCustomBindingFields(): void
    {
        $this->router->resource('users.posts', RouteListCommandTestController::class)
            ->only(['show'])
            ->scoped(['post' => 'slug']);
        $this->router->get('users/by-slug/{post:slug?}', fn () => '');

        $this->consoleApp->call('route:list', ['--json' => true, '--path' => 'users']);
        $routes = json_decode($this->consoleApp->output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertEqualsCanonicalizing(['users/{user}/posts/{post:slug}', 'users/by-slug/{post:slug?}'], array_column($routes, 'uri'));
    }

    public function testJsonOutputIsEmptyArrayWhenNoRoutesMatch(): void
    {
        $this->consoleApp->call('route:list', ['--json' => true, '--path' => 'missing']);

        $this->assertSame('[]', trim($this->consoleApp->output()));
    }

    public function testJsonOutputIsEmptyArrayWhenApplicationHasNoRoutes(): void
    {
        $hypervel = new FoundationApplication(__DIR__);
        $router = new Router(new Dispatcher($hypervel));

        $hypervel->instance(Kernel::class, new Kernel($hypervel, $router));

        $command = new RouteListCommand($router);
        $command->setHypervel($hypervel);

        $consoleApp = new Application(
            $hypervel,
            new Dispatcher($hypervel),
            'testing',
        );
        $consoleApp->addCommands([$command]);
        $consoleApp->call('route:list', ['--json' => true]);

        $this->assertSame('[]', trim($consoleApp->output()));
    }

    public function testClosureRouteShowsPathInCli(): void
    {
        RouteListCommand::resolveTerminalWidthUsing(static fn (): int => 200);

        $this->consoleApp->call('route:list');
        $output = $this->consoleApp->output();

        $this->assertStringContainsString('RouteListCommandTest.php:', $output);

        RouteListCommand::resolveTerminalWidthUsing(null);
    }

    public function testNarrowTerminalAlignsMethodsAndShowsRouteCount(): void
    {
        RouteListCommand::resolveTerminalWidthUsing(static fn (): int => 16);

        $this->router->match(['GET', 'POST', 'PATCH'], '/submit', static fn () => 'OK');
        $this->router->put('/update', static fn () => 'OK');
        $this->consoleApp->call('route:list');
        $output = $this->consoleApp->output();

        $this->assertStringContainsString('Showing [5] routes', $output);
        $this->assertStringContainsString('GET|POST|PATCH|HEAD       submit', $output);
        $this->assertStringContainsString('PUT                       update', $output);
    }

    public function testRouteListAlignsRoutesWithMultibyteUris(): void
    {
        $this->router->get('/contact', static fn () => 'Contact')->name('contact.en');
        $this->router->get('/お問い合わせ', static fn () => 'Contact')->name('contact.ja');
        $this->router->get('/long', static fn () => 'Contact')->name('long.' . str_repeat('界', 60));
        RouteListCommand::resolveTerminalWidthUsing(static fn (): int => 80);

        try {
            $this->consoleApp->call('route:list');
            $lines = explode("\n", $this->consoleApp->output());
        } finally {
            RouteListCommand::resolveTerminalWidthUsing(null);
        }

        $asciiLine = array_values(array_filter($lines, static fn ($line) => str_contains($line, 'contact.en')))[0];
        $multibyteLine = array_values(array_filter($lines, static fn ($line) => str_contains($line, 'contact.ja')))[0];
        $truncated = array_values(array_filter($lines, static fn ($line) => str_contains($line, 'long.')))[0];

        $this->assertSame(mb_strwidth($asciiLine), mb_strwidth($multibyteLine));
        $this->assertStringEndsWith('界…', $truncated);
        $this->assertLessThanOrEqual(80, mb_strwidth($truncated));
    }

    public function testRoutePathsRespectApplicationAndVendorDirectoryBoundaries(): void
    {
        $root = ParallelTesting::tempDir('RouteListPathBoundaries');
        $files = new Filesystem;
        $files->deleteDirectory($root);
        $app = FoundationApplication::getInstance();
        $originalBasePath = $app->basePath();

        try {
            $app->setBasePath($root . '/app');
            $vendor = $root . '/app-other';
            $app->make(PackageManifest::class)->vendorPath = $vendor;
            $files->ensureDirectoryExists($vendor);
            $files->put($vendor . '/routes.php', '<?php return static fn (): string => "ok";');
            $this->router->get('/package', require $vendor . '/routes.php');
            $files->ensureDirectoryExists($root . '/app/vendor-tools');
            $files->ensureDirectoryExists($root . '/app-other-tools');
            $files->put($root . '/app/vendor-tools/routes.php', '<?php return static fn (): string => "ok";');
            $files->put($root . '/app-other-tools/routes.php', '<?php return static fn (): string => "ok";');
            $this->router->get('/vendor-prefix', require $root . '/app/vendor-tools/routes.php');
            $this->router->get('/external', require $root . '/app-other-tools/routes.php');

            $this->consoleApp->call('route:list', ['--json' => true, '--except-vendor' => true]);
            $routes = array_column(json_decode($this->consoleApp->output(), true, flags: JSON_THROW_ON_ERROR), null, 'uri');

            $this->assertArrayNotHasKey('package', $routes);
            $this->assertArrayHasKey('vendor-prefix', $routes);
            $this->assertSame('vendor-tools/routes.php:1', $routes['vendor-prefix']['path']);
            $this->assertSame($root . '/app-other-tools/routes.php:1', $routes['external']['path']);
        } finally {
            $app->setBasePath($originalBasePath);
            $files->deleteDirectory($root);
        }
    }

    public function testControllerRoutePathIsNull(): void
    {
        $hypervel = new FoundationApplication(__DIR__);
        $router = new Router(new Dispatcher($hypervel));

        $kernel = new class($hypervel, $router) extends Kernel {
            protected array $middlewareGroups = [];
        };

        $hypervel->instance(Kernel::class, $kernel);

        $router->get('/controller-route', [RouteListCommandTestController::class, 'index']);

        $command = new RouteListCommand($router);
        $command->setHypervel($hypervel);

        $app = new Application(
            $hypervel,
            new Dispatcher($hypervel),
            'testing',
        );
        $app->addCommands([$command]);
        $app->call('route:list', ['--json' => true]);
        $output = $app->output();

        $routes = json_decode($output, true);

        $this->assertCount(1, $routes);
        $this->assertNull($routes[0]['path']);
    }

    public function testFiltersControllerAndClosureRoutesByModule(): void
    {
        $hypervel = new FoundationApplication(__DIR__);
        $router = new Router(new Dispatcher($hypervel), $hypervel);
        $kernel = new class($hypervel, $router) extends Kernel {
            protected array $middlewareGroups = [];
        };

        $hypervel->instance(Kernel::class, $kernel);
        $hypervel->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog', 'reports']));

        // App routes (closure and controller outside any module)
        $router->get('/app-closure', fn (): string => 'app');
        $router->get('/app-controller', [RouteListCommandTestController::class, 'index']);

        // Blog controller route
        $router->get('/blog/posts', [PostController::class, 'index']);

        // Load real module closure routes from blog and reports fixtures
        $previousFacadeApp = Facade::getFacadeApplication();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($hypervel);
        $hypervel->instance('router', $router);

        try {
            require ModuleFixtures::path('blog', 'routes/web.php');
            require ModuleFixtures::path('reports', 'routes/web.php');
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($previousFacadeApp);
        }

        $command = new RouteListCommand($router);
        $command->setHypervel($hypervel);

        $app = new Application($hypervel, new Dispatcher($hypervel), 'testing');
        $app->addCommands([$command]);

        $app->call('route:list', ['--json' => true, '--module' => 'blog']);
        $routes = json_decode($app->output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['blog', 'blog/posts', 'blog/posts/{post_id}'], array_column($routes, 'uri'));

        $app->call('route:list', ['--json' => true, '-M' => 'reports']);
        $reportRoutes = json_decode($app->output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['reports'], array_column($reportRoutes, 'uri'));
    }

    public function testFiltersModuleViewRedirectCachedClosureAndCrossModuleControllerRoutes(): void
    {
        $hypervel = new FoundationApplication(__DIR__);
        $router = new Router(new Dispatcher($hypervel), $hypervel);
        $kernel = new class($hypervel, $router) extends Kernel {
            protected array $middlewareGroups = [];
        };

        $hypervel->instance(Kernel::class, $kernel);
        $hypervel->instance(ResponseFactory::class, Double::for(ResponseFactory::class)->strict()->instance());
        $hypervel->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog', 'reports']));

        $router->group(['_module' => 'blog'], static function (Router $router): void {
            $router->view('/blog/about', 'blog::posts.index');
            $router->redirect('/blog/old', '/blog');
            $router->get('/blog/cached', static fn (): string => 'cached');
        });

        // A route declared by reports that points to a blog controller belongs to reports.
        $router->group(['_module' => 'reports'], static function (Router $router): void {
            $router->get('/reports/blog-posts', [PostController::class, 'index']);
        });

        foreach ($router->getRoutes() as $route) {
            $route->prepareForSerialization();
        }

        $router->setCompiledRoutes($router->getRoutes()->compile());

        $command = new RouteListCommand($router);
        $command->setHypervel($hypervel);

        $app = new Application($hypervel, new Dispatcher($hypervel), 'testing');
        $app->addCommands([$command]);

        $app->call('route:list', ['--json' => true, '--module' => 'blog']);
        $blogRoutes = json_decode($app->output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['blog/about', 'blog/cached', 'blog/old'], array_column($blogRoutes, 'uri'));

        $app->call('route:list', ['--json' => true, '--module' => 'reports']);
        $reportRoutes = json_decode($app->output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['reports/blog-posts'], array_column($reportRoutes, 'uri'));
    }
}

class RouteListCommandTestController
{
    /**
     * Handle the controller route.
     */
    public function index(): string
    {
        return 'Hello World';
    }
}
