<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation\Console;

use Composer\InstalledVersions;
use Dotenv\Dotenv;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Console\BroadcastingInstallCommand;
use Hypervel\Process\Exceptions\ProcessFailedException;
use Hypervel\Process\PendingProcess;
use Hypervel\Support\Facades\ParallelTesting;
use Hypervel\Support\Facades\Process;
use Hypervel\Tests\Testing\Fixtures\CleanupActions;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Exception\ProcessFailedException as SymfonyProcessFailedException;

use function array_filter;
use function array_slice;
use function base64_decode;
use function dirname;
use function file_put_contents;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function json_encode;
use function str_repeat;
use function strlen;
use function substr;
use function substr_count;

class BroadcastingInstallCommandTest extends \Hypervel\Testbench\TestCase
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

    /**
     * Original .env content (null if .env didn't exist before the test).
     */
    private ?string $originalEnvContent = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Save the original bootstrap/app.php.
        $this->originalBootstrapContent = file_get_contents(
            $this->app->bootstrapPath('app.php')
        );

        // Write a skeleton-style bootstrap/app.php.
        file_put_contents(
            $this->app->bootstrapPath('app.php'),
            $this->skeletonBootstrapFixture()
        );

        TestableBroadcastingInstallCommand::$composerRequireCalls = [];

        $this->app->singleton(BroadcastingInstallCommand::class, TestableBroadcastingInstallCommand::class);

        // Ensure routes/ directory exists.
        if (! is_dir($this->app->basePath('routes'))) {
            mkdir($this->app->basePath('routes'), 0755, true);
        }

        // Ensure resources/js/ directory exists.
        if (! is_dir($this->app->resourcePath('js'))) {
            mkdir($this->app->resourcePath('js'), 0755, true);
        }

        // Create resources/js/app.js (the command checks for this to append echo import).
        $appJsPath = $this->app->resourcePath('js/app.js');
        if (! is_file($appJsPath)) {
            file_put_contents($appJsPath, '//' . PHP_EOL);
            $this->createdFiles[] = $appJsPath;
        }

        // Save or create .env (Env::writeVariable requires it to exist).
        $envPath = $this->app->basePath('.env');
        if (is_file($envPath)) {
            $this->originalEnvContent = file_get_contents($envPath);
        } else {
            $this->originalEnvContent = null;
            file_put_contents($envPath, 'BROADCAST_CONNECTION=log' . PHP_EOL);
        }
    }

    protected function tearDown(): void
    {
        $files = new Filesystem;
        $actions = [fn () => $files->replace(
            $this->app->bootstrapPath('app.php'),
            $this->originalBootstrapContent,
        )];

        $envPath = $this->app->basePath('.env');

        if ($this->originalEnvContent === null) {
            $actions[] = static function () use ($envPath, $files): void {
                if ($files->isFile($envPath) && ! $files->delete($envPath)) {
                    throw new RuntimeException("Unable to delete the owned broadcasting test environment file [{$envPath}].");
                }
            };
        } else {
            $actions[] = fn () => $files->replace($envPath, $this->originalEnvContent);
        }

        $broadcastingConfig = $this->app->configPath('broadcasting.php');

        $actions[] = static function () use ($broadcastingConfig, $files): void {
            if ($files->isFile($broadcastingConfig) && ! $files->delete($broadcastingConfig)) {
                throw new RuntimeException("Unable to delete the owned broadcasting config file [{$broadcastingConfig}].");
            }
        };

        foreach ($this->createdFiles as $file) {
            $actions[] = static function () use ($file, $files): void {
                if ($files->isFile($file) && ! $files->delete($file)) {
                    throw new RuntimeException("Unable to delete owned broadcasting install test file [{$file}].");
                }
            };
        }

        $actions[] = fn () => parent::tearDown();

        CleanupActions::run(...$actions);
    }

    public function testCreatesChannelsRouteFile(): void
    {
        Process::fake();

        $channelsPath = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $channelsPath;

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true, '--without-node' => true])
            ->expectsOutputToContain("Published 'channels' route file.")
            ->assertSuccessful();

        $this->assertFileExists($channelsPath);

        $contents = file_get_contents($channelsPath);
        $this->assertStringContainsString('Hypervel\Support\Facades\Broadcast', $contents);
        $this->assertStringContainsString('declare(strict_types=1)', $contents);
    }

    public function testSkipsChannelsRouteFileWithoutForce(): void
    {
        Process::fake();

        $channelsPath = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $channelsPath;

        file_put_contents($channelsPath, '<?php // existing');

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true, '--without-node' => true])
            ->assertSuccessful();

        // File should NOT have been overwritten.
        $this->assertSame('<?php // existing', file_get_contents($channelsPath));
    }

    public function testOverwritesChannelsRouteFileWithForce(): void
    {
        Process::fake();

        $channelsPath = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $channelsPath;

        file_put_contents($channelsPath, '<?php // existing');
        chmod($channelsPath, 0640);

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true, '--without-node' => true, '--force' => true])
            ->expectsOutputToContain("Published 'channels' route file.")
            ->assertSuccessful();

        $contents = file_get_contents($channelsPath);
        $this->assertStringContainsString('Hypervel\Support\Facades\Broadcast', $contents);
        $this->assertSame(0640, fileperms($channelsPath) & 0777);
    }

    public function testInsertsChannelsLineInBootstrapFile(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true, '--without-node' => true])
            ->assertSuccessful();

        $bootstrapContent = file_get_contents($this->app->bootstrapPath('app.php'));

        $this->assertStringContainsString("channels: __DIR__ . '/../routes/channels.php',", $bootstrapContent);
        // Verify it was inserted after the commands line.
        $this->assertStringContainsString(
            "commands: __DIR__ . '/../routes/console.php'," . PHP_EOL . "        channels: __DIR__ . '/../routes/channels.php',",
            $bootstrapContent
        );
    }

    public function testUncommentsChannelsLineWhenCommentedOut(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');

        file_put_contents(
            $this->app->bootstrapPath('app.php'),
            $this->skeletonBootstrapFixtureWithCommentedChannels()
        );

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true, '--without-node' => true])
            ->assertSuccessful();

        $bootstrapContent = file_get_contents($this->app->bootstrapPath('app.php'));

        $this->assertStringContainsString("channels: __DIR__ . '/../routes/channels.php',", $bootstrapContent);
        $this->assertStringNotContainsString('// channels:', $bootstrapContent);
    }

    public function testFallsBackToWithRoutingInsertion(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');

        // Write a bootstrap with withRouting but no commands: line.
        file_put_contents(
            $this->app->bootstrapPath('app.php'),
            $this->skeletonBootstrapFixtureMinimal()
        );

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true, '--without-node' => true])
            ->assertSuccessful();

        $bootstrapContent = file_get_contents($this->app->bootstrapPath('app.php'));

        $this->assertStringContainsString("channels: __DIR__ . '/../routes/channels.php',", $bootstrapContent);
    }

    public function testReportsManualRegistrationWhenBootstrapHasNoRouting(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');

        $bootstrapPath = $this->app->bootstrapPath('app.php');
        file_put_contents($bootstrapPath, $this->skeletonBootstrapFixtureWithoutRouting());

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true, '--without-node' => true])
            ->expectsOutputToContain('Unable to register broadcast routes.')
            ->assertSuccessful();

        $this->assertSame($this->skeletonBootstrapFixtureWithoutRouting(), file_get_contents($bootstrapPath));
    }

    public function testWritesBroadcastConnectionEnv(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true, '--without-node' => true])
            ->assertSuccessful();

        $envContent = file_get_contents($this->app->basePath('.env'));
        $this->assertStringContainsString('BROADCAST_CONNECTION=reverb', $envContent);
    }

    public function testCreatesEchoJsFromReverbStub(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');

        $echoJsPath = $this->app->resourcePath('js/echo.js');
        $this->createdFiles[] = $echoJsPath;

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true, '--without-node' => true])
            ->assertSuccessful();

        $this->assertFileExists($echoJsPath);
        $contents = file_get_contents($echoJsPath);
        $this->assertStringContainsString("broadcaster: 'reverb'", $contents);
    }

    public function testCreatesEchoJsFromPusherStub(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');

        $echoJsPath = $this->app->resourcePath('js/echo.js');
        $this->createdFiles[] = $echoJsPath;

        // Pusher is already installed (InstalledVersions returns true), so
        // installDriverPackages() skips. collectPusherConfig() prompts for credentials.
        $this->artisan('install:broadcasting', ['--pusher' => true, '--without-node' => true])
            ->expectsQuestion('Pusher App ID', 'test-id')
            ->expectsQuestion('Pusher App Key', 'test-key')
            ->expectsQuestion('Pusher App Secret', 'test-secret')
            ->expectsQuestion('Pusher App Cluster', 'mt1')
            ->assertSuccessful();

        $this->assertFileExists($echoJsPath);
        $contents = file_get_contents($echoJsPath);
        $this->assertStringContainsString('broadcaster: "pusher"', $contents);
    }

    public function testCreatesEchoJsFromAblyStub(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');

        $echoJsPath = $this->app->resourcePath('js/echo.js');
        $this->createdFiles[] = $echoJsPath;

        // Ably is already installed. collectAblyConfig() prompts for key.
        $this->artisan('install:broadcasting', ['--ably' => true, '--without-node' => true])
            ->expectsQuestion('Ably Key', 'test-key:test-public')
            ->assertSuccessful();

        $this->assertFileExists($echoJsPath);
        $contents = file_get_contents($echoJsPath);
        $this->assertStringContainsString('broadcaster: "pusher"', $contents);
        $this->assertStringContainsString('VITE_ABLY_PUBLIC_KEY', $contents);
    }

    public function testAppendsEchoImportToAppJs(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $this->app->resourcePath('js/echo.js');

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true, '--without-node' => true])
            ->assertSuccessful();

        $appJsContent = file_get_contents($this->app->resourcePath('js/app.js'));
        $this->assertStringContainsString("import './echo'", $appJsContent);
    }

    public function testDoesNotDuplicateEchoImport(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $this->app->resourcePath('js/echo.js');

        // Pre-populate app.js with the echo import already present.
        file_put_contents(
            $this->app->resourcePath('js/app.js'),
            "import './echo';" . PHP_EOL
        );

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true, '--without-node' => true])
            ->assertSuccessful();

        $appJsContent = file_get_contents($this->app->resourcePath('js/app.js'));
        // Should appear exactly once.
        $this->assertSame(1, substr_count($appJsContent, './echo'));
    }

    public function testVueAppsUseStandardEchoConfiguration(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $this->app->resourcePath('js/echo.js');

        // Create a package.json that declares Vue as a dependency.
        $packageJsonPath = $this->app->basePath('package.json');
        file_put_contents($packageJsonPath, json_encode(['dependencies' => ['vue' => '^3.0']]));
        $this->createdFiles[] = $packageJsonPath;

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true, '--without-node' => true])
            ->assertSuccessful();

        $appJsContent = file_get_contents($this->app->resourcePath('js/app.js'));
        $this->assertStringContainsString("import './echo'", $appJsContent);
        $this->assertStringNotContainsString('@laravel/echo-vue', $appJsContent);

        $this->assertFileExists($this->app->resourcePath('js/echo.js'));
    }

    public function testInjectsEchoConfigIntoReactAppJsx(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');

        // Create a package.json that declares React as a dependency.
        $packageJsonPath = $this->app->basePath('package.json');
        file_put_contents($packageJsonPath, json_encode(['dependencies' => ['react' => '^18.0']]));
        $this->createdFiles[] = $packageJsonPath;

        // Create resources/js/app.jsx (the second candidate — app.tsx does NOT exist).
        $appJsxPath = $this->app->resourcePath('js/app.jsx');
        $imports = 'import React from "react";' . PHP_EOL . 'import { useEcho } from "@laravel/echo-react";' . PHP_EOL;
        file_put_contents($appJsxPath, $imports);
        $this->createdFiles[] = $appJsxPath;

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true, '--without-node' => true])
            ->expectsOutputToContain('Echo configuration added to [app.jsx].')
            ->assertSuccessful();

        $appJsxContent = file_get_contents($appJsxPath);
        $this->assertStringStartsWith($imports . "import { configureEcho } from '@laravel/echo-react'", $appJsxContent);
        $this->assertStringContainsString("broadcaster: 'reverb'", $appJsxContent);

        // Framework-specific path should NOT create echo.js.
        $this->assertFileDoesNotExist($this->app->resourcePath('js/echo.js'));

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true, '--without-node' => true])
            ->assertSuccessful();

        $this->assertSame($appJsxContent, file_get_contents($appJsxPath));
    }

    public function testInstallsReverbPackageAndRunsInstall(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $this->app->resourcePath('js/echo.js');

        // --reverb WITHOUT --without-reverb: triggers the Reverb install prompt.
        $this->withoutInstalledReverb(function (): void {
            $this->artisan('install:broadcasting', ['--reverb' => true, '--env' => 'staging', '--without-node' => true])
                ->expectsConfirmation('Would you like to install Hypervel Reverb?', 'yes')
                ->assertSuccessful();
        });

        // Verify composer require was called for reverb.
        $reverbCalls = array_filter(TestableBroadcastingInstallCommand::$composerRequireCalls, function (array $call): bool {
            return in_array('hypervel/reverb:^0.4', $call['packages'], true);
        });
        $this->assertCount(1, $reverbCalls);

        // Verify reverb:install was run via the Process facade.
        Process::assertRan(function (PendingProcess $process): bool {
            return is_array($process->command)
                && array_slice($process->command, 2) === [
                    'reverb:install',
                    '--env=staging',
                    ...($process->tty ? [] : ['--no-interaction']),
                ]
                && $process->timeout === null;
        });
    }

    public function testInstalledReverbSkipsComposerAndRunsReverbInstall(): void
    {
        Process::fake();

        $envPath = $this->app->basePath('.env');
        $initialEnv = file_get_contents($envPath);
        $this->createdFiles[] = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $this->app->resourcePath('js/echo.js');

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-node' => true])
            ->assertSuccessful();

        $this->assertSame([], TestableBroadcastingInstallCommand::$composerRequireCalls);
        $this->assertSame($initialEnv, file_get_contents($envPath));
        Process::assertRan(static fn (PendingProcess $process): bool => is_array($process->command)
            && array_slice($process->command, 2) === ['reverb:install', ...($process->tty ? [] : ['--no-interaction'])]
            && $process->timeout === null);
    }

    public function testSkipsNodeDepsWithFlag(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $this->app->resourcePath('js/echo.js');

        // --without-node should not prompt. If it does, the test fails with "unexpected question".
        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true, '--without-node' => true])
            ->assertSuccessful();
    }

    public function testWritesPusherEnvVariables(): void
    {
        Process::fake();

        file_put_contents(
            $this->app->basePath('.env'),
            'APP_NAME=Hypervel' . PHP_EOL . 'BROADCAST_CONNECTION=log' . PHP_EOL . PHP_EOL . 'VITE_APP_NAME="${APP_NAME}"' . PHP_EOL
        );

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $this->app->resourcePath('js/echo.js');

        $this->artisan('install:broadcasting', ['--pusher' => true, '--without-node' => true])
            ->expectsQuestion('Pusher App ID', 'my-app-id')
            ->expectsQuestion('Pusher App Key', 'my-key')
            ->expectsQuestion('Pusher App Secret', 'my-secret')
            ->expectsQuestion('Pusher App Cluster', 'eu')
            ->assertSuccessful();

        $envContent = (string) file_get_contents($this->app->basePath('.env'));
        // Hyphens in values trigger quoting in Env::writeVariables.
        $this->assertStringContainsString('PUSHER_APP_ID="my-app-id"', $envContent);
        $this->assertStringContainsString('PUSHER_APP_KEY="my-key"', $envContent);
        $this->assertStringContainsString('PUSHER_APP_SECRET="my-secret"', $envContent);
        $this->assertStringContainsString('PUSHER_APP_CLUSTER=eu', $envContent);

        $variables = Dotenv::parse($envContent);
        $this->assertSame('Hypervel', $variables['VITE_APP_NAME']);
        $this->assertSame('', $variables['PUSHER_HOST']);
        $this->assertSame('my-key', $variables['VITE_PUSHER_APP_KEY']);
        $this->assertSame('eu', $variables['VITE_PUSHER_APP_CLUSTER']);
        $this->assertSame('', $variables['VITE_PUSHER_HOST']);
        $this->assertSame('443', $variables['VITE_PUSHER_PORT']);
        $this->assertSame('https', $variables['VITE_PUSHER_SCHEME']);
    }

    public function testWritesAblyVariablesToTheSelectedEnvironmentFile(): void
    {
        Process::fake();

        $this->app->loadEnvironmentFrom('.env.ably');
        $environmentFile = $this->app->environmentFilePath();
        $this->createdFiles[] = $environmentFile;
        file_put_contents($environmentFile, 'BROADCAST_CONNECTION=log' . PHP_EOL);

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $this->app->resourcePath('js/echo.js');

        $this->artisan('install:broadcasting', ['--ably' => true, '--without-node' => true])
            ->expectsQuestion('Ably Key', 'abc123:public456')
            ->assertSuccessful();

        $envContent = file_get_contents($environmentFile);
        $this->assertStringContainsString('BROADCAST_CONNECTION=ably', $envContent);
        // The colon in the key triggers quoting in Env::writeVariables.
        $this->assertStringContainsString('ABLY_KEY="abc123:public456"', $envContent);
        $this->assertStringContainsString('ABLY_PUBLIC_KEY=abc123', $envContent);
    }

    public function testConfigPublishFailureStopsInstallationBeforeWritingRoutes(): void
    {
        Process::fake();

        $channelsPath = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $channelsPath;
        $tester = $this->commandTester(new FailingConfigBroadcastingInstallCommand);

        try {
            $tester->execute(['--reverb' => true, '--without-reverb' => true, '--without-node' => true]);
            $this->fail('Expected broadcasting configuration publication to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to publish the broadcasting configuration file.', $exception->getMessage());
        }

        $this->assertFileDoesNotExist($channelsPath);
        $this->assertSame([], TestableBroadcastingInstallCommand::$composerRequireCalls);
        $this->assertStringNotContainsString("Published 'channels' route file.", $tester->getDisplay());
    }

    public function testChannelsSourceReadFailurePreservesExistingRouteAndReportsNoSuccess(): void
    {
        Process::fake();

        $channelsPath = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $channelsPath;
        file_put_contents($channelsPath, 'existing route');
        $source = dirname((new ReflectionClass(BroadcastingInstallCommand::class))->getFileName())
            . '/stubs/broadcasting-routes.stub';
        $files = Double::for(new Filesystem)->passthru();
        $readException = new FileNotFoundException("File does not exist at path [{$source}].");
        $files->expects('get')->with($source)->throws($readException);
        $this->app->instance('files', $files);
        $tester = $this->commandTester(new TestableBroadcastingInstallCommand);

        try {
            $tester->execute([
                '--reverb' => true,
                '--without-reverb' => true,
                '--without-node' => true,
                '--force' => true,
            ]);
            $this->fail('Expected broadcasting route stub reading to fail.');
        } catch (FileNotFoundException $exception) {
            $this->assertSame($readException, $exception);
        }

        $this->assertSame('existing route', file_get_contents($channelsPath));
        $this->assertStringNotContainsString("Published 'channels' route file.", $tester->getDisplay());
    }

    public function testChannelsReplacementFailurePreservesExistingRouteAndReportsNoSuccess(): void
    {
        Process::fake();

        $channelsPath = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $channelsPath;
        file_put_contents($channelsPath, 'existing route');
        chmod($channelsPath, 0640);
        $files = Double::for(new Filesystem)->passthru();
        $publicationException = new RuntimeException('Unable to publish broadcasting route file.');
        $files->allows('replace')
            ->with($channelsPath, Argument::type('string'), 0640)
            ->throws($publicationException);
        $this->app->instance('files', $files);
        $tester = $this->commandTester(new TestableBroadcastingInstallCommand);

        try {
            $tester->execute([
                '--reverb' => true,
                '--without-reverb' => true,
                '--without-node' => true,
                '--force' => true,
            ]);
            $this->fail('Expected broadcasting route publication to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($publicationException, $exception);
        }

        $this->assertSame('existing route', file_get_contents($channelsPath));
        $this->assertSame(0640, fileperms($channelsPath) & 0777);
        $this->assertStringNotContainsString("Published 'channels' route file.", $tester->getDisplay());
    }

    public function testBootstrapReadFailureStopsBeforeEnvironmentAndJavaScriptChanges(): void
    {
        Process::fake();

        $channelsPath = $this->app->basePath('routes/channels.php');
        $bootstrapPath = $this->app->bootstrapPath('app.php');
        $appJsPath = $this->app->resourcePath('js/app.js');
        $envPath = $this->app->basePath('.env');
        $originalAppJs = file_get_contents($appJsPath);
        $originalEnv = file_get_contents($envPath);
        $this->createdFiles[] = $channelsPath;
        $files = Double::for(new Filesystem)->passthru();
        $readException = new FileNotFoundException("File does not exist at path [{$bootstrapPath}].");
        $files->allows('get')->with($bootstrapPath)->throws($readException);
        $this->app->instance('files', $files);
        $tester = $this->commandTester(new TestableBroadcastingInstallCommand);

        try {
            $tester->execute(['--reverb' => true, '--without-reverb' => true, '--without-node' => true]);
            $this->fail('Expected bootstrap file reading to fail.');
        } catch (FileNotFoundException $exception) {
            $this->assertSame($readException, $exception);
        }

        $this->assertFileExists($channelsPath);
        $this->assertSame($originalAppJs, file_get_contents($appJsPath));
        $this->assertSame($originalEnv, file_get_contents($envPath));
    }

    public function testBootstrapReplacementFailurePreservesTheExistingApplicationBootstrap(): void
    {
        Process::fake();

        $channelsPath = $this->app->basePath('routes/channels.php');
        $bootstrapPath = $this->app->bootstrapPath('app.php');
        $appJsPath = $this->app->resourcePath('js/app.js');
        $envPath = $this->app->basePath('.env');
        $bootstrapContent = file_get_contents($bootstrapPath);
        $bootstrapPermissions = fileperms($bootstrapPath) & 0777;
        $appJsContent = file_get_contents($appJsPath);
        $envContent = file_get_contents($envPath);
        $this->createdFiles[] = $channelsPath;
        $files = Double::for(new Filesystem)->passthru();
        $publicationException = new RuntimeException('Unable to update the application bootstrap file.');
        $files->allows('replace')
            ->with($bootstrapPath, Argument::type('string'), $bootstrapPermissions)
            ->throws($publicationException);
        $this->app->instance('files', $files);
        $tester = $this->commandTester(new TestableBroadcastingInstallCommand);

        try {
            $tester->execute(['--reverb' => true, '--without-reverb' => true, '--without-node' => true]);
            $this->fail('Expected application bootstrap publication to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($publicationException, $exception);
        }

        $this->assertSame($bootstrapContent, file_get_contents($bootstrapPath));
        $this->assertSame($bootstrapPermissions, fileperms($bootstrapPath) & 0777);
        $this->assertFileExists($channelsPath);
        $this->assertStringContainsString("Published 'channels' route file.", $tester->getDisplay());
        $this->assertSame($appJsContent, file_get_contents($appJsPath));
        $this->assertSame($envContent, file_get_contents($envPath));
        $this->assertSame([], TestableBroadcastingInstallCommand::$composerRequireCalls);
        Process::assertNothingRan();
    }

    public function testEchoStubReadFailureDoesNotCreateEchoScript(): void
    {
        Process::fake();

        $channelsPath = $this->app->basePath('routes/channels.php');
        $echoPath = $this->app->resourcePath('js/echo.js');
        $source = dirname((new ReflectionClass(BroadcastingInstallCommand::class))->getFileName())
            . '/stubs/echo-js-reverb.stub';
        $this->createdFiles[] = $channelsPath;
        $this->createdFiles[] = $echoPath;
        $files = Double::for(new Filesystem)->passthru();
        $readException = new FileNotFoundException("File does not exist at path [{$source}].");
        $files->allows('get')->with($source)->throws($readException);
        $this->app->instance('files', $files);
        $tester = $this->commandTester(new TestableBroadcastingInstallCommand);

        try {
            $tester->execute(['--reverb' => true, '--without-reverb' => true, '--without-node' => true]);
            $this->fail('Expected Echo stub reading to fail.');
        } catch (FileNotFoundException $exception) {
            $this->assertSame($readException, $exception);
        }

        $this->assertFileDoesNotExist($echoPath);
    }

    public function testAppScriptReplacementFailurePreservesExistingScript(): void
    {
        Process::fake();

        $channelsPath = $this->app->basePath('routes/channels.php');
        $echoPath = $this->app->resourcePath('js/echo.js');
        $appJsPath = $this->app->resourcePath('js/app.js');
        $this->createdFiles[] = $channelsPath;
        $this->createdFiles[] = $echoPath;
        file_put_contents($appJsPath, '// existing app script' . PHP_EOL);
        chmod($appJsPath, 0640);
        $files = Double::for(new Filesystem)->passthru();
        $publicationException = new RuntimeException('Unable to update application script.');
        $files->allows('replace')
            ->with($appJsPath, Argument::type('string'), 0640)
            ->throws($publicationException);
        $this->app->instance('files', $files);
        $tester = $this->commandTester(new TestableBroadcastingInstallCommand);

        try {
            $tester->execute(['--reverb' => true, '--without-reverb' => true, '--without-node' => true]);
            $this->fail('Expected application script publication to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($publicationException, $exception);
        }

        $this->assertSame('// existing app script' . PHP_EOL, file_get_contents($appJsPath));
        $this->assertSame(0640, fileperms($appJsPath) & 0777);
    }

    public function testMalformedPackageJsonFailsExplicitly(): void
    {
        Process::fake();

        $channelsPath = $this->app->basePath('routes/channels.php');
        $echoPath = $this->app->resourcePath('js/echo.js');
        $packageJsonPath = $this->app->basePath('package.json');
        $this->createdFiles[] = $channelsPath;
        $this->createdFiles[] = $echoPath;
        $this->createdFiles[] = $packageJsonPath;
        file_put_contents($packageJsonPath, '{invalid json');
        $tester = $this->commandTester(new TestableBroadcastingInstallCommand);

        try {
            $tester->execute(['--reverb' => true, '--without-reverb' => true, '--without-node' => true]);
            $this->fail('Expected malformed package JSON to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame("Unable to parse package file [{$packageJsonPath}].", $exception->getMessage());
            $this->assertInstanceOf(JsonException::class, $exception->getPrevious());
        }

        $this->assertFileDoesNotExist($echoPath);
    }

    public function testFailedReverbInstallationDoesNotReportSuccessOrInstallNodeDependencies(): void
    {
        Process::fake(static fn () => Process::result(exitCode: 1));

        $envPath = $this->app->basePath('.env');
        $initialEnv = file_get_contents($envPath);
        $channelsPath = $this->app->basePath('routes/channels.php');
        $echoPath = $this->app->resourcePath('js/echo.js');
        $this->createdFiles[] = $channelsPath;
        $this->createdFiles[] = $echoPath;
        $tester = $this->commandTester(new TestableBroadcastingInstallCommand);
        $tester->setInputs(['yes']);

        try {
            $this->withoutInstalledReverb(fn () => $tester->execute(['--reverb' => true, '--without-node' => true]));
            $this->fail('Expected Reverb installation to fail.');
        } catch (ProcessFailedException) {
        }

        $this->assertStringNotContainsString('Reverb installed successfully.', $tester->getDisplay());
        $this->assertSame($initialEnv, file_get_contents($envPath));
        $this->assertFileDoesNotExist($echoPath);
    }

    #[TestWith(['--mercure'])]
    #[TestWith(['--reverb'])]
    public function testFailedComposerInstallationPreservesSelectedEnvironmentFile(string $driverOption): void
    {
        Process::fake();

        $this->app->loadEnvironmentFrom('.env.failing');
        $environmentFile = $this->app->environmentFilePath();
        $this->createdFiles[] = $environmentFile;
        $initialEnv = 'BROADCAST_CONNECTION=log' . PHP_EOL;
        file_put_contents($environmentFile, $initialEnv);

        $echoPath = $this->app->resourcePath('js/echo.js');
        $this->createdFiles[] = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $echoPath;

        $directory = ParallelTesting::tempDir('BroadcastingInstallCommandComposerFailure');
        $files = new Filesystem;
        $files->ensureDirectoryExists($directory);
        $composer = $directory . '/composer.php';
        $files->put($composer, '<?php fwrite(STDERR, "composer failed\n"); exit(23);');

        $tester = $this->commandTester(new BroadcastingInstallCommandWithFakeConfig);
        if ($driverOption === '--reverb') {
            $tester->setInputs(['yes']);
        }

        try {
            $this->withoutInstalledReverb(fn () => $tester->execute([
                $driverOption => true,
                '--without-node' => true,
                '--composer' => $composer,
            ]));
            $this->fail('Expected Composer installation to fail.');
        } catch (SymfonyProcessFailedException $exception) {
            $this->assertSame(23, $exception->getProcess()->getExitCode());
        } finally {
            $files->deleteDirectory($directory);
        }

        $this->assertSame($initialEnv, file_get_contents($environmentFile));
        $this->assertFileDoesNotExist($echoPath);
        Process::assertNothingRan();
    }

    public function testDecliningReverbInstallationStillSelectsReverbDriver(): void
    {
        Process::fake();

        $this->createdFiles[] = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $this->app->resourcePath('js/echo.js');

        $this->withoutInstalledReverb(function (): void {
            $this->artisan('install:broadcasting', ['--reverb' => true, '--without-node' => true])
                ->expectsConfirmation('Would you like to install Hypervel Reverb?', 'no')
                ->assertSuccessful();
        });

        $this->assertSame([], TestableBroadcastingInstallCommand::$composerRequireCalls);
        $this->assertStringContainsString('BROADCAST_CONNECTION=reverb', file_get_contents($this->app->basePath('.env')));
        Process::assertNothingRan();
    }

    #[DataProvider('packageManagerCommands')]
    public function testNodePackageManagersUseSafeInstallFlags(
        ?string $lockFile,
        ?string $yarnVersion,
        string $expectedCommand,
    ): void {
        Process::fake([
            'yarn --version' => Process::result($yarnVersion . PHP_EOL),
            '*' => Process::result(),
        ]);

        $channelsPath = $this->app->basePath('routes/channels.php');
        $echoPath = $this->app->resourcePath('js/echo.js');
        $this->createdFiles[] = $channelsPath;
        $this->createdFiles[] = $echoPath;

        if ($lockFile !== null) {
            $lockPath = $this->app->basePath($lockFile);
            file_put_contents($lockPath, '');
            $this->createdFiles[] = $lockPath;
        }

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true])
            ->expectsConfirmation('Would you like to install and build the Node dependencies required for broadcasting?', 'yes')
            ->assertSuccessful();

        Process::assertRan(fn (PendingProcess $process): bool => $process->command === $expectedCommand);

        if ($yarnVersion === null) {
            Process::assertDidntRun('yarn --version');
        } else {
            Process::assertRan(fn (PendingProcess $process): bool => $process->command === 'yarn --version'
                && $process->path === $this->app->basePath());
        }
    }

    /**
     * Provide package manager installation commands.
     */
    public static function packageManagerCommands(): iterable
    {
        yield 'pnpm' => [
            'pnpm-lock.yaml',
            null,
            'pnpm add --save-dev laravel-echo pusher-js --ignore-scripts && pnpm run build',
        ];

        yield 'yarn 1' => [
            'yarn.lock',
            '1.22.22',
            'yarn add --dev laravel-echo pusher-js --ignore-scripts && yarn run build',
        ];

        yield 'yarn 2' => [
            'yarn.lock',
            '2.4.2',
            'YARN_ENABLE_SCRIPTS=false yarn add --dev laravel-echo pusher-js && yarn run build',
        ];

        yield 'yarn 3' => [
            'yarn.lock',
            '3.8.7',
            'yarn add --dev laravel-echo pusher-js --mode=skip-build && yarn run build',
        ];

        yield 'bun' => [
            'bun.lock',
            null,
            'bun add --dev laravel-echo pusher-js && bun run build',
        ];

        yield 'npm' => [
            null,
            null,
            'npm install --save-dev laravel-echo pusher-js --ignore-scripts && npm run build',
        ];
    }

    public function testFailedYarnVersionCheckDoesNotInstallNodeDependencies(): void
    {
        Process::fake([
            'yarn --version' => Process::result(errorOutput: 'yarn: command not found', exitCode: 127),
            '*' => Process::result(),
        ]);

        $channelsPath = $this->app->basePath('routes/channels.php');
        $echoPath = $this->app->resourcePath('js/echo.js');
        $lockPath = $this->app->basePath('yarn.lock');
        $this->createdFiles[] = $channelsPath;
        $this->createdFiles[] = $echoPath;
        $this->createdFiles[] = $lockPath;
        file_put_contents($lockPath, '');
        $tester = $this->commandTester(new TestableBroadcastingInstallCommand);
        $tester->setInputs(['yes']);

        try {
            $tester->execute(['--reverb' => true, '--without-reverb' => true]);
            $this->fail('Expected the Yarn version check to fail.');
        } catch (ProcessFailedException $exception) {
            $this->assertSame('yarn --version', $exception->result->command());
            $this->assertSame(127, $exception->result->exitCode());
        }

        Process::assertRan('yarn --version');
        Process::assertDidntRun(fn (PendingProcess $process): bool => $process->command !== 'yarn --version');
    }

    #[DataProvider('manualRecoveryCommands')]
    public function testNodeFailurePrintsCompleteManualRecoveryCommands(
        ?string $lockFile,
        ?string $yarnVersion,
        string $expectedCommand,
    ): void {
        Process::fake([
            'yarn --version' => Process::result($yarnVersion . PHP_EOL),
            '*' => Process::result(exitCode: 1),
        ]);

        $channelsPath = $this->app->basePath('routes/channels.php');
        $echoPath = $this->app->resourcePath('js/echo.js');
        $this->createdFiles[] = $channelsPath;
        $this->createdFiles[] = $echoPath;

        if ($lockFile !== null) {
            $lockPath = $this->app->basePath($lockFile);
            file_put_contents($lockPath, '');
            $this->createdFiles[] = $lockPath;
        }

        $this->artisan('install:broadcasting', ['--reverb' => true, '--without-reverb' => true])
            ->expectsConfirmation('Would you like to install and build the Node dependencies required for broadcasting?', 'yes')
            ->expectsOutputToContain($expectedCommand)
            ->assertSuccessful();
    }

    /**
     * Provide manual recovery commands.
     */
    public static function manualRecoveryCommands(): iterable
    {
        yield 'npm' => [
            null,
            null,
            'npm install --save-dev laravel-echo pusher-js --ignore-scripts && npm run build',
        ];

        yield 'yarn 2' => [
            'yarn.lock',
            '2.4.2',
            'YARN_ENABLE_SCRIPTS=false yarn add --dev laravel-echo pusher-js && yarn run build',
        ];

        yield 'yarn 4' => [
            'yarn.lock',
            '4.18.1',
            'yarn add --dev laravel-echo pusher-js --mode=skip-build && yarn run build',
        ];
    }

    #[TestWith(['https://hub.example.com/.well-known/mercure', false])]
    #[TestWith(['http://localhost/.well-known/mercure', true])]
    #[TestWith(['HTTP://localhost/.well-known/mercure', true])]
    public function testInstallsMercureConfiguration(string $publicUrl, bool $plainHttp): void
    {
        Process::fake();
        $this->createdFiles[] = $this->app->basePath('routes/channels.php');
        $echoPath = $this->app->resourcePath('js/echo.js');
        $this->createdFiles[] = $echoPath;
        $tester = $this->commandTester(new TestableBroadcastingInstallCommand);
        $tester->setInputs(['http://hub.internal/.well-known/mercure', $publicUrl, '', 'yes']);

        $tester->execute(['--mercure' => true, '--without-node' => true]);

        $this->assertSame(0, $tester->getStatusCode());
        $variables = Dotenv::parse(file_get_contents($this->app->basePath('.env')));
        $this->assertSame('mercure', $variables['BROADCAST_CONNECTION']);
        $this->assertSame('http://hub.internal/.well-known/mercure', $variables['MERCURE_URL']);
        $this->assertSame($publicUrl, $variables['MERCURE_PUBLIC_URL']);
        $this->assertSame($publicUrl, $variables['VITE_MERCURE_HUB_URL']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $variables['MERCURE_JWT_SECRET']);
        $this->assertStringStartsWith('base64:', $variables['MERCURE_ENCRYPTION_KEY']);
        $this->assertSame(32, strlen(base64_decode(substr($variables['MERCURE_ENCRYPTION_KEY'], 7), true)));

        if ($plainHttp) {
            $this->assertSame('mercure_access_token', $variables['MERCURE_COOKIE_NAME']);
            $this->assertStringContainsString('cookie_name mercure_access_token', $tester->getDisplay());
        } else {
            $this->assertArrayNotHasKey('MERCURE_COOKIE_NAME', $variables);
        }

        $this->assertStringContainsString("broadcaster: 'mercure'", file_get_contents($echoPath));
        $this->assertStringContainsString('host: import.meta.env.VITE_MERCURE_HUB_URL', file_get_contents($echoPath));
        Process::assertNothingRan();
    }

    public function testPretendPrintsDependencyCommandsWithoutInstalling(): void
    {
        Process::fake();
        $this->createdFiles[] = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $this->app->resourcePath('js/echo.js');
        $directory = ParallelTesting::tempDir('BroadcastingInstallCommandComposerPretend');
        $files = new Filesystem;
        $files->ensureDirectoryExists($directory);
        $composer = $directory . '/composer.php';
        $files->put($composer, '<?php echo json_encode(array_slice($argv, 1), JSON_UNESCAPED_SLASHES);');
        $tester = $this->commandTester(new BroadcastingInstallCommandWithFakeConfig);
        $tester->setInputs(['yes', 'yes']);

        try {
            $this->withoutInstalledReverb(fn () => $tester->execute(['--reverb' => true, '--pretend' => true, '--composer' => $composer]));
        } finally {
            $files->deleteDirectory($directory);
        }

        $this->assertSame(0, $tester->getStatusCode());
        $output = $tester->getDisplay();
        $this->assertStringContainsString('["require","--with-all-dependencies","hypervel/reverb:^0.4","--dry-run"]', $output);
        $this->assertStringContainsString('npm install --save-dev laravel-echo pusher-js --ignore-scripts && npm run build', $output);
        $this->assertStringNotContainsString('Installing and building Node dependencies.', $output);
        $this->assertStringNotContainsString('Reverb installed successfully.', $output);
        $this->assertStringNotContainsString('Node dependencies installed successfully.', $output);
        Process::assertNothingRan();
    }

    public function testDriverPackagesSkipOnlyInstalledUnconstrainedPackagesAndKeepVersionConstraints(): void
    {
        Process::fake();
        $this->createdFiles[] = $this->app->basePath('routes/channels.php');
        $this->createdFiles[] = $this->app->resourcePath('js/echo.js');
        $command = new class extends TestableBroadcastingInstallCommand {
            /**
             * Packages covering installed and missing dependencies, with and without constraints.
             *
             * @var array<string, array<string, string>>
             */
            protected array $driverPackages = [
                'mercure' => [
                    'symfony/mercure' => '^0.10.0',
                    'symfony/http-client' => '*',
                    'hypervel-test/missing' => '*',
                    'hypervel-test/constrained' => '^1.0',
                ],
            ];
        };
        $tester = $this->commandTester($command);
        $tester->setInputs(['https://hub.example.com/.well-known/mercure', '', str_repeat('s', 32), 'no']);

        $tester->execute(['--mercure' => true, '--pretend' => true, '--without-node' => true]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertSame([[
            'composer' => 'global',
            'packages' => ['symfony/mercure:^0.10.0', 'hypervel-test/missing', 'hypervel-test/constrained:^1.0'],
            'pretend' => true,
        ]], TestableBroadcastingInstallCommand::$composerRequireCalls);
    }

    /**
     * Exercise installation without the aggregate package's Reverb replacement.
     */
    private function withoutInstalledReverb(callable $callback): void
    {
        $installed = require dirname(__DIR__, 4) . '/vendor/composer/installed.php';
        $reloaded = $installed;
        unset($reloaded['versions']['hypervel/reverb']);
        $canGetVendors = new ReflectionProperty(InstalledVersions::class, 'canGetVendors');
        $previousCanGetVendors = $canGetVendors->getValue();

        $canGetVendors->setValue(null, false);
        InstalledVersions::reload($reloaded);

        try {
            $callback();
        } finally {
            InstalledVersions::reload($installed);
            $canGetVendors->setValue(null, $previousCanGetVendors);
        }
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
     * Get a skeleton-style bootstrap/app.php fixture with a commented-out channels line.
     */
    private function skeletonBootstrapFixtureWithCommentedChannels(): string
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
        // channels: __DIR__ . '/../routes/channels.php',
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
     * Get a minimal bootstrap fixture with withRouting but no commands: line.
     * Tests the fallback insertion after ->withRouting(.
     */
    private function skeletonBootstrapFixtureMinimal(): string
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
     * Get a bootstrap fixture that does not register routing.
     */
    private function skeletonBootstrapFixtureWithoutRouting(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

use Hypervel\Foundation\Application;
use Hypervel\Foundation\Configuration\Exceptions;

return Application::configure(basePath: dirname(__DIR__))
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
PHP;
    }

    /**
     * Create a tester for a broadcasting installer command.
     */
    private function commandTester(BroadcastingInstallCommand $command): CommandTester
    {
        $command->setHypervel($this->app);
        $application = new ConsoleApplication;
        $application->addCommand($command);

        return new CommandTester($command);
    }
}

class BroadcastingInstallCommandWithFakeConfig extends BroadcastingInstallCommand
{
    /**
     * Skip configuration publication while exercising the real Composer integration.
     */
    public function call(SymfonyCommand|string $command, array $arguments = []): int
    {
        return self::SUCCESS;
    }
}

/**
 * Testable BroadcastingInstallCommand that overrides requireComposerPackages to
 * record calls without actually running Composer.
 */
class TestableBroadcastingInstallCommand extends BroadcastingInstallCommandWithFakeConfig
{
    /**
     * Composer installation requests recorded by the fixture.
     *
     * @var list<array{composer: string, packages: array<int, string>, pretend: bool}>
     */
    public static array $composerRequireCalls = [];

    /**
     * Record dependency installation without running Composer.
     */
    protected function requireComposerPackages(string $composer, array $packages, bool $pretend = false): void
    {
        static::$composerRequireCalls[] = ['composer' => $composer, 'packages' => $packages, 'pretend' => $pretend];
    }
}

class FailingConfigBroadcastingInstallCommand extends TestableBroadcastingInstallCommand
{
    public function call(SymfonyCommand|string $command, array $arguments = []): int
    {
        return self::FAILURE;
    }
}
