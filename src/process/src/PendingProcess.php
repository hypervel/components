<?php

declare(strict_types=1);

namespace Hypervel\Process;

use Carbon\CarbonInterval;
use Closure;
use Hypervel\Contracts\Process\InvokedProcess as InvokedProcessContract;
use Hypervel\Contracts\Process\ProcessResult as ProcessResultContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Process\Exceptions\ProcessTimedOutException;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\GuardsProcessOutput;
use Hypervel\Support\Traits\Macroable;
use LogicException;
use RuntimeException;
use Stringable;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeoutException;
use Symfony\Component\Process\Process;
use Throwable;
use Traversable;

use function getcwd;
use function is_array;
use function is_int;
use function is_iterable;
use function is_string;
use function method_exists;

class PendingProcess
{
    use Conditionable;
    use GuardsProcessOutput;
    use Macroable;

    /**
     * The process factory instance.
     */
    protected Factory $factory;

    /**
     * The command to invoke the process.
     *
     * @var null|array<array-key, string>|string
     */
    public array|string|null $command = null;

    /**
     * The working directory of the process.
     */
    public ?string $path = null;

    /**
     * The maximum number of seconds the process may run.
     */
    public int|float|null $timeout = 60;

    /**
     * The maximum number of seconds the process may go without returning output.
     */
    public int|float|null $idleTimeout = null;

    /**
     * The additional environment variables for the process.
     *
     * @var array<string, false|string|Stringable>
     */
    public array $environment = [];

    /**
     * The standard input data that should be piped into the command.
     *
     * @var null|bool|float|int|resource|string|Traversable<mixed, mixed>
     */
    public mixed $input = null;

    /**
     * Indicates whether output should be disabled for the process.
     */
    public bool $quietly = false;

    /**
     * Indicates if TTY mode should be enabled.
     */
    public bool $tty = false;

    /**
     * Indicates if the process should inherit the standard streams of the current process.
     */
    public bool $inheritStdio = false;

    /**
     * The options that will be passed to "proc_open".
     *
     * @var array<string, mixed>
     */
    public array $options = [];

    /**
     * The registered fake handler callbacks.
     *
     * @var array<string, callable>
     */
    protected array $fakeHandlers = [];

    /**
     * Create a new pending process instance.
     */
    public function __construct(Factory $factory)
    {
        $this->factory = $factory;
    }

    /**
     * Specify the command that will invoke the process.
     *
     * @param array<array-key, string>|string $command
     * @return $this
     */
    public function command(array|string $command): static
    {
        $this->command = $command;

        return $this;
    }

    /**
     * Specify the working directory of the process.
     *
     * @return $this
     */
    public function path(string $path): static
    {
        $this->path = $path;

        return $this;
    }

    /**
     * Specify the maximum number of seconds the process may run.
     *
     * @return $this
     */
    public function timeout(CarbonInterval|int $timeout): static
    {
        $this->timeout = $timeout instanceof CarbonInterval ? $timeout->totalSeconds : $timeout;

        return $this;
    }

    /**
     * Specify the maximum number of seconds a process may go without returning output.
     *
     * @return $this
     */
    public function idleTimeout(CarbonInterval|int $timeout): static
    {
        $this->idleTimeout = $timeout instanceof CarbonInterval ? $timeout->totalSeconds : $timeout;

        return $this;
    }

    /**
     * Indicate that the process may run forever without timing out.
     *
     * @return $this
     */
    public function forever(): static
    {
        $this->timeout = null;

        return $this;
    }

    /**
     * Set the additional environment variables for the process.
     *
     * @param array<string, false|string|Stringable> $environment
     * @return $this
     */
    public function env(array $environment): static
    {
        $this->environment = $environment;

        return $this;
    }

    /**
     * Set the standard input that should be provided when invoking the process.
     *
     * @param null|bool|float|int|resource|string|Traversable<mixed, mixed> $input
     * @return $this
     */
    public function input(mixed $input): static
    {
        $this->input = $input;

        return $this;
    }

