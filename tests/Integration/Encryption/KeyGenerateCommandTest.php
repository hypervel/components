<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Encryption;

use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Encryption\Commands\KeyGenerateCommand;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Prompts\Prompt;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;

use function base64_decode;
use function base64_encode;
use function chmod;
use function clearstatcache;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function preg_match;
use function str_repeat;
use function strlen;

class KeyGenerateCommandTest extends TestCase
{
    private string $envDir;

    private Filesystem $filesystem;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->envDir = ParallelTesting::tempDir('KeyGenerateCommandTest');
        $this->filesystem->deleteDirectory($this->envDir);
        $this->filesystem->ensureDirectoryExists($this->envDir);
        $this->app->useEnvironmentPath($this->envDir);
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->filesystem->deleteDirectory($this->envDir);

        parent::tearDown();
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set('app.cipher', 'aes-128-cbc');
    }

    public function testShowOptionDisplaysKeyWithoutModifyingFiles(): void
    {
        $this->app->make('config')->set('app.key', '');

        file_put_contents($this->envDir . '/.env', 'APP_KEY=');
        $this->app->useEnvironmentPath($this->envDir);

        $this->artisan('key:generate', ['--show' => true])
            ->expectsOutputToContain('base64:')
            ->assertSuccessful();

        // .env file should remain unchanged
        $this->assertSame('APP_KEY=', file_get_contents($this->envDir . '/.env'));
    }

    public function testKeyIsWrittenToEnvFile(): void
    {
        $config = $this->app->make('config');
        $config->set('app.key', '');

        file_put_contents($this->envDir . '/.env', 'APP_KEY=');
        $this->app->useEnvironmentPath($this->envDir);

        $this->artisan('key:generate')
            ->expectsOutputToContain('Application key set successfully.')
            ->assertSuccessful();

        $envContents = file_get_contents($this->envDir . '/.env');
        $this->assertStringStartsWith('APP_KEY=base64:', $envContents);

        // Config should also be updated
        $this->assertStringStartsWith('base64:', $config->get('app.key'));
    }

    public function testKeyIsWrittenToEnvFileWhenCurrentConfigKeyIsNull(): void
    {
        $config = $this->app->make('config');
        $config->set('app.key', null);

        file_put_contents($this->envDir . '/.env', 'APP_KEY=');
        $this->app->useEnvironmentPath($this->envDir);

        $this->artisan('key:generate')
            ->expectsOutputToContain('Application key set successfully.')
            ->assertSuccessful();

        $envContents = file_get_contents($this->envDir . '/.env');
        $this->assertStringStartsWith('APP_KEY=base64:', $envContents);
        $this->assertStringStartsWith('base64:', $config->get('app.key'));
    }

    public function testForceOptionBypassesConfirmationInProduction(): void
    {
        $this->app->instance('env', 'production');
        $this->app->make('config')->set('app.key', 'base64:' . base64_encode(str_repeat('a', 16)));

        file_put_contents($this->envDir . '/.env', 'APP_KEY=base64:' . base64_encode(str_repeat('a', 16)));
        $this->app->useEnvironmentPath($this->envDir);

        $this->artisan('key:generate', ['--force' => true])
            ->expectsOutputToContain('Application key set successfully.')
            ->assertSuccessful();

        // Key should have been replaced
        $envContents = file_get_contents($this->envDir . '/.env');
        $this->assertStringStartsWith('APP_KEY=base64:', $envContents);
        $this->assertStringNotContainsString(base64_encode(str_repeat('a', 16)), $envContents);
    }

    public function testDecliningConfirmationDoesNotReplaceTheKey(): void
    {
        $this->app->instance('env', 'production');
        // Production disables the automatic test fallback for console prompts.
        Prompt::fallbackWhen(true);

        $key = 'base64:' . base64_encode(str_repeat('a', 16));
        config(['app.key' => $key]);
        $path = $this->envDir . '/.env';
        file_put_contents($path, 'APP_KEY=' . $key);

        $this->artisan('key:generate')
            ->expectsConfirmation('Are you sure you want to run this command?', 'no')
            ->assertFailed();

        $this->assertSame('APP_KEY=' . $key, file_get_contents($path));
        $this->assertSame($key, config('app.key'));
    }

    public function testErrorWhenEnvFileHasNoAppKeyLine(): void
    {
        $this->app->make('config')->set('app.key', '');

        file_put_contents($this->envDir . '/.env', 'APP_NAME=Hypervel');
        $this->app->useEnvironmentPath($this->envDir);

        $this->artisan('key:generate')
            ->expectsOutputToContain('No APP_KEY variable was found in the .env file.')
            ->assertFailed();
    }

    public function testGeneratedKeyHasCorrectLengthForCipher(): void
    {
        $config = $this->app->make('config');
        $config->set('app.key', '');
        $config->set('app.cipher', 'aes-256-cbc');

        file_put_contents($this->envDir . '/.env', 'APP_KEY=');
        $this->app->useEnvironmentPath($this->envDir);

        $this->artisan('key:generate')
            ->expectsOutputToContain('Application key set successfully.')
            ->assertSuccessful();

        // AES-256 needs a 32-byte key, which base64-encodes to 44 characters
        $envContents = file_get_contents($this->envDir . '/.env');
        preg_match('/APP_KEY=base64:(.+)/', $envContents, $matches);
        $this->assertNotEmpty($matches[1]);
        $this->assertSame(32, strlen(base64_decode($matches[1])));
    }

    public function testProhibitedCommandDoesNotGenerateOrPublishAKey(): void
    {
        $config = $this->app->make('config');
        $config->set('app.key', '');
        $path = $this->envDir . '/.env';
        file_put_contents($path, 'APP_KEY=');
        KeyGenerateCommand::prohibit();

        $this->artisan('key:generate')
            ->expectsOutputToContain('This command is prohibited from running in this environment.')
            ->assertFailed();

        $this->assertSame('APP_KEY=', file_get_contents($path));
        $this->assertSame('', $config->get('app.key'));
    }

    #[DataProvider('environmentKeyLines')]
    public function testExactKeyLinesAreReplaced(string $configuredKey, string $line, string $suffix, string $prefix = ''): void
    {
        $config = $this->app->make('config');
        $config->set('app.key', $configuredKey);
        $path = $this->envDir . '/.env';
        file_put_contents($path, $line);

        $this->artisan('key:generate', ['--force' => true])
            ->expectsOutputToContain('Application key set successfully.')
            ->assertSuccessful();

        $contents = file_get_contents($path);
        $generatedKey = $config->get('app.key');

        $this->assertIsString($generatedKey);
        $this->assertStringStartsWith('base64:', $generatedKey);
        $this->assertSame("{$prefix}APP_KEY={$generatedKey}{$suffix}", $contents);
    }

    /**
     * Provide supported environment key lines and suffixes that dotenv ignores.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3?: string}>
     */
    public static function environmentKeyLines(): array
    {
        return [
            'empty double quotes' => ['', 'APP_KEY=""', ''],
            'empty single quotes' => ['', "APP_KEY=''", ''],
            'quoted current key' => ['base64:current', 'APP_KEY="base64:current"', ''],
            'CRLF quoted current key' => ['base64:current', "APP_KEY=\"base64:current\"\r\nAPP_NAME=Hypervel", "\r\nAPP_NAME=Hypervel"],
            'exported empty key' => ['', 'export APP_KEY=', '', 'export '],
            'exported quoted key' => ['base64:current', 'export APP_KEY="base64:current"', '', 'export '],
            'indented export' => ['', "\texport\tAPP_KEY=''", '', "\texport\t"],
            'trailing whitespace' => ['base64:current', "APP_KEY=base64:current \t", " \t"],
            'trailing comment' => ['base64:current', 'APP_KEY=base64:current # rotate yearly', ' # rotate yearly'],
            'quoted key with comment' => ['base64:current', 'APP_KEY="base64:current" # rotate yearly', ' # rotate yearly'],
            'adjacent comment' => ['base64:current', 'APP_KEY=base64:current#rotate', '#rotate'],
            'empty key with whitespace' => ['', 'APP_KEY=   ', '   '],
            'CRLF with comment' => ['base64:current', "APP_KEY=base64:current # rotate\r\nAPP_NAME=Hypervel", " # rotate\r\nAPP_NAME=Hypervel"],
        ];
    }

    #[DataProvider('nonMatchingKeyLines')]
    public function testNonMatchingKeyLinesAreNotReplaced(string $line): void
    {
        $config = $this->app->make('config');
        $config->set('app.key', 'base64:current');
        $path = $this->envDir . '/.env';
        file_put_contents($path, $line);

        $this->artisan('key:generate', ['--force' => true])
            ->assertFailed();

        $this->assertSame($line, file_get_contents($path));
        $this->assertSame('base64:current', $config->get('app.key'));
    }

    /**
     * Provide environment key lines that do not exactly match the configured key.
     *
     * @return array<string, array{string}>
     */
    public static function nonMatchingKeyLines(): array
    {
        return [
            'longer prefixed key' => ['APP_KEY=base64:currentsuffix'],
            'mismatched quotes' => ['APP_KEY="base64:current\''],
            'exported different key' => ['export APP_KEY=base64:other'],
        ];
    }

    public function testMissingEnvironmentFileThrowsTheFilesystemException(): void
    {
        $this->app->make('config')->set('app.key', '');

        $this->expectException(FileNotFoundException::class);
        $this->expectExceptionMessageIsOrContains('File does not exist at path');

        $this->artisan('key:generate')->run();
    }

    public function testEnvironmentReadFailureRemainsAFileNotFoundException(): void
    {
        $this->app->make('config')->set('app.key', '');
        $path = $this->envDir . '/.env';
        file_put_contents($path, 'APP_KEY=');
        $filesystem = new FaultingKeyEnvironmentFilesystem;
        $filesystem->getFailure = new FileNotFoundException("Unable to read file at path {$path}.");
        $this->app->instance(Filesystem::class, $filesystem);

        $this->expectException(FileNotFoundException::class);
        $this->expectExceptionMessageIs("Unable to read file at path {$path}.");

        $this->artisan('key:generate')->run();
    }

    public function testEnvironmentReplacementFailureDoesNotPublishPartialState(): void
    {
        $config = $this->app->make('config');
        $config->set('app.key', '');
        $path = $this->envDir . '/.env';
        file_put_contents($path, 'APP_KEY=');
        $filesystem = new FaultingKeyEnvironmentFilesystem;
        $filesystem->replaceFailure = new RuntimeException('Unable to write the complete replacement contents.');
        $this->app->instance(Filesystem::class, $filesystem);

        try {
            $this->artisan('key:generate')->run();

            $this->fail('Expected the replacement failure to be thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to write the complete replacement contents.', $exception->getMessage());
        }

        $this->assertSame('APP_KEY=', file_get_contents($path));
        $this->assertSame('', $config->get('app.key'));
    }

    public function testEnvironmentFileModeIsPreservedWhenTheKeyIsReplaced(): void
    {
        $this->app->make('config')->set('app.key', '');
        $path = $this->envDir . '/.env';
        file_put_contents($path, 'APP_KEY=');
        chmod($path, 0640);

        $this->artisan('key:generate')
            ->assertSuccessful();

        clearstatcache(true, $path);
        $this->assertSame(0640, fileperms($path) & 0777);
    }
}

class FaultingKeyEnvironmentFilesystem extends Filesystem
{
    public ?Throwable $getFailure = null;

    public ?Throwable $replaceFailure = null;

    /**
     * Get the contents of a file.
     */
    #[Override]
    public function get(string $path, bool $lock = false): string
    {
        if ($this->getFailure !== null) {
            throw $this->getFailure;
        }

        return parent::get($path, $lock);
    }

    /**
     * Write the contents of a file, replacing it atomically if it already exists.
     */
    #[Override]
    public function replace(string $path, string $content, ?int $mode = null): void
    {
        if ($this->replaceFailure !== null) {
            throw $this->replaceFailure;
        }

        parent::replace($path, $content, $mode);
    }
}
