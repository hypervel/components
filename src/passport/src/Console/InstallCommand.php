<?php

declare(strict_types=1);

namespace Hypervel\Passport\Console;

use Hypervel\Console\Command;
use Hypervel\Passport\Enums\KeyStore;
use Hypervel\Passport\Enums\TenancyMode;
use Hypervel\Passport\KeyGenerator;
use Hypervel\Tenancy\TenancyManager;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'passport:install')]
class InstallCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'passport:install
                            {--force : Overwrite keys if they already exist}
                            {--without-migration-prompt : Do not prompt to run pending migrations}
                            {--length=' . KeyGenerator::DEFAULT_LENGTH . ' : The length of the private key}';

    /**
     * The console command description.
     */
    protected string $description = 'Run the commands necessary to prepare Passport for use';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $usesTenancy = $this->getHypervel()->bound(TenancyManager::class);
        $tenantServers = $usesTenancy
            && config()->enum('passport.tenancy.servers', TenancyMode::class) === TenancyMode::Tenant;
        $tenantClients = $usesTenancy
            && config()->enum('passport.tenancy.clients', TenancyMode::class) === TenancyMode::Tenant;
        $keyStore = config()->enum('passport.key_store', KeyStore::class);

        if (! $tenantServers && $keyStore === KeyStore::Files) {
            $this->createKeys();
        }

        if ($this->call('vendor:publish', ['--tag' => 'passport-config']) !== self::SUCCESS) {
            $this->fail('Passport installation stopped because publishing Passport configuration failed.');
        }

        if ($this->call('vendor:publish', ['--tag' => 'passport-migrations']) !== self::SUCCESS) {
            $this->fail('Passport installation stopped because publishing Passport migrations failed.');
        }

        if (! $this->option('without-migration-prompt')
            && $this->components->confirm('Would you like to run all pending database migrations?', true)) {
            if ($this->call('migrate') !== self::SUCCESS) {
                $this->fail('Passport installation stopped because migrations did not complete.');
            }

            if ($tenantServers) {
                $this->informAboutTenantServerKeys();
            } elseif ($keyStore === KeyStore::Database) {
                $this->createKeys();
            }

            if ($tenantClients) {
                $this->informAboutTenantPersonalClients();
            } elseif ($this->components->confirm('Would you like to create the "personal access" grant client?', true)) {
                if ($this->call('passport:client', [
                    '--personal' => true,
                    '--name' => config()->string('app.name'),
                ]) !== self::SUCCESS) {
                    $this->fail('Passport installation stopped because creating the personal access client failed.');
                }
            }
        } else {
            if ($tenantServers) {
                $this->informAboutTenantServerKeys();
            } elseif ($keyStore === KeyStore::Database) {
                $this->components->info('Run passport:keys after migrating to create the signing keys.');
            }

            if ($tenantClients) {
                $this->informAboutTenantPersonalClients();
            } else {
                $this->components->info('If you need personal access tokens, run passport:client --personal after migrating.');
            }
        }
    }

    /**
     * Generate the signing keys using the selected command options.
     */
    protected function createKeys(): void
    {
        if ($this->call('passport:keys', [
            '--force' => $this->option('force'),
            '--length' => $this->option('length'),
        ]) !== self::SUCCESS) {
            $this->fail('Passport installation stopped because creating signing keys failed.');
        }
    }

    /**
     * Explain how signing keys are managed when each tenant runs its own server.
     */
    protected function informAboutTenantServerKeys(): void
    {
        $this->components->info(
            'New and imported tenants provision Passport signing keys automatically. For existing tenants, run tenants:run --tenant=<key-or-slug> -- passport:keys (or --all-tenants).',
        );
    }

    /**
     * Explain how personal access clients are created when clients are tenant-owned.
     */
    protected function informAboutTenantPersonalClients(): void
    {
        $this->components->info(
            'If a tenant needs personal access tokens, run tenants:run --tenant=<key-or-slug> -- passport:client --personal.',
        );
    }
}
