<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\ClickHouseManager;
use Hypervel\ClickHouse\Connection;
use Hypervel\Config\Repository;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use UnitEnum;

class ClickHouseManagerTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('connectionNames')]
    public function testConnectionSelectionDelegatesToTheDatabaseManager(UnitEnum|string|null $name, UnitEnum|string $expected): void
    {
        $database = Double::for(DatabaseManager::class)->strict();
        $connection = Double::for(Connection::class)->strict();
        $database->expects('connection')->with($expected)->returns($connection);

        $manager = new ClickHouseManager($database, new Repository(['clickhouse' => ['default' => 'analytics']]));

        $this->assertSame($connection, $manager->connection($name));
    }

    /**
     * Supply Laravel-compatible named connection arguments.
     */
    public static function connectionNames(): iterable
    {
        yield 'default' => [null, 'analytics'];
        yield 'empty default' => ['', 'analytics'];
        yield 'named' => ['reports', 'reports'];
        yield 'read alias' => ['reports::read', 'reports::read'];
        yield 'write alias' => ['reports::write', 'reports::write'];
        yield 'enum' => [ClickHouseConnectionName::Reports, ClickHouseConnectionName::Reports];
    }

    public function testManagerDoesNotCacheTheResolvedConnection(): void
    {
        $first = Double::for(Connection::class)->strict();
        $second = Double::for(Connection::class)->strict();
        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('connection')->times(2)->with('analytics')->returns($first, $second);
        $manager = new ClickHouseManager($database, new Repository(['clickhouse' => ['default' => 'analytics']]));

        $this->assertSame($first, $manager->connection());
        $this->assertSame($second, $manager->connection());
    }

    public function testCallsForwardArgumentsAndReturnTheConnectionsActualResult(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('scalar')->with('select ?', [17], false)->returns(17);
        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('connection')->with('analytics')->returns($connection);
        $manager = new ClickHouseManager($database, new Repository(['clickhouse' => ['default' => 'analytics']]));

        $this->assertSame(17, $manager->scalar('select ?', [17], useReadPdo: false));
    }

    public function testNonClickHouseConnectionsAreRejected(): void
    {
        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('connection')->with('sqlite')->returns(Double::for(SQLiteConnection::class)->strict());
        $manager = new ClickHouseManager($database, new Repository);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not use the ClickHouse driver');

        $manager->connection('sqlite');
    }

    public function testMissingDefaultConfigurationFailsBeforeResolution(): void
    {
        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('connection')->never();
        $manager = new ClickHouseManager($database, new Repository);

        $this->expectException(InvalidArgumentException::class);

        $manager->connection();
    }
}

enum ClickHouseConnectionName: string
{
    case Reports = 'reports';
}
