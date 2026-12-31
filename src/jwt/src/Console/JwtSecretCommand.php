<?php

declare(strict_types=1);

namespace Hypervel\Jwt\Console;

use Hypervel\Console\Command;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Env;
use Hypervel\Support\EnvFile;
use Hypervel\Support\Str;

use function file_exists;

class JwtSecretCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'jwt:secret
        {--s|show : Display the key instead of modifying files}
        {--always-no : Skip generating key if it already exists}
        {--f|force : Skip confirmation when overwriting an existing key}';

    /**
     * The console command description.
     */
    protected string $description = 'Set the JWT secret key used to sign tokens';

    /**
     * Execute the console command.
     */
    public function handle(Filesystem $files): int
    {
        $key = Str::random(64);

        if ($this->option('show')) {
            $this->comment($key);

            return self::SUCCESS;
        }

        $environmentFile = $this->hypervel->environmentFilePath();

        if (! file_exists($environmentFile)) {
            $this->error("The file [{$environmentFile}] does not exist.");

            return self::FAILURE;
        }

        if ((new EnvFile($files, $environmentFile))->hasValue('JWT_SECRET')) {
            if ($this->option('always-no')) {
                $this->comment('JWT secret already exists. Skipping...');

                return self::SUCCESS;
            }

            if (! $this->option('force') && ! $this->confirm('This will invalidate all existing tokens. Are you sure you want to override the JWT secret?')) {
                $this->comment('No changes were made to your JWT secret.');

                return self::SUCCESS;
            }
        }

        Env::writeVariables([
            'JWT_SECRET' => $key,
        ], $environmentFile, overwrite: true);

        $this->components->info('JWT secret set successfully.');
        $this->components->warn(
            'Restart the server and every other long-running application process, including queue workers and custom server processes, '
            . 'before issuing tokens with the new secret.'
        );

        return self::SUCCESS;
    }
}
