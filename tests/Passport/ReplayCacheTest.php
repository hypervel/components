<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport;

use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\CacheManager;
use Hypervel\Cache\FileStore;
use Hypervel\Cache\NullStore;
use Hypervel\Cache\RedisStore;
use Hypervel\Cache\Repository;
use Hypervel\Cache\SessionStore;
use Hypervel\Cache\StackStore;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\DatabaseTransactionsManager;
use Hypervel\Passport\ReplayCache;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function array_map;
use function time;

class ReplayCacheTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Configure separate application and replay databases.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set([
            'passport' => require __DIR__ . '/../../src/passport/config/passport.php',
            'cache.coordination_store' => 'replay',
            'cache.stores.replay' => [
                'driver' => 'database',
                'connection' => 'replay',
                'table' => 'replays',
                'prefix' => '',
            ],
            'database.connections.replay' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
    }

    /**
     * Create the replay table without wrapping claims in a test transaction.
     */
    protected function setUpInCoroutine(): void
    {
        DB::connection('replay')->getSchemaBuilder()->create('replays', static function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->text('value');
            $table->integer('expiration');
        });
    }

    public function testAnEmptyReplayStoreCannotClaimOnTheDefaultStore(): void
    {
        config(['passport.replay.store' => '']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Cache store names cannot be empty');
        $this->app->make(ReplayCache::class)->consume('assertion', time() + 300);
    }

    #[TestWith([null])]
    #[TestWith(['replay'])]
    public function testClaimsAreConsumedOnceUntilTheirAcceptanceWindowEnds(?string $store): void
    {
        $now = $this->freezeSecond();
        config(['passport.replay.store' => $store]);
        if ($store !== null) {
            config(['cache.coordination_store' => 'worker-array']);
        }
        $replays = $this->app->make(ReplayCache::class);
        $expiresAt = $now->getTimestamp() + 300;

        $this->assertTrue($replays->consume('client:assertion', $expiresAt));
        $this->assertFalse($replays->consume('client:assertion', $expiresAt));
        $this->assertTrue($replays->consume('other-client:assertion', $expiresAt));
        $this->assertFalse($replays->consume('expired', $now->getTimestamp() - 1));
        $this->assertSame(2, DB::connection('replay')->table('replays')->count());
        $this->assertSame($expiresAt, DB::connection('replay')->table('replays')->min('expiration'));

        $this->travelTo($now->addSeconds(299));
        $this->assertFalse($replays->consume('client:assertion', $expiresAt));
        $this->travelTo($now->addSeconds(300));
        $this->assertFalse($replays->consume('client:assertion', $expiresAt));
        $this->assertTrue($replays->consume('client:assertion', $expiresAt + 300));
    }

    public function testAnApplicationTransactionCannotRollBackAClaimOnTheDedicatedConnection(): void
    {
        $replays = $this->app->make(ReplayCache::class);
        DB::beginTransaction();

        try {
            $this->assertTrue($replays->consume('independent', time() + 300));
        } finally {
            DB::rollBack();
        }

        $this->assertFalse($replays->consume('independent', time() + 300));
    }

    public function testAnActiveCacheTransactionIsRejectedBeforeAClaimCanBeAccepted(): void
    {
        $connection = DB::connection('replay');
        $connection->beginTransaction();

        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('active transaction');
            $this->app->make(ReplayCache::class)->consume('rollback', time() + 300);
        } finally {
            $this->assertSame(0, $connection->table('replays')->count());
            $connection->rollBack();
        }
    }

    public function testTestWrappersPermitClaimsButNestedApplicationTransactionsDoNot(): void
    {
        $connection = DB::connection('replay');
        (new DatabaseTransactionsManager(['replay']))->beginTransactions($this->app->make('db'));

        try {
            $replays = $this->app->make(ReplayCache::class);
            $this->assertTrue($replays->consume('wrapped', time() + 300));
            $this->assertFalse($replays->consume('wrapped', time() + 300));
            $connection->beginTransaction();

            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('active transaction');
            $replays->consume('nested', time() + 300);
        } finally {
            $this->assertSame(1, $connection->table('replays')->count());
            $connection->rollBack(0);
        }
    }

    #[DataProvider('unsupportedStores')]
    public function testLocalAndSwitchingStoresCannotBeUsedForReplayProtection(string $store): void
    {
        $factory = Double::for(CacheManager::class)->strict();
        $factory->allows('coordinationStore')->returns(new Repository(Double::for($store)->strict()));
        $replays = new ReplayCache($factory, $this->app->make(ConfigRepository::class));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('direct Redis or database');
        $replays->consume('assertion', time() + 300);
    }

    /**
     * List stores which cannot preserve a shared replay history.
     */
    public static function unsupportedStores(): array
    {
        return array_map(static fn (string $store): array => [$store], [
            ArrayStore::class,
            WorkerArrayStore::class,
            FileStore::class,
            NullStore::class,
            SessionStore::class,
            StackStore::class,
        ]);
    }

    public function testBackendFailureDoesNotAcceptTheProof(): void
    {
        $failure = new RuntimeException('Replay store unavailable');
        $store = Double::for(RedisStore::class)->strict();
        $store->expects('add')->throws($failure);
        $factory = Double::for(CacheManager::class)->strict();
        $factory->allows('coordinationStore')->returns(new Repository($store));

        $this->expectExceptionObject($failure);
        (new ReplayCache($factory, $this->app->make(ConfigRepository::class)))->consume('assertion', time() + 300);
    }
}
