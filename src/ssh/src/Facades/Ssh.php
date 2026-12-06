<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Facades;

use Hypervel\Support\Facades\Facade;

/**
 * @method static \Hypervel\Ssh\Algorithms\SshAlgorithms|null algorithmsFor(\Hypervel\Ssh\PendingConnection $connection)
 * @method static \Hypervel\Ssh\SshManager assertDidntDownload(string $remotePath, string $localPath)
 * @method static \Hypervel\Ssh\SshManager assertDidntRun(\Closure|string $callback)
 * @method static \Hypervel\Ssh\SshManager assertDownloaded(string $remotePath, string $localPath)
 * @method static \Hypervel\Ssh\SshManager assertNothingRan()
 * @method static \Hypervel\Ssh\SshManager assertRan(\Closure|string $callback)
 * @method static \Hypervel\Ssh\SshManager assertRanTimes(\Closure|string $callback, int $times = 1)
 * @method static \Hypervel\Ssh\SshManager assertRsyncRan(\Closure $callback)
 * @method static \Hypervel\Ssh\SshManager assertSyncedTo(string $localDirectory, string $remoteDirectory)
 * @method static \Hypervel\Ssh\SshManager assertUploaded(string $localPath, string $remotePath)
 * @method static \Hypervel\Ssh\SshManager assertUploadedDirectory(string $localDirectory, string $remoteDirectory)
 * @method static \Hypervel\Ssh\Concurrency\CancellationRegistry cancellationRegistry()
 * @method static void cancelLocalGroup(string $group)
 * @method static int defaultFanOutConcurrency()
 * @method static int defaultPort()
 * @method static int defaultTransferConcurrency()
 * @method static \Hypervel\Ssh\Doctor doctor()
 * @method static \Hypervel\Ssh\Contracts\Driver driver(\UnitEnum|string|null $driver = null)
 * @method static \Hypervel\Contracts\Events\Dispatcher events()
 * @method static \Hypervel\Ssh\SshManager extend(string $driver, \Closure $callback)
 * @method static \Hypervel\Ssh\Testing\SshFake fake(null|array<string, \Closure|\Hypervel\Ssh\CommandResult>|\Closure $handlers = null)
 * @method static \Hypervel\Ssh\SshManager forgetDrivers()
 * @method static \Hypervel\Contracts\Container\Container getContainer()
 * @method static string getDefaultDriver()
 * @method static array<array-key, mixed> getDrivers()
 * @method static \Hypervel\Ssh\Concurrency\ConnectionGovernor governor()
 * @method static \Hypervel\Ssh\FanOut\PendingPool pool(iterable<int|string, \Hypervel\Ssh\Contracts\SshTarget|string> $targets)
 * @method static \Hypervel\Ssh\Pool\PoolManager poolManager()
 * @method static \Hypervel\Ssh\SshManager preventStrayCommands(bool $prevent = true)
 * @method static \Hypervel\Process\Factory processFactory()
 * @method static \Hypervel\Ssh\SshManager setContainer(\Hypervel\Contracts\Container\Container $container)
 * @method static \Hypervel\Ssh\PendingConnection to(\Hypervel\Ssh\Contracts\SshTarget|string $target)
 * @method static int transferBufferSize()
 *
 * @see \Hypervel\Ssh\SshManager
 */
class Ssh extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'ssh';
    }
}
