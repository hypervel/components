<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Encryption;

use Dotenv\Dotenv;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Encryption\Commands\KeyGenerateCommand;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Prompts\Prompt;
use Hypervel\Support\DotenvManager;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ConsoleInput;
use Hypervel\Testing\ParallelTesting;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Throwable;

use function base64_decode;
use function base64_encode;
use function clearstatcache;
use function file_put_contents;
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
            ->assertOutputContains('base64:')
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
            ->assertOutputContains('Application key set successfully.')
            ->assertSuccessful();

        $envContents = file_get_contents($this->envDir . '/.env');
        $this->assertSame($config->string('app.key'), Dotenv::parse($envContents)['APP_KEY']);
        $this->assertStringStartsWith('base64:', $config->get('app.key'));
    }

    public function testKeyIsWrittenToEnvFileWhenCurrentConfigKeyIsNull(): void
    {
        $config = $this->app->make('config');
        $config->set('app.key', null);

        file_put_contents($this->envDir . '/.env', 'APP_KEY=');
        $this->app->useEnvironmentPath($this->envDir);

        $this->artisan('key:generate')
            ->assertOutputContains('Application key set successfully.')
            ->assertSuccessful();

        $envContents = file_get_contents($this->envDir . '/.env');
        $this->assertSame($config->string('app.key'), Dotenv::parse($envContents)['APP_KEY']);
        $this->assertStringStartsWith('base64:', $config->get('app.key'));
    }

    public function testForceOptionBypassesConfirmationInProduction(): void
    {
        $this->app->instance('env', 'production');
        $current = 'base64:' . base64_encode(str_repeat('a', 16));
        config(['app.key' => $current]);
        file_put_contents($this->app->environmentFilePath(), 'APP_KEY=' . $current);
        DotenvManager::reload([$this->envDir]);

        $this->artisan('key:generate', ['--force' => true])
            ->assertOutputContains('Application key set successfully.')
            ->assertSuccessful();

        $envContents = file_get_contents($this->envDir . '/.env');
        $this->assertStringStartsWith('base64:', Dotenv::parse($envContents)['APP_KEY']);
        $this->assertStringNotContainsString($current, $envContents);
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

        $this->artisan('key:generate', input: (new ConsoleInput)->confirm('Are you sure you want to run this command?', false))
            ->assertFailed();

        $this->assertSame('APP_KEY=' . $key, file_get_contents($path));
        $this->assertSame($key, config('app.key'));
    }

    public function testMissingKeyIsAddedWithoutChangingMultilineValues(): void
    {
        config(['app.key' => null]);
        $path = $this->app->environmentFilePath();
        $original = "APP_NOTES=\"example\r\nAPP_KEY=\r\nend\"\r\n";
        file_put_contents($path, $original);

        $this->artisan('key:generate')->assertSuccessful();

        $this->assertSame($original . 'APP_KEY="' . config()->string('app.key') . "\"\r\n", file_get_contents($path));
    }

    #[TestWith([''])]
    #[TestWith(['external'])]
    public function testExternalKeyPreventsReplacementEvenWithForce(string $key): void
    {
        config(['app.key' => $key]);
        $path = $this->app->environmentFilePath();
        file_put_contents($path, 'APP_KEY=' . $key);

        $this->withEnvironmentValue('APP_KEY', $key, function (): void {
            $this->artisan('key:generate', ['--force' => true])
                ->assertOutputContains('APP_KEY is set outside')
                ->assertFailed();
        });

        $this->assertSame('APP_KEY=' . $key, file_get_contents($path));
        $this->assertSame($key, config('app.key'));
    }

    public function testGeneratedKeyHasCorrectLengthForCipher(): void
    {
        $config = $this->app->make('config');
        $config->set('app.key', '');
        $config->set('app.cipher', 'aes-256-cbc');

        file_put_contents($this->envDir . '/.env', 'APP_KEY=');
        $this->app->useEnvironmentPath($this->envDir);

        $this->artisan('key:generate')
            ->assertOutputContains('Application key set successfully.')
            ->assertSuccessful();

        // AES-256 needs a 32-byte key, which base64-encodes to 44 characters
        $envContents = file_get_contents($this->envDir . '/.env');
        preg_match('/^base64:(.+)$/', Dotenv::parse($envContents)['APP_KEY'], $matches);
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
            ->assertOutputContains('This command is prohibited from running in this environment.')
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
            ->assertOutputContains('Application key set successfully.')
            ->assertSuccessful();

        $contents = file_get_contents($path);
        $generatedKey = $config->get('app.key');

        $this->assertIsString($generatedKey);
        $this->assertStringStartsWith('base64:', $generatedKey);
        $this->assertSame("{$prefix}APP_KEY=\"{$generatedKey}\"{$suffix}", $contents);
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
            'quoted spaced name' => ['', '  "APP_KEY" = ""', '', '  '],
            'last duplicate' => ['base64:current', "APP_KEY=older\nAPP_KEY=base64:current", '', "APP_KEY=older\n"],
            'quoted hash' => ['has#hash', 'APP_KEY="has#hash" # keep # both', ' # keep # both'],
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
            'missing key' => ['APP_NAME=Hypervel'],
            'stale earlier duplicate' => ["APP_KEY=base64:current\nAPP_KEY=base64:other"],
        ];
    }

    public function testMalformedFileFailsWithoutShowingItsContents(): void
    {
        config(['app.key' => null]);
        $path = $this->app->environmentFilePath();
        $contents = "APP_KEY=\nSECRET=\"private value";
        file_put_contents($path, $contents);

        $this->artisan('key:generate', ['--force' => true])
            ->assertOutputContains("Invalid environment entry at line 2 in [{$path}]")
            ->assertOutputMissing('private value')
            ->assertFailed();

        $this->assertSame($contents, file_get_contents($path));
        $this->assertNull(config('app.key'));
    }

    public function testMissingEnvironmentFileThrowsTheFilesystemException(): void
    {
        $this->app->make('config')->set('app.key', '');

        $this->expectException(FileNotFoundException::class);
        $this->expectExceptionMessageIsOrContains('File does not exist at path');

        (void) $this->artisan('key:generate');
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

        (void) $this->artisan('key:generate');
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
            (void) $this->artisan('key:generate');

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
