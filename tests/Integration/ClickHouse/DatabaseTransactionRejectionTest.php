<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\DatabaseTransactions;
use LogicException;

use function strtolower;

class DatabaseTransactionRejectionTest extends TestCase
{
    public function testNativeTransactionSetupRejectsClickHouseAndRestoresItsDispatcher(): void
    {
        $connection = ClickHouse::connection();
        $dispatcher = $connection->getEventDispatcher();
        $fixture = new DatabaseTransactionRejectionTestFixture($this->app);

        try {
            $fixture->beginDatabaseTransactionWork();
            $this->fail('ClickHouse cannot participate in transaction-based test resets.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('transaction', strtolower($exception->getMessage()));
        }

        $this->assertSame($dispatcher, $connection->getEventDispatcher());
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->inTransaction());
        $this->assertSame(1, $connection->scalar('SELECT 1'));
    }
}

/**
 * Enter the real trait boundary explicitly so PHPUnit can assert its setup failure.
 */
class DatabaseTransactionRejectionTestFixture
{
    use DatabaseTransactions {
        beginDatabaseTransactionWork as public;
    }

    protected array $connectionsToTransact = ['clickhouse'];

    public function __construct(protected Application $app)
    {
    }
}
