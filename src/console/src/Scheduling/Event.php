<?php

declare(strict_types=1);

namespace Hypervel\Console\Scheduling;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Cron\CronExpression;
use DateTimeInterface;
use DateTimeZone;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\ClientInterface as HttpClientInterface;
use GuzzleHttp\Exception\TransferException;
use Hypervel\Console\Application;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Console\Kernel as KernelContract;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Mail\Mailer;
use Hypervel\Contracts\Telescope\TelescopeTag;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Log\Context\Repository;
use Hypervel\Support\Arr;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Stringable;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Support\Traits\ReflectsClosures;
use Hypervel\Support\Traits\Tappable;
use LogicException;
use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Process\Process;
use Throwable;

use function abs;
use function array_merge;
use function base64_encode;
use function fwrite;
use function hash;
use function in_array;
use function is_a;
use function is_null;
use function is_string;
use function serialize;
use function spl_object_id;
use function str_replace;
use function strlen;

class Event
{
    use Macroable;
    use ManagesAttributes;
    use ManagesFrequencies;
    use ReflectsClosures;
    use Tappable;

    /**
     * Context key prefix for the current run's exit code.
     */
    protected const string EXIT_CODE_CONTEXT_KEY_PREFIX = '__console.scheduling_exit_code.';

    /**
     * Context key prefix for the current run's overlap skip state.
     */
    protected const string SKIPPED_BECAUSE_OVERLAPPING_CONTEXT_KEY_PREFIX = '__console.scheduling_skipped_because_overlapping.';

    /**
     * The command string.
     */
    public private(set) ?string $command = null;

    /**
     * The location that output should be sent to.
     */
    public ?string $output = null;

    /**
     * Indicates whether output should be appended.
     */
    public bool $shouldAppendOutput = false;

    /**
     * The array of callbacks to be run before the event is started.
     *
     * @var array<int, Closure>
     */
    protected array $beforeCallbacks = [];

    /**
     * The array of callbacks to be run after the event is finished.
     *
     * @var array<int, Closure>
     */
    protected array $afterCallbacks = [];

    /**
     * @var null|(Closure(Event): string)
     */
    public ?Closure $mutexNameResolver = null;

    /**
     * The last time the event was checked for eligibility to run.
     *
     * Utilized by sub-minute repeated events.
     */
    public ?CarbonInterface $lastChecked = null;

    /**
     * The exit status code of the command.
     *
     * Compatibility snapshot of the last completed run. Use exitCode() inside
     * callbacks so overlapping repeat/background runs read their own result.
     */
    public ?int $exitCode = null;

    /**
     * Determines if the event is system command.
     */
    public private(set) bool $isSystem = false;

    /**
     * Indicates whether the execution was skipped due to the mutex already being reserved.
     *
     * Compatibility snapshot of the most recently updated run. Use
     * wasSkippedDueToOverlapping() while handling an active event run.
     */
    public bool $skippedBecauseOverlapping = false;

    /** @var array<int, Lock> Live runs visible to the scheduler's signal handler. */
    private array $overlapLocks = [];

    /**
     * The Artisan command name followed by its literal command-line arguments.
     *
     * @var list<string>
     */
    private readonly array $artisanTokens;

    /**
     * Create a new event instance.
     *
     * @param EventMutex $mutex the event mutex implementation
     * @param string $command the command string
     * @param null|list<string> $artisanTokens the Artisan command name and its literal arguments, when the command string is not the command line to parse
     */
    public function __construct(
        public readonly EventMutex $mutex,
        ?string $command = null,
        DateTimeZone|string|null $timezone = null,
        bool $isSystem = false,
        ?array $artisanTokens = null,
    ) {
        $this->command = $command;
        $this->timezone = $timezone;
        $this->isSystem = $isSystem;
        $this->artisanTokens = $artisanTokens
            ?? ($isSystem || $command === null ? [] : (new StringInput($command))->getRawTokens());
    }

