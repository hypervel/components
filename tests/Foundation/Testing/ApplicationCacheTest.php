<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing\ApplicationCacheTest;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Testing\TestCase as FoundationTestCase;
use Hypervel\Routing\CompiledRouteCollection;
use Hypervel\Routing\RouteCollection;
use Hypervel\Routing\Router;
use Hypervel\Support\Facades\Route;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;

use function array_key_exists;
use function var_export;

class ApplicationCacheTest extends TestCase
{
    protected Filesystem $filesystem;

    protected string $appBasePath;

    protected mixed $previousEnvironmentBasePath = null;

    protected mixed $previousServerBasePath = null;

    protected bool $hadEnvironmentBasePath = false;

    protected bool $hadServerBasePath = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->appBasePath = ParallelTesting::tempDir('ApplicationCacheTest');
        $this->rememberBasePathOverride();

        $this->filesystem->deleteDirectory($this->appBasePath);
        $this->filesystem->ensureDirectoryExists($this->appBasePath . '/bootstrap/cache');
        $this->filesystem->ensureDirectoryExists($this->appBasePath . '/config');
        $this->filesystem->put($this->appBasePath . '/bootstrap/app.php', <<<'PHP'
<?php

declare(strict_types=1);

use Hypervel\Foundation\Application;
use Hypervel\Tests\Foundation\Testing\ApplicationCacheTest\CachedFoundationStateFixture;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(using: static fn () => CachedFoundationStateFixture::loadRoutes())
    ->create();
PHP);
        $this->filesystem->put($this->appBasePath . '/config/app.php', <<<'PHP'
<?php

declare(strict_types=1);

use Hypervel\Tests\Foundation\Testing\ApplicationCacheTest\CachedFoundationStateFixture;

return CachedFoundationStateFixture::loadConfig();
PHP);

        $_ENV['APP_BASE_PATH'] = $this->appBasePath;
        $_SERVER['APP_BASE_PATH'] = $this->appBasePath;

        CachedFoundationStateFixture::$configLoads = 0;
        CachedFoundationStateFixture::$routeLoads = 0;
    }

    protected function tearDown(): void
    {
        try {
            $this->restoreBasePathOverride();
            $this->filesystem->deleteDirectory($this->appBasePath);
        } finally {
            parent::tearDown();
        }
    }

    public function testFreshApplicationsReadOnlyTheCachesOnDisk(): void
    {
        $first = new CachedFoundationTestCase('testPlaceholder');

        try {
            $first->runSetUp();

            $this->assertInstanceOf(RouteCollection::class, $first->routeCollection());
            $configPath = $first->application()->getCachedConfigPath();
            $routePath = $first->application()->getCachedRoutesPath();
            $config = $first->application()->make('config')->all();
            $config['app']['name'] = 'From cache';
            $this->filesystem->put($configPath, '<?php return ' . var_export($config, true) . ';');
            $this->filesystem->put($routePath, <<<'PHP'
<?php
$router = app('router');
$router->get('/cached', static fn (): string => 'cached')->name('cached-only');
$router->setCompiledRoutes($router->getRoutes()->compile());
PHP);
            $this->assertSame(1, CachedFoundationStateFixture::$configLoads);
            $this->assertSame(1, CachedFoundationStateFixture::$routeLoads);
        } finally {
            $first->runTearDown();
        }

        $second = new CachedFoundationTestCase('testPlaceholder');

        try {
            $second->runSetUp();

            $this->assertSame('From cache', $second->application()->make('config')->string('app.name'));
            $this->assertTrue($second->application()->configurationIsCached());
            $this->assertTrue($second->application()->routesAreCached());
            $this->assertInstanceOf(CompiledRouteCollection::class, $second->routeCollection());
            $this->assertNotNull($second->routeCollection()->getByName('cached-only'));
            $this->assertSame(1, CachedFoundationStateFixture::$configLoads);
            $this->assertSame(1, CachedFoundationStateFixture::$routeLoads);
        } finally {
            $second->runTearDown();
        }

        $this->assertTrue($this->filesystem->delete([$configPath, $routePath]));
        $third = new CachedFoundationTestCase('testPlaceholder');

        try {
            $third->runSetUp();

            $this->assertFalse($third->application()->configurationIsCached());
            $this->assertFalse($third->application()->routesAreCached());
            $this->assertSame('Cached State Test', $third->application()->make('config')->string('app.name'));
            $this->assertNull($third->routeCollection()->getByName('cached-only'));
            $this->assertNotNull($third->routeCollection()->getByName('cached-state'));
            $this->assertSame(2, CachedFoundationStateFixture::$configLoads);
            $this->assertSame(2, CachedFoundationStateFixture::$routeLoads);
        } finally {
            $third->runTearDown();
        }
    }

    protected function rememberBasePathOverride(): void
    {
        $this->previousEnvironmentBasePath = $_ENV['APP_BASE_PATH'] ?? null;
        $this->previousServerBasePath = $_SERVER['APP_BASE_PATH'] ?? null;
        $this->hadEnvironmentBasePath = array_key_exists('APP_BASE_PATH', $_ENV);
        $this->hadServerBasePath = array_key_exists('APP_BASE_PATH', $_SERVER);
    }

    protected function restoreBasePathOverride(): void
    {
        if ($this->hadEnvironmentBasePath) {
            $_ENV['APP_BASE_PATH'] = $this->previousEnvironmentBasePath;
        } else {
            unset($_ENV['APP_BASE_PATH']);
        }

        if ($this->hadServerBasePath) {
            $_SERVER['APP_BASE_PATH'] = $this->previousServerBasePath;
        } else {
            unset($_SERVER['APP_BASE_PATH']);
        }
    }
}

class CachedFoundationTestCase extends FoundationTestCase
{
    public function testPlaceholder(): void
    {
    }

    public function runSetUp(): void
    {
        $this->setUp();
    }

    public function runTearDown(): void
    {
        $this->tearDown();
    }

    public function application(): ApplicationContract
    {
        return $this->app;
    }

    public function routeCollection(): CompiledRouteCollection|RouteCollection
    {
        return $this->app->make(Router::class)->getRoutes();
    }
}

class CachedFoundationStateFixture
{
    public static int $configLoads = 0;

    public static int $routeLoads = 0;

    public static function loadConfig(): array
    {
        ++self::$configLoads;

        return [
            'name' => 'Cached State Test',
        ];
    }

    public static function loadRoutes(): void
    {
        ++self::$routeLoads;

        Route::get('/cached-state', static fn (): string => 'cached')->name('cached-state');
    }
}
