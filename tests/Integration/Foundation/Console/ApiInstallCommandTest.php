<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation\Console;

use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Console\ApiInstallCommand;
use Hypervel\Process\Exceptions\ProcessFailedException;
use Hypervel\Process\PendingProcess;
use Hypervel\Support\DotenvManager;
use Hypervel\Support\Facades\Process;
use Hypervel\Testing\ConsoleInput;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Testing\Fixtures\CleanupActions;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Exception\ProcessFailedException as SymfonyProcessFailedException;

use function array_slice;
use function dirname;
use function file_put_contents;
use function implode;
use function is_array;
use function is_dir;
use function str_contains;
use function str_replace;
use function substr_count;
use function touch;

class ApiInstallCommandTest extends \Hypervel\Testbench\TestCase
{
    use VerifiesDoubles;

    /**
     * Original bootstrap/app.php content to restore after each test.
     */
    private string $originalBootstrapContent;

    /**
     * Files created during tests that need cleanup.
     *
     * @var list<string>
     */
    private array $createdFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Save the original bootstrap/app.php so we can restore it after each test.
        $this->originalBootstrapContent = file_get_contents(
            $this->app->bootstrapPath('app.php')
        );

        // Write a skeleton-style bootstrap/app.php that the install command expects.
        file_put_contents(
            $this->app->bootstrapPath('app.php'),
            $this->skeletonBootstrapFixture()
        );

        TestableApiInstallCommand::$composerRequireCalls = [];

        $this->app->singleton(ApiInstallCommand::class, TestableApiInstallCommand::class);

        // Ensure the routes directory exists.
        if (! is_dir($this->app->basePath('routes'))) {
            mkdir($this->app->basePath('routes'), 0755, true);
        }

