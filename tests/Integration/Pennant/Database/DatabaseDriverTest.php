<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Pennant\Database;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Connectors\MariaDbConnector;
use Hypervel\Database\Connectors\MySqlConnector;
use Hypervel\Pennant\Feature;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;

use function in_array;
use function json_encode;
use function str_repeat;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql'])]
class DatabaseDriverTest extends DatabaseDriverTestCase
{
    #[DataProvider('similarIdentifiers')]
    public function testSimilarIdentifiersAreStoredSeparately(string $first, string $second): void
    {
        Feature::for($first)->activate('foo', 'first');
        Feature::for($second)->activate('foo', 'second');
        Feature::for('shared-scope')->activate($first, 'first');
        Feature::for('shared-scope')->activate($second, 'second');
        Feature::flushCache();

        $this->assertSame('first', Feature::for($first)->value('foo'));
        $this->assertSame('second', Feature::for($second)->value('foo'));
        $this->assertSame('first', Feature::for('shared-scope')->value($first));
        $this->assertSame('second', Feature::for('shared-scope')->value($second));
        $this->assertSame(4, DB::table('features')->count());
    }

    /**
     * Provide identifiers that compare equal under common collations.
     */
    public static function similarIdentifiers(): array
    {
        return [
            'case' => ['Team-A', 'team-a'],
            'accents' => ['café', 'cafe'],
            'trailing spaces' => ['scope', 'scope '],
            'composed and decomposed' => ["caf\u{e9}", "cafe\u{301}"],
        ];
    }

    public function testLongFourByteIdentifiersAreStored(): void
    {
        $identifier = str_repeat("\u{1F600}", 255);

        Feature::for($identifier)->activate($identifier, 'stored');
        Feature::flushCache();

        $this->assertSame('stored', Feature::for($identifier)->value($identifier));
    }

    #[DefineEnvironment('cachingStoredValuesInTheDatabase')]
    public function testLongIdentifiersCanBeCachedInADatabaseCacheStore(): void
    {
        (require __DIR__ . '/../../../../src/testbench/hypervel/migrations/0001_01_01_000003_testbench_create_cache_table.php')->up();
        $feature = str_repeat('f', 255);
        $scope = str_repeat('s', 255);
        Feature::define($feature, fn () => 'resolved');

        $this->assertSame('resolved', Feature::for($scope)->value($feature));

        Feature::flushCache();
        DB::table('features')->update(['value' => json_encode('changed outside Pennant')]);

        $this->assertSame('resolved', Feature::for($scope)->value($feature));
    }

    /**
     * Share the default store's values through the database cache store.
     */
    protected function cachingStoredValuesInTheDatabase(ApplicationContract $app): void
    {
        $app->make('config')->set('pennant.stores.database.cache', ['store' => 'database']);
    }

    public function testFirstResolutionUsesOneReadAndOneInsert(): void
    {
        Feature::define('foo', fn () => 'resolved');
        DB::enableQueryLog();

        $this->assertSame(['resolved', 'resolved'], Feature::for(['tim', 'taylor'])->load('foo')['foo']);
        $this->assertCount(2, DB::getQueryLog());
    }

    public function testConcurrentWinnerIsReturned(): void
    {
        Feature::define('foo', fn () => 'candidate');
        $this->storeWinnerBeforeInsert('foo', 'tim', 'winner');

        $this->assertSame('winner', Feature::for('tim')->value('foo'));
    }

    #[RequiresDatabase(['mysql', 'mariadb'])]
    #[DefineEnvironment('countingFoundRowsInTheConnectionOptions')]
    public function testConcurrentWinnerIsReturnedWhenTheConnectionOptionsCountFoundRows(): void
    {
        Feature::define('foo', fn () => 'candidate');
        $this->storeWinnerBeforeInsert('foo', 'tim', 'winner');

        $this->assertSame('winner', Feature::for('tim')->value('foo'));
    }

    /**
     * Count matched rather than changed rows through the connection options.
     */
    protected function countingFoundRowsInTheConnectionOptions(ApplicationContract $app): void
    {
        $config = $app->make('config');
        $connection = $config->string('database.default');

        // Environment methods run before RequiresDatabase skips the test on other drivers.
        if (in_array($config->string("database.connections.{$connection}.driver"), ['mysql', 'mariadb'], true)) {
            $config->set("database.connections.{$connection}.options", [Mysql::ATTR_FOUND_ROWS => true]);
        }
    }

    #[RequiresDatabase(['mysql', 'mariadb'])]
    #[DefineEnvironment('countingFoundRowsInABoundConnector')]
    public function testConcurrentWinnerIsReturnedWhenABoundConnectorCountsFoundRows(): void
    {
        Feature::define('foo', fn () => 'candidate');
        $this->storeWinnerBeforeInsert('foo', 'tim', 'winner');

        $this->assertSame('winner', Feature::for('tim')->value('foo'));
    }

    /**
     * Count matched rather than changed rows through a bound connector's default options.
     */
    protected function countingFoundRowsInABoundConnector(ApplicationContract $app): void
    {
        $config = $app->make('config');
        $driver = $config->string('database.connections.' . $config->string('database.default') . '.driver');

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        $app->bind("db.connector.{$driver}", function () use ($driver) {
            $connector = $driver === 'mariadb' ? new MariaDbConnector : new MySqlConnector;
            $connector->setDefaultOptions($connector->getDefaultOptions() + [Mysql::ATTR_FOUND_ROWS => true]);

            return $connector;
        });
    }
}
