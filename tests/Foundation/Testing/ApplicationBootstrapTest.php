<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing;

use Error;
use ErrorException;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Http\Kernel as HttpKernel;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Testing\DatabaseConnectionResolver;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Foundation\Testing\TestCase as FoundationTestCase;
use Hypervel\Routing\Router;
use Hypervel\Support\Facades\Config;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Facade;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;

use function array_key_exists;
use function dirname;

/**
 * Prove base application tests bootstrap the app during setUp().
 *
 * This guards the real app-test path that failed before user tests ran
 * because the lifecycle touched facades before the app was bootstrapped.
 */
class ApplicationBootstrapTest extends TestCase
{
    /**
     * Let the nested Foundation test case own the coroutine lifecycle under test.
     */
    protected bool $runTestsInCoroutine = false;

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
        $this->appBasePath = ParallelTesting::tempDir('ApplicationBootstrapTest');
        $this->rememberBasePathOverride();

        $this->filesystem->deleteDirectory($this->appBasePath);

        // Full kernel bootstrap expects writable boot cache and proxy output paths.
        $this->filesystem->ensureDirectoryExists($this->appBasePath . '/bootstrap/cache');
        $this->filesystem->ensureDirectoryExists($this->appBasePath . '/config');
        $this->filesystem->ensureDirectoryExists($this->appBasePath . '/routes');
        $this->filesystem->put($this->appBasePath . '/bootstrap/app.php', <<<'PHP'
<?php

declare(strict_types=1);

use Hypervel\Foundation\Application;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(using: static function (): void {
        require dirname(__DIR__) . '/routes/web.php';
    })
    ->withExceptions()
    ->create();
PHP);
        $this->filesystem->put($this->appBasePath . '/config/app.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
    'name' => 'Foundation Bootstrap Test',
    'env' => 'testing',
    'providers' => [
        // Keep this Hypervel-prefixed provider first so it boots before DatabaseServiceProvider.
        \Hypervel\Tests\Foundation\Testing\DatabaseQueryingTestServiceProvider::class,
        \Hypervel\Testing\TestingServiceProvider::class,
        ...\Hypervel\Support\ServiceProvider::defaultProviders()->toArray(),
    ],
];
PHP);
        $this->filesystem->put($this->appBasePath . '/config/database.php', <<<'PHP'
<?php

declare(strict_types=1);

$file = dirname(__DIR__) . '/testing.sqlite';

return [
    'default' => 'testing',
    'connections' => [
        'testing' => [
            'driver' => 'sqlite',
            'database' => is_file($file) ? $file : ':memory:',
            'pool' => [
                'testing_enabled' => is_file($file),
                'min_retained_connections' => 1,
                'max_connections' => 1,
                'wait_timeout' => 0.05,
            ],
        ],
    ],
];
PHP);
        $this->filesystem->put($this->appBasePath . '/routes/web.php', <<<'PHP'
<?php

declare(strict_types=1);

use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Route;

Route::post('/testing/database-resolver', function () {
    $parentVisible = DB::table('testing_resolver_records')
        ->where('value', 'parent')
        ->exists();

    DB::table('testing_resolver_records')->insert(['value' => 'request']);

    return response()->json(['parent_visible' => $parentVisible]);
});
PHP);

        // Application::inferBasePath() supports either source.
        $_ENV['APP_BASE_PATH'] = $this->appBasePath;
        $_SERVER['APP_BASE_PATH'] = $this->appBasePath;
    }

    protected function tearDown(): void
    {
        try {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication(null);
            $this->restoreBasePathOverride();
            $this->filesystem->deleteDirectory($this->appBasePath);
        } finally {
            parent::tearDown();
        }
    }

    public function testProviderRouteNamesWorkWithoutApplicationRoutes(): void
    {
        $app = Application::configure($this->appBasePath)->withProviders([FirstProvider::class])->create();
        $app->make(Kernel::class)->bootstrap();

        $this->assertTrue($app->make(Router::class)->has('package.home'));
    }

    public function testMissingBootstrapProviderFailsRegistration(): void
    {
        $this->filesystem->put($this->appBasePath . '/bootstrap/providers.php', '<?php return [MissingProvider::class];');

        $this->expectException(Error::class);
        $this->expectExceptionMessageIsOrContains('MissingProvider');

        Application::configure($this->appBasePath)->create()->make(Kernel::class)->bootstrap();
    }

    public function testProviderAdditionsAndBootstrapFileChoiceBelongToEachApplication(): void
    {
        $this->filesystem->put($this->appBasePath . '/bootstrap/providers.php', '<?php return [' . FileProvider::class . '::class];');

        $first = Application::configure($this->appBasePath)
            ->withProviders([FirstProvider::class])
            ->withProviders([SecondProvider::class], withBootstrapProviders: false)
            ->withExceptions()
            ->create();
        $second = Application::configure($this->appBasePath)->withExceptions()->create();

        $first->make(Kernel::class)->bootstrap();
        $this->assertTrue($first->providerIsLoaded(FirstProvider::class));
        $this->assertTrue($first->providerIsLoaded(SecondProvider::class));
        $this->assertFalse($first->providerIsLoaded(FileProvider::class));

        $second->make(Kernel::class)->bootstrap();
        $this->assertFalse($second->providerIsLoaded(FirstProvider::class));
        $this->assertFalse($second->providerIsLoaded(SecondProvider::class));
        $this->assertTrue($second->providerIsLoaded(FileProvider::class));
    }

    #[TestWith([Kernel::class])]
    #[TestWith([HttpKernel::class])]
    public function testConsoleRoutesWaitForProviderBoot(string $bootKernel): void
    {
        $path = $this->appBasePath . '/routes/console.php';
        $this->filesystem->put($path, <<<'PHP'
<?php

$this->command('test:example', static fn (): int => 0);
PHP);

        $app = Application::configure($this->appBasePath)->withRouting(commands: $path)->withExceptions()->create();
        $kernel = $app->make(Kernel::class);

        $app->booting(function () use ($kernel): void {
            $this->assertArrayNotHasKey('test:example', $kernel->all());
        });

        $app->make($bootKernel)->bootstrap();
        $this->assertArrayHasKey('test:example', $kernel->all());
    }

    #[TestWith(['web'])]
    #[TestWith(['api'])]
    #[TestWith(['channels'])]
    #[TestWith(['commands'])]
    public function testExplicitRouteFilesAreRequired(string $group): void
    {
        $missing = $this->appBasePath . '/routes/missing.php';
        $routes = match ($group) {
            'web', 'api' => [$this->appBasePath . '/routes/web.php', $missing],
            default => $missing,
        };

        $this->expectException(ErrorException::class);
        $this->expectExceptionMessageIsOrContains($missing);

        Application::configure($this->appBasePath)
            ->withRouting(...[$group => $routes])
            ->withExceptions()
            ->create()->make(Kernel::class)->bootstrap();
    }

    public function testFoundationTestCaseBootstrapsCreatedApplication(): void
    {
        $testCase = new class('testApplicationBootstraps') extends FoundationTestCase {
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

            public function hasApplication(): bool
            {
                return isset($this->app);
            }

            public function testApplicationBootstraps(): void
            {
            }
        };

        try {
            // The real setUp() hits the facade call that failed before app bootstrap.
            $testCase->runSetUp();

            $app = $testCase->application();

            $this->assertTrue($app->hasBeenBootstrapped());
            $this->assertSame($this->appBasePath, $app->basePath());
            $this->assertSame($app, Facade::getFacadeApplication());
            $this->assertSame('Foundation Bootstrap Test', Config::get('app.name'));

            $directory = $app->storagePath('framework/views');
            $testing = $app->make(ParallelTesting::class);
            if ($testing->inParallel()) {
                $directory .= '/test_' . $testing->token();
            }
            $this->assertSame($directory, dirname($app->make('test.boot_compiled_path')));
        } finally {
            if ($testCase->hasApplication()) {
                $testCase->runTearDown();
            }
        }
    }

    public function testFixtureCleanupCanQueryTheDatabaseBeforeMigrationTeardown(): void
    {
        $testCase = new class('runMigrationLifecycle') extends FoundationTestCase {
            use DatabaseMigrations;

            public bool $tableAvailable = false;

            public bool $lateTableAvailable = false;

            /**
             * Run Foundation's setup and teardown in their normal order.
             */
            public function runMigrationLifecycle(): void
            {
                try {
                    $this->setUp();
                    Schema::create('late_fixtures', static fn (Blueprint $table) => $table->id());
                    $this->beforeApplicationDestroyed(function (): void {
                        $this->lateTableAvailable = Schema::hasTable('late_fixtures');
                    });
                } finally {
                    $this->tearDown();
                }
            }

            /**
             * Check the fixture table from the application's destruction callback.
             */
            protected function afterRefreshingDatabase(): void
            {
                Schema::create('fixtures', static fn (Blueprint $table) => $table->id());
                $this->beforeApplicationDestroyed(function (): void {
                    $this->tableAvailable = Schema::hasTable('fixtures');
                });
            }
        };

        $testCase->runMigrationLifecycle();
        $this->assertTrue($testCase->tableAvailable);
        $this->assertTrue($testCase->lateTableAvailable);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testApplicationRefreshKeepsTheMigratedDatabaseWithASinglePooledSession(bool $withoutDatabases): void
    {
        $path = $this->appBasePath . '/testing.sqlite';
        $base = new PDO('sqlite:' . $path);
        $base->exec('create table original (id integer)');
        $testCase = new class('testRefresh') extends FoundationTestCase {
            use DatabaseMigrations;

            /**
             * Run the application refresh in the test coroutine.
             */
            public function runLifecycleWithDatabase(): void
            {
                try {
                    $this->setUp();
                    $this->invokeTestMethod('testRefresh', []);
                } finally {
                    $this->tearDown();
                }
            }

            public function testRefresh(): void
            {
                $this->refreshApplication();
                $this->assertTrue(Schema::hasTable('migrations'));
            }
        };

        $previous = $_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES'] ?? null;
        $_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES'] = $withoutDatabases;

        try {
            $testCase->runLifecycleWithDatabase();
        } finally {
            if ($previous === null) {
                unset($_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES']);
            } else {
                $_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES'] = $previous;
            }
        }

        $parallel = ! empty($_SERVER['HYPERVEL_PARALLEL_TESTING']) && isset($_SERVER['TEST_TOKEN']) && ! $withoutDatabases;
        $this->assertSame((int) $parallel, $base->query("select count(*) from sqlite_master where name = 'original'")->fetchColumn());
    }

    public function testFoundationTestCaseSharesItsDatabaseConnectionWithNestedRequests(): void
    {
        $testCase = new class('testDatabaseConnectionIsShared') extends FoundationTestCase {
            use RefreshDatabase;

            public function runSetUp(): void
            {
                $this->setUp();
            }

            public function runTearDown(): void
            {
                $this->tearDown();
            }

            public function hasApplication(): bool
            {
                return isset($this->app);
            }

            public function runTestMethod(): void
            {
                $this->invokeTestMethod('testDatabaseConnectionIsShared', []);
            }

            protected function afterRefreshingDatabase(): void
            {
                Schema::create('testing_resolver_records', function (Blueprint $table): void {
                    $table->id();
                    $table->string('value');
                });
            }

            public function testDatabaseConnectionIsShared(): void
            {
                $resolver = $this->app->make('db.resolver');

                $this->assertInstanceOf(DatabaseConnectionResolver::class, $resolver);
                $this->assertSame($resolver, $this->app->make('test.boot_database_resolver'));
                $this->assertTrue($this->app->make('test.boot_model_resolver_matches'));

                DB::table('testing_resolver_records')->insert(['value' => 'parent']);

                $this->post('/testing/database-resolver')
                    ->assertOk()
                    ->assertJson(['parent_visible' => true]);

                $this->assertDatabaseHas('testing_resolver_records', ['value' => 'request']);
            }
        };

        try {
            $testCase->runSetUp();
            $testCase->runTestMethod();
        } finally {
            if ($testCase->hasApplication()) {
                $testCase->runTearDown();
            }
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

final class FirstProvider extends ServiceProvider
{
    public function boot(Router $router): void
    {
        $router->get('/package', static fn () => 'home')->name('package.home');
    }
}

final class SecondProvider extends ServiceProvider
{
}

final class FileProvider extends ServiceProvider
{
}

class DatabaseQueryingTestServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->instance('test.boot_compiled_path', $this->app->make('blade.compiler')->getCompiledPath('early'));
        $this->app->instance('test.boot_database_resolver', $this->app->make('db.resolver'));
        $this->app->instance(
            'test.boot_model_resolver_matches',
            Model::getConnectionResolver() === $this->app->make('db'),
        );

        DB::selectOne('select 1');
    }
}