    /**
     * Disable output for the process.
     *
     * @return $this
     */
    public function quietly(): static
    {
        $this->quietly = true;

        return $this;
    }

    /**
     * Enable TTY mode for the process.
     *
     * @return $this
     */
    public function tty(bool $tty = true): static
    {
        $this->tty = $tty;

        return $this;
    }

    /**
     * Make the process inherit the standard input, output, and error streams of the current process.
     *
     * @return $this
     */
    public function inheritStdio(bool $inheritStdio = true): static
    {
        $this->inheritStdio = $inheritStdio;

        return $this;
    }

    /**
     * Set the "proc_open" options that should be used when invoking the process.
     *
     * @param array<string, mixed> $options
     * @return $this
     */
    public function options(array $options): static
    {
        $this->options = $options;

        return $this;
    }

    /**
     * Run the process.
     *
     * @param null|array<array-key, string>|string $command
     *
     * @throws ProcessTimedOutException
     * @throws RuntimeException
     */
    public function run(array|string|null $command = null, ?callable $output = null): ProcessResultContract
    {
        $this->command = $command ?? $this->command;

        $process = $this->toSymfonyProcess($command);

        try {
            if ($fake = $this->fakeFor($command = $process->getCommandline())) {
                return tap($this->resolveSynchronousFake($command, $fake), function ($result) {
                    $this->factory->recordIfRecording($this, $result);
                });
            } elseif ($this->factory->isRecording() && $this->factory->preventingStrayProcesses()) {
                throw new RuntimeException('Attempted process [' . $command . '] without a matching fake.');
            }

            $process = $this->withInheritedStdio($process);

            ConnectionResolver::releaseIdleConnections();

            return new ProcessResult(tap($process)->run($this->guardProcessOutput($process, $output)));
        } catch (SymfonyTimeoutException $e) {
            throw ProcessTimedOutException::make($e, new ProcessResult($process));
        } catch (Throwable $exception) {
            $this->stopAfterFailure($process, $exception);
        }
    }

    /**
     * Start the process in the background.
     *
     * Start the process in the coroutine that will wait for it. It is stopped when that
     * coroutine exits, unless the create_new_console option explicitly detaches it.
     *
     * @param null|array<array-key, string>|string $command
     *
     * @throws RuntimeException
     */
    public function start(array|string|null $command = null, ?callable $output = null): InvokedProcessContract
    {
        $this->command = $command ?? $this->command;

        $process = $this->toSymfonyProcess($command);

        if ($fake = $this->fakeFor($command = $process->getCommandline())) {
            return tap($this->resolveAsynchronousFake($command, $output, $fake), function (InvokedProcessContract $process) {
                /** @var FakeInvokedProcess $process */
                $this->factory->recordIfRecording($this, $process->predictProcessResult());
            });
        } elseif ($this->factory->isRecording() && $this->factory->preventingStrayProcesses()) {
            throw new RuntimeException('Attempted process [' . $command . '] without a matching fake.');
        }

        try {
            $this->withInheritedStdio($process)->start($this->guardProcessOutput($process, $output));

            if (Coroutine::inCoroutine() && ! ($this->options['create_new_console'] ?? false)) {
                ProcessState::current()->processes[$process] = true;
            }

            return new InvokedProcess($process);
        } catch (Throwable $exception) {
            $this->stopAfterFailure($process, $exception);
        }
    }

    /**
     * Stop an owned child before propagating an execution failure.
     */
    private function stopAfterFailure(Process $process, Throwable $exception): never
    {
        try {
            (new InvokedProcess($process))->stop(0);
        } catch (Throwable $cleanupException) {
            throw Coroutine::preferCancellation($exception, $cleanupException);
        }

        throw $exception;
    }

