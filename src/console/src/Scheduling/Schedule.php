<?php

declare(strict_types=1);

namespace Hypervel\Console\Scheduling;

use BadMethodCallException;
use Carbon\CarbonInterval;
use Closure;
use DateInvalidTimeZoneException;
use DateTimeInterface;
use DateTimeZone;
use Hypervel\Bus\DispatchLockContext;
use Hypervel\Bus\UniqueLock;
use Hypervel\Cache\CacheManager;
use Hypervel\Console\Events\ScheduledTaskFailed;
use Hypervel\Console\Events\ScheduledTaskFinished;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Contracts\Events\Dispatcher as EventDispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Queue\ShouldBeUnique;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\ForeignCancellationException;
use Hypervel\Queue\CallQueuedClosure;
use Hypervel\Queue\Events\UniqueJobSkipped;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\ProcessUtils;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\StringInput;
use Throwable;
use UnitEnum;

use function array_any;
use function array_filter;
use function array_last;
use function array_pop;
use function array_values;
use function func_num_args;
use function Hypervel\Support\enum_value;
use function in_array;
use function is_a;
use function is_array;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function method_exists;
use function preg_match;
use function spl_object_id;
use function sprintf;
use function str_starts_with;

/**
 * @mixin PendingEventAttributes
 */
class Schedule
{
    use InteractsWithTime;
    use Macroable {
        __call as macroCall;
    }

    public const int SUNDAY = 0;

    public const int MONDAY = 1;

    public const int TUESDAY = 2;

    public const int WEDNESDAY = 3;

    public const int THURSDAY = 4;

    public const int FRIDAY = 5;

    public const int SATURDAY = 6;

    /**
     * The context key prefix for the task a duration handler has reported in the current run.
     */
    protected const string TASK_DURATION_HANDLED_CONTEXT_KEY_PREFIX = '__console.scheduling_task_duration_handled.';

    /**
     * All of the events on the schedule.
     *
     * @var list<Event>
     */
    protected array $events = [];

    /** @var list<callable(self): void> */
    private array $configurationCallbacks = [];

    private ?Throwable $configurationFailure = null;

    /**
     * The event mutex implementation.
     */
    private readonly EventMutex $eventMutex;

    /**
     * The scheduling mutex implementation.
     */
    private readonly SchedulingMutex $schedulingMutex;

    /**
     * The job dispatcher implementation.
     */
    protected ?Dispatcher $dispatcher = null;

    /**
     * The cache of mutex results.
     *
     * @var array<string, bool>
     */
    protected array $mutexCache = [];

    /**
     * The minute currently represented by the in-memory mutex cache.
     */
    protected ?string $mutexCacheMinute = null;

    /**
     * The attributes to pass to the event.
     */
    protected ?PendingEventAttributes $attributes = null;

    /**
     * The schedule group attributes stack.
     *
     * @var array<int, PendingEventAttributes>
     */
    protected array $groupStack = [];

    /**
     * Indicates if the schedule should check for the paused signal in the cache.
     */
    public static bool $pausable = true;

    /**
     * Indicates if the schedule should check for the interrupt signal in the cache.
     */
    public static bool $interruptible = true;

    /**
     * Indicates if every event should only run on one server for each cron expression.
     */
    public static bool $alwaysOnOneServer = false;

    /**
     * Create a new schedule instance.
     *
     * @param null|DateTimeZone|string $timezone the timezone the date should be evaluated on
     *
     * @throws DateInvalidTimeZoneException
     */
    public function __construct(
        private readonly CacheManager $cache,
        protected DateTimeZone|string|null $timezone = null
    ) {
        if (is_string($timezone)) {
            // Every task inherits this zone, so report a bad name here and not when the scheduler next runs.
            new DateTimeZone($timezone);
        }

        $this->eventMutex = new EventMutex($cache);
        $this->schedulingMutex = new SchedulingMutex($cache);
    }

