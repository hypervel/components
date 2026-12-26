<?php

declare(strict_types=1);

namespace Hypervel\Process;

use Closure;
use Hypervel\Contracts\Process\ProcessResult as ProcessResultContract;
use Hypervel\Support\Collection;
use InvalidArgumentException;

use function call_user_func;

/**
 * @mixin Factory
 * @mixin PendingProcess
 */
class Pipe
{
    /**
     * The array of pending processes.
     *
     * @var array<int|string, PendingProcess>
     */
    protected array $pendingProcesses = [];

    /**
     * The callback that resolves the pending processes.
     */
    protected Closure $callback;

    /**
     * Create a new series of piped processes.
     */
    public function __construct(
        protected Factory $factory,
        callable $callback
    ) {
        $this->callback = $callback(...);
    }

    /**
     * Add a process to the pipe with a key.
     */
    public function as(string $key): PendingProcess
    {
        return tap($this->factory->newPendingProcess(), function ($pendingProcess) use ($key) {
            $this->pendingProcesses[$key] = $pendingProcess;
        });
    }

    /**
     * Run the processes in the pipe.
     *
     * @throws InvalidArgumentException
     */
    public function run(?callable $output = null): ProcessResultContract
    {
        call_user_func($this->callback, $this);

        if ($this->pendingProcesses === []) {
            throw new InvalidArgumentException('Process pipe must contain at least one pending process.');
        }

        // @phpstan-ignore return.type (a pipe with at least one process returns its last result)
        return (new Collection($this->pendingProcesses))
            ->reduce(function ($previousProcessResult, $pendingProcess, $key) use ($output) {
                if (! $pendingProcess instanceof PendingProcess) {
                    throw new InvalidArgumentException('Process pipe must only contain pending processes.');
                }

                if ($previousProcessResult && $previousProcessResult->failed()) {
                    return $previousProcessResult;
                }

                return $pendingProcess->when(
                    $previousProcessResult,
                    fn () => $pendingProcess->input($previousProcessResult->output())
                )->run(output: $output ? function ($type, $buffer) use ($key, $output) {
                    $output($type, $buffer, $key);
                } : null);
            });
    }

    /**
     * Dynamically proxy methods calls to a new pending process.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): PendingProcess
    {
        return tap($this->factory->{$method}(...$parameters), function ($pendingProcess) {
            $this->pendingProcesses[] = $pendingProcess;
        });
    }
}