    /**
     * Get a Symfony Process instance from the current pending command.
     *
     * @param null|array<array-key, string>|string $command
     */
    protected function toSymfonyProcess(array|string|null $command): Process
    {
        $command ??= $this->command;

        $process = is_iterable($command)
            ? new Process($command, null, $this->environment)
            : Process::fromShellCommandline((string) $command, null, $this->environment);

        $process->setWorkingDirectory((string) ($this->path ?? getcwd()));
        $process->setTimeout($this->timeout);

        if ($this->idleTimeout) {
            $process->setIdleTimeout($this->idleTimeout);
        }

        if ($this->input !== null) {
            $process->setInput($this->input);
        }

        if ($this->quietly) {
            $process->disableOutput();
        }

        if ($this->tty) {
            $process->setTty(true);
        }

        if (! empty($this->options)) {
            $process->setOptions($this->options);
        }

        return $process;
    }

    /**
     * Make the given Symfony process inherit the standard streams, if requested.
     *
     * @throws LogicException
     */
    protected function withInheritedStdio(Process $process): Process
    {
        if (! $this->inheritStdio) {
            return $process;
        }

        // @phpstan-ignore function.alreadyNarrowedType (symfony/process ^8.1 allows 8.1 installs where inheritStdio() does not exist)
        if (! method_exists($process, 'inheritStdio')) {
            throw new LogicException('Inheriting the standard streams requires symfony/process 8.2 or later.');
        }

        return $process->inheritStdio();
    }

    /**
     * Determine whether TTY is supported on the current operating system.
     */
    public function supportsTty(): bool
    {
        return Process::isTtySupported();
    }

    /**
     * Specify the fake process result handlers for the pending process.
     *
     * @param array<string, callable> $fakeHandlers
     * @return $this
     */
    public function withFakeHandlers(array $fakeHandlers): static
    {
        $this->fakeHandlers = $fakeHandlers;

        return $this;
    }

    /**
     * Get the fake handler for the given command, if applicable.
     */
    protected function fakeFor(string $command): ?callable
    {
        return (new Collection($this->fakeHandlers))
            ->first(fn ($handler, $pattern) => $pattern === '*' || Str::is($pattern, $command));
    }

    /**
     * Resolve the given fake handler for a synchronous process.
     *
     * @throws LogicException
     * @throws Throwable
     */
    protected function resolveSynchronousFake(string $command, Closure $fake): ProcessResultContract
    {
        $result = $fake($this);

        if (is_int($result)) {
            return (new FakeProcessResult(exitCode: $result))->withCommand($command);
        }

        if (is_string($result) || is_array($result)) {
            return (new FakeProcessResult(output: $result))->withCommand($command);
        }

        return match (true) {
            $result instanceof FakeProcessResult => $result->withCommand($command),
            $result instanceof ProcessResultContract => $result,
            $result instanceof FakeProcessDescription => $result->toProcessResult($command),
            $result instanceof FakeProcessSequence => $this->resolveSynchronousFake($command, fn () => $result()),
            $result instanceof Throwable => throw $result,
            default => throw new LogicException('Unsupported synchronous process fake result provided.'),
        };
    }

    /**
     * Resolve the given fake handler for an asynchronous process.
     *
     * @throws LogicException
     * @throws Throwable
     */
    protected function resolveAsynchronousFake(string $command, ?callable $output, Closure $fake): InvokedProcessContract
    {
        $result = $fake($this);

        if (is_int($result)) {
            $result = new FakeProcessResult(exitCode: $result);
        }

        if (is_string($result) || is_array($result)) {
            $result = new FakeProcessResult(output: $result);
        }

        if ($result instanceof ProcessResultContract) {
            return (new FakeInvokedProcess(
                $command,
                (new FakeProcessDescription)
                    ->replaceOutput($result->output())
                    ->replaceErrorOutput($result->errorOutput())
                    ->runsFor(iterations: 0)
                    ->exitCode($result->exitCode())
            ))->withOutputHandler($output);
        }
        if ($result instanceof FakeProcessDescription) {
            return (new FakeInvokedProcess($command, $result))->withOutputHandler($output);
        }
        if ($result instanceof FakeProcessSequence) {
            return $this->resolveAsynchronousFake($command, $output, fn () => $result());
        }
        if ($result instanceof Throwable) {
            throw $result;
        }

        throw new LogicException('Unsupported asynchronous process fake result provided.');
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