    /**
     * Add a new callback event to the schedule.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function call(callable|string $callback, array $parameters = []): CallbackEvent
    {
        $this->events[] = $event = new CallbackEvent(
            $this->eventMutex,
            $callback,
            $parameters,
            $this->timezone
        );

        $this->mergePendingAttributes($event);

        return $event;
    }

    /**
     * Add a new Artisan command event to the schedule.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function command(SymfonyCommand|string $command, array $parameters = []): Event
    {
        if (! $command instanceof SymfonyCommand && is_a($command, SymfonyCommand::class, true)) {
            $command = Container::getInstance()->make($command);
        }

        $description = '';

        if ($command instanceof SymfonyCommand) {
            $description = $command->getDescription();
            $command = $command->getName();
        }

        // @phpstan-ignore argument.type (a command without a name fails on the string parameter)
        $event = $this->addCommandEvent($command, $parameters, artisan: true);

        if ($description !== '') {
            $event->description($description);
        }

        return $event;
    }

    /**
     * Add a new job callback event to the schedule.
     */
    public function job(
        object|string $job,
        UnitEnum|string|null $queue = null,
        UnitEnum|string|null $connection = null
    ): CallbackEvent {
        $jobName = $job;

        $queue = $queue instanceof UnitEnum ? (string) enum_value($queue) : $queue;
        $connection = $connection instanceof UnitEnum ? (string) enum_value($connection) : $connection;

        if (! is_string($job)) {
            $jobName = method_exists($job, 'displayName')
                ? $job->displayName()
                : $job::class;
        }

        $this->events[] = $event = new CallbackEvent(
            $this->eventMutex,
            function () use ($job, $queue, $connection) {
                // Ordinary make() would reuse an implicit auto-singleton across firings.
                $job = is_string($job)
                    ? Container::getInstance()->makeTransient($job)
                    : $job;

                if ($job instanceof ShouldQueue) {
                    $this->dispatchToQueue($job, $queue ?? $job->queue, $connection ?? $job->connection); // @phpstan-ignore property.notFound (Queueable property), property.notFound (Queueable property)
                } else {
                    $this->dispatchNow($job);
                }
            },
            [],
            $this->timezone
        );

        $event->name($jobName);

        $this->mergePendingAttributes($event);

        return $event;
    }

    /**
     * Dispatch the given job to the queue.
     *
     * @throws RuntimeException
     */
    protected function dispatchToQueue(object $job, ?string $queue, ?string $connection): void
    {
        if ($job instanceof Closure) {
            $job = CallQueuedClosure::create($job);
        }

        if ($job instanceof ShouldBeUnique) {
            $this->dispatchUniqueJobToQueue($job, $queue, $connection);
            return;
        }

        $this->getDispatcher()->dispatch(
            // @phpstan-ignore method.notFound (queued jobs use the Queueable trait)
            $job->onConnection($connection)->onQueue($queue)
        );
    }

    /**
     * Dispatch the given unique job to the queue.
     */
    protected function dispatchUniqueJobToQueue(object $job, ?string $queue, ?string $connection): void
    {
        // @phpstan-ignore method.notFound (queued jobs use the Queueable trait)
        $job = $job->onConnection($connection)->onQueue($queue);

        $lock = new UniqueLock($this->cache);

        if (! $lock->acquireForDispatch($job)) {
            if (Container::getInstance()->bound(EventDispatcher::class)) {
                $events = Container::getInstance()->make(EventDispatcher::class);

                if ($events->hasListeners(UniqueJobSkipped::class)) {
                    $events->dispatch(new UniqueJobSkipped($job));
                }
            }

            return;
        }

        try {
            $this->getDispatcher()->dispatch($job);
        } finally {
            DispatchLockContext::release($job);
        }
    }

    /**
     * Dispatch the given job right now.
     */
    protected function dispatchNow(object $job): void
    {
        $this->getDispatcher()->dispatchNow($job);
    }

    /**
     * Add a new shell command event to the schedule.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws InvalidArgumentException
     */
    public function exec(string $command, array $parameters = []): Event
    {
        if (func_num_args() > 2) {
            throw new InvalidArgumentException('Schedule::exec() runs a shell command. Schedule an Artisan command with Schedule::command().');
        }

        return $this->addCommandEvent($command, $parameters, artisan: false);
    }

