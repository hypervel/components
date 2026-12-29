<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Dotenv\Parser\Lines;
use Exception;
use Hypervel\Console\Command;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Encryption\Encrypter;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Console\Concerns\ResolvesEnvironmentFile;
use Hypervel\Support\Env;
use Hypervel\Support\Str;
use RuntimeException;
use SensitiveParameter;

use function base64_decode;
use function basename;
use function dirname;
use function explode;
use function Hypervel\Prompts\password;
use function intval;
use function is_string;
use function ltrim;
use function str_replace;
use function strpos;
use function substr;

class EnvironmentDecryptCommand extends Command
{
    use ResolvesEnvironmentFile;

    protected ?string $signature = 'env:decrypt
                    {--key= : The encryption key}
                    {--cipher= : The encryption cipher}
                    {--env= : The environment to be decrypted}
                    {--force : Overwrite the existing environment file}
                    {--path= : Path to write the decrypted file}
                    {--filename= : Filename of the decrypted file}';

    protected string $description = 'Decrypt an environment file';

    /**
     * Create a new command instance.
     */
    public function __construct(
        protected Filesystem $files,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $environmentFile = $this->targetEnvironmentFilePath();
        $encryptedFile = $environmentFile . '.encrypted';
        $outputFile = $this->outputFilePath($environmentFile);

        $hasKeyOption = $this->input->hasParameterOption('--key', true);
        if ($hasKeyOption) {
            $key = $this->option('key');
        } else {
            // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (the key decrypts the environment file, so configuration cannot hold it)
            $key = Env::get('HYPERVEL_ENV_ENCRYPTION_KEY');

            if (($key === null || $key === '') && $this->input->isInteractive()) {
                $key = password('What is the decryption key?');
            }
        }

        if (! is_string($key) || $key === '') {
            $this->fail($hasKeyOption ? 'The --key option requires a value.' : 'A decryption key is required.');
        }

        $cipher = $this->option('cipher') ?: 'AES-256-CBC';

        $key = $this->parseKey($key);

        if (Str::endsWith($outputFile, '.encrypted')) {
            $this->fail('Invalid filename.');
        }

        if (! $this->files->exists($encryptedFile)) {
            $this->fail('Encrypted environment file not found.');
        }

        $outputFileExists = $this->files->exists($outputFile);

        if ($outputFileExists && ! $this->option('force')) {
            $this->fail('Environment file already exists.');
        }

        try {
            $encrypter = new Encrypter($key, $cipher);

            $encryptedContents = $this->files->get($encryptedFile);

            $decrypted = $this->isReadableFormat($encryptedContents)
                ? $this->decryptReadableFormat($encryptedContents, $encrypter)
                : $encrypter->decrypt($encryptedContents);

            $mode = 0600;

            if ($outputFileExists) {
                $permissions = $this->files->chmod($outputFile);

                if (! is_string($permissions)) {
                    throw new RuntimeException("Unable to determine permissions for [{$outputFile}].");
                }

                $mode = intval($permissions, 8);
            }

            $this->files->replace($outputFile, $decrypted, $mode);
        } catch (Exception $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            $this->fail($e->getMessage());
        }

        $this->components->info('Environment successfully decrypted.');

        $this->components->twoColumnDetail('Decrypted file', $outputFile);

        $this->newLine();
    }

    /**
     * Determine if the content is in readable format where each variable still has its own plain-text key.
     */
    protected function isReadableFormat(string $contents): bool
    {
        return ! Encrypter::appearsEncrypted($contents);
    }

    /**
     * Decrypt the environment file from readable format.
     */
    protected function decryptReadableFormat(string $contents, Encrypter $encrypter): string
    {
        $result = '';

        foreach (Lines::process(explode("\n", str_replace(["\r\n", "\r"], "\n", $contents))) as $entry) {
            $pos = strpos($entry, '=');

            if ($pos === false) {
                continue;
            }

            $name = substr($entry, 0, $pos);
            $encryptedValue = substr($entry, $pos + 1);

            $result .= $name . '=' . $encrypter->decryptString($encryptedValue) . "\n";
        }

        return $result;
    }

    /**
     * Parse the encryption key.
     */
    protected function parseKey(#[SensitiveParameter] string $key): string
    {
        if (Str::startsWith($key, $prefix = 'base64:')) {
            $key = base64_decode(Str::after($key, $prefix));
        }

        return $key;
    }

    /**
     * Get the output file path that should be used for the command.
     */
    protected function outputFilePath(string $environmentFile): string
    {
        $path = $this->environmentFileOption('path') ?? dirname($environmentFile);
        $filename = $this->environmentFileOption('filename') ?? basename($environmentFile);

        return Str::finish($path, DIRECTORY_SEPARATOR) . ltrim($filename, DIRECTORY_SEPARATOR);
    }
}
