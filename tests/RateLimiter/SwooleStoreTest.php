<?php

declare(strict_types=1);

namespace Hypervel\Tests\RateLimiter;

use Closure;
use Hypervel\Config\Repository;
use Hypervel\Core\Swoole\StripedLock;
use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Foundation\Testing\Concerns\InteractsWithSwooleTables;
use Hypervel\RateLimiter\Backoff;
use Hypervel\RateLimiter\Cooldown;
use Hypervel\RateLimiter\Exceptions\SwooleTableFullException;
use Hypervel\RateLimiter\KeyResolver;
use Hypervel\RateLimiter\LeakyBucket;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\Limiter;
use Hypervel\RateLimiter\SlidingWindow;
use Hypervel\RateLimiter\Swoole\TableManager;
use Hypervel\RateLimiter\Swoole\TableState;
use Hypervel\RateLimiter\SwooleStore;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\RateLimiter\Fixtures\RateLimiterStoreContract;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use UnexpectedValueException;

use function error_reporting;
use function Hypervel\Coroutine\parallel;
use function ini_set;
use function restore_error_handler;
use function set_error_handler;
use function time;

class SwooleStoreTest extends TestCase
{
    use InteractsWithSwooleTables;
    use RateLimiterStoreContract;
    use VerifiesDoubles;

    public function testFixedWindowOperationsUseNumericState(): void
    {
        [$store, $state] = $this->store();
        $policy = Limit::perMinute(5)->cost(2);

        $first = $store->consume('123', $policy);
        $second = $store->consumeMany([['key' => '123', 'policy' => $policy]])[0];
        $denied = $store->consumeMany([['key' => '123', 'policy' => $policy]])[0];

        $this->assertTrue($first->allowed());
        $this->assertSame(3, $first->remaining());
        $this->assertSame(1, $second->remaining());
        $this->assertTrue($denied->denied());
        $this->assertSame(1, $denied->remaining());
        $this->assertSame(4, $state->table()->get('123', 'value'));
        $this->assertTrue($store->clear('123'));
        $this->assertFalse($store->clear('123'));
    }

    public function testInspectingMissingStateDoesNotCreateARow(): void
    {
        [$store, $state] = $this->store();

        $result = $store->inspect('missing', Limit::perMinute(10));

        $this->assertTrue($result->allowed());
        $this->assertSame(10, $result->remaining());
        $this->assertSame(0, $result->resetAfter());
        $this->assertFalse($state->table()->exist('missing'));
    }

    public function testLeakyBucketAndBackoffUseTheSharedCalculator(): void
    {
        CarbonImmutable::setTestNow('2026-08-04 00:00:00');
        [$store] = $this->store();

        $bucket = LeakyBucket::perSecond(2);
        $this->assertTrue($store->consume('bucket', $bucket)->allowed());
        $this->assertTrue($store->consume('bucket', $bucket)->allowed());
        $this->assertTrue($store->consume('bucket', $bucket)->denied());

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMilliseconds(500));
        $this->assertTrue($store->consume('bucket', $bucket)->allowed());

