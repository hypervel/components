<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Passport\Fixtures;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Passport\PassportServiceProvider;
use Hypervel\Testbench\TestCase;

use function array_reverse;
use function bin2hex;
use function dirname;
use function glob;
use function Hypervel\Filesystem\glob_quote;
use function random_bytes;

abstract class PassportDatabaseTestCase extends TestCase
{
    /** @var list<Migration> */
    protected array $migrations = [];

    /**
     * Register Passport to publish its migrations.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [...parent::getPackageProviders($app), PassportServiceProvider::class];
    }

    /**
     * Isolate migration tables on each configured database engine.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $config = $app->make('config');
        $connection = $config->string('database.default');
        $configuration = (new ConfigurationUrlParser)->parseConfiguration(
            $config->array("database.connections.{$connection}"),
        );
        $configuration['prefix'] = 'p_' . bin2hex(random_bytes(3)) . '_';
        $configuration['prefix_indexes'] = true;
        $configuration['foreign_key_constraints'] = true;
        $config->set([
            'database.default' => 'passport-test',
            'database.connections.passport-test' => $configuration,
            'passport.key_store' => 'database',
            'cache.default' => 'file',
        ]);
        $app->booting(fn () => $app->singleton('db.resolver', ConnectionResolver::class));
    }

    /**
     * Create only the OAuth tables.
     */
    protected function setUpInCoroutine(): void
    {
        foreach (glob(glob_quote(dirname(__DIR__, 4) . '/src/passport/database/migrations') . '/*.php') as $path) {
            /** @var Migration $migration */
            $migration = require $path;
            $this->migrations[] = $migration;
            $migration->up();
        }
    }

    /**
     * Remove test-owned tables in reverse dependency order.
     */
    protected function tearDownInCoroutine(): void
    {
        foreach (array_reverse($this->migrations) as $migration) {
            $migration->down();
        }
    }
}
