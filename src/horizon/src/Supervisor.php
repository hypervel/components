<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use Closure;
use Exception;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Horizon\Contracts\HorizonCommandQueue;
use Hypervel\Horizon\Contracts\Pausable;
use Hypervel\Horizon\Contracts\Restartable;
use Hypervel\Horizon\Contracts\SupervisorRepository;
use Hypervel\Horizon\Contracts\Terminable;
use Hypervel\Horizon\Events\SupervisorLooped;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Throwable;

use function call_user_func;
use function count;
use function explode;
use function floor;
use function getmypid;
use function max;
use function memory_get_usage;
use function posix_getppid;
use function sleep;

class Supervisor implements Pausable, Restartable, Terminable
{
    use ListensForSignals;

    /**
     * The name of this supervisor instance.
     */
    public string $name;

    /**
     * All of the process pools being managed.
     *
     * @var Collection<int, ProcessPool>
     */
    public Collection $processPools;

    /**
     * Indicates if the Supervisor processes are working.
     */
    public bool $working = true;

    /**
     * The time at which auto-scaling last ran for this supervisor.
     */
    public ?CarbonImmutable $lastAutoScaled = null;

    /**
     * The output handler.
     */
    public ?Closure $output = null;

    /**
     * The terminal exit status for this supervisor.
     */
    protected ?int $exitStatus = null;

    /**
     * Create a new supervisor instance.
     *
     * @param SupervisorOptions $options the SupervisorOptions that should be utilized
     */
    public function __construct(
        public SupervisorOptions $options
    ) {
        $this->name = $options->name;
        $this->processPools = $this->createProcessPools();

        $this->output = function () {
        };

        app(HorizonCommandQueue::class)->flush($this->name);
    }

    /**
     * Create the supervisor's process pools.
     *
     * @return Collection<int, ProcessPool>
     */
    public function createProcessPools(): Collection
    {
        return $this->options->balancing()
                        ? $this->createProcessPoolPerQueue()
                        : $this->createSingleProcessPool();
    }

    /**
     * Create a process pool for each queue.
     *
     * @return Collection<int, ProcessPool>
     */
    protected function createProcessPoolPerQueue(): Collection
    {
        return collect(explode(',', $this->options->queue))->map(function ($queue) {
            return $this->createProcessPool($this->options->withQueue($queue));
        });
    }

    /**
     * Create a single process pool.
     *
     * @return Collection<int, ProcessPool>
     */
    protected function createSingleProcessPool(): Collection
    {
        return collect([$this->createProcessPool($this->options)]);
    }

    /**
     * Create a new process pool with the given options.
     */
    protected function createProcessPool(SupervisorOptions $options): ProcessPool
    {
        return new ProcessPool($options, function ($type, $line) {
            $this->output($type, $line);
        });
    }

    /**
     * Scale the process count.
     */
    public function scale(int $processes): void
    {
        $this->options->maxProcesses = max(
            $this->options->maxProcesses,
            $processes,
            count($this->processPools)
        );

        $this->balance($this->processPools->mapWithKeys(function ($pool) use ($processes) {
            return [$pool->queue() => (int) floor($processes / count($this->processPools))];
        })->all());
    }

    /**
     * Balance the process pool at the given scales.
     *
     * @param array<array-key, int> $balance
     */
    public function balance(array $balance): void
    {
        foreach ($balance as $queue => $scale) {
            $queue = (string) $queue;

            $this->processPools->first(function ($pool) use ($queue) {
                return $pool->queue() === $queue;
            }, new class {
                /**
                 * Ignore calls when no process pool matches the queue.
                 *
                 * @param array<array-key, mixed> $arguments
                 */
                public function __call(string $method, array $arguments): void
                {
                }
            })->scale($scale);
        }
    }

    /**
     * Terminate all current workers and start fresh ones.
     */
    public function restart(): void
    {
        $this->working = true;

        $this->processPools->each->restart();
    }

    /**
     * Pause all of the worker processes.
     */
    public function pause(): void
    {
        $this->working = false;

        $this->processPools->each->pause();
    }

    /**
     * Instruct all of the worker processes to continue working.
     */
    public function continue(): void
    {
        $this->working = true;

        $this->processPools->each->continue();
    }

    /**
     * Terminate this supervisor process and all of its workers.
     */
    public function terminate(int $status = 0): void
    {
        $this->working = false;

        // We will mark this supervisor as terminating so that any user interface can
        // correctly show the supervisor's status. Then, we will scale the process
        // pools down to zero workers to gracefully terminate them all out here.
        app(SupervisorRepository::class)->forget($this->name);

        $this->processPools->each->scale(0);

        if ($this->shouldWait()) {
            while ($this->processPools->map->runningProcesses()->collapse()->isNotEmpty()) {
                // @phpstan-ignore hypervel.rawSleep (waits in real time for worker processes to exit)
                sleep(1);
            }
        }

        $this->pendingSignals = [];
        $this->exitStatus = $status;
    }

