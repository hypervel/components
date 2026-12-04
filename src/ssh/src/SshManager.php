<?php

declare(strict_types=1);

namespace Hypervel\Ssh;

use Closure;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Process\Factory as ProcessFactory;
use Hypervel\Ssh\Algorithms\SshAlgorithms;
use Hypervel\Ssh\Concurrency\CancellationRegistry;
use Hypervel\Ssh\Concurrency\ConnectionGovernor;
use Hypervel\Ssh\Contracts\Driver;
use Hypervel\Ssh\Contracts\Factory;
use Hypervel\Ssh\Contracts\KnownHostRepository;
use Hypervel\Ssh\Contracts\SshTarget;
use Hypervel\Ssh\Drivers\SwooleDriver;
use Hypervel\Ssh\FanOut\PendingPool;
use Hypervel\Ssh\Pool\PoolManager;
use Hypervel\Ssh\Support\Deadline;
use Hypervel\Ssh\Testing\SshFake;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Manager;
use RuntimeException;
use UnitEnum;

class SshManager extends Manager implements Factory
{
    /**
     * Get the default SSH driver name.
     */
    public function getDefaultDriver(): string
    {
        return $this->config->string('ssh.driver');
    }

    /**
     * Get an SSH driver instance.
     */
    public function driver(UnitEnum|string|null $driver = null): Driver
    {
        return parent::driver($driver);
    }

    /**
     * Create a pending SSH connection.
     */
    public function to(SshTarget|string $target): PendingConnection
    {
        return new PendingConnection($this, $target);
    }

    /**
     * Create a pending multi-host SSH pool.
     *
     * @param iterable<int|string, SshTarget|string> $targets
     */
    public function pool(iterable $targets): PendingPool
    {
        return new PendingPool($this, $targets);
    }

    /**
     * Get the default SSH port.
     */
    public function defaultPort(): int
    {
        return $this->config->integer('ssh.defaults.port');
    }

    /**
     * Get the default transfer concurrency.
     */
    public function defaultTransferConcurrency(): int
    {
        return $this->config->integer('ssh.transfers.default_concurrency');
    }

    /**
     * Get the configured transfer buffer size.
     */
    public function transferBufferSize(): int
    {
        return $this->config->integer('ssh.transfers.buffer_size');
    }

    /**
     * Get the default multi-host fan-out concurrency.
     */
    public function defaultFanOutConcurrency(): int
    {
        return $this->config->integer('ssh.governance.fanout_concurrency');
    }

    /**
     * Get the effective algorithm policy for a pending connection.
     */
    public function algorithmsFor(PendingConnection $connection): ?SshAlgorithms
    {
        return $connection->getAlgorithms()
            ?? SshAlgorithms::fromArray($this->config->array('ssh.algorithms'));
    }

    /**
     * Get SSH runtime diagnostics.
     */
    public function doctor(): Doctor
    {
        return $this->container->make(Doctor::class);
    }

    /**
     * Get the SSH pool manager.
     */
    public function poolManager(): PoolManager
    {
        return $this->container->make(PoolManager::class);
    }

    /**
     * Get the SSH connection governor.
     */
    public function governor(): ConnectionGovernor
    {
        return $this->container->make(ConnectionGovernor::class);
    }

    /**
     * Get the process factory used by Process-backed SSH features.
     */
    public function processFactory(): ProcessFactory
    {
        return $this->container->make(ProcessFactory::class);
    }

    /**
     * Get the event dispatcher.
     */
    public function events(): Dispatcher
    {
        return $this->container->make('events');
    }

    /**
     * Get the SSH cancellation registry.
     */
    public function cancellationRegistry(): CancellationRegistry
    {
        return $this->container->make(CancellationRegistry::class);
    }

    /**
     * Cancel every in-flight operation in a group owned by this worker.
     */
    public function cancelLocalGroup(string $group): void
    {
        $this->cancellationRegistry()->cancelLocalGroup($group);
    }

