<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\Connectors\ConnectorInterface;
use Hypervel\Database\Pool\DatabasePool;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

use function count;

class DatabaseReadPoolTest extends TestCase
{
    use VerifiesDoubles;

    public function testReadRecordsAreSelectedForEachPhysicalCreationAndReconnect(): void
    {
        config(['database.connections.read_pool' => [
            'driver' => 'pgsql',
            'database' => 'app',
            'write' => [],
            'read' => [['host' => 'first-reader'], ['host' => 'second-reader']],
            'pool' => ['min_retained_connections' => 0, 'max_connections' => 2],
        ]]);
        $factory = new ReadPoolConnectionFactory($this->app);
        $this->app->instance('db.factory', $factory);
        $hosts = [];
        $connector = Double::for(ConnectorInterface::class)->strict();
        $connector->expects('connect')->times(3)->resolves(static function (array $config) use (&$hosts): PDO {
            $hosts[] = $config['host'];

            return new PDO('sqlite::memory:');
        });
        $this->app->instance('db.connector.pgsql', $connector);
        $pool = new DatabasePool($this->app, 'read_pool::read');
        $first = $second = null;

        try {
            $first = $pool->borrow();
            $second = $pool->borrow();
            $first->getConnection()->getPdo();
            $connection = $second->getConnection();
            $connection->getPdo();
            $connection->reconnect();

            $this->assertSame(['first-reader', 'second-reader', 'first-reader'], $hosts);
            $this->assertSame($connection, $second->getConnection());
            $this->assertSame('first-reader', $connection->getConfig('host'));
        } finally {
            $first?->release();
            $second?->release();
            $pool->close();
        }
    }

    #[DataProvider('readPoolOptions')]
    public function testReadRecordsRequireTheSameEffectivePoolOptions(array $secondOptions, bool $conflicting): void
    {
        config(['database.connections.read_pool_options' => [
            'driver' => 'pgsql',
            'database' => 'app',
            'pool' => ['max_connections' => 5],
            'write' => [],
            'read' => [
                ['host' => 'first-reader', 'pool' => ['max_connections' => 2, 'connect_timeout' => 1]],
                ['host' => 'second-reader', 'pool' => $secondOptions],
            ],
        ]]);

        if ($conflicting) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessageIsOrContains('must use the same effective pool options');
        }

        $pool = new DatabasePool($this->app, 'read_pool_options::read');

        try {
            $this->assertSame(2, $pool->getOptions()->maxConnections);
            $this->assertSame(1.0, $pool->getOptions()->connectTimeout);
        } finally {
            $pool->close();
        }
    }

    /**
     * Provide equivalent and conflicting read pool configurations.
     */
    public static function readPoolOptions(): array
    {
        return [
            'matching normalized values' => [[
                'max_connections' => 2,
                'connect_timeout' => 1.0,
                'wait_timeout' => 3.0,
                'testing_enabled' => true,
            ], false],
            'conflicting capacity' => [['max_connections' => 3, 'connect_timeout' => 1], true],
        ];
    }

    public function testEveryReadRecordIsCheckedForAnInMemorySqliteDatabase(): void
    {
        config(['database.connections.read_pool_memory' => [
            'driver' => 'sqlite',
            'database' => '/unused/write.sqlite',
            'write' => [],
            'read' => [
                ['database' => '/unused/read.sqlite'],
                ['url' => 'sqlite:///:memory:'],
            ],
        ]]);
        $this->app->instance('db.factory', new ReadPoolConnectionFactory($this->app));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('cannot use a derived read pool for in-memory SQLite');

        new DatabasePool($this->app, 'read_pool_memory::read');
    }
}

class ReadPoolConnectionFactory extends ConnectionFactory
{
    protected int $readSelection = 0;

    /**
     * Select consecutive replicas whenever a new read record is needed.
     */
    protected function selectEndpoint(array $endpoints, string $role): array
    {
        return $role === 'read' && isset($endpoints[$role][0])
            ? $endpoints[$role][$this->readSelection++ % count($endpoints[$role])]
            : parent::selectEndpoint($endpoints, $role);
    }
}
