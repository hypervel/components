<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Console\Commands;

use Hypervel\Console\Command;
use Hypervel\Support\Env;
use Hypervel\Support\EnvTemplate;
use Hypervel\Support\Facades\File;
use Hypervel\Support\Str;

use function Hypervel\Prompts\confirm;
use function random_int;

class InstallCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'reverb:install';

    /**
     * The console command description.
     */
    protected string $description = 'Install the Reverb dependencies';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $this->addEnvironmentVariables();
        $this->publishConfiguration();
        $this->updateBroadcastingDriver();

        $this->components->info('Reverb installed successfully.');
    }

    /**
     * Add the Reverb variables to the environment file.
     */
    protected function addEnvironmentVariables(): void
    {
        if (File::missing($env = $this->hypervel->environmentFilePath())) {
            return;
        }

        Env::writeVariables([
            'REVERB_APP_ID' => (string) random_int(100_000, 999_999),
            'REVERB_APP_KEY' => Str::lower(Str::random(20)),
            'REVERB_APP_SECRET' => Str::lower(Str::random(20)),
            'REVERB_HOST' => 'localhost',
            'REVERB_PORT' => 8080,
            'REVERB_SCHEME' => 'http',
            'REVERB_SERVER_HOST' => '0.0.0.0',
            'REVERB_SERVER_PORT' => 8080,
            'VITE_REVERB_APP_KEY' => new EnvTemplate('${REVERB_APP_KEY}'),
            'VITE_REVERB_HOST' => new EnvTemplate('${REVERB_HOST}'),
            'VITE_REVERB_PORT' => new EnvTemplate('${REVERB_PORT}'),
            'VITE_REVERB_SCHEME' => new EnvTemplate('${REVERB_SCHEME}'),
        ], $env);
    }

    /**
     * Publish the Reverb configuration file.
     */
    protected function publishConfiguration(): void
    {
        $this->callSilently('vendor:publish', [
            '--provider' => 'Hypervel\Reverb\ReverbServiceProvider',
            '--tag' => 'reverb-config',
        ]);
    }

    /**
     * Update the configured broadcasting driver.
     */
    protected function updateBroadcastingDriver(): void
    {
        $enable = confirm('Would you like to enable the Reverb broadcasting driver?', default: true);

        if (! $enable || File::missing($env = $this->hypervel->environmentFilePath())) {
            return;
        }

        Env::writeVariable('BROADCAST_CONNECTION', 'reverb', $env, true);
    }
}
