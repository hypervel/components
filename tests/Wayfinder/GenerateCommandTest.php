<?php

declare(strict_types=1);

namespace Hypervel\Tests\Wayfinder;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Console\Kernel as ConsoleKernel;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Http\Kernel as HttpKernel;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Routing\RouteCollection;
use Hypervel\Routing\Router;
use Hypervel\Support\Env;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\URL;
use Hypervel\Support\Str;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Http\Controllers\PostController;
use Hypervel\Tests\Wayfinder\Fixtures\Controllers\Index as IndexController;
use Hypervel\Tests\Wayfinder\Fixtures\Controllers\TwoRoutesSameActionController;
use Hypervel\View\Factory;
use Hypervel\View\FileViewFinder;
use Hypervel\Wayfinder\ControllerPathResolver;
use Symfony\Component\Console\Exception\InvalidArgumentException;

use function array_map;
use function basename;
use function dirname;
use function Hypervel\Filesystem\join_paths;
use function preg_match;
use function symlink;

class GenerateCommandTest extends GenerateCommandTestCase
{
    private string $middlewareSourcePath;

    /**
     * Prepare an isolated middleware source directory and route collection.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $filesystem = new Filesystem;
        $this->middlewareSourcePath = ParallelTesting::tempDir('wayfinder-generate-command-middleware');
        $filesystem->deleteDirectory($this->middlewareSourcePath);
        $filesystem->ensureDirectoryExists($this->middlewareSourcePath);
        $this->app->make(Router::class)->setRoutes(new RouteCollection);
    }

    /**
     * Remove the middleware source directory.
     */
    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->middlewareSourcePath);

        parent::tearDown();
    }

    public function testSameActionAndUriKeepEachVerbsDefaults(): void
    {
        Route::get('/same-uri/{tenant}', [TwoRoutesSameActionController::class, 'sameUri'])
            ->middleware(FirstWayfinderDefaultsMiddleware::class);
        Route::post('/same-uri/{tenant}', [TwoRoutesSameActionController::class, 'sameUri'])
            ->middleware(SecondWayfinderDefaultsMiddleware::class);

        $this->artisan('wayfinder:generate', [
            '--path' => $this->tempPath,
            '--skip-routes' => true,
        ])->assertSuccessful();

        $content = (new Filesystem)->get(join_paths(
            $this->tempPath,
            'actions',
            'Hypervel',
            'Tests',
            'Wayfinder',
            'Fixtures',
            'Controllers',
            'TwoRoutesSameActionController.ts',
        ));

        foreach (['get' => 'first', 'post' => 'second'] as $verb => $default) {
            $this->assertSame(1, preg_match("/'{$verb} \\/same-uri\\/\\{tenant\\?\\}': (\\w+),/", $content, $matches));

            $declaration = Str::before(Str::after($content, "const {$matches[1]} = "), "\nconst ");

            $this->assertStringContainsString("tenant: args?.tenant ?? '{$default}'", $declaration);
        }
    }

    public function testABareOrBlankOutputPathIsRejectedWithoutTouchingTheDefaultDirectory(): void
    {
        $filesystem = new Filesystem;
        $this->app->setBasePath(join_paths($this->tempPath, 'application'));
        $stale = $this->app->resourcePath('js/actions/stale.ts');
        $filesystem->ensureDirectoryExists(dirname($stale));
        $filesystem->put($stale, '// stale');

        foreach (['', null] as $path) {
            $this->artisan('wayfinder:generate', ['--path' => $path])
                ->assertOutputContains('The --path option requires a value.')
                ->assertExitCode(1);

            $this->assertSame(['stale.ts'], array_map('basename', $filesystem->allFiles($this->app->resourcePath('js'))));
        }
    }

    public function testGenerationWritesAndPrunesOnlyItsOwnApplicationsDirectory(): void
    {
        Route::get('/same-uri/{tenant}', [TwoRoutesSameActionController::class, 'sameUri']);

        $filesystem = new Filesystem;
        $this->app->setBasePath(join_paths($this->tempPath, 'application'));
        $kernel = $this->app->make(ConsoleKernel::class);

        try {
            // Building an application makes it the one the global helpers read.
            $other = new Application(join_paths($this->tempPath, 'other-application'));
            $sentinel = $other->resourcePath('js/actions/sentinel.ts');
            $filesystem->ensureDirectoryExists(dirname($sentinel));
            $filesystem->put($sentinel, '// sentinel');

            $this->assertSame(0, $kernel->call('wayfinder:generate', ['--skip-routes' => true]));

            $this->assertFileExists($this->app->resourcePath(
                'js/actions/Hypervel/Tests/Wayfinder/Fixtures/Controllers/TwoRoutesSameActionController.ts'
            ));
            $this->assertSame(['sentinel.ts'], array_map('basename', $filesystem->allFiles($other->resourcePath('js'))));
        } finally {
            Container::setInstance($this->app);
        }
    }

    public function testControllerModuleCannotCollideWithItsBarrelPath(): void
    {
        Route::get('/index-controller', [IndexController::class, 'show']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Controller [\\' . IndexController::class . '] cannot generate module');

        (void) $this->artisan('wayfinder:generate', [
            '--path' => $this->tempPath,
            '--skip-routes' => true,
        ]);
    }

    public function testRepeatedGenerationDoesNotGrowViewRegistration(): void
    {
        $arguments = [
            '--path' => $this->tempPath,
            '--skip-actions' => true,
        ];

        $this->artisan('wayfinder:generate', $arguments)->assertSuccessful();
        $this->artisan('wayfinder:generate', $arguments)->assertSuccessful();

        /** @var Factory $view */
        $view = $this->app->make('view');
        $finder = $view->getFinder();

        $this->assertInstanceOf(FileViewFinder::class, $finder);
        $this->assertCount(1, $finder->getHints()['wayfinder']);
        $this->assertSame(
            1,
            collect($finder->getExtensions())->filter(fn (string $extension): bool => $extension === 'blade.ts')->count(),
        );
    }

    public function testRepeatedGenerationKeepsCollisionBarrelByteIdentical(): void
    {
        Route::get('/collision/foo-bar', fn (): string => 'foo-bar')->name('collision.foo-bar');
        Route::get('/collision/foo-bar-camel', fn (): string => 'fooBar')->name('collision.fooBar');
        Route::get('/collision/foo-bar-two', fn (): string => 'fooBar2')->name('collision.fooBar2');

        $arguments = [
            '--path' => $this->tempPath,
            '--skip-actions' => true,
        ];

        $this->artisan('wayfinder:generate', $arguments)->assertSuccessful();

        $path = join_paths($this->tempPath, 'routes', 'collision', 'index.ts');
        $first = (new Filesystem)->get($path);

        $this->artisan('wayfinder:generate', $arguments)->assertSuccessful();

        $this->assertSame($first, (new Filesystem)->get($path));
    }

    public function testDuplicateGeneratedRouteNamesFailBeforeWritingFiles(): void
    {
        Route::get('/package', fn (): string => 'package')->name('my-package::store');
        Route::post('/namespaced-package', fn (): string => 'namespaced')->name('namespaced.my-package.store');

        try {
            (void) $this->artisan('wayfinder:generate', [
                '--path' => $this->tempPath,
                '--skip-actions' => true,
            ]);

            $this->fail('Expected duplicate generated route names to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('[namespaced.my-package.store]', $exception->getMessage());
            $this->assertStringContainsString('[my-package::store] (GET|HEAD', $exception->getMessage());
            $this->assertStringContainsString('[namespaced.my-package.store] (POST', $exception->getMessage());
            $this->assertStringContainsString("'/package'", $exception->getMessage());
            $this->assertStringContainsString("'/namespaced-package'", $exception->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->tempPath);
    }

    public function testDuplicateRawRouteNamesIdentifyEveryConflictingRoute(): void
    {
        Route::get('/first', fn (): string => 'first')->name('duplicate');
        Route::post('/second', fn (): string => 'second')->name('duplicate');

        try {
            (void) $this->artisan('wayfinder:generate', [
                '--path' => $this->tempPath,
                '--skip-actions' => true,
            ]);

            $this->fail('Expected duplicate route names to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('[duplicate]', $exception->getMessage());
            $this->assertStringContainsString("(GET|HEAD '/first')", $exception->getMessage());
            $this->assertStringContainsString("(POST '/second')", $exception->getMessage());
        }
    }

    public function testSkipRoutesIgnoresDuplicateNamesWhenGeneratingActions(): void
    {
        Route::get('/first', [TwoRoutesSameActionController::class, 'same'])->name('duplicate');
        Route::get('/second', [TwoRoutesSameActionController::class, 'same'])->name('duplicate');

        $this->artisan('wayfinder:generate', [
            '--path' => $this->tempPath,
            '--skip-routes' => true,
        ])->assertSuccessful();

        $this->assertFileExists(join_paths(
            $this->tempPath,
            'actions',
            'Hypervel',
            'Tests',
            'Wayfinder',
            'Fixtures',
            'Controllers',
            'TwoRoutesSameActionController.ts',
        ));
        $this->assertDirectoryDoesNotExist(join_paths($this->tempPath, 'routes'));
    }

    #[DefineEnvironment('configureParameterizedDefaultsMiddleware')]
    public function testParameterizedMiddlewareUsesItsResolvedClassForUrlDefaults(): void
    {
        Route::get('/direct/{tenant}', [ParameterizedWayfinderDefaultsController::class, 'direct'])
            ->middleware(ParameterizedWayfinderDefaultsMiddleware::class . ':tenant');
        Route::get('/alias/{tenant}', [ParameterizedWayfinderDefaultsController::class, 'alias'])
            ->middleware('wayfinder.defaults:tenant');
        Route::get('/plain/{tenant}', [ParameterizedWayfinderDefaultsController::class, 'plain'])
            ->middleware(ParameterizedWayfinderDefaultsMiddleware::class);
        Route::get('/group/{tenant}', [ParameterizedWayfinderDefaultsController::class, 'group'])
            ->middleware('wayfinder');
        // This class is intentionally undefined to exercise the absent-middleware guard.
        Route::get('/missing/{tenant}', [ParameterizedWayfinderDefaultsController::class, 'missing'])
            ->middleware(MissingWayfinderDefaultsMiddleware::class . ':tenant');

        $this->artisan('wayfinder:generate', [
            '--path' => $this->tempPath,
            '--skip-routes' => true,
        ])->assertSuccessful();

        $content = (new Filesystem)->get(join_paths(
            $this->tempPath,
            'actions',
            'Hypervel',
            'Tests',
            'Wayfinder',
            'ParameterizedWayfinderDefaultsController.ts',
        ));

        $this->assertStringContainsString("url: '/direct/{tenant?}'", $content);
        $this->assertStringContainsString("url: '/alias/{tenant?}'", $content);
        $this->assertStringContainsString("url: '/plain/{tenant?}'", $content);
        $this->assertStringContainsString("url: '/group/{tenant?}'", $content);
        $this->assertStringContainsString("url: '/missing/{tenant}'", $content);
    }

    /**
     * Configure a parameterized defaults alias and group on the HTTP kernel.
     */
    protected function configureParameterizedDefaultsMiddleware(ApplicationContract $app): void
    {
        $app->afterResolving(HttpKernel::class, static function (HttpKernel $kernel): void {
            $kernel->setMiddlewareAliases([
                ...$kernel->getMiddlewareAliases(),
                'wayfinder.defaults' => ParameterizedWayfinderDefaultsMiddleware::class,
            ]);
            $kernel->setMiddlewareGroups([
                ...$kernel->getMiddlewareGroups(),
                'wayfinder' => ['wayfinder.defaults:tenant'],
            ]);
        });
    }

    public function testUppercaseExplicitOctalMiddlewareDefaultIsParsed(): void
    {
        $middlewarePath = join_paths($this->middlewareSourcePath, 'UppercaseOctalDefaultsMiddleware.php');

        (new Filesystem)->put($middlewarePath, <<<'PHP'
<?php

declare(strict_types=1);

namespace Hypervel\Tests\Wayfinder\GeneratedFixtures;

use Closure;
use Hypervel\Support\Facades\URL;

class UppercaseOctalDefaultsMiddleware
{
    public function handle(mixed $request, Closure $next): mixed
    {
        URL::defaults(['uppercaseOctalDefault' => 0O12]);

        return $next($request);
    }
}
PHP);

        require $middlewarePath;

        Route::get('/uppercase-octal/{uppercaseOctalDefault}', [ParameterizedWayfinderDefaultsController::class, 'direct'])
            ->middleware('Hypervel\Tests\Wayfinder\GeneratedFixtures\UppercaseOctalDefaultsMiddleware');

        $this->artisan('wayfinder:generate', [
            '--path' => $this->tempPath,
            '--skip-routes' => true,
        ])->assertSuccessful();

        $content = (new Filesystem)->get(join_paths(
            $this->tempPath,
            'actions',
            'Hypervel',
            'Tests',
            'Wayfinder',
            'ParameterizedWayfinderDefaultsController.ts',
        ));

        $this->assertStringContainsString("url: '/uppercase-octal/{uppercaseOctalDefault?}'", $content);
        $this->assertStringContainsString('uppercaseOctalDefault: args?.uppercaseOctalDefault ?? 10', $content);
    }

    public function testGeneratesActionsAndRoutesForAModuleController(): void
    {
        Route::get('/blog/posts', [PostController::class, 'index'])->name('blog.posts.index');

        $this->artisan('wayfinder:generate', [
            '--path' => $this->tempPath,
        ])->assertSuccessful();

        $actionPath = join_paths(
            $this->tempPath,
            'actions',
            'Hypervel',
            'Tests',
            'Foundation',
            'Fixtures',
            'Modules',
            'Blog',
            'Http',
            'Controllers',
            'PostController.ts',
        );
        $routePath = join_paths($this->tempPath, 'routes', 'blog', 'posts', 'index.ts');

        $this->assertFileExists($actionPath);
        $this->assertStringContainsString("url: '/blog/posts'", (new Filesystem)->get($actionPath));
        $this->assertFileExists($routePath);
        $this->assertStringContainsString("url: '/blog/posts'", (new Filesystem)->get($routePath));
    }

    public function testGeneratesAppRelativeSeePathsForSymlinkedComposerPackageControllers(): void
    {
        $filesystem = new Filesystem;
        $physicalVendorPath = join_paths($this->middlewareSourcePath, 'vendor');
        $vendorRelative = 'vendor-wayfinder-linked-test';
        $linkedVendorPath = base_path($vendorRelative);
        $originalVendorDirectory = Env::getRepository()->get('COMPOSER_VENDOR_DIR');

        try {
            $filesystem->ensureDirectoryExists(join_paths($physicalVendorPath, 'acme'));
            $filesystem->ensureDirectoryExists(join_paths($physicalVendorPath, 'composer'));
            symlink(__DIR__ . '/Fixtures', join_paths($physicalVendorPath, 'acme', 'linked-package'));
            $filesystem->put(join_paths($physicalVendorPath, 'composer', 'installed.php'), <<<'PHP'
<?php return [
    'root' => [
        'name' => 'acme/app',
        'install_path' => __DIR__ . '/../../',
    ],
    'versions' => [
        'acme/linked-package' => [
            'install_path' => __DIR__ . '/../acme/linked-package',
        ],
    ],
];
PHP);

            Env::deleteMany(['COMPOSER_VENDOR_DIR']);
            Env::getRepository()->set('COMPOSER_VENDOR_DIR', '../' . basename($this->middlewareSourcePath) . '/vendor');

            $externalFile = join_paths($physicalVendorPath, 'acme', 'plain-pkg', 'Controller.php');

            $this->assertSame($externalFile, (new ControllerPathResolver(base_path()))->resolve($externalFile));

            symlink($physicalVendorPath, $linkedVendorPath);
            Env::getRepository()->set('COMPOSER_VENDOR_DIR', $vendorRelative);

            Route::get('/linked-package', [InheritedLinkedPackageController::class, 'sameUri'])
                ->name('linked-package.show');

            $this->artisan('wayfinder:generate', ['--path' => $this->tempPath])->assertSuccessful();

            $expectedSee = '* @see ' . $vendorRelative . '/acme/linked-package/Controllers/TwoRoutesSameActionController.php:13';
            $actionContent = $filesystem->get(join_paths(
                $this->tempPath,
                'actions',
                'Hypervel',
                'Tests',
                'Wayfinder',
                'InheritedLinkedPackageController.ts',
            ));
            $routeContent = $filesystem->get(join_paths($this->tempPath, 'routes', 'linked-package', 'index.ts'));

            $this->assertStringContainsString('* @see \\' . InheritedLinkedPackageController::class . '::sameUri', $actionContent);
            $this->assertStringContainsString($expectedSee, $actionContent);
            $this->assertStringContainsString($expectedSee, $routeContent);
        } finally {
            Env::deleteMany(['COMPOSER_VENDOR_DIR']);

            if ($originalVendorDirectory !== null) {
                Env::getRepository()->set('COMPOSER_VENDOR_DIR', $originalVendorDirectory);
            }

            $filesystem->delete($linkedVendorPath);
        }
    }
}

class InheritedLinkedPackageController extends TwoRoutesSameActionController
{
}

class FirstWayfinderDefaultsMiddleware
{
    public function handle(mixed $request, Closure $next): mixed
    {
        URL::defaults(['tenant' => 'first']);

        return $next($request);
    }
}

class SecondWayfinderDefaultsMiddleware
{
    public function handle(mixed $request, Closure $next): mixed
    {
        URL::defaults(['tenant' => 'second']);

        return $next($request);
    }
}

class ParameterizedWayfinderDefaultsController
{
    /**
     * Handle the route with parameterized middleware defaults.
     */
    public function direct(): void
    {
    }

    /**
     * Handle the route with aliased middleware defaults.
     */
    public function alias(): void
    {
    }

    /**
     * Handle the route with unparameterized middleware defaults.
     */
    public function plain(): void
    {
    }

    /**
     * Handle the route with grouped middleware defaults.
     */
    public function group(): void
    {
    }

    /**
     * Handle the route with an undefined middleware class.
     */
    public function missing(): void
    {
    }
}

class ParameterizedWayfinderDefaultsMiddleware
{
    public function handle(mixed $request, Closure $next): mixed
    {
        URL::defaults(['tenant' => 'hypervel']);

        return $next($request);
    }
}
