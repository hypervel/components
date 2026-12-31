<?php

declare(strict_types=1);

namespace Hypervel\Encryption\Commands;

use Dotenv\Exception\InvalidFileException;
use Hypervel\Console\Command;
use Hypervel\Console\ConfirmableTrait;
use Hypervel\Console\Prohibitable;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Encryption\Encrypter;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\DotenvManager;
use Hypervel\Support\Env;
use Hypervel\Support\EnvFile;
use SensitiveParameter;

use function base64_encode;
use function in_array;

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

    public function handle(Repository $config, Filesystem $files): int
    {
        if ($this->isProhibited()) {
            return self::FAILURE;
        }

        $key = 'base64:' . base64_encode(Encrypter::generateKey($config->string('app.cipher')));

        if ($this->option('show')) {
            $this->line('<comment>' . $key . '</comment>');

            return self::SUCCESS;
        }

        if (! $this->setKeyInEnvironmentFile($key, $config, $files)) {
            return self::FAILURE;
        }

        $config->set('app.key', $key);
        $this->components->info('Application key set successfully.');

        return self::SUCCESS;
    }

    protected function setKeyInEnvironmentFile(#[SensitiveParameter] string $key, Repository $config, Filesystem $files): bool
    {
        if (Env::getRepository()->has('APP_KEY') && ! in_array('APP_KEY', DotenvManager::getLoadedVariableNames(), true)) {
            $this->components->error('APP_KEY is set outside the environment file. Update it at its source.');

            return false;
        }

        $currentKey = $config->nullableString('app.key') ?? '';

        if ($currentKey !== '' && ! $this->confirmToProceed()) {
            return false;
        }

        return $this->writeNewEnvironmentFileWith($key, $currentKey, $files);
    }

    protected function writeNewEnvironmentFileWith(
        #[SensitiveParameter]
        string $key,
        #[SensitiveParameter]
        string $currentKey,
        Filesystem $files,
    ): bool {
        try {
            $file = new EnvFile($files, $this->hypervel->environmentFilePath());
        } catch (InvalidFileException $exception) {
            $this->components->error($exception->getMessage());

            return false;
        }

        if (($file->value('APP_KEY') ?? '') !== $currentKey) {
            $this->components->error('APP_KEY does not match the loaded configuration. Check the environment file and configuration cache.');

            return false;
        }

        $file->write(['APP_KEY' => $key], overwrite: true);

        return true;
    }
}