    /**
     * Fake SSH operations.
     *
     * Replaces the worker-shared driver and closes every SSH pool, affecting
     * all subsequent operations in the worker.
     *
     * @param null|array<string, Closure|CommandResult>|Closure $handlers
     */
    #[TestsOnly]
    public function fake(array|Closure|null $handlers = null): SshFake
    {
        $this->poolManager()->purgeAll();

        $fake = new SshFake(
            handlers: $handlers,
            events: $this->events(),
            transferBufferSize: $this->transferBufferSize(),
            remoteTemporaryDirectory: $this->config->string('ssh.transfers.remote_temp_dir'),
        );
        $this->extend($this->getDefaultDriver(), fn () => $fake);
        $this->forgetDrivers();

        return $fake;
    }

    /**
     * Prevent SSH commands without matching fake handlers.
     *
     * Installs or updates the worker-shared fake driver.
     */
    #[TestsOnly]
    public function preventStrayCommands(bool $prevent = true): static
    {
        $driver = $this->driver();
        $fake = $driver instanceof SshFake ? $driver : $this->fake();
        $fake->preventStrayCommands($prevent);

        return $this;
    }

    /**
     * Assert that a command was run.
     */
    public function assertRan(Closure|string $callback): static
    {
        $this->fakeDriver()->assertRan($callback);

        return $this;
    }

    /**
     * Assert that a command was run a number of times.
     */
    public function assertRanTimes(Closure|string $callback, int $times = 1): static
    {
        $this->fakeDriver()->assertRanTimes($callback, $times);

        return $this;
    }

    /**
     * Assert that a command was not run.
     */
    public function assertDidntRun(Closure|string $callback): static
    {
        $this->fakeDriver()->assertDidntRun($callback);

        return $this;
    }

    /**
     * Assert that no SSH operations were run.
     */
    public function assertNothingRan(): static
    {
        $this->fakeDriver()->assertNothingRan();

        return $this;
    }

    /**
     * Assert that a file upload was run.
     */
    public function assertUploaded(string $localPath, string $remotePath): static
    {
        $this->fakeDriver()->assertUploaded($localPath, $remotePath);

        return $this;
    }

    /**
     * Assert that a file download was run.
     */
    public function assertDownloaded(string $remotePath, string $localPath): static
    {
        $this->fakeDriver()->assertDownloaded($remotePath, $localPath);

        return $this;
    }

    /**
     * Assert that a file download was not run.
     */
    public function assertDidntDownload(string $remotePath, string $localPath): static
    {
        $this->fakeDriver()->assertDidntDownload($remotePath, $localPath);

        return $this;
    }

    /**
     * Assert that a directory upload was run.
     */
    public function assertUploadedDirectory(string $localDirectory, string $remoteDirectory): static
    {
        $this->fakeDriver()->assertUploadedDirectory($localDirectory, $remoteDirectory);

        return $this;
    }

    /**
     * Assert that a directory sync was run.
     */
    public function assertSyncedTo(string $localDirectory, string $remoteDirectory): static
    {
        $this->fakeDriver()->assertSyncedTo($localDirectory, $remoteDirectory);

        return $this;
    }

    /**
     * Assert that an rsync operation was run.
     */
    public function assertRsyncRan(Closure $callback): static
    {
        $this->fakeDriver()->assertRsyncRan($callback);

        return $this;
    }

    /**
     * Get the current fake SSH driver.
     */
    protected function fakeDriver(): SshFake
    {
        $driver = $this->driver();

        if (! $driver instanceof SshFake) {
            throw new RuntimeException('SSH operations are not currently faked.');
        }

        return $driver;
    }

    /**
     * Create the Swoole SSH driver.
     */
    protected function createSwooleDriver(): SwooleDriver
    {
        return new SwooleDriver(
            doctor: $this->doctor(),
            config: $this->config,
            deadline: $this->container->make(Deadline::class),
            events: $this->container->make('events'),
            knownHosts: $this->container->bound(KnownHostRepository::class)
                ? $this->container->make(KnownHostRepository::class)
                : null,
        );
    }
}
