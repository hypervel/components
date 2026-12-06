<?php

declare(strict_types=1);

namespace Hypervel\Encryption\Commands;

use Hypervel\Console\Command;
use Hypervel\Console\ConfirmableTrait;
use Hypervel\Console\Prohibitable;
use Hypervel\Encryption\Encrypter;
use Hypervel\Filesystem\Filesystem;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Console\Attribute\AsCommand;

use function base64_encode;
use function clearstatcache;
use function preg_quote;
use function preg_replace;
use function strlen;

#[AsCommand(name: 'key:generate')]
class KeyGenerateCommand extends Command
{
    use ConfirmableTrait;
    use Prohibitable;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'key:generate
                    {--show : Display a new key instead of modifying files}
                    {--force : Force the operation to run when in production}';

    /**
     * The console command description.
     */
    protected string $description = 'Set the application key';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if ($this->isProhibited()) {
            return self::FAILURE;
        }

        $key = $this->generateRandomKey();

        if ($this->option('show')) {
            $this->line('<comment>' . $key . '</comment>');

            return self::SUCCESS;
        }

        // Next, we will replace the application key in the environment file so it is
        // automatically setup for this developer. This key gets generated using a
        // secure random byte generator and is later base64 encoded for storage.
        if (! $this->setKeyInEnvironmentFile($key)) {
            return self::FAILURE;
        }

        $this->hypervel->make('config')->set('app.key', $key);

        $this->components->info('Application key set successfully.');

        return self::SUCCESS;
    }

    /**
     * Generate a random key for the application.
     */
    protected function generateRandomKey(): string
    {
        return 'base64:' . base64_encode(
            Encrypter::generateKey($this->hypervel->make('config')->string('app.cipher'))
        );
    }

    /**
     * Set the application key in the environment file.
     */
    protected function setKeyInEnvironmentFile(#[SensitiveParameter] string $key): bool
    {
        $currentKey = $this->hypervel->make('config')->nullableString('app.key') ?? '';

        if (strlen($currentKey) !== 0 && (! $this->confirmToProceed())) {
            return false;
        }

        if (! $this->writeNewEnvironmentFileWith($key)) {
            return false;
        }

        return true;
    }

    /**
     * Write a new environment file with the given key.
     */
    protected function writeNewEnvironmentFileWith(#[SensitiveParameter] string $key): bool
    {
        $path = $this->hypervel->environmentFilePath();
        $filesystem = $this->hypervel->make(Filesystem::class);

        $replaced = preg_replace(
            $this->keyReplacementPattern(),
            'APP_KEY=' . $key,
            $input = $filesystem->get($path)
        );

        if ($replaced === $input || $replaced === null) {
            if (isset($_ENV['APP_KEY'])) {
                $this->components->error('Unable to set application key. APP_KEY is already present in the environment.');
            } else {
                $this->components->error('Unable to set application key. No APP_KEY variable was found in the .env file.');
            }

            return false;
        }

        $filesystem->replace($path, $replaced, $this->fileMode($path));

        return true;
    }

    /**
     * Get a regex pattern matching the current APP_KEY assignment, excluding ignored trailing whitespace or comments.
     */
    protected function keyReplacementPattern(): string
    {
        $escaped = preg_quote($this->hypervel->make('config')->nullableString('app.key') ?? '', '/');

        return "/^(?:[ \\t]*export[ \\t]+)?\\KAPP_KEY=([\"']?){$escaped}\\1(?=[ \\t]*(?:#.*)?\\r?$)/m";
    }

    /**
     * Get the basic permission bits for the environment file.
     */
    protected function fileMode(string $path): int
    {
        clearstatcache(true, $path);

        $mode = @fileperms($path);

        if ($mode === false) {
            throw new RuntimeException("Unable to read permissions for environment file [{$path}].");
        }

        return $mode & 0777;
    }
}