    /**
     * Run the given event.
     *
     * @throws Throwable
     */
    public function run(Container $container): mixed
    {
        $this->resetRunState();
        $this->skippedBecauseOverlapping = false;

        $lock = null;

        if ($this->usesOverlapMutex()) {
            $lock = $this->mutex->acquire($this);

            if ($lock === null) {
                CoroutineContext::set(
                    $this->skippedBecauseOverlappingContextKey(),
                    $this->skippedBecauseOverlapping = true
                );

                return null;
            }

            $this->overlapLocks[spl_object_id($lock)] = $lock;
        }

        $exception = null;
        $exitCode = null;

        try {
            $exitCode = $this->start($container);
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        if ($exitCode !== null) {
            try {
                $this->writeOutput($container);
            } catch (Throwable $throwable) {
                $exception = $throwable;
            }
        }

        if ($exitCode !== null && ($exception === null || ! Coroutine::causedByCancellation($exception))) {
            try {
                $this->finish($container, $exitCode);
            } catch (Throwable $throwable) {
                $exception = Coroutine::preferCancellation($exception, $throwable);
            }
        }

        if ($lock !== null) {
            try {
                $this->releaseOverlapLock($lock);
            } catch (Throwable $throwable) {
                $exception = Coroutine::preferCancellation($exception, $throwable);
            }
        }

        if ($exception !== null) {
            throw $exception;
        }

        return null;
    }

    public function hasOverlapLock(): bool
    {
        return $this->usesOverlapMutex() && $this->mutex->exists($this);
    }

    protected function usesOverlapMutex(): bool
    {
        return $this->withoutOverlapping;
    }

    /**
     * Determine if the event has been configured to repeat multiple times per minute.
     *
     * @phpstan-assert-if-true int $this->repeatSeconds
     */
    public function isRepeatable(): bool
    {
        return ! is_null($this->repeatSeconds);
    }

    /**
     * Determine if the event is ready to repeat.
     */
    public function shouldRepeatNow(): bool
    {
        return $this->isRepeatable()
            && $this->lastChecked !== null
            && abs($this->lastChecked->diffInSeconds()) >= $this->repeatSeconds;
    }

    /**
     * Run the command process.
     *
     * @throws Throwable
     */
    protected function start(Container $container): int
    {
        $this->callBeforeCallbacks($container);

        return $this->execute($container);
    }

    /**
     * Run the command process.
     */
    protected function execute(Container $container): int
    {
        if ($this->isSystem) {
            return $this->runProcess($container);
        }

        // Array parameters are compiled into the command string for display. Parsing
        // that back would strip the backslashes from a quoted class name.
        return $container->make(KernelContract::class)
            ->callInput(new ArgvInput(['artisan', ...$this->artisanTokens]));
    }

    /**
     * Run the system command process.
     */
    protected function runProcess(Container $container): int
    {
        $context = base64_encode(serialize(Repository::getInstance()->dehydrate()));

        /** @var ApplicationContract $container */
        $process = Process::fromShellCommandline(
            // @phpstan-ignore argument.type (only callback events have no command, and they override `execute()`)
            $this->command,
            $container->basePath(),
            ['__HYPERVEL_CONTEXT' => $context],
            timeout: null,
        );

        // Symfony otherwise keeps everything the command prints until the process object is released.
        $process->disableOutput();

        if ($this->output === null) {
            return $process->run();
        }

        $destination = fopen($this->output, $this->shouldAppendOutput ? 'ab' : 'wb');

        if ($destination === false) {
            throw new RuntimeException("Unable to write the scheduled event output to [{$this->output}].");
        }

        try {
            return $process->run(function (string $type, string $output) use ($destination): void {
                if (fwrite($destination, $output) !== strlen($output)) {
                    throw new RuntimeException("Unable to write the scheduled event output to [{$this->output}].");
                }
            });
        } finally {
            fclose($destination);
        }
    }

    /**
     * Mark the command process as finished and run after callbacks.
     */
    public function finish(Container $container, int $exitCode): void
    {
        $exception = null;

        try {
            $this->setExitCode($exitCode);
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        try {
            $this->callAfterCallbacks($container);
        } catch (Throwable $throwable) {
            $exception = Coroutine::preferCancellation($exception, $throwable);
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Call all of the "before" callbacks for the event.
     */
    public function callBeforeCallbacks(Container $container): void
    {
        foreach ($this->beforeCallbacks as $callback) {
            $this->callEventCallback($container, $callback);
        }
    }

    /**
     * Call all of the "after" callbacks for the event.
     */
    public function callAfterCallbacks(Container $container): void
    {
        foreach ($this->afterCallbacks as $callback) {
            $this->callEventCallback($container, $callback);
        }
    }

    /**
     * Determine if the given event should run based on the Cron expression.
     */
    public function isDue(ApplicationContract $app): bool
    {
        return $this->isDueAt($app, Date::now());
    }

    /**
     * Determine if the given event should run based on the Cron expression at the given time.
     */
    public function isDueAt(ApplicationContract $app, DateTimeInterface $time): bool
    {
        if (! $this->runsInMaintenanceMode() && $app->isDownForMaintenance()) {
            return false;
        }

        return $this->expressionPasses($time)
            && $this->runsInEnvironment($app->environment());
    }

    /**
     * Determine if the event runs in maintenance mode.
     */
    public function runsInMaintenanceMode(): bool
    {
        return $this->evenInMaintenanceMode;
    }

    /**
     * Determine if the event runs when the scheduler is paused.
     */
    public function runsWhenPaused(): bool
    {
        return $this->evenWhenPaused;
    }

    /**
     * Determine if the Cron expression passes.
     */
    protected function expressionPasses(DateTimeInterface $time): bool
    {
        $date = Date::instance($time);

        if ($this->timezone) {
            $date = $date->setTimezone($this->timezone);
        }

        // Passing a formatted string loses the event timezone and shifts runs at daylight saving transitions.
        return (new CronExpression($this->expression))->isDue($date);
    }

    /**
     * Determine if the event runs in the given environment.
     */
    public function runsInEnvironment(string $environment): bool
    {
        return empty($this->environments)
            || in_array($environment, $this->environments);
    }

    public function hasConditions(): bool
    {
        return $this->filters !== [] || $this->rejects !== [];
    }

    /**
     * Determine if the filters pass for the event.
     */
    public function filtersPass(ApplicationContract $app): bool
    {
        $this->lastChecked = Date::now();

        // Keep these loops to avoid an extra callback per filter.
        foreach ($this->filters as $callback) {
            if (! $this->callEventCallback($app, $callback)) {
                return false;
            }
        }

        foreach ($this->rejects as $callback) {
            if ($this->callEventCallback($app, $callback)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Ensure that the output is stored on disk in a log file.
     *
     * @return $this
     */
    public function storeOutput(): static
    {
        $this->ensureOutputIsBeingCaptured();

        return $this;
    }

    /**
     * Send the output of the command to a given location.
     *
     * @return $this
     */
    public function sendOutputTo(string $location, bool $append = false): static
    {
        $this->output = $location;

        $this->shouldAppendOutput = $append;

        return $this;
    }

    /**
     * Write the output of the command to the destination file.
     */
    public function writeOutput(Container $container): void
    {
        // A system command writes its output to the destination while it runs.
        if ($this->output === null || $this->isSystem) {
            return;
        }

        $filesystem = $container->make(Filesystem::class);
        $output = (string) $this->getOutput($container);

        $written = $this->shouldAppendOutput
            ? $filesystem->append($this->output, $output)
            : $filesystem->put($this->output, $output);

        if ($written !== strlen($output)) {
            throw new RuntimeException("Unable to write the scheduled event output to [{$this->output}].");
        }
    }

    /**
     * Get the output for the event.
     */
    public function getOutput(Container $container): ?string
    {
        if ($this->isSystem) {
            // An appended destination also holds the output of earlier runs.
            return $this->output === null || $this->shouldAppendOutput
                ? null
                : $this->readOutput($container->make(Filesystem::class));
        }

        return $container->make(KernelContract::class)->output();
    }

    /**
     * Append the output of the command to a given location.
     *
     * @return $this
     */
    public function appendOutputTo(string $location): static
    {
        return $this->sendOutputTo($location, true);
    }

    /**
     * E-mail the results of the scheduled operation.
     *
     * @return $this
     *
     * @throws LogicException
     */
    public function emailOutputTo(mixed $addresses, bool $onlyIfOutputExists = true): static
    {
        $this->ensureOutputIsBeingCaptured();

        $addresses = Arr::wrap($addresses);

        return $this->then(function (Mailer $mailer, Filesystem $filesystem) use ($addresses, $onlyIfOutputExists) {
            $this->emailOutput($mailer, $filesystem, $addresses, $onlyIfOutputExists);
        });
    }

    /**
     * E-mail the results of the scheduled operation if it produces output.
     *
     * @return $this
     *
     * @throws LogicException
     */
    public function emailWrittenOutputTo(mixed $addresses): static
    {
        return $this->emailOutputTo($addresses, true);
    }

    /**
     * E-mail the results of the scheduled operation if it fails.
     *
     * @return $this
     */
    public function emailOutputOnFailure(mixed $addresses): static
    {
        $this->ensureOutputIsBeingCaptured();

        $addresses = Arr::wrap($addresses);

        return $this->onFailure(function (Mailer $mailer, Filesystem $filesystem) use ($addresses) {
            $this->emailOutput($mailer, $filesystem, $addresses, false);
        });
    }

    /**
     * Ensure that the command output is being captured.
     */
    protected function ensureOutputIsBeingCaptured(): void
    {
        if (is_null($this->output)) {
            $this->sendOutputTo(storage_path('logs/schedule-' . hash('xxh128', $this->mutexName()) . '.log'));
        }
    }

    /**
     * @param array<array-key, mixed> $addresses
     */
    protected function emailOutput(
        Mailer $mailer,
        Filesystem $filesystem,
        array $addresses,
        bool $onlyIfOutputExists = true
    ): void {
        $text = $this->readOutput($filesystem);

        if ($onlyIfOutputExists && empty($text)) {
            return;
        }

        $mailer->raw($text, function ($m) use ($addresses) {
            $m->to($addresses)->subject($this->getEmailSubject());
        });
    }

    /**
     * Get the e-mail subject line for output results.
     */
    protected function getEmailSubject(): string
    {
        return $this->displayDescription() ?? "Scheduled Job Output For [{$this->command}]";
    }

    /**
     * Register a callback to ping a given URL before the job runs.
     *
     * @return $this
     */
    public function pingBefore(string $url): static
    {
        return $this->before($this->pingCallback($url));
    }

    /**
     * Register a callback to ping a given URL before the job runs if the given condition is true.
     *
     * @return $this
     */
    public function pingBeforeIf(bool $value, string $url): static
    {
        return $value ? $this->pingBefore($url) : $this;
    }

    /**
     * Register a callback to ping a given URL after the job runs.
     *
     * @return $this
     */
    public function thenPing(string $url): static
    {
        return $this->then($this->pingCallback($url));
    }

    /**
     * Register a callback to ping a given URL after the job runs if the given condition is true.
     *
     * @return $this
     */
    public function thenPingIf(bool $value, string $url): static
    {
        return $value ? $this->thenPing($url) : $this;
    }

    /**
     * Register a callback to ping a given URL if the operation succeeds.
     *
     * @return $this
     */
    public function pingOnSuccess(string $url): static
    {
        return $this->onSuccess($this->pingCallback($url));
    }

    /**
     * Register a callback to ping a given URL if the operation succeeds and if the given condition is true.
     *
     * @return $this
     */
    public function pingOnSuccessIf(bool $value, string $url): static
    {
        return $value ? $this->onSuccess($this->pingCallback($url)) : $this;
    }

    /**
     * Register a callback to ping a given URL if the operation fails.
     *
     * @return $this
     */
    public function pingOnFailure(string $url): static
    {
        return $this->onFailure($this->pingCallback($url));
    }

    /**
     * Register a callback to ping a given URL if the operation fails and if the given condition is true.
     *
     * @return $this
     */
    public function pingOnFailureIf(bool $value, string $url): static
    {
        return $value ? $this->onFailure($this->pingCallback($url)) : $this;
    }

    /**
     * Get the callback that pings the given URL.
     */
    protected function pingCallback(string $url): Closure
    {
        return function (Container $container) use ($url) {
            try {
                $this->getHttpClient($container)->request('GET', $url);
            } catch (ClientExceptionInterface|TransferException $e) {
                $container->make(ExceptionHandler::class)->report($e);
            }
        };
    }

    /**
     * Get the Guzzle HTTP client to use to send pings.
     */
    protected function getHttpClient(Container $container): HttpClientInterface
    {
        return match (true) {
            $container->bound(HttpClientInterface::class) => $container->make(HttpClientInterface::class),
            $container->bound(HttpClient::class) => $container->make(HttpClient::class),
            default => new HttpClient([
                'telescope_tags' => [TelescopeTag::SchedulePing],
                'connect_timeout' => 10,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
                'timeout' => 30,
            ]),
        };
    }

    /**
     * Register a callback to be called before the operation.
     *
     * @return $this
     */
    public function before(Closure $callback): static
    {
        $this->beforeCallbacks[] = $callback;

        return $this;
    }

    /**
     * Register a callback to be called after the operation.
     *
     * @return $this
     */
    public function after(Closure $callback): static
    {
        return $this->then($callback);
    }

    /**
     * Register a callback to be called after the operation.
     *
     * @return $this
     */
    public function then(Closure $callback): static
    {
        $parameters = $this->closureParameterTypes($callback);

        if (Arr::get($parameters, 'output') === Stringable::class) {
            return $this->thenWithOutput($callback);
        }

        $this->afterCallbacks[] = $callback;

        return $this;
    }

    /**
     * Register a callback that uses the output after the job runs.
     *
     * @return $this
     */
    public function thenWithOutput(Closure $callback, bool $onlyIfOutputExists = false): static
    {
        $this->ensureOutputIsBeingCaptured();

        return $this->then($this->withOutputCallback($callback, $onlyIfOutputExists));
    }

    /**
     * Register a callback to be called if the operation succeeds.
     *
     * @return $this
     */
    public function onSuccess(Closure $callback): static
    {
        $parameters = $this->closureParameterTypes($callback);

        if (Arr::get($parameters, 'output') === Stringable::class) {
            return $this->onSuccessWithOutput($callback);
        }

        return $this->then(function (Container $container) use ($callback) {
            if ($this->exitCode() === 0) {
                $this->callEventCallback($container, $callback);
            }
        });
    }

    /**
     * Register a callback that uses the output if the operation succeeds.
     *
     * @return $this
     */
    public function onSuccessWithOutput(Closure $callback, bool $onlyIfOutputExists = false): static
    {
        $this->ensureOutputIsBeingCaptured();

        return $this->onSuccess($this->withOutputCallback($callback, $onlyIfOutputExists));
    }

    /**
     * Register a callback to be called if the operation fails.
     *
     * @return $this
     */
    public function onFailure(Closure $callback): static
    {
        $parameters = $this->closureParameterTypes($callback);

        if (Arr::get($parameters, 'output') === Stringable::class) {
            return $this->onFailureWithOutput($callback);
        }

        return $this->then(function (Container $container) use ($callback) {
            if ($this->exitCode() !== 0) {
                $this->callEventCallback($container, $callback);
            }
        });
    }

    /**
     * Register a callback that uses the output if the operation fails.
     *
     * @return $this
     */
    public function onFailureWithOutput(Closure $callback, bool $onlyIfOutputExists = false): static
    {
        $this->ensureOutputIsBeingCaptured();

        return $this->onFailure($this->withOutputCallback($callback, $onlyIfOutputExists));
    }

    /**
     * Get a callback that provides output.
     */
    protected function withOutputCallback(Closure $callback, bool $onlyIfOutputExists = false): Closure
    {
        return function (Container $container) use ($callback, $onlyIfOutputExists) {
            $output = $this->readOutput($container->make(Filesystem::class));

            return $onlyIfOutputExists && empty($output)
                ? null
                : $this->callEventCallback($container, $callback, ['output' => new Stringable($output)]);
        };
    }

    /**
     * Read the captured event output.
     */
    protected function readOutput(Filesystem $filesystem): string
    {
        if (! $this->output || ! $filesystem->isFile($this->output)) {
            return '';
        }

        return $filesystem->get($this->output);
    }

    /**
     * Call the given event callback.
     *
     * @param array<string, mixed> $parameters
     */
    protected function callEventCallback(Container $container, callable $callback, array $parameters = []): mixed
    {
        $eventParameters = $callback instanceof Closure
            ? $this->eventParametersForCallback($callback)
            : [];

        return $container->call($callback, array_merge(
            $eventParameters,
            $parameters
        ));
    }

    /**
     * Get the event parameters for the given callback.
     *
     * @return array<string, static>
     */
    protected function eventParametersForCallback(Closure $callback): array
    {
        $parameters = $this->closureParameterTypes($callback);

        foreach ($parameters as $name => $type) {
            if ($type !== null && is_a($this, $type)) {
                return [$name => $this];
            }
        }

        return [];
    }

    /**
     * Get the summary of the event for display.
     */
    public function getSummaryForDisplay(): string
    {
        // @phpstan-ignore return.type (only callback events have no command, and they override this method)
        return $this->displayDescription() ?? $this->command;
    }

    protected function displayDescription(): ?string
    {
        return $this->description === '' ? null : $this->description;
    }

    /**
     * Determine the next due date for an event.
     *
     * @return CarbonImmutable
     */
    public function nextRunDate(DateTimeInterface|string $currentTime = 'now', int $nth = 0, bool $allowCurrentDate = false): CarbonInterface
    {
        $timezone = $this->timezone instanceof DateTimeZone ? $this->timezone->getName() : $this->timezone;

        return Date::instance((new CronExpression($this->getExpression()))
            ->getNextRunDate($currentTime, $nth, $allowCurrentDate, $timezone));
    }

    /**
     * Get the Cron expression for the event.
     */
    public function getExpression(): string
    {
        return $this->expression;
    }

    public function mutexName(): string
    {
        if ($this->mutexNameResolver !== null) {
            return ($this->mutexNameResolver)($this);
        }

        return 'framework' . DIRECTORY_SEPARATOR . 'schedule-' . hash('xxh128', $this->mutexIdentity());
    }

    protected function mutexIdentity(): string
    {
        return $this->expression . static::normalizeCommand($this->command ?? '');
    }

    /**
     * @param (Closure(Event): string)|string $mutexName
     * @return $this
     */
    public function createMutexNameUsing(Closure|string $mutexName): static
    {
        $this->mutexNameResolver = is_string($mutexName)
            ? static fn (): string => $mutexName
            : $mutexName;

        return $this;
    }

    /**
     * Release the event mutex if this process owns it during signal termination.
     */
    public function releaseMutexOnTerminationSignal(): void
    {
        if ($this->releaseOnTerminationSignals) {
            foreach ($this->overlapLocks as $lock) {
                $this->releaseOverlapLock($lock);
            }
        }
    }

    private function releaseOverlapLock(Lock $lock): void
    {
        $id = spl_object_id($lock);

        if (isset($this->overlapLocks[$id])) {
            unset($this->overlapLocks[$id]);
            $lock->release();
        }
    }

    /**
     * Reset coroutine-local state for a new run of the event.
     *
     * @internal
     */
    public function resetRunState(): void
    {
        CoroutineContext::forget($this->exitCodeContextKey());
        CoroutineContext::set($this->skippedBecauseOverlappingContextKey(), false);
    }

    /**
     * Set the exit code for the current event run.
     */
    protected function setExitCode(int $exitCode): void
    {
        $this->exitCode = $exitCode;

        // The public property is kept for compatibility, but onSuccess/onFailure
        // must read the coroutine-local value when repeat/background runs overlap.
        CoroutineContext::set($this->exitCodeContextKey(), $exitCode);
    }

    /**
     * Get the exit code for the current event run.
     */
    public function exitCode(): ?int
    {
        $exitCode = CoroutineContext::get($this->exitCodeContextKey());

        if ($exitCode !== null) {
            return $exitCode;
        }

        // Once this coroutine started a run of this event, return null instead of the
        // shared compatibility snapshot until setExitCode() records this run's exit code.
        return CoroutineContext::has($this->skippedBecauseOverlappingContextKey())
            ? null
            : $this->exitCode;
    }

    /**
     * Determine if this event's most recent run in the current coroutine was skipped due to overlapping.
     */
    public function wasSkippedDueToOverlapping(): bool
    {
        return CoroutineContext::get(
            $this->skippedBecauseOverlappingContextKey(),
            $this->skippedBecauseOverlapping
        );
    }

    /**
     * Get the context key for this event's current run.
     */
    protected function exitCodeContextKey(): string
    {
        return self::EXIT_CODE_CONTEXT_KEY_PREFIX . spl_object_id($this);
    }

    /**
     * Get the context key for this event's overlap skip state.
     */
    protected function skippedBecauseOverlappingContextKey(): string
    {
        return self::SKIPPED_BECAUSE_OVERLAPPING_CONTEXT_KEY_PREFIX . spl_object_id($this);
    }

    /**
     * Format the given command string with a normalized PHP binary path.
     */
    public static function normalizeCommand(string $command): string
    {
        return str_replace([
            Application::phpBinary(),
            Application::artisanBinary(),
        ], [
            'php',
            str_replace(["'", '"'], '', Application::artisanBinary()),
        ], $command);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
