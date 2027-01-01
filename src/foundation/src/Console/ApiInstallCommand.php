<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Filesystem\Filesystem;
use RuntimeException;

use function dirname;
use function intval;
use function preg_match;
use function str_replace;

class ApiInstallCommand extends Command
{
    use InteractsWithComposerPackages;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'install:api
                    {--composer=global : Absolute path to the Composer binary which should be used to install packages}
                    {--force : Overwrite any existing API routes file}
                    {--passport : Install Hypervel Passport instead of Hypervel Sanctum}
                    {--without-migration-prompt : Do not prompt to run pending migrations}';

    /**
     * The console command description.
     */
    protected string $description = 'Create an API routes file and install Hypervel Sanctum or Hypervel Passport';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        if ($this->option('passport')) {
            $this->installPassport();
        } else {
            $this->installSanctum();
        }

        $files = $this->hypervel->make(Filesystem::class);
        $apiRoutesPath = $this->hypervel->basePath('routes/api.php');

        $publish = ! $files->exists($apiRoutesPath) || $this->option('force');
        if ($publish) {
            $files->ensureDirectoryExists(dirname($apiRoutesPath));

            $mode = null;

            if ($files->exists($apiRoutesPath)) {
                $permissions = $files->chmod($apiRoutesPath);

                if ($permissions === false) {
                    throw new RuntimeException("Unable to determine permissions for [{$apiRoutesPath}].");
                }

                $mode = intval($permissions, 8);
            }

            $routes = $files->get(__DIR__ . '/internal-stubs/api-routes.stub');

            if ($this->option('passport')) {
                $routes = str_replace('auth:sanctum', 'auth:passport', $routes);
            }

            $files->replace($apiRoutesPath, $routes, $mode);
        }

        BootstrapRoutes::register($files, $this->hypervel->bootstrapPath('app.php'), 'api');
        $this->components->info($publish ? 'Published API routes file.' : 'Using existing API routes file.');

        if ($this->option('passport')) {
            $this->runInstallationCommand([
                'passport:install',
                ...($this->option('without-migration-prompt') ? ['--without-migration-prompt'] : []),
            ]);

            $this->components->info('API scaffolding installed. Please add the [Hypervel\Passport\HasApiTokens] trait and [Hypervel\Passport\Contracts\OAuthenticatable] interface to your User model.');
        } else {
            if (! $this->option('without-migration-prompt')) {
                if ($this->confirm('Would you like to run all pending database migrations?', true)) {
                    $this->call('migrate');
                }
            }

            $this->components->info('API scaffolding installed. Please add the [Hypervel\Sanctum\HasApiTokens] trait to your User model.');
        }
    }

    /**
     * Install Hypervel Sanctum into the application.
     */
    protected function installSanctum(): void
    {
        $this->requireComposerPackages((string) $this->option('composer'), [
            'hypervel/sanctum:^0.4',
        ]);

        $migrationPath = $this->hypervel->databasePath('migrations');
        $migrations = @scandir($migrationPath);

        if ($migrations === false) {
            throw new RuntimeException("Unable to read migration directory [{$migrationPath}].");
        }

        foreach ($migrations as $migration) {
            if (preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_create_personal_access_tokens_table\.php\z/', $migration)) {
                return;
            }
        }

        $this->runInstallationCommand([
            'vendor:publish',
            '--provider',
            'Hypervel\Sanctum\SanctumServiceProvider',
        ]);
    }

    /**
     * Install Hypervel Passport into the application.
     */
    protected function installPassport(): void
    {
        $this->requireComposerPackages((string) $this->option('composer'), [
            'hypervel/passport:^0.4',
        ]);
    }
}
