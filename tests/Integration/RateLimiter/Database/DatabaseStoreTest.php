<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\RateLimiter\Database;

use Closure;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\RateLimiter\AdmissionPolicy;
use Hypervel\RateLimiter\Backoff;
use Hypervel\RateLimiter\Cooldown;
use Hypervel\RateLimiter\DatabaseStore;
use Hypervel\RateLimiter\KeyResolver;
use Hypervel\RateLimiter\LeakyBucket;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\Limiter;
use Hypervel\RateLimiter\SlidingWindow;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;
use Hypervel\Tests\Integration\Database\Fixtures\UsesFileBackedSqlite;
use Hypervel\Tests\RateLimiter\Fixtures\RateLimiterStoreContract;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use UnexpectedValueException;

use function array_filter;
use function array_reverse;
use function count;
use function end;
use function Hypervel\Coroutine\parallel;
use function range;
use function str_contains;
use function str_pad;
use function str_repeat;
use function strtolower;

#[WithMigration]
class DatabaseStoreTest extends DatabaseTestCase
{
    use RateLimiterStoreContract;
    use UsesFileBackedSqlite;

    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $connection = $config->string('database.default');

        $config->set("database.connections.{$connection}.pool.testing_enabled", true);
        $config->set("database.connections.{$connection}.pool.max_connections", 10);
        $config->set("database.connections.{$connection}.pool.heartbeat_interval", null);

