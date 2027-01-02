<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing\Console;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use Symfony\Component\Process\Process;

use function array_column;
use function dirname;
use function json_decode;
use function json_encode;
use function symlink;
use function trim;

class PackageCommandTest extends TestCase
{
    private Filesystem $files;

    private string $root;

    private string|false $runtime = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new Filesystem;
        $this->root = ParallelTesting::tempDir('package-cli');
        $this->files->deleteDirectory($this->root);
    }

    protected function tearDown(): void
    {
        $this->files->deleteDirectory($this->root);

        parent::tearDown();
    }

    private function preparePackage(): void
    {
        $this->files->ensureDirectoryExists($this->root . '/src/Console/Commands');
        $this->files->ensureDirectoryExists($this->root . '/src/Models');
        $this->files->ensureDirectoryExists($this->root . '/tests');
        $this->files->ensureDirectoryExists($this->root . '/.cache/hypervel');
        $this->files->ensureDirectoryExists($this->root . '/runtime');
        symlink($this->root . '/runtime', $this->root . '/.cache/hypervel/cli');
        $this->files->put($this->root . '/composer.json', <<<'JSON'
            {
                "name": "test/package",
                "autoload": {"psr-4": {"Example\\": ["src/", "lib/"], "Example\\Database\\Factories\\": "factories/"}},
                "autoload-dev": {"psr-4": {"Example\\": "generated/", "Example\\Tests\\": "tests/"}}
            }
            JSON);
        $this->files->put($this->root . '/tests/app.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Hypervel\Foundation\Application;
            use Hypervel\Support\Composer;

            Composer::getLoader()->addPsr4('Example\\', [dirname(__DIR__) . '/src', dirname(__DIR__) . '/lib', dirname(__DIR__) . '/generated']);
            Composer::getLoader()->addPsr4('Example\\Database\\Factories\\', dirname(__DIR__) . '/factories');
            Composer::getLoader()->addPsr4('Example\\Tests\\', __DIR__);
            Composer::getLoader()->addPsr4('Fixtures\\', __DIR__ . '/Fixtures');

            return static fn (string $runtimePath): Application => Application::configure($runtimePath)
                ->withProviders([\Hypervel\Mcp\Server\McpServiceProvider::class, \Hypervel\Saloon\SaloonServiceProvider::class])
                ->withCommands([dirname(__DIR__) . '/src/Console/Commands'])
                ->create();
            PHP);
    }

    private function command(string ...$arguments): Process
    {
        $binary = dirname(__DIR__, 3) . '/src/testing/bin/hypervel';

        return new Process([PHP_BINARY, $binary, ...$arguments], $this->root, [
            'HYPERVEL_PACKAGE_RUNTIME' => $this->runtime,
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => false,
            'COMPOSER_VENDOR_DIR' => dirname(__DIR__, 3) . '/vendor',
        ]);
    }

    private function registerResources(): void
    {
        $this->command('make:provider', 'PackageProvider')->mustRun();
        $this->files->replace($this->root . '/src/Providers/PackageProvider.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Example\Providers;

            use Hypervel\Support\ServiceProvider;

            final class PackageProvider extends ServiceProvider
            {
                public function boot(): void
                {
                    $this->publishes([dirname(__DIR__, 2) . '/source.php' => $this->app->configPath('published.php')], 'example');
                    $this->loadViewsFrom(dirname(__DIR__, 2) . '/templates', 'courier.mail');
                    $this->loadMigrationsFrom(dirname(__DIR__, 2) . '/database/migrations');
                }
            }
            PHP);
        $this->files->put($this->root . '/source.php', '<?php return ["published" => true];');
    }

    public function testPackageGeneratorsProduceLoadableClassesAndRegisteredResources(): void
    {
        $this->preparePackage();
        $make = $this->command('make:command', 'Probe', '--command=example:probe', '--test');
        $this->assertStringContainsString('[src/Console/Commands/Probe.php]', $make->mustRun()->getOutput());
        $this->assertStringContainsString(
            'namespace Example\Tests\Feature\Console\Commands;',
            file_get_contents($this->root . '/tests/Feature/Console/Commands/ProbeTest.php'),
        );
        $this->assertStringContainsString('example:probe', $this->command('list', '--raw')->mustRun()->getOutput());

        $this->assertSame(1, $this->command('make:mail', 'Shipped', '--markdown')->run());
        $this->assertFileDoesNotExist($this->root . '/src/Mail/Shipped.php');

        $this->registerResources();
        $published = $this->command('vendor:publish', '--tag=example')->mustRun()->getOutput();
        $this->assertStringContainsString('Copying file [source.php] to [runtime/config/published.php]', $published);
        $this->assertFileEquals($this->root . '/source.php', $this->root . '/runtime/config/published.php');

        $this->command('make:mail', 'Shipped', '--markdown')->mustRun();
        $this->assertFileExists($this->root . '/templates/mail/shipped.blade.php');

        $this->command('make:mcp-skill', 'Billing/CheckInvoice')->mustRun();
        $this->files->replaceInFile(
            'description:',
            'description: Check an invoice.',
            $this->root . '/resources/skills/check-invoice/SKILL.md',
        );

        $this->command('make:model', 'Billing/ToyFactory', '--all', '--test', '--no-interaction')->mustRun();
        $this->assertFileExists($this->root . '/tests/Feature/Models/Billing/ToyFactoryTest.php');
        $this->assertFileExists($this->root . '/src/Http/Requests/StoreToyFactoryRequest.php');
        $this->assertFileExists($this->root . '/factories/Billing/ToyFactoryFactory.php');
        $this->assertStringContainsString('create_toy_factories_table', $this->command('migrate', '--force')->mustRun()->getOutput());

        $probe = $this->command('example:probe');
        $this->assertSame(1, $probe->run());
        $this->assertStringContainsString('Probe::handle() is not implemented.', $probe->getErrorOutput());

        $this->files->replaceInFile("        throw new \\LogicException(__METHOD__ . '() is not implemented.');", <<<'PHP'
                    $this->line(\Example\Models\Billing\ToyFactory::factory()->make()::class);
                    $this->line((new \Example\Mail\Shipped)->render());
                    $this->line((new \Example\Mcp\Skills\Billing\CheckInvoice)->uri());
            PHP, $this->root . '/src/Console/Commands/Probe.php');
        $this->assertSame(1, $probe->run());
        $this->assertStringContainsString('Mail content is not implemented.', $probe->getErrorOutput());

        $this->files->replaceInFile(
            "@php(throw new \\LogicException('Mail content is not implemented.'))",
            'Your order has shipped.',
            $this->root . '/templates/mail/shipped.blade.php',
        );
        $output = $probe->mustRun()->getOutput();
        $this->assertStringContainsString('Example\Models\Billing\ToyFactory', $output);
        $this->assertStringContainsString('Your order has shipped.', $output);
        $this->assertStringContainsString('check-invoice', $output);

        $this->command('make:view', 'courier.mail::orders.print')->mustRun();
        $this->assertFileExists($this->root . '/templates/orders/print.blade.php');
    }

    public function testMissingPackageTestBasePreventsCompanionWrites(): void
    {
        $this->preparePackage();
        $this->files->put($this->root . '/tests/empty.php', '<?php');
        $this->files->replaceInFile(
            'return static fn',
            <<<'PHP'
                Composer::getLoader()->addClassMap(['Hypervel\Testbench\TestCase' => __DIR__ . '/empty.php']);

                return static fn
                PHP,
            $this->root . '/tests/app.php',
        );

        $make = $this->command('make:command', 'Probe', '--test');
        $this->assertSame(1, $make->run());
        $this->assertStringContainsString('hypervel/testbench', $make->getErrorOutput());
        $this->assertFileDoesNotExist($this->root . '/src/Console/Commands/Probe.php');
        $this->assertFileDoesNotExist($this->root . '/tests/Feature/Console/Commands/ProbeTest.php');
    }

    public function testNestedMappingsKeepTheApplicationModelRootAndFindExistingClasses(): void
    {
        $this->preparePackage();
        $this->runtime = $this->root . '/runtime';
        $this->files->ensureDirectoryExists($this->runtime . '/app/Models');
        $this->files->put($this->runtime . '/app/Models/User.php', '<?php');
        $this->files->put($this->runtime . '/composer.json', <<<'JSON'
            {"autoload":{"psr-4":{"Acme\\":"src/","Acme\\App\\":"app/","Acme\\App\\Observers\\":"observers/","Acme\\App\\Models\\":"models/"}}}
            JSON);
        $this->files->put($this->root . '/tests/app.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Hypervel\Foundation\Application;
            use Hypervel\Support\Composer;

            return static function (string $runtimePath): Application {
                Composer::getLoader()->addPsr4('Acme\\App\\Observers\\', $runtimePath . '/observers');
                Composer::getLoader()->addPsr4('Acme\\App\\Models\\', $runtimePath . '/models');

                return Application::configure($runtimePath)->create();
            };
            PHP);

        $this->command('make:observer', 'Acme\App\Observers\UserObserver', '--model=User')->mustRun();
        $this->assertStringContainsString('use Acme\App\Models\User;', $this->files->get($this->runtime . '/observers/UserObserver.php'));

        $collision = $this->command('make:class', 'Acme\App\Models\User');
        $this->assertSame(1, $collision->run());
        $this->assertStringContainsString('app/Models/User.php', $collision->getErrorOutput());
        $this->assertFileDoesNotExist($this->runtime . '/models/User.php');

        $invoice = $this->runtime . '/src/App/Models/Invoice.php';
        $this->files->ensureDirectoryExists(dirname($invoice));
        $this->files->put($invoice, '<?php');
        $overwrite = $this->command('make:model', 'Acme\App\Models\Invoice', '--force');
        $this->assertSame(1, $overwrite->run());
        $this->assertStringContainsString('PSR-4 mapping for [Acme\] is not loaded', $overwrite->getErrorOutput());
        $this->assertSame('<?php', $this->files->get($invoice));
    }

    public function testCollisionsAndRuntimeDestinationsPreventCompanionWrites(): void
    {
        $this->preparePackage();
        $this->files->ensureDirectoryExists($this->root . '/generated/Policies');
        $this->files->put($this->root . '/generated/Policies/ExistingPolicy.php', '<?php');
        $collision = $this->command('make:model', 'Existing', '--all', '--no-interaction');
        $this->assertSame(1, $collision->run());
        $this->assertStringContainsString('generated/Policies/ExistingPolicy.php', $collision->getErrorOutput());
        $this->assertFileDoesNotExist($this->root . '/src/Models/Existing.php');

        symlink($this->root . '/.cache/hypervel/cli/database', $this->root . '/database');
        $this->assertSame(1, $this->command('make:model', 'Misplaced', '--migration')->run());
        $this->assertFileDoesNotExist($this->root . '/src/Models/Misplaced.php');
    }

    public function testGeneratorsSelectTheRightNamespaceAndRejectAmbiguousMigrations(): void
    {
        $this->preparePackage();
        $this->registerResources();
        $this->files->ensureDirectoryExists($this->root . '/generated/Http/Integrations/Stripe');
        $this->files->put($this->root . '/generated/Http/Integrations/Stripe/StripeConnector.php', '<?php');
        $connector = $this->command('saloon:connector', 'Stripe', 'StripeConnector', '--no-interaction');
        $this->assertSame(1, $connector->run());
        $this->assertStringContainsString('already exists', $connector->getErrorOutput());

        $manifest = $this->files->json($this->root . '/composer.json');
        $manifest['autoload']['psr-4']['Another\\'] = 'another/';
        $manifest['autoload-dev']['psr-4']['Fixtures\\'] = 'tests/Fixtures/';
        $this->files->put($this->root . '/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $this->command('make:model', 'Example/Fixtures/Invoice', '--factory', '--test')->mustRun();
        $this->assertFileExists($this->root . '/factories/Fixtures/InvoiceFactory.php');
        $this->assertFileExists($this->root . '/tests/Feature/Fixtures/InvoiceTest.php');
        $migration = $this->command('make:model', 'Example/Models/Order', '--migration');
        $this->assertSame(1, $migration->run());
        $this->assertStringContainsString('make:migration --path', $migration->getErrorOutput());
        $this->assertFileDoesNotExist($this->root . '/src/Models/Order.php');
        $this->command('make:class', 'Fixtures\ExampleData')->mustRun();
        $this->assertFileExists($this->root . '/tests/Fixtures/ExampleData.php');
        $this->command('make:component', 'courier.mail::forms.alert', '--view')->mustRun();
        $this->assertFileExists($this->root . '/templates/components/forms/alert.blade.php');
        $this->assertStringContainsString('Stripe', $this->command('saloon:list')->mustRun()->getOutput());

        $this->assertStringContainsString('.cache/hypervel/cli/database/migrations/', $this->command('make:queue-table')->mustRun()->getOutput());
    }

    public function testRootModuleUsesItsOwnTestAndViewPaths(): void
    {
        $this->prepareModule();
        $this->command('make:component', 'Badge', '--test')->mustRun();
        $this->assertFileExists($this->root . '/tests/Feature/View/Components/BadgeTest.php');
        $this->assertFileExists($this->root . '/resources/views/components/badge.blade.php');
    }

    private function prepareModule(): void
    {
        $this->preparePackage();
        $manifest = $this->files->json($this->root . '/composer.json');
        $manifest['type'] = 'hypervel-module';
        $this->files->put($this->root . '/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    }

    public function testInheritedRuntimeCannotWriteToTheProjectOrModule(): void
    {
        $this->prepareModule();
        $this->files->ensureDirectoryExists($this->root . '/worker');
        symlink($this->root . '/worker', $this->root . '/alias');
        $this->runtime = $this->root . '/alias';
        $module = $this->command('make:class', 'Leaked', '--module=package');
        $this->assertSame(1, $module->run());
        $this->assertFileDoesNotExist($this->root . '/src/Leaked.php');
        $this->command('make:class', 'Isolated')->mustRun();
        $this->assertFileExists($this->root . '/worker/app/Isolated.php');
        $this->assertFileDoesNotExist($this->root . '/src/Isolated.php');
    }

    public function testParallelCommandBootsPackageInADisposableRuntime(): void
    {
        $this->preparePackage();
        $this->files->put($this->root . '/tests/app.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Hypervel\Foundation\Application;
            use Hypervel\Testing\ParallelTesting;
            use Hypervel\Testing\TestingServiceProvider;

            return static fn (string $runtimePath): Application => Application::configure($runtimePath)
                ->withProviders([TestingServiceProvider::class])
                ->booted(static function (Application $app): void {
                    $app->make(ParallelTesting::class)->setUpProcess(static function (string $token) use ($app): void {
                        file_put_contents(__DIR__ . '/setup-' . $token, $app->basePath());
                    });
                })->create();
            PHP);
        $this->files->put($this->root . '/phpunit.xml', '<phpunit><testsuites><testsuite name="package"><directory>tests</directory></testsuite></testsuites></phpunit>');
        $this->files->put($this->root . '/tests/PackageTest.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            final class PackageTest extends \Hypervel\Testing\UnitTestCase
            {
                public function testSetup(): void
                {
                    $this->assertDirectoryExists(file_get_contents(__DIR__ . '/setup-' . $_SERVER['TEST_TOKEN']));
                }
            }
            PHP);

        $this->command('test', '--parallel', '--processes=2', '--without-tty', '--without-databases')->mustRun();
        $runtime = $this->files->get($this->root . '/tests/setup-1');
        $this->assertSame($runtime, $this->files->get($this->root . '/tests/setup-2'));
        $this->assertDirectoryDoesNotExist($runtime);
    }

    public function testCacheCommandsUseThePackageEntryAndTheParentsRuntime(): void
    {
        $files = $this->files;
        $root = $this->root;
        $runtime = $root . '/worker';
        $binary = dirname(__DIR__, 3) . '/src/testing/bin/hypervel';

        $files->ensureDirectoryExists($root . '/tests');
        $files->put($root . '/composer.json', '{"name":"test/package"}');
        $files->put($root . '/tests/app.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Hypervel\Foundation\Application;
            use Hypervel\Foundation\Configuration\Routing;
            use Hypervel\Routing\Router;

            return static fn (string $runtimePath): Application => Application::configure($runtimePath)
                ->booting(static function (Application $app): void {
                    $app->make(Routing::class)->beforeLoadingRoutes(static function (Router $router): void {
                        $router->get('/ready', static fn () => 'ready')->name('ready');
                    });
                })
                ->create();
            PHP);
        $files->ensureDirectoryExists($runtime . '/config');
        $files->put($runtime . '/config/probe.php', "<?php return ['value' => 'worker'];");
        $environment = [
            'HYPERVEL_PACKAGE_RUNTIME' => $runtime,
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => false,
            'COMPOSER_VENDOR_DIR' => dirname(__DIR__, 3) . '/vendor',
        ];

        (new Process([PHP_BINARY, $binary, 'config:cache'], $root, $environment))->mustRun();
        $files->delete($runtime . '/config/probe.php');
        $read = new Process([PHP_BINARY, $binary, 'config:show', 'probe.value', '--json'], $root, $environment);
        $this->assertSame('"worker"', trim($read->mustRun()->getOutput()));

        $environment['HYPERVEL_PACKAGE_RUNTIME'] = false;
        (new Process([PHP_BINARY, $binary, 'route:cache'], $root, $environment))->mustRun();
        $files->replaceInFile('/ready', '/changed', $root . '/tests/app.php');
        $routes = new Process([PHP_BINARY, $binary, 'route:list', '--json'], $root, $environment);
        $this->assertContains('ready', array_column(json_decode($routes->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR), 'uri'));
        $this->assertDirectoryDoesNotExist($root . '/bootstrap');

        (new Process([PHP_BINARY, $binary, 'migrate', '--force'], $root, $environment))->mustRun();
        $this->assertFileExists($root . '/.cache/hypervel/cli/database/database.sqlite');

        $files->ensureDirectoryExists($root . '/modules/billing');
        $files->put($root . '/modules/billing/composer.json', '{"name":"test/billing","type":"hypervel-module"}');
        $modules = new Process([PHP_BINARY, $binary, 'module:list', '--json'], $root, $environment);
        $rows = json_decode($modules->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertContains('modules/billing', array_column($rows, 'path'));

        $files->ensureDirectoryExists($root . '/database/migrations');
        $files->put($root . '/database/migrations/2026_01_01_000000_create_probe.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Hypervel\Database\Migrations\Migration;

            return new class extends Migration {
                public function up(): void
                {
                    touch(__DIR__ . '/ran');
                }
            };
            PHP);
        (new Process([PHP_BINARY, $binary, 'migrate', '--force', '--path=database/migrations'], $root, $environment))->mustRun();
        $this->assertFileExists($root . '/database/migrations/ran');
    }
}