    /**
     * Check if the supervisor should wait for all its workers to terminate.
     */
    protected function shouldWait(): bool
    {
        return ! config()->boolean('horizon.fast_termination')
            || app(CacheFactory::class)->store()->get('horizon:terminate:wait');
    }

    /**
     * Monitor the worker processes.
     */
    public function monitor(): int
    {
        $this->ensureNoDuplicateSupervisors();

        try {
            $this->listenForSignals();
            $this->persist();

            while (true) {
                // @phpstan-ignore hypervel.rawSleep (the monitor loop polls its processes in real time)
                sleep(1);

                $this->loop();

                if ($this->exitStatus !== null) {
                    return $this->exitStatus;
                }
            }
        } finally {
            $this->stopListeningForSignals();
        }
    }

    /**
     * Ensure no other supervisors are running with the same name.
     *
     * @throws Exception
     */
    public function ensureNoDuplicateSupervisors(): void
    {
        if (app(SupervisorRepository::class)->find($this->name) !== null) {
            throw new Exception("A supervisor with the name [{$this->name}] is already running.");
        }
    }

    /**
     * Perform a monitor loop.
     */
    public function loop(): void
    {
        try {
            $this->ensureParentIsRunning();

            $this->processPendingSignals();

            $this->processPendingCommands();

            if ($this->exitStatus !== null) {
                return;
            }

            // If the supervisor is working, we will perform any needed scaling operations and
            // monitor all of these underlying worker processes to make sure they are still
            // processing queued jobs. If they have died, we will restart them each here.
            if ($this->working) {
                $this->autoScale();

                $this->processPools->each->monitor();
            }

            // Persist before the loop event so observers always see this iteration's state.
            $this->persist();

            event(new SupervisorLooped($this));
        } catch (Throwable $e) {
            // Let cancellation unwind the monitor and release its signal handlers.
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            app(ExceptionHandler::class)->report($e);
        }
    }

    /**
     * Ensure the parent process is still running.
     */
    protected function ensureParentIsRunning(): void
    {
        if ($this->options->parentId > 1 && posix_getppid() <= 1) {
            $this->terminate();
        }
    }

    /**
     * Handle any pending commands for the supervisor.
     */
    protected function processPendingCommands(): void
    {
        foreach (app(HorizonCommandQueue::class)->pending($this->name) as $command) {
            if ($this->exitStatus !== null) {
                return;
            }

            app($command->command)->process($this, $command->options);
        }
    }

    /**
     * Run the auto-scaling routine for the supervisor.
     */
    protected function autoScale(): void
    {
        $this->lastAutoScaled = $this->lastAutoScaled
                    ?: CarbonImmutable::now()->subSeconds($this->options->balanceCooldown + 1);

        if (CarbonImmutable::now()->subSeconds($this->options->balanceCooldown)->gte($this->lastAutoScaled)) {
            $this->lastAutoScaled = CarbonImmutable::now();

            app(AutoScaler::class)->scale($this);
        }
    }

    /**
     * Persist information about this supervisor instance.
     */
    public function persist(): void
    {
        app(SupervisorRepository::class)->update($this);
    }

    /**
     * Prune all terminating processes and return the total process count.
     */
    public function pruneAndGetTotalProcesses(): int
    {
        $this->pruneTerminatingProcesses();

        return $this->totalProcessCount();
    }

    /**
     * Prune any terminating processes that have finished terminating.
     */
    public function pruneTerminatingProcesses(): void
    {
        $this->processPools->each->pruneTerminatingProcesses();
    }

    /**
     * Get all of the current processes as a collection.
     *
     * @return Collection<int, WorkerProcess>
     */
    public function processes(): Collection
    {
        return $this->processPools->map->processes()->collapse();
    }

    /**
     * Get the processes that are still terminating.
     *
     * @return Collection<int, array{process: WorkerProcess, terminatedAt: CarbonImmutable}>
     */
    public function terminatingProcesses(): Collection
    {
        return $this->processPools->map->terminatingProcesses()->collapse();
    }

    /**
     * Get the total active process count, including processes pending termination.
     */
    public function totalProcessCount(): int
    {
        return $this->processPools->sum->totalProcessCount();
    }

    /**
     * Get the total active process count by asking the OS.
     */
    public function totalSystemProcessCount(): int
    {
        return app(SystemProcessCounter::class)->get($this->name);
    }

    /**
     * Get the process ID for this supervisor.
     */
    public function pid(): int
    {
        return getmypid();
    }

    /**
     * Get the current memory usage (in megabytes).
     */
    public function memoryUsage(): float
    {
        return memory_get_usage() / 1024 / 1024;
    }

    /**
     * Determine if the supervisor is paused.
     */
    public function isPaused(): bool
    {
        return ! $this->working;
    }

    /**
     * Set the output handler.
     *
     * @return $this
     */
    public function handleOutputUsing(Closure $callback): static
    {
        $this->output = $callback;

        return $this;
    }

    /**
     * Handle the given output.
     */
    public function output(string $type, string $line): void
    {
        call_user_func($this->output, $type, $line);
    }
}