    /**
     * Add a shell or Artisan command event to the schedule.
     *
     * @param array<array-key, mixed> $parameters
     */
    private function addCommandEvent(string $command, array $parameters, bool $artisan): Event
    {
        $artisanTokens = $artisan ? $this->artisanTokens($command, $parameters) : null;

        if ($parameters !== []) {
            $command .= ' ' . $this->compileParameters($parameters);
        }

        $this->events[] = $event = new Event($this->eventMutex, $command, $this->timezone, ! $artisan, $artisanTokens);

        $this->mergePendingAttributes($event);

        return $event;
    }

    /**
     * Get the Artisan command name followed by its literal command-line arguments.
     *
     * The scheduled command receives each value exactly as given, with no shell or string parsing.
     *
     * @param array<array-key, mixed> $parameters
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    private function artisanTokens(string $command, array $parameters): array
    {
        $tokens = (new StringInput($command))->getRawTokens();

        foreach ($parameters as $key => $value) {
            // Only "--name=value" keeps a value literal. A plain key would arrive as the argument "key=value",
            // and a shortcut's value as a separate token the command may read as another option.
            if (is_string($key) && ! str_starts_with($key, '--')) {
                throw new InvalidArgumentException("The scheduled command parameter key [{$key}] is not a long option name. Pass an argument or a flag as a list entry, and an option's value under its long name, such as [--queue].");
            }

            foreach (is_array($value) ? $value : [$value] as $item) {
                if (! is_string($item) && ! is_int($item) && ! is_float($item)) {
                    throw new InvalidArgumentException("The scheduled command parameter [{$key}] must be a string or a number. Pass a flag such as [--force] as a list entry.");
                }

                $tokens[] = is_int($key) ? (string) $item : "{$key}={$item}";
            }
        }

        return $tokens;
    }

    /**
     * Create new schedule group.
     *
     * @throws RuntimeException
     */
    public function group(Closure $events): void
    {
        if ($this->attributes === null) {
            throw new RuntimeException('Invoke an attribute method such as Schedule::daily() before defining a schedule group.');
        }

        $this->groupStack[] = $this->attributes;
        $this->attributes = null;

        try {
            $events($this);
        } finally {
            // Attributes started inside the group and never attached to a task must not reach a later one.
            $this->attributes = null;

            array_pop($this->groupStack);
        }
    }

    /**
     * Merge the current group attributes with the given event.
     */
    protected function mergePendingAttributes(Event $event): void
    {
        if (isset($this->attributes)) {
            // Pending attributes already inherit the current group's callbacks.
            $this->attributes->mergeAttributes($event);

            $this->attributes = null;

            return;
        }

        if (! empty($this->groupStack)) {
            $group = array_last($this->groupStack);

            $group->mergeAttributes($event);
        }
    }

    /**
     * Compile parameters for a command.
     *
     * @param array<array-key, mixed> $parameters
     */
    protected function compileParameters(array $parameters): string
    {
        return (new Collection($parameters))->map(function ($value, $key) {
            if (is_array($value)) {
                return $this->compileArrayInput($key, $value);
            }

            $named = ! is_numeric($key);

            // Numbers and standalone flags stay readable in schedule:list. Everything else is quoted,
            // so no value can end the argument it belongs to.
            $literal = $named
                ? '/^-?\d+(?:\.\d+)?$/D'
                : '/^(?:-?\d+(?:\.\d+)?|-[A-Za-z0-9]|--[\w:.=-]*)$/D';

            if (! is_int($value) && ! is_float($value) && preg_match($literal, $value) !== 1) {
                $value = ProcessUtils::escapeArgument($value);
            }

            return $named ? $this->escapeParameterName($key) . "={$value}" : $value;
        })->implode(' ');
    }

