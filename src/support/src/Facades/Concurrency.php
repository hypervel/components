<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Concurrency\ConcurrencyManager;

/**
 * @method static \Hypervel\Concurrency\CoroutineDriver createCoroutineDriver()
 * @method static \Hypervel\Concurrency\ProcessDriver createProcessDriver()
 * @method static \Hypervel\Concurrency\SyncDriver createSyncDriver()
 * @method static \Hypervel\Contracts\Concurrency\Driver driver(\UnitEnum|string|null $name = null)
 * @method static \Hypervel\Concurrency\ConcurrencyManager extend(string $name, \Closure $callback)
 * @method static \Hypervel\Concurrency\ConcurrencyManager forgetInstance(null|array<array-key, string>|string $name = null)
 * @method static string getDefaultInstance()
 * @method static array<string, mixed> getInstanceConfig(string $name)
 * @method static mixed instance(string|null $name = null)
 * @method static void purge(string|null $name = null)
 * @method static ($tasks is \Closure ? array{0: TValue} : array<TKey, TValue>) run<TKey of array-key, TValue = mixed>(array<TKey, \Closure(): TValue>|\Closure(): TValue $tasks, \Carbon\CarbonInterval|int|null $timeout = null)
 * @method static \Hypervel\Concurrency\ConcurrencyManager setApplication(\Hypervel\Contracts\Foundation\Application $app)
 * @method static void setDefaultInstance(string $name)
 * @method static \Hypervel\Support\Defer\DeferredCallback defer(array<array-key, (\Closure(): mixed)>|(\Closure(): mixed) $tasks)
 *
 * @see \Hypervel\Concurrency\ConcurrencyManager
 */
class Concurrency extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return ConcurrencyManager::class;
    }
}
