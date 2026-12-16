<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\PHPStan;

use Hypervel\Support\ServiceProvider;
use Hypervel\Tenancy\Integrations\Oidc\OidcIntegration;
use Hypervel\Tenancy\Integrations\Passport\PassportIntegration;

use function dirname;
use function Hypervel\Testbench\default_migration_path;

class AnalysisServiceProvider extends ServiceProvider
{
    /**
     * Load the optional tenant schemas for static analysis.
     */
    public function boot(PassportIntegration $passport, OidcIntegration $oidc): void
    {
        $database = dirname(__DIR__, 4) . '/src/tenancy/database';

        $this->loadMigrationsFrom([
            default_migration_path('notifications'),
            dirname(__DIR__, 4) . '/src/sanctum/database/migrations',
            $database . '/publish',
            $database . '/saloon',
            ...$passport->migrationPaths(),
            ...$oidc->migrationPaths(),
        ]);
    }
}