    /**
     * Compile array input for a command.
     *
     * @param array<array-key, mixed> $value
     *
     * @throws InvalidArgumentException
     */
    public function compileArrayInput(int|string $key, array $value): string
    {
        if ($value === []) {
            // An empty list compiles to nothing, which turns "these and no others" into "no filter".
            throw new InvalidArgumentException("The scheduled command parameter [{$key}] was given an empty list.");
        }

        $value = (new Collection($value))->map(function ($value) {
            return ProcessUtils::escapeArgument($value);
        });

        if (is_string($key) && str_starts_with($key, '--')) {
            $key = $this->escapeParameterName($key);

            $value = $value->map(function ($value) use ($key) {
                return "{$key}={$value}";
            });
        } elseif (is_string($key) && str_starts_with($key, '-')) {
            $key = $this->escapeParameterName($key);

            $value = $value->map(function ($value) use ($key) {
                return "{$key} {$value}";
            });
        }

        return $value->implode(' ');
    }

    /**
     * Quote a parameter name unless the shell reads every character of it literally.
     */
    protected function escapeParameterName(string $name): string
    {
        return preg_match('/^[\w:.-]+$/D', $name) === 1 ? $name : ProcessUtils::escapeArgument($name);
    }

    /**
     * Determine if the server is allowed to run this event.
     */
    public function serverShouldRun(Event $event, DateTimeInterface $time): bool
    {
        $mutexCacheMinute = $time->format('YmdHi');

        if ($this->mutexCacheMinute !== $mutexCacheMinute) {
            $this->mutexCacheMinute = $mutexCacheMinute;
            $this->mutexCache = [];
        }

        return $this->mutexCache[$event->mutexName()] ??= $this->schedulingMutex->create($event, $time);
    }

    /**
     * Get all of the events on the schedule that are due.
     *
     * @return Collection<int, Event>
     */
    public function dueEvents(Application $app): Collection
    {
        return $this->dueEventsAt($app, Date::now());
    }

    /**
     * Get all of the events on the schedule that are due at the given time.
     *
     * @return Collection<int, Event>
     */
    public function dueEventsAt(Application $app, DateTimeInterface $time): Collection
    {
        return (new Collection($this->events()))
            ->filter(fn (Event $event) => $event->isDueAt($app, $time));
    }

    /**
     * Apply the callback once on the next events() read. Read after console startup to include all tasks.
     *
     * @internal
     * @param callable(self): void $callback
     */
    #[BootOnly]
    public function configureUsing(callable $callback): void
    {
        $this->configurationCallbacks[] = $callback;
    }

    /**
     * Get all of the events on the schedule.
     *
     * @return list<Event>
     */
    public function events(): array
    {
        if ($this->configurationFailure !== null) {
            throw new RuntimeException('Schedule configuration failed.', previous: $this->configurationFailure);
        }

        if ($this->configurationCallbacks !== []) {
            // Callbacks may read and edit existing events. Never replay a partially applied batch.
            $callbacks = $this->configurationCallbacks;
            $this->configurationCallbacks = [];
            try {
                foreach ($callbacks as $callback) {
                    $callback($this);
                }
            } catch (Throwable $exception) {
                $this->configurationFailure = Coroutine::causedByCancellation($exception)
                    ? new ForeignCancellationException('Schedule configuration was canceled.', previous: $exception)
                    : $exception;
                throw $exception;
            }
        }

        if (static::$alwaysOnOneServer) {
            foreach ($this->events as $event) {
                if ($event instanceof CallbackEvent && $event->description === null) {
                    continue;
                }

                $event->onOneServer();
            }
        }

        return $this->events;
    }

    /**
     * Get all of the events on the schedule which run on any of the provided environments.
     *
     * @param list<string> $environments
     * @return list<Event>
     */
    public function eventsForEnvironments(array $environments): array
    {
        return array_values(array_filter(
            $this->events(),
            static fn (Event $event): bool => array_any($environments, $event->runsInEnvironment(...))
        ));
    }

