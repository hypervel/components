<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Pennant\Database;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Pennant\PennantServiceProvider;
use Hypervel\Support\Facades\DB;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;

use function json_encode;
use function str_starts_with;

abstract class DatabaseDriverTestCase extends DatabaseTestCase
{
    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [PennantServiceProvider::class];
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');

        $config->set('pennant.default', 'database');
        $config->set('database.connections.competitor', $config->array('database.connections.' . $config->string('database.default')));
    }

    protected function afterRefreshingDatabase(): void
    {
        (require __DIR__ . '/../../../../src/pennant/database/migrations/2022_11_01_000001_create_features_table.php')->up();
    }

    /**
     * Store a competing row through another connection after the next read, before Pennant inserts its own.
     */
    protected function storeWinnerBeforeInsert(string $feature, string $scope, mixed $value): void
    {
        $stored = false;

        DB::listen(function (QueryExecuted $event) use ($feature, $scope, $value, &$stored) {
            if (! $stored && str_starts_with($event->sql, 'select')) {
                $stored = true;

                DB::connection('competitor')->table('features')->insert([
                    'name' => $feature,
                    'scope' => $scope,
                    'value' => json_encode($value),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }
}