        if ($this->driver === 'sqlite') {
            $config->set("database.connections.{$connection}.database", $this->sqliteDatabasePath());
        }
    }

    public function testFixedWindowOperationsUseNumericDatabaseState(): void
    {
        $store = $this->store();
        $key = '123';
        $policy = Limit::perMinute(2);

        $first = $store->consume($key, $policy);
        $second = $store->consumeMany([['key' => $key, 'policy' => $policy]])[0];
        $denied = $store->consumeMany([['key' => $key, 'policy' => $policy]])[0];
        $row = DB::table('rate_limits')->where('key', $key)->first();

        $this->assertTrue($first->allowed());
        $this->assertSame(1, $first->remaining());
        $this->assertTrue($second->allowed());
        $this->assertSame(0, $second->remaining());
        $this->assertTrue($denied->denied());
        $this->assertSame(0, $denied->remaining());
        $this->assertSame(2, (int) $row->value);
        $this->assertSame(0, (int) $row->secondary_value);
        $this->assertGreaterThan(0, (int) $row->expires_at);
    }

    public function testInspectingMissingStateDoesNotCreateARow(): void
    {
        $store = $this->store();
        $key = str_repeat('b', 32);

        $result = $store->inspect($key, Limit::perMinute(10));

        $this->assertTrue($result->allowed());
        $this->assertSame(10, $result->remaining());
        $this->assertSame(0, $result->resetAfter());
        $this->assertFalse(DB::table('rate_limits')->where('key', $key)->exists());
    }

    public function testSlidingWindowRotatesInTheDatabase(): void
    {
        $store = $this->store();
        $key = str_repeat('s', 32);
        $policy = SlidingWindow::perSecond(10)->cost(4);

        $this->assertTrue($store->consume($key, $policy)->allowed());
        $initial = DB::table('rate_limits')->where('key', $key)->first();
        $this->assertSame(4, (int) $initial->value);
        $this->assertSame(0, (int) $initial->secondary_value);

        $this->waitForRateLimiterStoreContract(
            static fn (): bool => $store->inspect($key, $policy)->resetAfter() <= 1,
            1,
        );

        $this->assertTrue($store->consume($key, $policy->cost(3))->allowed());
        $rotated = DB::table('rate_limits')->where('key', $key)->first();
        $this->assertSame(3, (int) $rotated->value);
        $this->assertSame(4, (int) $rotated->secondary_value);
        $this->assertGreaterThan((int) $initial->expires_at, (int) $rotated->expires_at);
    }

    public function testLeakyBucketAndBackoffUseTheSharedCalculator(): void
    {
        $store = $this->store();
        $bucketKey = str_repeat('c', 32);
        $bucket = LeakyBucket::perMinute(60)->burst(1);

        $this->assertTrue($store->consume($bucketKey, $bucket)->allowed());
        $this->assertTrue($store->consume($bucketKey, $bucket)->denied());

        $backoffKey = str_repeat('d', 32);
        $backoff = Backoff::exponential(
            after: 2,
            initialDelay: 1,
            maxDelay: 4,
            resetAfter: 10,
        );

        $this->assertTrue($store->recordFailure($backoffKey, $backoff)->allowed());
        $this->assertTrue($store->recordFailure($backoffKey, $backoff)->denied());
        $this->assertTrue($store->inspect($backoffKey, $backoff)->denied());
    }

    public function testClearDeletesOnlyTheRequestedState(): void
    {
        $store = $this->store();
        $firstKey = str_repeat('e', 32);
        $secondKey = str_repeat('f', 32);
        $policy = Limit::perMinute(1);
        $store->consume($firstKey, $policy);
        $store->consume($secondKey, $policy);

        $this->assertTrue($store->clear($firstKey));
        $this->assertFalse($store->clear($firstKey));
        $this->assertFalse(DB::table('rate_limits')->where('key', $firstKey)->exists());
        $this->assertTrue(DB::table('rate_limits')->where('key', $secondKey)->exists());
    }

    public function testConfiguredTableUsesTheConnectionPrefix(): void
    {
        DB::setTablePrefix('limiter_');

        try {
            Schema::create('custom_rate_limits', function (Blueprint $table): void {
                $table->char('key', 32)->primary();
                $table->unsignedBigInteger('value')->default(0);
                $table->unsignedBigInteger('secondary_value')->default(0);
                $table->unsignedBigInteger('expires_at')->index();
            });

            $store = new DatabaseStore(
                $this->app->make(ConnectionResolverInterface::class),
                config()->string('database.default'),
                'custom_rate_limits',
            );
            $key = str_repeat('p', 32);

            $this->assertTrue($store->consume($key, Limit::perMinute(1))->allowed());
            $this->assertSame(1, (int) DB::table('custom_rate_limits')->where('key', $key)->value('value'));
        } finally {
            Schema::dropIfExists('custom_rate_limits');
            DB::setTablePrefix('');
        }
    }

    public function testPrunesExpiredStateInBoundedBatches(): void
    {
        $store = $this->store();

        foreach (range(1, 5) as $index) {
            DB::table('rate_limits')->insert([
                'key' => str_pad("expired{$index}", 32, 'x'),
                'value' => 1,
                'secondary_value' => 0,
                'expires_at' => 1,
            ]);
        }

        DB::table('rate_limits')->insert([
            'key' => str_repeat('l', 32),
            'value' => 1,
            'secondary_value' => 0,
            'expires_at' => AdmissionPolicy::MAX_INTEGER,
        ]);

        $this->assertSame(5, $store->pruneExpired(2));
        $this->assertSame([str_repeat('l', 32)], DB::table('rate_limits')->pluck('key')->all());
    }

    public function testPruningDoesNotDeleteStateRenewedAfterSelection(): void
    {
        $key = str_repeat('r', 32);
        DB::table('rate_limits')->insert([
            'key' => $key,
            'value' => 1,
            'secondary_value' => 0,
            'expires_at' => 1,
        ]);
        $renewed = false;

        DB::listen(function (QueryExecuted $event) use ($key, &$renewed): void {
            $sql = strtolower($event->sql);

            if ($renewed || ! str_contains($sql, 'rate_limits') || ! str_contains($sql, 'select')) {
                return;
            }

            $renewed = true;

            DB::table('rate_limits')->where('key', $key)->update([
                'expires_at' => AdmissionPolicy::MAX_INTEGER,
            ]);
        });

        $this->assertSame(0, $this->store()->pruneExpired(1));
        $this->assertTrue($renewed);
        $this->assertSame(
            AdmissionPolicy::MAX_INTEGER,
            (int) DB::table('rate_limits')->where('key', $key)->value('expires_at'),
        );
    }

    public function testCorruptStateFailsClosed(): void
    {
        $key = str_repeat('g', 32);
        DB::table('rate_limits')->insert([
            'key' => $key,
            'value' => 1,
            'secondary_value' => AdmissionPolicy::MAX_INTEGER,
            'expires_at' => AdmissionPolicy::MAX_INTEGER - 1,
        ]);

        $this->expectException(UnexpectedValueException::class);

        $this->store()->consume($key, Limit::perMinute(10));
    }

    public function testConcurrentFirstUseAdmitsExactlyTheConfiguredCapacity(): void
    {
        $store = $this->store();
        $policy = Limit::perMinute(5);

        foreach ([false, true] as $group) {
            $key = str_repeat($group ? 'k' : 'h', 32);
            $globalKey = str_repeat('m', 32);
            $operations = [];

            for ($index = 0; $index < 10; ++$index) {
                $policies = [
                    ['key' => $globalKey, 'policy' => Limit::perMinute(100)],
                    ['key' => $key, 'policy' => $policy],
                ];

                if ($index % 2 === 1) {
                    $policies = array_reverse($policies);
                }

                $operations[] = static function () use ($store, $key, $policy, $group, $policies): bool {
                    if (! $group) {
                        return $store->consume($key, $policy)->allowed();
                    }

                    $results = $store->consumeMany($policies);

                    return end($results)->allowed();
                };
            }

            $results = parallel($operations);

            $this->assertSame(5, count(array_filter($results)));
            $this->assertSame(5, (int) DB::table('rate_limits')->where('key', $key)->value('value'));

            if ($group) {
                $this->assertSame(5, (int) DB::table('rate_limits')->where('key', $globalKey)->value('value'));
            }
        }
    }

    public function testDeniedRepeatedKeysLeaveTheStoredCapacityUnchanged(): void
    {
        $limiter = $this->rateLimiterStoreContract();
        $policy = Limit::perMinute(10)->by('repeated-denial');
        $limiter->consume($policy->cost(7));

        $results = $limiter->consumeMany([$policy->cost(2), $policy->cost(2)]);

        $this->assertTrue($results[0]->allowed());
        $this->assertSame(3, $results[0]->remaining());
        $this->assertTrue($results[1]->denied());
        $this->assertSame(3, $results[1]->remaining());
        $this->assertSame(3, $limiter->inspect($policy)->remaining());
    }

    public function testConcurrentSlidingWindowFirstUseAdmitsExactlyTheConfiguredCapacity(): void
    {
        $store = $this->store();
        $key = str_repeat('j', 32);
        $policy = SlidingWindow::perMinute(5);
        $operations = [];

        for ($index = 0; $index < 10; ++$index) {
            $operations[] = static fn (): bool => $store->consume($key, $policy)->allowed();
        }

        $results = parallel($operations);

        $this->assertSame(5, count(array_filter($results)));
        $this->assertSame(5, (int) DB::table('rate_limits')->where('key', $key)->value('value'));
        $this->assertSame(0, (int) DB::table('rate_limits')->where('key', $key)->value('secondary_value'));
    }

    #[RequiresDatabase(['mysql', 'mariadb', 'pgsql'])]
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

    #[RequiresDatabase(['mysql', 'mariadb', 'pgsql'])]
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

    #[RequiresDatabase(['mysql', 'mariadb', 'pgsql'])]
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

    public function testConcurrentExistingStateDoesNotLoseUpdates(): void
    {
        $store = $this->store();
        $key = str_repeat('i', 32);
        $policy = Limit::perMinute(5);
        $store->consume($key, $policy);
        $operations = [];

        for ($index = 0; $index < 8; ++$index) {
            $operations[] = static fn (): bool => $store->consume($key, $policy)->allowed();
        }

        $results = parallel($operations);

        $this->assertSame(4, count(array_filter($results)));
        $this->assertSame(5, (int) DB::table('rate_limits')->where('key', $key)->value('value'));
    }

    public function testConcurrentCooldownBlocksRetainTheLongestExpiry(): void
    {
        $limiter = new Limiter(
            $this->store(),
            new KeyResolver('database-cooldown', static fn (): ?string => null),
        );
        $cooldown = Cooldown::for('concurrent');

        parallel([
            static fn () => $limiter->block($cooldown, 1),
            static fn () => $limiter->block($cooldown, 60),
            static fn () => $limiter->block($cooldown, 2),
            static fn () => $limiter->block($cooldown, 3),
        ]);

        $inspectionRetryAfter = $limiter->inspect($cooldown)->retryAfter();
        $shorterRetryAfter = $limiter->block($cooldown, 1)->retryAfter();

        $this->assertGreaterThan(30, $inspectionRetryAfter);
        $this->assertLessThanOrEqual(60, $inspectionRetryAfter);
        $this->assertGreaterThan(30, $shorterRetryAfter);
        $this->assertLessThanOrEqual(60, $shorterRetryAfter);
    }

    #[DataProvider('invalidPruneChunkSizes')]
    public function testRejectsInvalidPruneChunkSizes(int $chunkSize): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->store()->pruneExpired($chunkSize);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function invalidPruneChunkSizes(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'above maximum' => [10_001],
        ];
    }

    /**
     * Create a database rate limiter store for the configured integration connection.
     */
    protected function store(): DatabaseStore
    {
        return new DatabaseStore(
            $this->app->make(ConnectionResolverInterface::class),
            config()->string('database.default'),
            'rate_limits',
        );
    }

    /**
     * Create a store whose first write is preceded by the given change from another connection.
     */
    private function storeInterruptedBy(Closure $change): DatabaseStore
    {
        return new class($this->app->make(ConnectionResolverInterface::class), config()->string('database.default'), 'rate_limits', $change) extends DatabaseStore {
            public function __construct(
                ConnectionResolverInterface $connections,
                string $connectionName,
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

    /**
     * Create a limiter for the shared store contract.
     */
    protected function rateLimiterStoreContract(): Limiter
    {
        if ($this->driver === 'sqlite') {
            // SQLite uses PHP time, so elapsed I/O must not change back-to-back decisions.
            $this->freezeTime();
        }

        return new Limiter(
            $this->store(),
            new KeyResolver('database-contract', static fn (): ?string => null),
        );
    }

    /**
     * Advance the SQLite store's clock when the contract test freezes time.
     */
    protected function advanceRateLimiterStoreContractClock(int $seconds): bool
    {
        if ($this->driver !== 'sqlite' || ! CarbonImmutable::hasTestNow()) {
            return false;
        }

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds($seconds));

        return true;
    }
}
