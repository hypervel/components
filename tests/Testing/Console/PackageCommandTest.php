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
    public function testPackageGeneratorsProduceLoadableClassesAndRegisteredResources(): void
    {
        $files = new Filesystem;
        $root = ParallelTesting::tempDir('package-generators');
        $binary = dirname(__DIR__, 3) . '/src/testing/bin/hypervel';
        $files->deleteDirectory($root);

        try {
            $files->ensureDirectoryExists($root . '/src/Console/Commands');
            $files->ensureDirectoryExists($root . '/src/Models');
            $files->ensureDirectoryExists($root . '/tests');
            $files->ensureDirectoryExists($root . '/.cache/hypervel');
            $files->ensureDirectoryExists($root . '/runtime');
            symlink($root . '/runtime', $root . '/.cache/hypervel/cli');
            $files->put($root . '/composer.json', <<<'JSON'
                {
                    "name": "test/package",
                    "autoload": {"psr-4": {"Example\\": ["src/", "generated/"], "Example\\Database\\Factories\\": "factories/"}},
                    "autoload-dev": {"psr-4": {"Example\\Tests\\": "tests/"}}
                }
                JSON);
            $files->put($root . '/tests/app.php', <<<'PHP'
                <?php

                declare(strict_types=1);

                use Hypervel\Foundation\Application;
                use Hypervel\Support\Composer;

                Composer::getLoader()->addPsr4('Example\\', [dirname(__DIR__) . '/src', dirname(__DIR__) . '/generated']);
                Composer::getLoader()->addPsr4('Example\\Database\\Factories\\', dirname(__DIR__) . '/factories');
                Composer::getLoader()->addPsr4('Example\\Tests\\', __DIR__);
                Composer::getLoader()->addPsr4('Fixtures\\', __DIR__ . '/Fixtures');

                return static fn (string $runtimePath): Application => Application::configure($runtimePath)
                    ->withProviders([\Hypervel\Mcp\Server\McpServiceProvider::class, \Hypervel\Saloon\SaloonServiceProvider::class])
                    ->withCommands([dirname(__DIR__) . '/src/Console/Commands'])
                    ->create();
                PHP);
            $environment = [
                'HYPERVEL_PACKAGE_RUNTIME' => false,
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => false,
                'COMPOSER_VENDOR_DIR' => dirname(__DIR__, 3) . '/vendor',
            ];

            $run = static fn (string ...$arguments): Process => new Process([PHP_BINARY, $binary, ...$arguments], $root, $environment);
            $make = $run('make:command', 'Probe', '--command=example:probe', '--test');
            $this->assertStringContainsString('[src/Console/Commands/Probe.php]', $make->mustRun()->getOutput());
            $this->assertStringContainsString(
                'namespace Example\Tests\Feature\Console\Commands;',
                file_get_contents($root . '/tests/Feature/Console/Commands/ProbeTest.php'),
            );
            $this->assertStringContainsString('example:probe', $run('list', '--raw')->mustRun()->getOutput());

            $this->assertSame(1, $run('make:mail', 'Shipped', '--markdown')->run());
            $this->assertFileDoesNotExist($root . '/src/Mail/Shipped.php');
            $run('make:provider', 'PackageProvider')->mustRun();
            $files->replaceInFile('public function boot(): void
    {
        //', <<<'PHP'
                public function boot(): void
                    {
                        $this->loadViewsFrom(dirname(__DIR__, 2) . '/templates', 'courier.mail');
                        $this->loadMigrationsFrom(dirname(__DIR__, 2) . '/database/migrations');
                PHP, $root . '/src/Providers/PackageProvider.php');
            $run('make:mail', 'Shipped', '--markdown')->mustRun();
            $this->assertFileExists($root . '/templates/mail/shipped.blade.php');

            $run('make:mcp-skill', 'Billing/CheckInvoice')->mustRun();

            $files->ensureDirectoryExists($root . '/generated/Policies');
            $files->put($root . '/generated/Policies/ExistingPolicy.php', '<?php');
            $collision = $run('make:model', 'Existing', '--all', '--no-interaction');
            $this->assertSame(1, $collision->run());
            $this->assertStringContainsString('generated/Policies/ExistingPolicy.php', $collision->getOutput());
            $this->assertFileDoesNotExist($root . '/src/Models/Existing.php');

            symlink($root . '/.cache/hypervel/cli/database', $root . '/database');
            $this->assertSame(1, $run('make:model', 'Misplaced', '--migration')->run());
            $this->assertFileDoesNotExist($root . '/src/Models/Misplaced.php');
            unlink($root . '/database');

            $run('make:model', 'Billing/ToyFactory', '--all', '--test', '--no-interaction')->mustRun();
            $this->assertFileExists($root . '/tests/Feature/Models/Billing/ToyFactoryTest.php');
            $this->assertFileExists($root . '/src/Http/Requests/StoreToyFactoryRequest.php');
            $this->assertFileExists($root . '/factories/Billing/ToyFactoryFactory.php');
            $this->assertStringContainsString('create_toy_factories_table', $run('migrate', '--force')->mustRun()->getOutput());

            $files->replaceInFile('        //', <<<'PHP'
                        $this->line(\Example\Models\Billing\ToyFactory::factory()->make()::class);
                        $this->line((new \Example\Mail\Shipped)->render());
                        $this->line((new \Example\Mcp\Skills\Billing\CheckInvoice)->uri());
                PHP, $root . '/src/Console/Commands/Probe.php');
            $output = $run('example:probe')->mustRun()->getOutput();
            $this->assertStringContainsString('Example\Models\Billing\ToyFactory', $output);
            $this->assertStringContainsString('The body of your message.', $output);
            $this->assertStringContainsString('check-invoice', $output);

            $run('make:view', 'courier.mail::orders.print')->mustRun();
            $this->assertFileExists($root . '/templates/orders/print.blade.php');

            $files->ensureDirectoryExists($root . '/generated/Http/Integrations/Stripe');
            $files->put($root . '/generated/Http/Integrations/Stripe/StripeConnector.php', '<?php');
            $connector = $run('saloon:connector', 'Stripe', 'StripeConnector', '--no-interaction');
            $this->assertSame(1, $connector->run());
            $this->assertStringContainsString('already exists', $connector->getOutput());

            $manifest = $files->json($root . '/composer.json');
            $multiple = $manifest;
            $multiple['autoload']['psr-4']['Another\\'] = 'another/';
            $multiple['autoload-dev']['psr-4']['Fixtures\\'] = 'tests/Fixtures/';
            $files->put($root . '/composer.json', json_encode($multiple, JSON_THROW_ON_ERROR));
            $run('make:model', 'Example/Fixtures/Invoice', '--factory', '--test')->mustRun();
            $this->assertFileExists($root . '/factories/Fixtures/InvoiceFactory.php');
            $this->assertFileExists($root . '/tests/Feature/Fixtures/InvoiceTest.php');
            $migration = $run('make:model', 'Example/Models/Order', '--migration');
            $this->assertSame(1, $migration->run());
            $this->assertStringContainsString('make:migration --path', $migration->getOutput());
            $this->assertFileDoesNotExist($root . '/src/Models/Order.php');
            $run('make:class', 'Fixtures\ExampleData')->mustRun();
            $this->assertFileExists($root . '/tests/Fixtures/ExampleData.php');
            $run('make:component', 'courier.mail::forms.alert', '--view')->mustRun();
            $this->assertFileExists($root . '/templates/components/forms/alert.blade.php');
            $this->assertStringContainsString('Stripe', $run('saloon:list')->mustRun()->getOutput());

            $this->assertStringContainsString('.cache/hypervel/cli/database/migrations/', $run('make:queue-table')->mustRun()->getOutput());

            $manifest['type'] = 'hypervel-module';
            $files->put($root . '/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR));
            $run('make:component', 'Badge', '--test')->mustRun();
            $this->assertFileExists($root . '/tests/Feature/View/Components/BadgeTest.php');
            $this->assertFileExists($root . '/resources/views/components/badge.blade.php');

            $files->ensureDirectoryExists($root . '/worker');
            symlink($root . '/worker', $root . '/alias');
            $environment['HYPERVEL_PACKAGE_RUNTIME'] = $root . '/alias';
            $module = new Process([PHP_BINARY, $binary, 'make:class', 'Leaked', '--module=package'], $root, $environment);
            $this->assertSame(1, $module->run());
            $this->assertFileDoesNotExist($root . '/src/Leaked.php');
            (new Process([PHP_BINARY, $binary, 'make:class', 'Isolated'], $root, $environment))->mustRun();
            $this->assertFileExists($root . '/worker/app/Isolated.php');
            $this->assertFileDoesNotExist($root . '/src/Isolated.php');
        } finally {
            $files->deleteDirectory($root);
        }
    }

    public function testCacheCommandsUseThePackageEntryAndTheParentsRuntime(): void
    {
        $files = new Filesystem;
        $root = ParallelTesting::tempDir('package-cli');
        $runtime = $root . '/worker';
        $binary = dirname(__DIR__, 3) . '/src/testing/bin/hypervel';
        $files->deleteDirectory($root);

        try {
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
        } finally {
            $files->deleteDirectory($root);
        }
    }
}
