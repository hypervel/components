<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Cache\ArrayLock;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Repository;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Doctor\Diagnostics\CacheStoreIsReachable;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Support\ActiveDrivers;
use Hypervel\Support\Facades\Cache;
use Hypervel\Tests\Doctor\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

class CacheStoreIsReachableTest extends TestCase
{
    use VerifiesDoubles;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->detectEnvironment(static fn (): string => 'local');
    }

    public function testPassesWhenTheDefaultCacheStoreCanBeReached(): void
    {
        config([
            'cache.default' => 'array',
            'cache.stores.array' => ['driver' => 'array'],
        ]);

        $result = $this->app->makeTransient(CacheStoreIsReachable::class)->check();

        $this->assertSame('pass', $result->status->value);
    }

    public function testLinksToCacheConfigurationWhenTheDefaultStoreCannotBeReached(): void
    {
        config(['cache.default' => 'missing']);

        $result = $this->app->makeTransient(CacheStoreIsReachable::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertEquals([Link::docs('cache', 'configuration')], $result->links);
    }

    public function testRejectsWorkerLocalCoordinationInProduction(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config(['cache.default' => 'array', 'cache.coordination_store' => 'worker-array']);

        $result = $this->app->makeTransient(CacheStoreIsReachable::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertFalse($result->fixable);
        $this->assertStringContainsString('coordination', $result->summary);
        $this->assertStringContainsString('shared store', $result->details);
    }

    public function testMalformedCoordinationSettingDoesNotBlameTheDefaultStore(): void
    {
        config(['cache.default' => 'array', 'cache.coordination_store' => false]);

        $result = $this->app->makeTransient(CacheStoreIsReachable::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertStringNotContainsString('[array]', $result->summary);
        $this->assertStringContainsString('cache.coordination_store', $result->details);
    }

    public function testChecksLocksOnTheSeparateCoordinationStore(): void
    {
        config(['cache.default' => 'array', 'cache.coordination_store' => 'signals', 'cache.stores.signals' => ['driver' => 'probe']]);
        Cache::extend('probe', fn (): Repository => new Repository(new class extends WorkerArrayStore {
            public function lock(string $name, int $seconds = 0, ?string $owner = null): ArrayLock
            {
                throw new RuntimeException('Locks unavailable.');
            }
        }));

        $result = $this->app->makeTransient(CacheStoreIsReachable::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertStringContainsString('signals', $result->summary);
        $this->assertSame('Locks unavailable.', $result->details);
    }

    public function testDisabledDataCacheDoesNotHideInvalidCoordination(): void
    {
        config(['cache.default' => 'null', 'cache.coordination_store' => 'null']);

        $result = $this->app->makeTransient(CacheStoreIsReachable::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertStringContainsString('CACHE_COORDINATION_STORE', $result->details);
    }

    #[DataProvider('probeFailures')]
    public function testRejectsFailedRoundTrips(string $mode, string $detail): void
    {
        config(['cache.default' => 'probe', 'cache.stores.probe' => ['driver' => 'probe']]);
        Cache::extend('probe', fn (): Repository => new Repository(new DoctorProbeStore($mode)));

        $result = $this->app->makeTransient(CacheStoreIsReachable::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertStringContainsString($detail, $result->details);
    }

    /**
     * Provide meaningful failures in each part of the round trip.
     */
    public static function probeFailures(): array
    {
        return [
            'write rejected' => ['false-write', 'rejected put()'],
            'wrong value' => ['wrong-read', 'did not return'],
            'cleanup rejected' => ['false-cleanup', 'rejected forget()'],
            'cleanup throws' => ['cleanup-throws', 'cleanup failed'],
        ];
    }

    #[DataProvider('probeExceptions')]
    public function testCleanupPreservesPrimaryFailuresAndCancellation(bool $primaryCanceled, bool $cleanupCanceled, bool $cleanupCarried = false): void
    {
        $primary = $primaryCanceled ? new CanceledException('primary canceled') : new RuntimeException('primary failed');
        $cleanup = match (true) {
            $cleanupCarried => new RuntimeException('cleanup failed', previous: new CanceledException('cleanup canceled')),
            $cleanupCanceled => new CanceledException('cleanup canceled'),
            default => new RuntimeException('cleanup failed'),
        };
        $store = Double::for(Store::class)->strict();
        $store->expects('put')->throws($primary);
        $store->expects('forget')->throws($cleanup);
        Cache::extend('probe', fn (): Repository => new Repository($store));
        config(['cache.default' => 'probe', 'cache.stores.probe' => ['driver' => 'probe']]);
        $caught = null;
        $result = null;

        try {
            $result = $this->app->makeTransient(CacheStoreIsReachable::class)->check();
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        if ($primaryCanceled || $cleanupCanceled) {
            $this->assertSame($primaryCanceled ? $primary : $cleanup, $caught);
        } else {
            $this->assertNull($caught);
            $this->assertSame('fail', $result->status->value);
            $this->assertSame('primary failed', $result->details);
        }
    }

    /**
     * Provide exception precedence cases.
     */
    public static function probeExceptions(): array
    {
        return [[false, false], [true, false], [false, true], [true, true], [false, true, true]];
    }

    public function testNullStoreIsSkippedAndSessionStoreCanRoundTrip(): void
    {
        config(['cache.default' => 'null']);
        $this->assertSame('skip', $this->app->makeTransient(CacheStoreIsReachable::class)->check()->status->value);

        config(['cache.default' => 'session', 'session.driver' => 'array']);
        $this->assertSame('pass', $this->app->makeTransient(CacheStoreIsReachable::class)->check()->status->value);
    }

    #[DataProvider('wrapperConfigurations')]
    public function testChecksStackOperations(array $stores, string $expected): void
    {
        config(['cache.default' => 'selected', 'cache.stores' => $stores + ['worker-array' => ['driver' => 'worker-array']]]);
        Cache::extend('false-write', fn (): Repository => new Repository(new DoctorProbeStore('false-write')));

        $result = $this->app->makeTransient(CacheStoreIsReachable::class)->check();

        $this->assertSame($expected, $result->status->value, $result->details ?? '');
    }

    /**
     * Provide valid and broken cache stacks.
     */
    public static function wrapperConfigurations(): array
    {
        $stack = ['driver' => 'stack', 'stores' => ['first', 'second']];
        $healthy = ['driver' => 'array'];
        $unreachable = ['driver' => 'unreachable'];
        $falseWrite = ['driver' => 'false-write'];

        return [
            'numeric stack' => [[
                'selected' => ['driver' => 'stack', 'stores' => ['first', 'second']],
                'first' => $healthy, 'second' => $healthy,
            ], 'pass'],
            'named stack' => [[
                'selected' => ['driver' => 'stack', 'stores' => ['0' => ['ttl' => 20], 'second' => []]],
                '0' => $healthy, 'second' => $healthy,
            ], 'pass'],
            'enum stack' => [[
                'selected' => ['driver' => 'stack', 'stores' => [DoctorCacheStoreName::Zero]],
                '0' => $healthy,
            ], 'pass'],
            'default stack cycle' => [[
                'selected' => ['driver' => 'stack', 'stores' => [null]],
            ], 'fail'],
            'unreachable layer' => [['selected' => $stack, 'first' => $healthy, 'second' => $unreachable], 'fail'],
            'rejected write' => [['selected' => $stack, 'first' => $healthy, 'second' => $falseWrite], 'fail'],
            'cycle' => [[
                'selected' => ['driver' => 'stack', 'stores' => ['nested']],
                'nested' => ['driver' => 'stack', 'stores' => ['selected']],
            ], 'fail'],
        ];
    }

    public function testActiveCacheDiscoveryNormalizesEnumAndDefaultStackEntries(): void
    {
        config([
            'cache.default' => 'array',
            'cache.stores.selected' => ['driver' => 'stack', 'stores' => [DoctorCacheStoreName::Zero, null, '2' => ['ttl' => 60]]],
            'cache.stores.0' => ['driver' => 'array'],
            'cache.stores.2' => ['driver' => 'array'],
        ]);

        $this->assertSame(['0', 'array', '2'], $this->app->make(ActiveDrivers::class)->cacheStores('selected'));
    }
}

enum DoctorCacheStoreName: int
{
    case Zero = 0;
}

class DoctorProbeStore extends ArrayStore
{
    /**
     * Create a store with one failing round-trip operation.
     */
    public function __construct(private string $mode)
    {
        parent::__construct();
    }

    /**
     * Store the value unless the write is rejected.
     */
    public function put(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool
    {
        return $this->mode !== 'false-write' && parent::put($key, $value, $seconds, $tags);
    }

    /**
     * Read the value or simulate a mismatched response.
     */
    public function get(string $key): mixed
    {
        return $this->mode === 'wrong-read' ? 'wrong' : parent::get($key);
    }

    /**
     * Remove the value unless cleanup fails.
     */
    public function forget(string $key): bool
    {
        return match ($this->mode) {
            'false-cleanup' => false,
            'cleanup-throws' => throw new RuntimeException('cleanup failed'),
            default => parent::forget($key),
        };
    }
}