    /**
     * Get the job dispatcher, if available.
     *
     * @throws RuntimeException
     */
    protected function getDispatcher(): Dispatcher
    {
        if ($this->dispatcher === null) {
            try {
                $this->dispatcher = Container::getInstance()->make(Dispatcher::class);
            } catch (BindingResolutionException $e) {
                throw new RuntimeException(
                    'Unable to resolve the dispatcher from the service container. Please bind it or install the hypervel/bus package.',
                    $e->getCode(),
                    $e
                );
            }
        }

        return $this->dispatcher;
    }

    /**
     * Indicate that the scheduler should not poll for pause or interrupt signals.
     *
     * Mutates process-global scheduler flags; runtime use changes pause and
     * interrupt behavior for every concurrent scheduler run.
     */
    #[BootOnly]
    public static function withoutInterruptionPolling(): void
    {
        static::$pausable = false;
        static::$interruptible = false;
    }

    /**
     * Determine if the schedule has been interrupted since the given time.
     */
    public function hasBeenInterruptedSince(DateTimeInterface $time): bool
    {
        if (! static::$interruptible) {
            return false;
        }

        $interruptedAt = $this->cache->coordinationStore()->get('hypervel:schedule:interrupt');

        return is_numeric($interruptedAt) && (int) $interruptedAt >= Date::instance($time)->getTimestampMs();
    }

    /**
     * Indicate that every event on the schedule should only run on one server for each cron expression.
     *
     * The flag persists for the worker lifetime and affects every schedule
     * evaluated in the process.
     */
    #[BootOnly]
    public static function alwaysOnOneServer(bool $value = true): void
    {
        static::$alwaysOnOneServer = $value;
    }

    /**
     * Register a callback to be invoked when a scheduled task runs for longer than a given amount of time.
     *
     * The listener persists on the singleton event dispatcher for the worker
     * lifetime and runs for every subsequent matching scheduler event.
     *
     * @param callable(Event, float): mixed $handler
     */
    #[BootOnly]
    public function whenTaskRunsLongerThan(DateTimeInterface|CarbonInterval|float|int $threshold, callable $handler): void
    {
        $threshold = $threshold instanceof DateTimeInterface
            ? $this->secondsUntil($threshold)
            : $threshold;

        $threshold = $threshold instanceof CarbonInterval
            ? $threshold->totalSeconds
            : $threshold;

        // Identifies this registration, even when the same handler is registered twice. The listener
        // retains the object, so its id cannot be reused by another registration.
        $registration = new stdClass;

        Container::getInstance()->make(EventDispatcher::class)->listen(
            [ScheduledTaskFinished::class, ScheduledTaskFailed::class],
            // ScheduledTaskFailed follows ScheduledTaskFinished when a command exits with an error or a
            // Finished listener throws. Each run has its own coroutine, so this marker reports a run once.
            function (ScheduledTaskFinished|ScheduledTaskFailed $event) use ($threshold, $handler, $registration): void {
                if ($event->runtime === null || $event->runtime <= $threshold || $event->task->wasSkippedDueToOverlapping()) {
                    return;
                }

                $handledKey = self::TASK_DURATION_HANDLED_CONTEXT_KEY_PREFIX . spl_object_id($registration);

                if (CoroutineContext::get($handledKey) === $event->task) {
                    return;
                }

                CoroutineContext::set($handledKey, $event->task);

                $handler($event->task, $event->runtime);
            }
        );
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$pausable = true;
        static::$interruptible = true;
        static::$alwaysOnOneServer = false;
        static::flushMacros();
    }

    /**
     * Dynamically handle calls into the schedule instance.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws BadMethodCallException
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        if (
            method_exists(PendingEventAttributes::class, $method)
            || in_array($method, PendingEventAttributes::DEFERRED_EVENT_METHODS, true)
            || Event::hasMacro($method)
        ) {
            $this->attributes ??= $this->groupStack ? clone array_last($this->groupStack) : new PendingEventAttributes($this);

            return $this->attributes->{$method}(...$parameters);
        }

        throw new BadMethodCallException(sprintf(
            'Method %s::%s does not exist.',
            static::class,
            $method
        ));
    }
}
