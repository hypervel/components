<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\RateLimiter\Database;

use Closure;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\RateLimiter\DatabaseStore;
use Hypervel\RateLimiter\Limit;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\Attributes\WithMigration;

use function Hypervel\Coroutine\parallel;
use function str_repeat;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql'])]
#[WithMigration]
class DatabaseStoreTest extends DatabaseStoreTestCase
{
    public function testRowChangedBeforeItsWriteIsMutatedFromTheNewState(): void
    {
        $key = str_repeat('p', 32);
        $policy = Limit::perMinute(5);
        $this->store()->consume($key, $policy);
        $store = $this->storeInterruptedBy(fn () => $this->store()->consume($key, $policy));

        $result = $store->consume($key, $policy);

        $this->assertSame(2, $result->remaining());
        $this->assertSame(3, (int) DB::table('rate_limits')->where('key', $key)->value('value'));
    }

    public function testRowClearedBeforeItsWriteIsCreatedAgain(): void
    {
        $key = str_repeat('q', 32);
        $policy = Limit::perMinute(5);
        $this->store()->consume($key, $policy);
        $store = $this->storeInterruptedBy(fn () => $this->store()->clear($key));

        $result = $store->consume($key, $policy);

        $this->assertSame(4, $result->remaining());
        $this->assertSame(1, (int) DB::table('rate_limits')->where('key', $key)->value('value'));
    }

    public function testGroupChargesEachKeyOnceWhenALaterRowChangedBeforeItsWrite(): void
    {
        $first = str_repeat('r', 32);
        $second = str_repeat('t', 32);
        $policy = Limit::perMinute(5);
        $this->store()->consume($first, $policy);
        $this->store()->consume($second, $policy);
        $store = $this->storeInterruptedBy(fn () => $this->store()->consume($second, $policy));

        $results = $store->consumeMany([
            ['key' => $first, 'policy' => $policy],
            ['key' => $second, 'policy' => $policy],
        ]);

        $this->assertSame([3, 2], [$results[0]->remaining(), $results[1]->remaining()]);
        $this->assertSame(2, (int) DB::table('rate_limits')->where('key', $first)->value('value'));
        $this->assertSame(3, (int) DB::table('rate_limits')->where('key', $second)->value('value'));
    }

    /**
     * Create a store whose first write is preceded by the given change from another connection.
     */
    private function storeInterruptedBy(Closure $change): DatabaseStore
    {
        return new class($this->app->make(ConnectionResolverInterface::class), null, 'rate_limits', $change) extends DatabaseStore {
            public function __construct(
                ConnectionResolverInterface $connections,
                ?string $connectionName,
                string $table,
                private ?Closure $change,
            ) {
                parent::__construct($connections, $connectionName, $table);
            }

            protected function compareAndSetState(
                ConnectionInterface $connection,
                string $driver,
                string $key,
                ?array $stored,
                array $state,
            ): bool {
                if ($this->change !== null) {
                    $change = $this->change;
                    $this->change = null;
                    // Another coroutine borrows its own connection, as another request would.
                    parallel([$change]);
                }

                return parent::compareAndSetState($connection, $driver, $key, $stored, $state);
            }
        };
    }
}
