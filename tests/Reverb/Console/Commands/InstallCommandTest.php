<?php

declare(strict_types=1);

namespace Hypervel\Tests\Reverb\Console\Commands;

use Dotenv\Dotenv;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Reverb\ReverbServiceProvider;
use Hypervel\Support\Facades\ParallelTesting;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Testing\ConsoleInput;
use Hypervel\Tests\Reverb\TestCase;
use Hypervel\Tests\Testing\Fixtures\CleanupActions;
use RuntimeException;

use function file_get_contents;
use function file_put_contents;

class InstallCommandTest extends TestCase
{
    private string $envDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->envDirectory = ParallelTesting::tempDir('ReverbInstallCommandTest');
        $files = new Filesystem;
        $files->deleteDirectory($this->envDirectory);
        $files->ensureDirectoryExists($this->envDirectory);
        $this->app->useEnvironmentPath($this->envDirectory);
    }

    protected function tearDown(): void
    {
        $files = new Filesystem;
        $reverbConfig = $this->app->configPath('reverb.php');

        CleanupActions::run(
            static function () use ($reverbConfig, $files): void {
                if ($files->isFile($reverbConfig) && ! $files->delete($reverbConfig)) {
                    throw new RuntimeException("Unable to delete published Reverb config file [{$reverbConfig}].");
                }
            },
            fn () => $files->deleteDirectory($this->envDirectory),
            fn () => parent::tearDown(),
        );
    }

    public function testInstallsReverbVariablesPreservesFirstLineCredentialsAndInsertsDriver(): void
    {
        $envPath = $this->envDirectory . '/.env';
        file_put_contents(
            $envPath,
            'REVERB_APP_ID=existing-id' . PHP_EOL . 'REVERB_APP_KEY=' . PHP_EOL . 'VITE_REVERB_HOST=custom.example.test' . PHP_EOL
        );

        $this->artisan('reverb:install', input: (new ConsoleInput)->confirm('Would you like to enable the Reverb broadcasting driver?', true))
            ->assertOutputContains('Reverb installed successfully.')
            ->assertSuccessful();

        $contents = (string) file_get_contents($envPath);
        $this->assertStringContainsString('VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"', $contents);
        $this->assertStringContainsString('VITE_REVERB_PORT="${REVERB_PORT}"', $contents);
        $this->assertStringContainsString('VITE_REVERB_SCHEME="${REVERB_SCHEME}"', $contents);

        $variables = Dotenv::parse($contents);
        $this->assertSame('existing-id', $variables['REVERB_APP_ID']);
        $this->assertMatchesRegularExpression('/^[a-z0-9]{20}$/', $variables['REVERB_APP_KEY']);
        $this->assertMatchesRegularExpression('/^[a-z0-9]{20}$/', $variables['REVERB_APP_SECRET']);
        $this->assertSame('localhost', $variables['REVERB_HOST']);
        $this->assertSame('8080', $variables['REVERB_PORT']);
        $this->assertSame('http', $variables['REVERB_SCHEME']);
        $this->assertSame('0.0.0.0', $variables['REVERB_SERVER_HOST']);
        $this->assertSame('8080', $variables['REVERB_SERVER_PORT']);
        $this->assertSame($variables['REVERB_APP_KEY'], $variables['VITE_REVERB_APP_KEY']);
        $this->assertSame('custom.example.test', $variables['VITE_REVERB_HOST']);
        $this->assertSame('8080', $variables['VITE_REVERB_PORT']);
        $this->assertSame('http', $variables['VITE_REVERB_SCHEME']);
        $this->assertSame('reverb', $variables['BROADCAST_CONNECTION']);
    }

    public function testFailedPublicationLeavesTheEnvironmentUntouched(): void
    {
        $path = $this->envDirectory . '/.env';
        file_put_contents($path, 'BROADCAST_CONNECTION=log');
        $this->app->make(ProviderRegistrations::class)->publish(ReverbServiceProvider::class, [
            $this->envDirectory . '/missing.php' => $this->app->configPath('reverb.php'),
        ], 'reverb-config');

        $this->artisan('reverb:install')->assertFailed();

        $this->assertSame('BROADCAST_CONNECTION=log', file_get_contents($path));
    }

    public function testDecliningDriverPromptPreservesExistingBroadcastConnection(): void
    {
        $envPath = $this->envDirectory . '/.env';
        file_put_contents($envPath, 'BROADCAST_CONNECTION=log' . PHP_EOL);

        $this->artisan('reverb:install', input: (new ConsoleInput)->confirm('Would you like to enable the Reverb broadcasting driver?', false))
            ->assertSuccessful();

        $variables = Dotenv::parse((string) file_get_contents($envPath));
        $this->assertSame('log', $variables['BROADCAST_CONNECTION']);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $variables['REVERB_APP_ID']);
    }

    public function testWritesOnlyToSelectedAlternateEnvironmentFile(): void
    {
        $defaultEnv = $this->envDirectory . '/.env';
        $stagingEnv = $this->envDirectory . '/.env.staging';
        file_put_contents($defaultEnv, 'BROADCAST_CONNECTION=log' . PHP_EOL);
        file_put_contents(
            $stagingEnv,
            'APP_NAME=Hypervel' . PHP_EOL
            . '# BROADCAST_CONNECTION=log' . PHP_EOL
            . 'BROADCAST_CONNECTION=pusher' . PHP_EOL
            . PHP_EOL
            . 'VITE_APP_NAME="${APP_NAME}"' . PHP_EOL
        );

        $this->app->loadEnvironmentFrom('.env.staging');

        $this->artisan('reverb:install', input: (new ConsoleInput)->confirm('Would you like to enable the Reverb broadcasting driver?', true))
            ->assertSuccessful();

        $this->assertSame('BROADCAST_CONNECTION=log' . PHP_EOL, file_get_contents($defaultEnv));

        $stagingContents = (string) file_get_contents($stagingEnv);
        $this->assertStringContainsString('# BROADCAST_CONNECTION=log', $stagingContents);
        $variables = Dotenv::parse($stagingContents);
        $this->assertSame('reverb', $variables['BROADCAST_CONNECTION']);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $variables['REVERB_APP_ID']);
        $this->assertSame('Hypervel', $variables['VITE_APP_NAME']);
        $this->assertSame($variables['REVERB_APP_KEY'], $variables['VITE_REVERB_APP_KEY']);
        $this->assertSame($variables['REVERB_HOST'], $variables['VITE_REVERB_HOST']);
        $this->assertSame($variables['REVERB_PORT'], $variables['VITE_REVERB_PORT']);
        $this->assertSame($variables['REVERB_SCHEME'], $variables['VITE_REVERB_SCHEME']);
    }
}