        $backoff = Backoff::exponential(
            after: 2,
            initialDelay: 1,
            maxDelay: 4,
            resetAfter: 10,
        );
        $this->assertTrue($store->recordFailure('backoff', $backoff)->allowed());
        $this->assertTrue($store->recordFailure('backoff', $backoff)->denied());
        $this->assertTrue($store->inspect('backoff', $backoff)->denied());
        $this->assertTrue($store->clear('backoff'));
    }

    public function testSlidingWindowRotatesStateAndKeepsItForTwoWindows(): void
    {
        $now = CarbonImmutable::parse('2026-08-04 00:00:00.000000');
        CarbonImmutable::setTestNow($now);
        [$store, $state] = $this->store();
        $policy = SlidingWindow::perSecond(10, 2)->cost(4);
        $expiresAt = (int) $now->getPreciseTimestamp(6) + 4_000_000;

        $this->assertTrue($store->consume('sliding', $policy)->allowed());
        $this->assertSame([
            'value' => 4,
            'secondary_value' => 0,
            'expires_at' => $expiresAt,
        ], $state->table()->get('sliding'));

        CarbonImmutable::setTestNow($now->addSeconds(2));

        $this->assertTrue($store->consume('sliding', $policy->cost(3))->allowed());
        $this->assertSame([
            'value' => 3,
            'secondary_value' => 4,
            'expires_at' => $expiresAt + 2_000_000,
        ], $state->table()->get('sliding'));

        CarbonImmutable::setTestNow($now->addSeconds(5));
        $this->assertSame(0, $store->pruneExpiredRows());

        CarbonImmutable::setTestNow($now->addSeconds(6));
        $this->assertSame(1, $store->pruneExpiredRows());
    }

    public function testConcurrentCooldownBlocksRetainTheLongestExpiry(): void
    {
        CarbonImmutable::setTestNow('2026-08-04 00:00:00');
        [$store] = $this->store();

        parallel([
            static fn () => $store->block('cooldown', 1_000_000),
            static fn () => $store->block('cooldown', 5_000_000),
            static fn () => $store->block('cooldown', 2_000_000),
            static fn () => $store->block('cooldown', 3_000_000),
        ]);

        $this->assertSame(5, $store->inspect('cooldown', Cooldown::for('resource'))->retryAfter());
        $this->assertSame(5, $store->block('cooldown', 1_000_000)->retryAfter());
    }

    public function testSwitchingToTestTimeKeepsTheEpochClockScale(): void
    {
        [$store] = $this->store();
        $policy = Limit::perSecond(1);

        $this->assertTrue($store->consume('clock', $policy)->allowed());

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(time() + 2));

        $this->assertTrue($store->consume('clock', $policy)->allowed());
    }

    public function testPrunesExpiredRows(): void
    {
        CarbonImmutable::setTestNow('2026-08-04 00:00:00');
        [$store, $state] = $this->store();

        $store->consume('expired', Limit::perSecond(1));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(2));

        $this->assertSame(1, $store->pruneExpiredRows());
        $this->assertFalse($state->table()->exist('expired'));
    }

    public function testPrunesEveryExpiredCollisionRowInOnePass(): void
    {
        CarbonImmutable::setTestNow('2026-08-04 00:00:00');
        [$store, $state] = $this->store(rows: 64);
        $now = (int) CarbonImmutable::now()->getPreciseTimestamp(6);
        $capacity = $this->fillUntilAllocationFails($state, $now - 1);

        $this->assertGreaterThan(1, $capacity['inserted']);
        $this->assertSame($capacity['inserted'], $store->pruneExpiredRows());
        $this->assertSame(0, $state->table()->count());
    }

    public function testPruningPreservesAWindowRenewedAfterTheScan(): void
    {
        [$store, $state] = $this->store();
        $policy = Limit::perSecond(1);
        CarbonImmutable::setTestNow('2026-08-04 00:00:00');
        $store->consume('123', $policy);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(2));

        $pruningState = new class('swoole', $state->table(), new StripedLock) extends TableState {
            public Closure $renew;

            /**
             * Renew the expired window before the pruner acquires its stripe.
             */
            public function withLock(string $key, callable $callback): mixed
            {
                ($this->renew)($key);

                return parent::withLock($key, $callback);
            }
        };
        $pruningState->renew = fn (string $key) => $store->consume($key, $policy);
        $pruner = new SwooleStore($pruningState, 0.05, new NullLogger);

        $this->assertSame(0, $pruner->pruneExpiredRows());
        $this->assertTrue($store->inspect('123', $policy)->denied());
    }

    public function testPeriodicMaintenanceReportsPostPrunePressure(): void
    {
        $logger = Double::for(LoggerInterface::class)->strict();
        $logger->expects('warning')
            ->with(
                'Swoole rate limiter table [swoole] is nearing capacity.',
                Argument::satisfies(fn (array $context): bool => $context['threshold'] === 0.0010000000000000009),
            );
        [$store] = $this->store(memoryLimitBuffer: 0.999, logger: $logger);

        $store->consume('live', Limit::perMinute(1));

        $this->assertSame(0, $store->maintain());
    }

    public function testFullTablePrunesExpiredRowsAndRetriesOnce(): void
    {
        CarbonImmutable::setTestNow('2026-08-04 00:00:00');
        [$store, $state] = $this->store(rows: 64);
        $table = $state->table();
        $now = (int) CarbonImmutable::now()->getPreciseTimestamp(6);
        $capacity = $this->fillUntilAllocationFails($state, $now + 60_000_000);
        $this->assertTrue($table->set($capacity['conflict_key'], [
            'value' => 1,
            'secondary_value' => 0,
            'expires_at' => $now - 1,
        ]));

        $result = $this->withProductionWarnings(fn () => $store->consume($capacity['failed_key'], Limit::perMinute(1)));

        $this->assertTrue($result->allowed());
        $this->assertFalse($table->exist($capacity['conflict_key']));
        $this->assertTrue($table->exist($capacity['failed_key']));
    }

    public function testFullTableOfLiveRowsFailsClosed(): void
    {
        CarbonImmutable::setTestNow('2026-08-04 00:00:00');
        [$store, $state] = $this->store(rows: 64);
        $now = (int) CarbonImmutable::now()->getPreciseTimestamp(6);
        $capacity = $this->fillUntilAllocationFails($state, $now + 60_000_000);

        $this->expectException(SwooleTableFullException::class);
        $this->expectExceptionMessageIsOrContains('cannot allocate a new entry after pruning expired state');

        $this->withProductionWarnings(fn () => $store->consume($capacity['failed_key'], Limit::perMinute(1)));
    }

    public function testFullTableRestoresEarlierGroupChargesBeforeFailing(): void
    {
        CarbonImmutable::setTestNow('2026-08-04 00:00:00');
        [$store, $state] = $this->store(rows: 64);
        $now = (int) CarbonImmutable::now()->getPreciseTimestamp(6);
        $capacity = $this->fillUntilAllocationFails($state, $now + 60_000_000);
        $original = $state->table()->get('capacity:0');
        $this->assertTrue($state->table()->del($capacity['conflict_key']));

        try {
            $this->withProductionWarnings(fn () => $store->consumeMany([
                ['key' => 'capacity:0', 'policy' => Limit::perMinute(10)],
                ['key' => $capacity['conflict_key'], 'policy' => Limit::perMinute(10)],
                ['key' => $capacity['failed_key'], 'policy' => Limit::perMinute(10)],
            ]));
            $this->fail('The full table must reject the group.');
        } catch (SwooleTableFullException) {
            $this->assertSame($original, $state->table()->get('capacity:0'));
            $this->assertFalse($state->table()->exist($capacity['conflict_key']));
            $this->assertFalse($state->table()->exist($capacity['failed_key']));
        }
    }

    public function testFullTablePrunesAndRetriesTheWholeGroup(): void
    {
        CarbonImmutable::setTestNow('2026-08-04 00:00:00');
        [$store, $state] = $this->store(rows: 64);
        $now = (int) CarbonImmutable::now()->getPreciseTimestamp(6);
        $capacity = $this->fillUntilAllocationFails($state, $now - 1);

        $results = $this->withProductionWarnings(fn () => $store->consumeMany([
            ['key' => $capacity['conflict_key'], 'policy' => Limit::perMinute(10)],
            ['key' => $capacity['failed_key'], 'policy' => Limit::perMinute(10)],
        ]));

        $this->assertSame(9, $results[0]->remaining());
        $this->assertSame(9, $results[1]->remaining());
        $this->assertSame(1, $state->table()->get($capacity['conflict_key'], 'value'));
        $this->assertSame(1, $state->table()->get($capacity['failed_key'], 'value'));
        $this->assertSame(2, $state->table()->count());
    }

    public function testCorruptStateFailsClosed(): void
    {
        CarbonImmutable::setTestNow('2026-08-04 00:00:00');
        [$store, $state] = $this->store();
        $expiresAt = (int) CarbonImmutable::now()->getPreciseTimestamp(6) + 60_000_000;
        $this->assertTrue($state->table()->set('corrupt', [
            'value' => 1,
            'secondary_value' => $expiresAt + 1,
            'expires_at' => $expiresAt,
        ]));

        $this->expectException(UnexpectedValueException::class);

        $store->consume('corrupt', Limit::perMinute(10));
    }

    public function testCorruptSlidingWindowStateFailsClosed(): void
    {
        CarbonImmutable::setTestNow('2026-08-04 00:00:00');
        [$store, $state] = $this->store();
        $expiresAt = (int) CarbonImmutable::now()->getPreciseTimestamp(6) + 120_000_000;
        $this->assertTrue($state->table()->set('corrupt-sliding', [
            'value' => 0,
            'secondary_value' => 1,
            'expires_at' => $expiresAt,
        ]));

        $this->expectException(UnexpectedValueException::class);

        $store->consume('corrupt-sliding', SlidingWindow::perMinute(10));
    }

    /**
     * @return array{SwooleStore, TableState}
     */
    private function store(
        int $rows = 128,
        float $memoryLimitBuffer = 0.05,
        ?LoggerInterface $logger = null,
    ): array {
        $manager = new TableManager(new Repository([
            'rate-limiter' => [
                'stores' => [
                    'swoole' => [
                        'driver' => 'swoole',
                        'rows' => $rows,
                        'conflict_proportion' => 0.2,
                    ],
                ],
            ],
        ]));
        $state = $manager->get('swoole');
        $this->trackSwooleTable($state->table());

        return [
            new SwooleStore($state, $memoryLimitBuffer, $logger ?? new NullLogger),
            $state,
        ];
    }

    /**
     * Run an operation with framework warning conversion enabled.
     */
    private function withProductionWarnings(Closure $operation): mixed
    {
        $displayErrors = ini_set('swoole.display_errors', '1');
        $reporting = error_reporting(-1);
        set_error_handler([new HandleExceptions, 'handleError']);

        try {
            return $operation();
        } finally {
            restore_error_handler();
            error_reporting($reporting);
            ini_set('swoole.display_errors', $displayErrors);
        }
    }

    /**
     * Fill the collision pool and return an exact key that cannot be allocated.
     *
     * @return array{failed_key: string, conflict_key: string, inserted: int}
     */
    private function fillUntilAllocationFails(TableState $state, int $expiresAt): array
    {
        $table = $state->table();
        $availableSlices = (int) $table->stats()['available_slice_num'];
        $conflictKey = null;
        $inserted = 0;

        for ($index = 0; $index < 10_000; ++$index) {
            $key = "capacity:{$index}";
            $stored = @$table->set($key, [
                'value' => 1,
                'secondary_value' => 0,
                'expires_at' => $expiresAt,
            ]);

            if (! $stored) {
                if ($conflictKey === null) {
                    $this->fail('The test table failed before allocating a conflict row.');
                }

                return [
                    'failed_key' => $key,
                    'conflict_key' => $conflictKey,
                    'inserted' => $inserted,
                ];
            }

            ++$inserted;
            $remainingSlices = (int) $table->stats()['available_slice_num'];

            if ($remainingSlices < $availableSlices) {
                $conflictKey = $key;
            }

            $availableSlices = $remainingSlices;
        }

        $this->fail('The test table did not reach capacity.');
    }

    /**
     * Create a limiter with a deterministic clock for the shared contract.
     */
    protected function rateLimiterStoreContract(): Limiter
    {
        // Keep back-to-back decisions independent of elapsed execution time.
        CarbonImmutable::setTestNow(CarbonImmutable::now());
        [$store] = $this->store();

        return new Limiter(
            $store,
            new KeyResolver('swoole-contract', static fn (): ?string => null),
        );
    }

    protected function advanceRateLimiterStoreContractClock(int $seconds): bool
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds($seconds));

        return true;
    }
}