        // Ensure the database/migrations directory exists.
        if (! is_dir($this->app->databasePath('migrations'))) {
            mkdir($this->app->databasePath('migrations'), 0755, true);
        }
    }

    protected function tearDown(): void
    {
        $files = new Filesystem;
        $actions = [fn () => $files->replace(
            $this->app->bootstrapPath('app.php'),
            $this->originalBootstrapContent,
        )];

        foreach ($this->createdFiles as $file) {
            $actions[] = static function () use ($file, $files): void {
                if ($files->isFile($file) && ! $files->delete($file)) {
                    throw new RuntimeException("Unable to delete owned API install test file [{$file}].");
                }
            };
        }

        $actions[] = fn () => parent::tearDown();

        CleanupActions::run(...$actions);
    }

    public function testCreatesApiRoutesFile(): void
    {
        Process::fake();

        $apiRoutesPath = $this->app->basePath('routes/api.php');
        $this->createdFiles[] = $apiRoutesPath;

        $this->artisan('install:api', ['--without-migration-prompt' => true])
            ->assertOutputContains('Published API routes file.')
            ->assertSuccessful();

        $this->assertFileExists($apiRoutesPath);

        $contents = file_get_contents($apiRoutesPath);
        $this->assertStringContainsString('Hypervel\Http\Request', $contents);
        $this->assertStringContainsString('Hypervel\Support\Facades\Route', $contents);
        $this->assertStringContainsString("->middleware('auth:sanctum')", $contents);
    }

    public function testRefusesOverwriteWithoutForce(): void
    {
        Process::fake();

        $apiRoutesPath = $this->app->basePath('routes/api.php');
        $this->createdFiles[] = $apiRoutesPath;

        file_put_contents($apiRoutesPath, '<?php // existing');

        $this->artisan('install:api', ['--without-migration-prompt' => true])
            ->assertOutputContains('Using existing API routes file.')
            ->assertSuccessful();

        $this->assertStringContainsString("api: __DIR__ . '/../routes/api.php'", file_get_contents($this->app->bootstrapPath('app.php')));
        $this->assertSame('<?php // existing', file_get_contents($apiRoutesPath));
    }

    public function testOverwritesWithForce(): void
    {
        Process::fake();

        $apiRoutesPath = $this->app->basePath('routes/api.php');
        $this->createdFiles[] = $apiRoutesPath;

        file_put_contents($apiRoutesPath, '<?php // existing');

        $this->artisan('install:api', ['--force' => true, '--without-migration-prompt' => true])
            ->assertOutputContains('Published API routes file.')
            ->assertSuccessful();

        $contents = file_get_contents($apiRoutesPath);
        $this->assertStringContainsString('Hypervel\Http\Request', $contents);
    }

    #[TestWith([''])]
    #[TestWith(['using: null, api: null, '])]
    #[TestWith(['api: [], '])]
    public function testInsertsApiLineInBootstrapFile(string $options): void
    {
        Process::fake();
        file_put_contents(
            $this->app->bootstrapPath('app.php'),
            str_replace('web:', $options . 'web:', $this->skeletonBootstrapFixture())
        );

        $this->createdFiles[] = $this->app->basePath('routes/api.php');

        $this->artisan('install:api', ['--without-migration-prompt' => true])
            ->assertSuccessful();

        $bootstrapContent = file_get_contents($this->app->bootstrapPath('app.php'));

        $this->assertStringContainsString("api: __DIR__ . '/../routes/api.php',", $bootstrapContent);
        $this->assertSame(1, substr_count($bootstrapContent, 'api:'));
        $this->artisan('install:api', ['--force' => true, '--without-migration-prompt' => true])->assertSuccessful();
        $this->assertSame($bootstrapContent, file_get_contents($this->app->bootstrapPath('app.php')));
    }

    public function testCustomApiRegistrationOnTheWebLineIsPreserved(): void
    {
        Process::fake();
        $this->createdFiles[] = $this->app->basePath('routes/api.php');
        $bootstrap = $this->app->bootstrapPath('app.php');
        $source = str_replace("web.php',", "web.php', api: 'custom.php',", $this->skeletonBootstrapFixture());
        file_put_contents($bootstrap, $source);

        $this->artisan('install:api', ['--force' => true, '--without-migration-prompt' => true])->assertSuccessful();
        $this->assertSame($source, file_get_contents($bootstrap));
    }

    public function testApiRegistrationRequiresNamedRoutesWithoutUsing(): void
    {
        Process::fake();
        $this->createdFiles[] = $routes = $this->app->basePath('routes/api.php');
        $bootstrap = $this->app->bootstrapPath('app.php');
        $source = '<?php return \Hypervel\Foundation\Application::configure()->withRouting(using: static fn () => null)->create();';
        file_put_contents($bootstrap, $source);

        $this->artisan('install:api', ['--without-migration-prompt' => true])
            ->assertOutputContains("api: __DIR__ . '/../routes/api.php'")
            ->assertExitCode(1);
        $this->assertFileExists($routes);
        $this->assertSame($source, file_get_contents($bootstrap));

        $fixed = str_replace('using:', "api: __DIR__ . '/../routes/api.php', then:", $source);
        file_put_contents($bootstrap, $fixed);
        $this->artisan('install:api', ['--without-migration-prompt' => true])->assertSuccessful();
        $this->assertSame($fixed, file_get_contents($bootstrap));
    }

    public function testRegistersApiWithoutEditingComments(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/api.php');

        file_put_contents(
            $this->app->bootstrapPath('app.php'),
            str_replace('commands:', "// api: __DIR__ . '/../routes/api.php',\n        commands:", $this->skeletonBootstrapFixture()) . "\n// End of bootstrap"
        );

        $this->artisan('install:api', ['--without-migration-prompt' => true])
            ->assertSuccessful();

        $bootstrapContent = file_get_contents($this->app->bootstrapPath('app.php'));

        $this->assertSame(2, substr_count($bootstrapContent, "api: __DIR__ . '/../routes/api.php',"));
        $this->assertSame(2, substr_count($bootstrapContent, 'api:'));
        $this->assertStringContainsString('// api:', $bootstrapContent);
        $this->assertStringEndsWith('// End of bootstrap', $bootstrapContent);
    }

    public function testCallsSanctumComposerRequire(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/api.php');

        $this->artisan('install:api', ['--without-migration-prompt' => true])
            ->assertSuccessful();

        $this->assertCount(1, TestableApiInstallCommand::$composerRequireCalls);
        $this->assertSame(['hypervel/sanctum:^0.4'], TestableApiInstallCommand::$composerRequireCalls[0]['packages']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testInstallsPassportAndPublishesRoutesUsingItsGuard(bool $withoutMigrationPrompt): void
    {
        Process::fake();
        $apiRoutesPath = $this->app->basePath('routes/api.php');
        $this->createdFiles[] = $apiRoutesPath;

        $this->artisan('install:api', [
            '--passport' => true,
            '--env' => 'staging',
            '--without-migration-prompt' => $withoutMigrationPrompt,
        ])
            ->assertOutputContains('API scaffolding installed. Please add the [Hypervel\Passport\HasApiTokens] trait and [Hypervel\Passport\Contracts\OAuthenticatable] interface to your User model.')
            ->assertSuccessful();

        $this->assertSame([
            ['composer' => 'global', 'packages' => ['hypervel/passport:^0.4']],
        ], TestableApiInstallCommand::$composerRequireCalls);
        $this->assertStringContainsString("->middleware('auth:passport')", file_get_contents($apiRoutesPath));
        Process::assertRanInOrder([
            static fn (PendingProcess $process): bool => is_array($process->command)
                && array_slice($process->command, 2) === [
                    'passport:install',
                    ...($withoutMigrationPrompt ? ['--without-migration-prompt'] : []),
                    '--env=staging',
                    ...($process->tty ? [] : ['--no-interaction']),
                ]
                && $process->timeout === null,
        ]);
    }

    #[TestWith([0])]
    #[TestWith([17])]
    public function testPassportInstallerStreamsChildOutputAndPreservesFailure(int $exitCode): void
    {
        $files = new Filesystem;
        $artisan = $this->app->basePath('artisan');
        $original = $files->get($artisan);
        $this->createdFiles[] = $this->app->basePath('routes/api.php');
        $tester = $this->commandTester(new TestableApiInstallCommand);
        $this->createdFiles[] = $this->app->basePath('.env.installer');
        $files->put($this->app->basePath('.env.installer'), 'INSTALLER_PARENT_VALUE=stale');
        DotenvManager::reload([$this->app->basePath()], '.env.installer');
        $files->put($artisan, '<?php fwrite(STDOUT, implode(" ", $argv)); fwrite(STDERR, "child diagnostic" . getenv("INSTALLER_PARENT_VALUE")); exit(' . $exitCode . ');');

        try {
            try {
                $tester->execute(['--passport' => true, '--without-migration-prompt' => true], ['interactive' => false]);
                $this->assertSame(0, $exitCode);
            } catch (ProcessFailedException $exception) {
                $this->assertSame($exitCode, $exception->result->exitCode());
            }

            $output = $tester->getDisplay();
            $this->assertStringContainsString('passport:install --without-migration-prompt --no-interaction', $output);
            $this->assertStringContainsString('child diagnostic', $output);
            $this->assertStringNotContainsString('stale', $output);
            $this->assertSame($exitCode === 0, str_contains($output, 'API scaffolding installed.'));
        } finally {
            $files->put($artisan, $original);
        }
    }

    public function testPublishesSanctumMigrationWhenMissing(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/api.php');

        $this->createdFiles[] = $backup = $this->app->databasePath('migrations/2023_08_03_000000_create_personal_access_tokens_table.php.bak');
        touch($backup);

        $this->artisan('install:api', ['--env' => 'staging', '--without-migration-prompt' => true])
            ->assertSuccessful();

        Process::assertRan(fn (PendingProcess $process): bool => is_array($process->command)
            && $process->path === $this->app->basePath()
            && array_slice($process->command, 2) === [
                'vendor:publish',
                '--provider',
                'Hypervel\Sanctum\SanctumServiceProvider',
                '--env=staging',
                ...($process->tty ? [] : ['--no-interaction']),
            ]
            && $process->timeout === null);
    }

    public function testSkipsSanctumMigrationWhenExists(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/api.php');

        // Pre-create a matching migration file.
        $migrationPath = $this->app->databasePath('migrations/2023_08_03_000000_create_personal_access_tokens_table.php');
        file_put_contents($migrationPath, '<?php // migration');
        $this->createdFiles[] = $migrationPath;

        $this->artisan('install:api', ['--without-migration-prompt' => true])
            ->assertSuccessful();

        Process::assertNotRan(function (PendingProcess $process): bool {
            $command = implode(' ', (array) $process->command);

            return str_contains($command, 'vendor:publish');
        });
    }

    public function testPromptsMigrationByDefault(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/api.php');

        $input = (new ConsoleInput)->confirm('Would you like to run all pending database migrations?', false);

        $this->artisan('install:api', input: $input)
            ->assertSuccessful();
    }

    public function testSkipsMigrationPromptWithFlag(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/api.php');

        // Should not prompt — if it does, the test will fail with "unexpected question".
        $this->artisan('install:api', ['--without-migration-prompt' => true])
            ->assertSuccessful();
    }

    public function testOutputsHasApiTokensReminder(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/api.php');

        $this->artisan('install:api', ['--without-migration-prompt' => true])
            ->assertOutputContains('Hypervel\Sanctum\HasApiTokens')
            ->assertSuccessful();
    }

    public function testComposerFailureStopsInstallationBeforePublishingRoutes(): void
    {
        $directory = ParallelTesting::tempDir('ApiInstallCommandComposerFailure');
        $files = new Filesystem;
        $files->deleteDirectory($directory);
        $files->ensureDirectoryExists($directory);
        $composer = $directory . '/composer.php';
        $files->put($composer, '<?php exit(17);');
        $apiRoutesPath = $this->app->basePath('routes/api.php');
        $this->createdFiles[] = $apiRoutesPath;
        $tester = $this->commandTester(new ApiInstallCommand);

        try {
            $tester->execute([
                '--composer' => $composer,
                '--without-migration-prompt' => true,
            ]);
            $this->fail('Expected Composer installation to fail.');
        } catch (SymfonyProcessFailedException) {
        } finally {
            $files->deleteDirectory($directory);
        }

        $this->assertFileDoesNotExist($apiRoutesPath);
        $this->assertStringNotContainsString('Published API routes file.', $tester->getDisplay());
        $this->assertStringNotContainsString('API scaffolding installed.', $tester->getDisplay());
    }

    public function testFailedSanctumPublishingStopsInstallationBeforePublishingRoutes(): void
    {
        Process::fake(static fn () => Process::result(exitCode: 1));

        $apiRoutesPath = $this->app->basePath('routes/api.php');
        $this->createdFiles[] = $apiRoutesPath;
        $tester = $this->commandTester(new TestableApiInstallCommand);

        try {
            $tester->execute(['--without-migration-prompt' => true]);
            $this->fail('Expected Sanctum migration publishing to fail.');
        } catch (ProcessFailedException) {
        }

        $this->assertFileDoesNotExist($apiRoutesPath);
        $this->assertStringNotContainsString('Published API routes file.', $tester->getDisplay());
        $this->assertStringNotContainsString('API scaffolding installed.', $tester->getDisplay());
    }

    public function testUnreadableMigrationDirectoryStopsInstallation(): void
    {
        Process::fake();

        $directory = ParallelTesting::tempDir('ApiInstallCommandMigrationDirectory');
        $files = new Filesystem;
        $files->deleteDirectory($directory);
        $files->ensureDirectoryExists($directory);
        $migrationPath = $directory . '/migrations';
        $files->put($migrationPath, 'not a directory');
        $this->app->useDatabasePath($directory);
        $apiRoutesPath = $this->app->basePath('routes/api.php');
        $this->createdFiles[] = $apiRoutesPath;

        try {
            (void) $this->artisan('install:api', ['--without-migration-prompt' => true]);
            $this->fail('Expected migration directory enumeration to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame("Unable to read migration directory [{$migrationPath}].", $exception->getMessage());
        } finally {
            $files->deleteDirectory($directory);
        }

        $this->assertFileDoesNotExist($apiRoutesPath);
    }

    public function testApiRouteSourceReadFailurePreservesExistingRouteAndReportsNoSuccess(): void
    {
        Process::fake();

        $apiRoutesPath = $this->app->basePath('routes/api.php');
        $this->createdFiles[] = $apiRoutesPath;
        file_put_contents($apiRoutesPath, 'existing route');
        $source = dirname((new ReflectionClass(ApiInstallCommand::class))->getFileName()) . '/internal-stubs/api-routes.stub';
        $files = Double::for(new Filesystem)->passthru();
        $readException = new FileNotFoundException("File does not exist at path [{$source}].");
        $files->expects('get')->with($source)->throws($readException);
        $this->app->instance('files', $files);
        $tester = $this->commandTester(new TestableApiInstallCommand);

        try {
            $tester->execute(['--force' => true, '--without-migration-prompt' => true]);
            $this->fail('Expected API route stub reading to fail.');
        } catch (FileNotFoundException $exception) {
            $this->assertSame($readException, $exception);
        }

        $this->assertSame('existing route', file_get_contents($apiRoutesPath));
        $this->assertStringNotContainsString('Published API routes file.', $tester->getDisplay());
        $this->assertStringNotContainsString('API scaffolding installed.', $tester->getDisplay());
    }

    public function testApiRouteReplacementFailurePreservesExistingRouteAndReportsNoSuccess(): void
    {
        Process::fake();

        $apiRoutesPath = $this->app->basePath('routes/api.php');
        $this->createdFiles[] = $apiRoutesPath;
        file_put_contents($apiRoutesPath, 'existing route');
        chmod($apiRoutesPath, 0640);
        $files = Double::for(new Filesystem)->passthru();
        $publicationException = new RuntimeException('Unable to publish API route file.');
        $files->expects('replace')
            ->with($apiRoutesPath, Argument::type('string'), 0640)
            ->throws($publicationException);
        $this->app->instance('files', $files);
        $tester = $this->commandTester(new TestableApiInstallCommand);

        try {
            $tester->execute(['--force' => true, '--without-migration-prompt' => true]);
            $this->fail('Expected API route publication to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($publicationException, $exception);
        }

        $this->assertSame('existing route', file_get_contents($apiRoutesPath));
        $this->assertSame(0640, fileperms($apiRoutesPath) & 0777);
        $this->assertStringNotContainsString('Published API routes file.', $tester->getDisplay());
        $this->assertStringNotContainsString('API scaffolding installed.', $tester->getDisplay());
    }

    public function testBootstrapReadFailureReportsNoRouteOrInstallationSuccess(): void
    {
        Process::fake();

        $apiRoutesPath = $this->app->basePath('routes/api.php');
        $bootstrapPath = $this->app->bootstrapPath('app.php');
        $this->createdFiles[] = $apiRoutesPath;
        $files = Double::for(new Filesystem)->passthru();
        $readException = new FileNotFoundException("File does not exist at path [{$bootstrapPath}].");
        $files->allows('get')->with($bootstrapPath)->throws($readException);
        $this->app->instance('files', $files);
        $tester = $this->commandTester(new TestableApiInstallCommand);

        try {
            $tester->execute(['--without-migration-prompt' => true]);
            $this->fail('Expected bootstrap file reading to fail.');
        } catch (FileNotFoundException $exception) {
            $this->assertSame($readException, $exception);
        }

        $this->assertFileExists($apiRoutesPath);
        $this->assertStringNotContainsString('Published API routes file.', $tester->getDisplay());
        $this->assertStringNotContainsString('API scaffolding installed.', $tester->getDisplay());
    }

    public function testBootstrapReplacementFailurePreservesTheExistingApplicationBootstrap(): void
    {
        Process::fake();

        $apiRoutesPath = $this->app->basePath('routes/api.php');
        $bootstrapPath = $this->app->bootstrapPath('app.php');
        $bootstrapContent = file_get_contents($bootstrapPath);
        $bootstrapPermissions = fileperms($bootstrapPath) & 0777;
        $this->createdFiles[] = $apiRoutesPath;
        $files = Double::for(new Filesystem)->passthru();
        $publicationException = new RuntimeException('Unable to update the application bootstrap file.');
        $files->allows('replace')
            ->with($bootstrapPath, Argument::type('string'), $bootstrapPermissions)
            ->throws($publicationException);
        $this->app->instance('files', $files);
        $tester = $this->commandTester(new TestableApiInstallCommand);

        try {
            $tester->execute(['--without-migration-prompt' => true]);
            $this->fail('Expected application bootstrap publication to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($publicationException, $exception);
        }

        $this->assertSame($bootstrapContent, file_get_contents($bootstrapPath));
        $this->assertSame($bootstrapPermissions, fileperms($bootstrapPath) & 0777);
        $this->assertFileExists($apiRoutesPath);
        $this->assertStringNotContainsString('Published API routes file.', $tester->getDisplay());
        $this->assertStringNotContainsString('API scaffolding installed.', $tester->getDisplay());
    }

    /**
     * Get a skeleton-style bootstrap/app.php fixture with only web + commands + health.
     */
    private function skeletonBootstrapFixture(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

use Hypervel\Foundation\Application;
use Hypervel\Foundation\Configuration\Exceptions;
use Hypervel\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
PHP;
    }

    /**
     * Create a tester for an API installer command.
     */
    private function commandTester(ApiInstallCommand $command): CommandTester
    {
        $command->setHypervel($this->app);
        $application = new ConsoleApplication;
        $application->addCommand($command);

        return new CommandTester($command);
    }
}

/**
 * Testable ApiInstallCommand that overrides requireComposerPackages to record
 * calls without actually running Composer (which uses raw Symfony Process,
 * not the fakeable facade).
 */
class TestableApiInstallCommand extends ApiInstallCommand
{
    /** @var list<array{composer: string, packages: array<int, string>}> */
    public static array $composerRequireCalls = [];

    /**
     * Record dependency installation without running Composer.
     */
    protected function requireComposerPackages(string $composer, array $packages, bool $pretend = false): void
    {
        static::$composerRequireCalls[] = ['composer' => $composer, 'packages' => $packages];
    }
}
