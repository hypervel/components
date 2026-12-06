<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Foundation\Console;

use Closure;
use Hypervel\Console\OutputStyle;
use Hypervel\Console\View\Components\Factory;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Composer;
use Hypervel\Testbench\Foundation\Config;
use Hypervel\Testbench\Foundation\Console\InstallCommand;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Console\Fixtures\ComponentsFactory;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\Process;

use function array_count_values;
use function array_replace_recursive;
use function dirname;
use function file;
use function Hypervel\Filesystem\join_paths;
use function Hypervel\Support\php_binary;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function sprintf;
use function uniqid;
use function var_export;

class InstallCommandTest extends TestCase
{
    use VerifiesDoubles;

    private Filesystem $filesystem;

    private string $workingPath;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->workingPath = ParallelTesting::tempDir('InstallCommandTest-' . uniqid());

        $this->filesystem->deleteDirectory($this->workingPath);
        $this->filesystem->ensureDirectoryExists($this->workingPath);

        $this->writeComposerJson();
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->filesystem->deleteDirectory($this->workingPath);

        parent::tearDown();
    }

    #[Test]
    public function itInstallsTheDefaultWorkbenchScaffold(): void
    {
        $runtimeBasePath = $this->path('runtime-hypervel');

        $this->filesystem->copyDirectory($this->componentPath('src/testbench/hypervel'), $runtimeBasePath);

        $this->runInstallCommand(['--no-interaction'], [
            'TESTBENCH_BASE_PATH' => $runtimeBasePath,
            'TESTBENCH_PACKAGE_REMOTE' => '(true)',
        ]);

        $this->assertFileExists($this->path('testbench.yaml'));
        $this->assertFileExists($this->path('workbench/.gitignore'));
        $this->assertFileExists($this->path('workbench/app/Providers/WorkbenchServiceProvider.php'));
        $this->assertFileExists($this->path('workbench/app/Models/User.php'));
        $this->assertFileExists($this->path('workbench/database/factories/UserFactory.php'));
        $this->assertFileExists($this->path('workbench/database/migrations/.gitkeep'));
        $this->assertFileExists($this->path('workbench/database/seeders/DatabaseSeeder.php'));
        $this->assertFileExists($this->path('workbench/bootstrap/.gitkeep'));
        $this->assertFileDoesNotExist($this->path('workbench/bootstrap/app.php'));
        $this->assertFileExists($this->path('workbench/routes/web.php'));
        $this->assertFileExists($this->path('workbench/routes/api.php'));
        $this->assertFileExists($this->path('workbench/routes/console.php'));
        $this->assertFileDoesNotExist($this->path('workbench/.env'));
        $this->assertGeneratedWorkbenchClasses();

        // The configured sync link owns workbench/storage.
        $this->assertDirectoryDoesNotExist($this->path('workbench/storage'));
        $this->assertFileExists(join_paths($runtimeBasePath, 'database', 'database.sqlite'));

        $this->assertSame([
            'Tests\\' => 'tests/',
            'Workbench\App\\' => 'workbench/app/',
            'Workbench\Database\Factories\\' => 'workbench/database/factories/',
            'Workbench\Database\Seeders\\' => 'workbench/database/seeders/',
        ], $this->composerAutoloadDevNamespaces());
        $this->assertFileExists($this->path('vendor/autoload.php'));

        $config = Config::loadFromYaml($this->workingPath);

        $this->assertSame([
            'Workbench\App\Providers\WorkbenchServiceProvider',
        ], $config->getExtraAttributes()['providers']);
        $this->assertSame(['workbench/database/migrations'], $config['migrations']);
        $this->assertSame(['Workbench\Database\Seeders\DatabaseSeeder'], $config['seeders']);
        $this->assertSame([
            'start' => '/',
            'user' => null,
            'guard' => null,
            'install' => true,
            'auth' => true,
            'welcome' => null,
            'health' => true,
            'sync' => [
                [
                    'from' => 'storage',
                    'to' => 'workbench/storage',
                    'reverse' => true,
                ],
            ],
            'discovers' => [
                'config' => true,
                'factories' => true,
                'web' => true,
                'api' => true,
                'commands' => true,
                'components' => false,
                'views' => true,
            ],
        ], $config->getWorkbenchAttributes());
    }

    #[Test]
    public function itInstallsTheBasicWorkbenchScaffold(): void
    {
        $this->runInstallCommand(['--basic', '--no-interaction']);

        $this->assertFileExists($this->path('testbench.yaml'));
        $this->assertFileExists($this->path('workbench/app/Providers/WorkbenchServiceProvider.php'));
        $this->assertFileExists($this->path('workbench/app/Models/User.php'));
        $this->assertFileExists($this->path('workbench/database/factories/UserFactory.php'));
        $this->assertFileExists($this->path('workbench/database/seeders/DatabaseSeeder.php'));
        $this->assertFileExists($this->path('workbench/bootstrap/.gitkeep'));
        $this->assertDirectoryDoesNotExist($this->path('workbench/config'));
        $this->assertDirectoryDoesNotExist($this->path('workbench/resources'));
        $this->assertDirectoryDoesNotExist($this->path('workbench/routes'));

        $config = Config::loadFromYaml($this->workingPath);

        $this->assertSame([
            'start' => '/',
            'user' => null,
            'guard' => null,
            'install' => true,
            'auth' => true,
            'welcome' => null,
            'health' => null,
            'sync' => [],
            'discovers' => [
                'config' => false,
                'factories' => false,
                'web' => false,
                'api' => false,
                'commands' => false,
                'components' => false,
                'views' => false,
            ],
        ], $config->getWorkbenchAttributes());
    }

    #[Test]
    public function itDoesNotOverwriteExistingFilesUnlessForced(): void
    {
        $this->filesystem->put($this->path('testbench.yaml'), "workbench:\n  install: false\n");
        $this->filesystem->ensureDirectoryExists($this->path('workbench/routes'));
        $this->filesystem->put($this->path('workbench/routes/web.php'), 'existing route file');

        $this->runInstallCommand(['--no-interaction']);

        $this->assertSame("workbench:\n  install: false\n", $this->filesystem->get($this->path('testbench.yaml')));
        $this->assertSame('existing route file', $this->filesystem->get($this->path('workbench/routes/web.php')));

        $autoloadNamespaces = $this->composerAutoloadDevNamespaces();

        $this->runInstallCommand(['--no-interaction']);

        $this->assertSame($autoloadNamespaces, $this->composerAutoloadDevNamespaces());

        $this->runInstallCommand(['--force', '--no-interaction']);

        $this->assertStringContainsString('Workbench\App\Providers\WorkbenchServiceProvider', $this->filesystem->get($this->path('testbench.yaml')));
        $this->assertStringContainsString('Workbench', $this->filesystem->get($this->path('workbench/routes/web.php')));
    }

    #[Test]
    public function itCanPretendToInstallTheWorkbenchScaffold(): void
    {
        $runtimeBasePath = $this->path('runtime-hypervel');
        $testbenchYaml = "# {{ WorkbenchServiceProvider }}\nworkbench:\n  install: false\n";

        $this->filesystem->copyDirectory($this->componentPath('src/testbench/hypervel'), $runtimeBasePath);
        $this->filesystem->put($this->path('testbench.yaml'), $testbenchYaml);
        $composer = $this->filesystem->get($this->path('composer.json'));

        $process = $this->runInstallCommand(['--pretend', '--force', '--no-interaction'], [
            'TESTBENCH_BASE_PATH' => $runtimeBasePath,
            'TESTBENCH_PACKAGE_REMOTE' => '(true)',
        ]);

        $this->assertStringContainsString('testbench.yaml] would be generated', $process->getOutput());
        $this->assertStringContainsString('database.sqlite] would be generated', $process->getOutput());
        $this->assertSame($testbenchYaml, $this->filesystem->get($this->path('testbench.yaml')));
        $this->assertSame($composer, $this->filesystem->get($this->path('composer.json')));
        $this->assertDirectoryDoesNotExist($this->path('workbench'));
        $this->assertDirectoryDoesNotExist($this->path('vendor'));
        $this->assertFileDoesNotExist(join_paths($runtimeBasePath, 'database', 'database.sqlite'));
    }

    #[Test]
    public function itUsesExistingWorkbenchAutoloadNamespaces(): void
    {
        $this->writeComposerJson([
            'autoload-dev' => [
                'psr-4' => [
                    'Tests\\' => 'tests/',
                    'App\\' => 'workbench/app/',
                    'Database\Factories\\' => 'workbench/database/factories/',
                    'Database\Seeders\\' => 'workbench/database/seeders/',
                ],
            ],
        ]);

        $this->runInstallCommand(['--no-interaction']);

        $this->assertSame([
            'Tests\\' => 'tests/',
            'App\\' => 'workbench/app/',
            'Database\Factories\\' => 'workbench/database/factories/',
            'Database\Seeders\\' => 'workbench/database/seeders/',
        ], $this->composerAutoloadDevNamespaces());
        $this->assertStringContainsString('App\Providers\WorkbenchServiceProvider', $this->filesystem->get($this->path('testbench.yaml')));
        $this->assertGeneratedWorkbenchClasses(prefix: false);
    }

    #[Test]
    public function itFailsWhenDefaultWorkbenchAutoloadNamespaceUsesADifferentPath(): void
    {
        $this->writeComposerJson([
            'autoload-dev' => [
                'psr-4' => [
                    'Tests\\' => 'tests/',
                    'Workbench\App\\' => 'app/',
                ],
            ],
        ]);

        $process = $this->runInstallCommand(['--no-interaction'], mustRun: false);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('Unable to add Workbench autoload mapping [Workbench\App\ => workbench/app/]', $process->getErrorOutput());
        $this->assertStringContainsString('because [Workbench\App\] is already mapped to a different path.', $process->getErrorOutput());
    }

    #[Test]
    public function itCanSkipExportingTheWorkbenchEnvironmentFile(): void
    {
        $this->filesystem->put($this->path('.env.example'), 'APP_NAME=Workbench');

        $this->runInstallCommandStep(
            'copyWorkbenchDotEnvFile',
            [],
            fn (ComponentsFactory&DoubleInterface $components) => $components
                ->expects('choice')
                ->with("Export '.env' file as?", [
                    'skip' => 'Skip exporting .env',
                    '.env' => '.env',
                    '.env.example' => '.env.example',
                    '.env.dist' => '.env.dist',
                ], null)
                ->returns('skip')
        );

        $this->assertFileDoesNotExist($this->path('workbench/.env'));
        $this->assertFileDoesNotExist($this->path('workbench/.env.example'));
        $this->assertFileDoesNotExist($this->path('workbench/.env.dist'));
    }

    #[Test]
    public function itExportsTheSelectedWorkbenchEnvironmentFile(): void
    {
        $this->filesystem->put($this->path('.env.example'), 'APP_NAME=Workbench');

        $this->runInstallCommandStep(
            'copyWorkbenchDotEnvFile',
            [],
            fn (ComponentsFactory&DoubleInterface $components) => $components
                ->expects('choice')
                ->with("Export '.env' file as?", [
                    'skip' => 'Skip exporting .env',
                    '.env' => '.env',
                    '.env.example' => '.env.example',
                    '.env.dist' => '.env.dist',
                ], null)
                ->returns('.env')
        );

        $this->assertSame('APP_NAME=Workbench', $this->filesystem->get($this->path('workbench/.env')));
    }

    #[Test]
    public function itDoesNotExportTheWorkbenchEnvironmentFileWhenPretending(): void
    {
        $this->filesystem->put($this->path('.env.example'), 'APP_NAME=Workbench');

        $this->runInstallCommandStep(
            'copyWorkbenchDotEnvFile',
            ['--pretend' => true],
            fn (ComponentsFactory&DoubleInterface $components) => $components
                ->expects('choice')
                ->with("Export '.env' file as?", [
                    'skip' => 'Skip exporting .env',
                    '.env' => '.env',
                    '.env.example' => '.env.example',
                    '.env.dist' => '.env.dist',
                ], null)
                ->returns('.env')
        );

        $this->assertFileDoesNotExist($this->path('workbench/.env'));
    }

    #[Test]
    public function itSkipsEnvironmentExportWhenEveryEnvironmentFileAlreadyExists(): void
    {
        $this->filesystem->put($this->path('.env.example'), 'APP_NAME=Workbench');
        $this->filesystem->ensureDirectoryExists($this->path('workbench'));
        $this->filesystem->put($this->path('workbench/.env'), 'existing .env');
        $this->filesystem->put($this->path('workbench/.env.example'), 'existing .env.example');
        $this->filesystem->put($this->path('workbench/.env.dist'), 'existing .env.dist');

        $this->runInstallCommandStep(
            'copyWorkbenchDotEnvFile',
            [],
            fn (ComponentsFactory&DoubleInterface $components) => $components
                ->expects('twoColumnDetail')
                ->with('File [.env] already exists', '<fg=yellow;options=bold>SKIPPED</>')
        );

        $this->assertSame('existing .env', $this->filesystem->get($this->path('workbench/.env')));
        $this->assertSame('existing .env.example', $this->filesystem->get($this->path('workbench/.env.example')));
        $this->assertSame('existing .env.dist', $this->filesystem->get($this->path('workbench/.env.dist')));
    }

    #[Test]
    public function itOffersExistingEnvironmentFilesWhenForced(): void
    {
        $this->filesystem->put($this->path('.env.example'), 'APP_NAME=Workbench');
        $this->filesystem->ensureDirectoryExists($this->path('workbench'));
        $this->filesystem->put($this->path('workbench/.env.dist'), 'existing .env.dist');

        $this->runInstallCommandStep(
            'copyWorkbenchDotEnvFile',
            ['--force' => true],
            fn (ComponentsFactory&DoubleInterface $components) => $components
                ->expects('choice')
                ->with("Export '.env' file as?", [
                    'skip' => 'Skip exporting .env',
                    '.env' => '.env',
                    '.env.example' => '.env.example',
                    '.env.dist' => '.env.dist',
                ], null)
                ->returns('.env.dist')
        );

        $this->assertSame('APP_NAME=Workbench', $this->filesystem->get($this->path('workbench/.env.dist')));
    }

    #[Test]
    public function itGeneratesTheSelectedWorkbenchBootstrapFiles(): void
    {
        $this->filesystem->ensureDirectoryExists($this->path('workbench/bootstrap'));

        $this->runInstallCommandStep(
            'copyWorkbenchBootstrapFiles',
            [],
            function (ComponentsFactory&DoubleInterface $components): void {
                $components->expects('confirm')->with('Generate `workbench/bootstrap/app.php` file?', true)->returns(true);
                $components->expects('confirm')->with('Generate `workbench/bootstrap/providers.php` file?', false)->returns(true);
            }
        );

        $this->assertFileEquals(
            $this->componentPath('src/testbench/src/Foundation/Console/stubs/bootstrap.app.stub'),
            $this->path('workbench/bootstrap/app.php')
        );
        $this->assertFileEquals(
            $this->componentPath('src/testbench/src/Foundation/Console/stubs/bootstrap.providers.stub'),
            $this->path('workbench/bootstrap/providers.php')
        );
    }

    #[Test]
    public function itGeneratesABasicWorkbenchApplicationBootstrapThatBootsWithoutRouteFiles(): void
    {
        $this->filesystem->ensureDirectoryExists($this->path('workbench/bootstrap'));

        $this->runInstallCommandStep(
            'copyWorkbenchBootstrapFiles',
            ['--basic' => true],
            function (ComponentsFactory&DoubleInterface $components): void {
                $components->expects('confirm')->with('Generate `workbench/bootstrap/app.php` file?', true)->returns(true);
                $components->expects('confirm')->with('Generate `workbench/bootstrap/providers.php` file?', false)->returns(false);
            }
        );

        $this->assertFileEquals(
            $this->componentPath('src/testbench/src/Foundation/Console/stubs/bootstrap.app.stub'),
            $this->path('workbench/bootstrap/app.php')
        );
        $this->assertFileDoesNotExist($this->path('workbench/bootstrap/providers.php'));
        $this->assertDirectoryDoesNotExist($this->path('workbench/routes'));

        (new Process(
            [php_binary(), $this->componentPath('src/testbench/bin/testbench'), 'list'],
            $this->workingPath,
            ['TESTBENCH_WORKING_PATH' => $this->workingPath],
        ))->setTimeout(null)->mustRun();
    }

    /**
     * @param array<string, int> $expectedLoads
     */
    #[Test]
    #[DataProvider('routeDiscoverySettings')]
    public function itLeavesTheGeneratedBootstrapRouteFilesToWorkbenchDiscovery(bool $discovers, array $expectedLoads): void
    {
        $log = $this->path('route-loads.log');

        $this->filesystem->ensureDirectoryExists($this->path('workbench/bootstrap'));
        $this->filesystem->copy(
            $this->componentPath('src/testbench/src/Foundation/Console/stubs/bootstrap.app.stub'),
            $this->path('workbench/bootstrap/app.php')
        );
        $this->filesystem->ensureDirectoryExists($this->path('workbench/routes'));

        foreach (['web', 'console'] as $routes) {
            $this->filesystem->put(
                $this->path("workbench/routes/{$routes}.php"),
                sprintf("<?php\n\nfile_put_contents(%s, \"%s\\n\", FILE_APPEND);\n", var_export($log, true), $routes)
            );
        }

        $discovery = $discovers ? 'true' : 'false';
        $this->filesystem->put(
            $this->path('testbench.yaml'),
            "workbench:\n  discovers:\n    web: {$discovery}\n    commands: {$discovery}\n"
        );

        (new Process(
            [php_binary(), $this->componentPath('src/testbench/bin/testbench'), 'list'],
            $this->workingPath,
            ['TESTBENCH_WORKING_PATH' => $this->workingPath],
        ))->setTimeout(null)->mustRun();

        $this->assertEquals(
            $expectedLoads,
            is_file($log) ? array_count_values(file($log, FILE_IGNORE_NEW_LINES)) : []
        );
    }

    /**
     * @return array<string, array{bool, array<string, int>}>
     */
    public static function routeDiscoverySettings(): array
    {
        return [
            'discovery enabled' => [true, ['web' => 1, 'console' => 1]],
            'discovery disabled' => [false, []],
        ];
    }

    #[Test]
    public function itStopsWhenSqliteDatabaseCreationFails(): void
    {
        $command = new InstallCommandFailureHarness;
        $command->setInput(new ArrayInput([], $command->getDefinition()));
        $composer = Double::for(Composer::class)->strict();
        $composer->expects('setWorkingPath')->never();
        $composer->expects('dumpAutoloads')->never();

        $this->assertSame(InstallCommand::FAILURE, $command->handle($this->filesystem, $composer));
        $this->assertSame(['package:create-sqlite-db'], $command->calls);
    }

    /**
     * Assert the generated Workbench classes use the installed namespaces.
     */
    private function assertGeneratedWorkbenchClasses(bool $prefix = true): void
    {
        $namespace = $prefix ? 'Workbench\\' : '';
        $otherNamespace = $prefix ? '' : 'Workbench\\';

        $user = $this->filesystem->get($this->path('workbench/app/Models/User.php'));
        $provider = $this->filesystem->get($this->path('workbench/app/Providers/WorkbenchServiceProvider.php'));
        $factory = $this->filesystem->get($this->path('workbench/database/factories/UserFactory.php'));
        $seeder = $this->filesystem->get($this->path('workbench/database/seeders/DatabaseSeeder.php'));

        $this->assertStringContainsString(sprintf('namespace %sApp\Models;', $namespace), $user);
        $this->assertStringContainsString(sprintf('use %sDatabase\Factories\UserFactory;', $namespace), $user);
        $this->assertStringContainsString('class User extends Authenticatable', $user);
        $this->assertStringContainsString('@use HasFactory<UserFactory>', $user);
        $this->assertStringNotContainsString(sprintf('use %sDatabase\Factories\UserFactory;', $otherNamespace), $user);

        $this->assertStringContainsString(sprintf('namespace %sApp\Providers;', $namespace), $provider);
        $this->assertStringContainsString('class WorkbenchServiceProvider extends ServiceProvider', $provider);

        $this->assertStringContainsString(sprintf('namespace %sDatabase\Factories;', $namespace), $factory);
        $this->assertStringContainsString(sprintf('use %sApp\Models\User;', $namespace), $factory);
        $this->assertStringContainsString('class UserFactory extends Factory', $factory);
        $this->assertStringNotContainsString(sprintf('use %sApp\Models\User;', $otherNamespace), $factory);

        $this->assertStringContainsString(sprintf('namespace %sDatabase\Seeders;', $namespace), $seeder);
        $this->assertStringContainsString(sprintf('use %sDatabase\Factories\UserFactory;', $namespace), $seeder);
        $this->assertStringContainsString('class DatabaseSeeder extends Seeder', $seeder);
        $this->assertStringContainsString('// UserFactory::new()->times(10)->create();', $seeder);
        $this->assertStringContainsString('UserFactory::new()->create([', $seeder);
    }

    /**
     * Run the package install command against the temporary package.
     *
     * @param array<int, string> $arguments
     * @param array<string, string> $environment
     */
    private function runInstallCommand(array $arguments = [], array $environment = [], bool $mustRun = true): Process
    {
        $process = new Process(
            [
                php_binary(),
                $this->componentPath('src/testbench/bin/testbench'),
                'package:install',
                ...$arguments,
            ],
            $this->workingPath,
            [
                'TESTBENCH_WORKING_PATH' => $this->workingPath,
                ...$environment,
            ],
        );

        $process->setTimeout(null);

        if ($mustRun) {
            $process->mustRun();
        } else {
            $process->run();
        }

        return $process;
    }

    /**
     * Run one interactive install step against the temporary package.
     *
     * @param 'copyWorkbenchBootstrapFiles'|'copyWorkbenchDotEnvFile' $step
     * @param array<string, mixed> $input
     * @param Closure(ComponentsFactory&DoubleInterface): mixed $expectations
     */
    private function runInstallCommandStep(string $step, array $input, Closure $expectations): void
    {
        $command = new class($this->filesystem, $this->workingPath, $step) extends InstallCommand {
            public function __construct(
                private readonly Filesystem $filesystem,
                private readonly string $workingPath,
                private readonly string $step
            ) {
                parent::__construct();
            }

            /**
             * Execute the console command.
             */
            public function handle(Filesystem $filesystem, Composer $composer): int
            {
                $this->{$this->step}($this->filesystem, $this->workingPath);

                return self::SUCCESS;
            }
        };

        $application = Double::for(Application::class, override: true)->strict();
        $consoleInput = new ArrayInput($input);
        $output = new NullOutput;
        $outputStyle = new OutputStyle($consoleInput, $output);
        $components = Double::for(ComponentsFactory::class)->strict();

        $this->filesystem->ensureDirectoryExists($this->path('workbench'));

        $command->setHypervel($application->instance());

        $application->allows('make')->with(OutputStyle::class, ['input' => $consoleInput, 'output' => $output])->returns($outputStyle);
        $application->allows('make')->with(Factory::class, ['output' => $outputStyle])->returns($components);
        $application->allows('bound')->returns(false);
        $application->allows('basePath')->with('.env.example')->returns($this->path('.env.example'));
        $application->allows('runningUnitTests')->returns(true);
        $application->allows('call')->with([$command, 'handle'])->resolves(fn (array $callback): int => $callback[0]->handle($this->filesystem, Double::for(Composer::class)->strict()));
        $components->allows('task');

        $expectations($components);

        $status = $command->run($consoleInput, $output);

        $this->assertSame(InstallCommand::SUCCESS, $status);
    }

    /**
     * Write composer.json into the temporary package.
     *
     * @param array<string, mixed> $overrides
     */
    private function writeComposerJson(array $overrides = []): void
    {
        $composer = array_replace_recursive([
            'name' => 'hypervel/install-command-test',
            'description' => 'Test package',
            'autoload' => [
                'psr-4' => [
                    'Package\\' => 'src/',
                ],
            ],
            'autoload-dev' => [
                'psr-4' => [
                    'Tests\\' => 'tests/',
                ],
            ],
        ], $overrides);

        $this->filesystem->put(
            $this->path('composer.json'),
            json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Get composer autoload-dev namespaces.
     *
     * @return array<string, array<int, string>|string>
     */
    private function composerAutoloadDevNamespaces(): array
    {
        /** @var array{autoload-dev: array{psr-4: array<string, array<int, string>|string>}} $composer */
        $composer = json_decode($this->filesystem->get($this->path('composer.json')), true, 512, JSON_THROW_ON_ERROR);

        return $composer['autoload-dev']['psr-4'];
    }

    /**
     * Get a temporary package path.
     */
    private function path(string $path): string
    {
        return join_paths($this->workingPath, $path);
    }

    /**
     * Get a component repository path.
     */
    private function componentPath(string $path): string
    {
        return join_paths(dirname(__DIR__, 4), $path);
    }
}

class InstallCommandFailureHarness extends InstallCommand
{
    /** @var list<string> */
    public array $calls = [];

    public function call(SymfonyCommand|string $command, array $arguments = []): int
    {
        $this->calls[] = is_string($command) ? $command : $command->getName();

        return self::FAILURE;
    }

    protected function configureComposerAutoloads(Composer $composer, Filesystem $filesystem, string $workingPath): array
    {
        return ['app' => 'Workbench\App\\', 'factories' => 'Workbench\Database\Factories\\', 'seeders' => 'Workbench\Database\Seeders\\'];
    }

    protected function prepareWorkbenchDirectories(Filesystem $filesystem, string $workingPath): void
    {
    }

    protected function copyTestbenchConfigurationFile(Filesystem $filesystem, string $workingPath, array $namespaces): void
    {
    }

    protected function copyWorkbenchFiles(Filesystem $filesystem, string $workingPath, array $namespaces): void
    {
    }

    protected function copyWorkbenchDotEnvFile(Filesystem $filesystem, string $workingPath): void
    {
    }

    protected function copyWorkbenchBootstrapFiles(Filesystem $filesystem, string $workingPath): void
    {
    }
}
