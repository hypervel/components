<?php

declare(strict_types=1);

namespace Hypervel\Events;

use Closure;
use Error;
use Hypervel\Bus\DebounceLock;
use Hypervel\Bus\DispatchLockContext;
use Hypervel\Bus\UniqueLock;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Broadcasting\Factory as BroadcastFactory;
use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Contracts\Events\ShouldDispatchAfterCommit;
use Hypervel\Contracts\Events\ShouldHandleEventsAfterCommit;
use Hypervel\Contracts\Events\ShouldNotBeDeferred;
use Hypervel\Contracts\Queue\Factory as QueueFactory;
use Hypervel\Contracts\Queue\ShouldBeEncrypted;
use Hypervel\Contracts\Queue\ShouldBeUnique;
use Hypervel\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Contracts\Queue\ShouldQueueAfterCommit;
use Hypervel\Contracts\Queue\ShouldQueueViaOutbox;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Queue\Attributes\Backoff;
use Hypervel\Queue\Attributes\Connection;
use Hypervel\Queue\Attributes\CountCrashesAsExceptions;
use Hypervel\Queue\Attributes\DebounceFor;
use Hypervel\Queue\Attributes\Delay;
use Hypervel\Queue\Attributes\DeleteWhenMissingModels;
use Hypervel\Queue\Attributes\FailOnTimeout;
use Hypervel\Queue\Attributes\MaxExceptions;
use Hypervel\Queue\Attributes\Queue as QueueAttribute;
use Hypervel\Queue\Attributes\ReadsQueueAttributes;
use Hypervel\Queue\Attributes\Timeout;
use Hypervel\Queue\Attributes\Tries;
use Hypervel\Queue\Attributes\UniqueFor;
use Hypervel\Queue\Events\UniqueJobSkipped;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Queue\Concerns\ResolvesQueueRoutes;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Support\Traits\ReflectsClosures;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use ReflectionException;
use Throwable;
use UnitEnum;

use function array_key_exists;
use function array_map;
use function array_merge;
use function array_push;
use function array_values;
use function call_user_func;
use function class_exists;
use function class_implements;
use function func_get_args;
use function Hypervel\Support\enum_value;
use function in_array;
use function interface_exists;
use function is_a;
use function is_array;
use function is_null;
use function is_object;
use function is_string;
use function mb_check_encoding;
use function method_exists;
use function preg_match;
use function preg_quote;
use function property_exists;
use function rtrim;
use function str_contains;
use function str_replace;
use function str_starts_with;

class Dispatcher implements DispatcherContract
{
    use Macroable;
    use ReadsQueueAttributes;
    use ReflectsClosures;
    use ResolvesQueueRoutes;

    /**
     * Context key prefix for whether event deferral is active.
     */
    protected const string DEFERRING_CONTEXT_KEY_PREFIX = '__events.deferring.';

    /**
     * Context key prefix for the queue of deferred events.
     */
    protected const string DEFERRED_EVENTS_CONTEXT_KEY_PREFIX = '__events.deferred_events.';

    /**
     * Context key prefix for the list of event classes to defer.
     */
    protected const string EVENTS_TO_DEFER_CONTEXT_KEY_PREFIX = '__events.events_to_defer.';

    /**
     * Context key prefix for events queued via push() and dispatched via flush().
     */
    protected const string PUSHED_EVENTS_CONTEXT_KEY_PREFIX = '__events.pushed.';

    /**
     * The number of dispatchers created in this worker.
     *
     * Each dispatcher takes the next number for its context keys, so two dispatchers used in
     * one coroutine never share pushed or deferred events. It is never reset: an object ID can
     * be reused while an earlier dispatcher's state is still in a coroutine's context.
     */
    private static int $contextKeyCount = 0;

    /**
     * The context key for whether event deferral is active.
     */
    private readonly string $deferringContextKey;

    /**
     * The context key for the queue of deferred events.
     */
    private readonly string $deferredEventsContextKey;

    /**
     * The context key for the list of event classes to defer.
     */
    private readonly string $eventsToDeferContextKey;

    /**
     * The context key for events queued via push() and dispatched via flush().
     */
    private readonly string $pushedEventsContextKey;

    /**
     * The IoC container instance.
     */
    protected ContainerContract $container;

    /**
     * The registered event listeners.
     *
     * @var array<string, array<int, array{class-string|object, string}|callable|string>>
     */
    protected array $listeners = [];

    /**
     * The wildcard listeners.
     *
     * @var array<string, array<int, array{class-string|object, string}|callable|string>>
     */
    protected array $wildcards = [];

    /**
     * The registered interface listener keys.
     *
     * @var array<string, true>
     */
    protected array $interfaceListeners = [];

    /**
     * The prepared event listeners keyed by registered event name.
     *
     * @var array<string, list<Closure>>
     */
    protected array $preparedListeners = [];

    /**
     * The prepared wildcard listeners keyed by registered pattern.
     *
     * @var array<string, list<Closure>>
     */
    protected array $preparedWildcardListeners = [];

    /**
     * The registered event observers.
     *
     * @var array<string, array<int, array{class-string|object, string}|callable|string>>
     */
    protected array $observers = [];

    /**
     * The wildcard observers.
     *
     * @var array<string, array<int, array{class-string|object, string}|callable|string>>
     */
    protected array $observerWildcards = [];

    /**
     * The compiled listener and observer wildcard patterns.
     *
     * @var array<string, string>
     */
    protected array $compiledWildcardPatterns = [];

    /**
     * Literal prefixes for patterns whose only wildcards are trailing stars.
     *
     * @var array<string, string>
     */
    private array $wildcardPrefixes = [];

    /**
     * The prepared event observers keyed by registered event name.
     *
     * @var array<string, list<Closure>>
     */
    protected array $preparedObservers = [];

    /**
     * The prepared wildcard observers keyed by registered pattern.
     *
     * @var array<string, list<Closure>>
     */
    protected array $preparedWildcardObservers = [];

    /**
     * The queue resolver instance.
     *
     * @var callable(): QueueFactory
     */
    protected $queueResolver;

    /**
     * The database transaction manager resolver instance.
     *
     * @var callable
     */
    protected $transactionManagerResolver;

    // Deferred event state is stored in Context (__events.deferring, __events.deferred_events,
    // __events.events_to_defer) for coroutine safety. See defer() and shouldDeferEvent().

    /**
     * Create a new event dispatcher instance.
     */
    public function __construct(?ContainerContract $container = null)
    {
        $this->container = $container ?: Container::getInstance();

        $id = ++self::$contextKeyCount;
        $this->deferringContextKey = self::DEFERRING_CONTEXT_KEY_PREFIX . $id;
        $this->deferredEventsContextKey = self::DEFERRED_EVENTS_CONTEXT_KEY_PREFIX . $id;
        $this->eventsToDeferContextKey = self::EVENTS_TO_DEFER_CONTEXT_KEY_PREFIX . $id;
        $this->pushedEventsContextKey = self::PUSHED_EVENTS_CONTEXT_KEY_PREFIX . $id;
    }

    /**
     * Register an event listener with the dispatcher.
     *
     * The listener registry persists on the singleton Dispatcher for the worker
     * lifetime; per-request registration races across coroutines.
     */
    #[BootOnly(whenShared: true)]
    public function listen(array|Closure|QueuedClosure|string $events, array|callable|QueuedClosure|string|null $listener = null): void
    {
        if ($events instanceof Closure) {
            (new Collection($this->firstClosureParameterTypes($events)))
                ->each(function ($event) use ($events) {
                    $this->listen($event, $events);
                });

            return;
        }
        if ($events instanceof QueuedClosure) {
            (new Collection($this->firstClosureParameterTypes($events->closure)))
                ->each(function ($event) use ($events) {
                    $this->listen($event, $events->resolve());
                });

            return;
        }
        if ($listener instanceof QueuedClosure) {
            $listener = $listener->resolve();
        }

        if ($listener === null) {
            throw new InvalidArgumentException('A listener is required when listening for events by name.');
        }

        foreach ((array) $events as $event) {
            // Catch-all '*' listeners are routed through the observer pipeline
            // so they cannot defeat hasListeners() guards. A bare '*' is almost
            // certainly observability tooling and should use observe() directly,
            // but routing it here ensures correct passive behavior regardless.
            if ($event === '*') {
                $this->setupWildcardObserver($event, $listener);
            } elseif (str_contains($event, '*')) {
                $this->setupWildcardListen($event, $listener);
            } else {
                $this->listeners[$event][] = $listener;
                unset($this->preparedListeners[$event]);

                // Autoload interfaces at registration. Only the exact names returned by
                // class_implements() can match, even though interface_exists() ignores case.
                if (interface_exists($event)
                    && ! isset($this->interfaceListeners[$event])
                    && (new ReflectionClass($event))->getName() === $event) {
                    $this->interfaceListeners[$event] = true;
                }
            }
        }
    }

    /**
     * Set up a wildcard listener callback.
     *
     * @param array{class-string|object, string}|callable|string $listener
     */
    protected function setupWildcardListen(string $event, array|callable|string $listener): void
    {
        $this->wildcards[$event][] = $listener;
        $this->prepareWildcardPattern($event);
        unset($this->preparedWildcardListeners[$event]);
    }

    /**
     * Register a passive event observer.
     *
     * The observer registry persists on the singleton Dispatcher for the worker
     * lifetime; per-request registration races across coroutines.
     *
     * Observers receive dispatched events but are not counted by hasListeners().
     * They run after active listener processing ends, including ordinary listener
     * failure, do not participate in halt or propagation-stop semantics, and run
     * synchronously (no queue support). Every observer is attempted before the
     * first ordinary observer failure is rethrown. Cancellation stops observation.
     *
     * Use this for observability tooling (tracing, metrics, logging) that must
     * not influence whether guarded events fire.
     */
    #[BootOnly(whenShared: true)]
    public function observe(array|string $events, array|callable|string $observer): void
    {
        foreach ((array) $events as $event) {
            if (str_contains($event, '*')) {
                $this->setupWildcardObserver($event, $observer);
            } else {
                $this->observers[$event][] = $observer;
                unset($this->preparedObservers[$event]);
            }
        }
    }

    /**
     * Set up a wildcard observer callback.
     *
     * @param array{class-string|object, string}|callable|string $observer
     */
    protected function setupWildcardObserver(string $event, array|callable|string $observer): void
    {
        $this->observerWildcards[$event][] = $observer;
        $this->prepareWildcardPattern($event);
        unset($this->preparedWildcardObservers[$event]);
    }

    /**
     * Prepare a wildcard pattern shared by listeners and observers.
     */
    private function prepareWildcardPattern(string $event): void
    {
        if (isset($this->compiledWildcardPatterns[$event])) {
            return;
        }

        // WorkerLifetimes reads the regex for every pattern, including literal prefixes.
        $this->compiledWildcardPatterns[$event] = $this->compileWildcardPattern($event);

        if (static::class === self::class && $event !== '*') {
            $prefix = rtrim($event, '*');

            if (! str_contains($prefix, '*')) {
                $this->wildcardPrefixes[$event] = $prefix;
            }
        }
    }

    /**
     * Compile a case-sensitive wildcard pattern.
     */
    protected function compileWildcardPattern(string $pattern): string
    {
        $pattern = preg_quote($pattern, '#');
        $pattern = str_replace('\*', '.*', $pattern);

        return '#^' . $pattern . '\z#su';
    }

    /**
     * Determine if a given event has listeners.
     */
    public function hasListeners(string $eventName): bool
    {
        // With an empty list neither call can find a listener. A subclass may answer hasWildcardListeners()
        // from elsewhere, so only this class skips it.
        return isset($this->listeners[$eventName])
            || (($this->wildcards !== [] || static::class !== self::class)
                && (isset($this->wildcards[$eventName]) || $this->hasWildcardListeners($eventName)))
            || ($this->interfaceListeners !== [] && $this->hasInterfaceListeners($eventName));
    }

    /**
     * Determine whether dispatching the given event name is sure to do nothing.
     *
     * The answer leaves the payload out: one that broadcasts is always dispatched, which the caller checks.
     *
     * @internal
     */
    public function ignores(string $eventName): bool
    {
        // Covers every receiver dispatch() would call. Its early return gives up on any wildcard or
        // interface listener; this is asked once for many events, so it matches them against the name.
        return static::class === self::class
            && ! isset($this->listeners[$eventName])
            && ! isset($this->observers[$eventName])
            && ($this->wildcards === [] || ! $this->hasWildcardListeners($eventName))
            && ($this->observerWildcards === [] || ! $this->hasWildcardObservers($eventName))
            && ($this->interfaceListeners === [] || ! $this->hasInterfaceListeners($eventName))
            && ! $this->shouldDeferEvent($eventName);
    }

    /**
     * Determine if the given event has any wildcard listeners.
     */
    public function hasWildcardListeners(string $eventName): bool
    {
        return $this->hasMatchingWildcard($eventName, $this->wildcards);
    }

    /**
     * Determine if the given event has any wildcard observers.
     */
    protected function hasWildcardObservers(string $eventName): bool
    {
        return $this->hasMatchingWildcard($eventName, $this->observerWildcards);
    }

    /**
     * Check for a match without preparing any callbacks.
     *
     * @param array<string, array<int, mixed>> $patterns
     */
    private function hasMatchingWildcard(string $eventName, array $patterns): bool
    {
        // Keep the prefix check inline in both loops. The regex uses /u, so a matching
        // prefix still requires a valid UTF-8 event name.
        foreach ($patterns as $key => $_) {
            $prefix = $this->wildcardPrefixes[$key] ?? null;

            if ($prefix !== null) {
                if (str_starts_with($eventName, $prefix) && mb_check_encoding($eventName, 'UTF-8')) {
                    return true;
                }
            } elseif ($key === '*' || preg_match($this->compiledWildcardPatterns[$key], $eventName) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the event class implements an interface with listeners.
     */
    private function hasInterfaceListeners(string $eventName): bool
    {
        if (! $this->shouldResolveInterfaceListeners($eventName)) {
            return false;
        }

        // The guard only needs a boolean, while resolution keeps class_implements() to preserve Laravel's listener order.
        foreach ($this->interfaceListeners as $interface => $registered) {
            if (is_a($eventName, $interface, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if interface listeners should be resolved for the event.
     *
     * Relies on interface listener keys being classified at registration time.
     *
     * @phpstan-assert-if-true class-string $eventName
     */
    protected function shouldResolveInterfaceListeners(string $eventName): bool
    {
        return $this->interfaceListeners !== [] && class_exists($eventName);
    }

    /**
     * Register an event and payload to be fired later.
     */
    public function push(string $event, mixed $payload = []): void
    {
        CoroutineContext::override($this->pushedEventsContextKey, function (?array $events) use ($event, $payload) {
            $events ??= [];
            $events[$event][] = $payload;

            return $events;
        });
    }

    /**
     * Flush a set of pushed events.
     */
    public function flush(string $event): void
    {
        foreach (CoroutineContext::get($this->pushedEventsContextKey, [])[$event] ?? [] as $payload) {
            $this->dispatch($event, $payload);
        }
    }

    /**
     * Register an event subscriber with the dispatcher.
     *
     * Subscriber registrations persist on the singleton Dispatcher for the worker
     * lifetime; per-request registration races across coroutines.
     */
    #[BootOnly(whenShared: true)]
    public function subscribe(object|string $subscriber): void
    {
        $subscriber = $this->resolveSubscriber($subscriber);

        $events = $subscriber->subscribe($this);

        if (is_array($events)) {
            foreach ($events as $event => $listeners) {
                foreach (Arr::wrap($listeners) as $listener) {
                    if (is_string($listener) && method_exists($subscriber, $listener)) {
                        $this->listen($event, [$subscriber::class, $listener]);

                        continue;
                    }

                    $this->listen($event, $listener);
                }
            }
        }
    }

    /**
     * Resolve the subscriber instance.
     *
     * @return ($subscriber is object ? object : mixed)
     */
    protected function resolveSubscriber(object|string $subscriber): mixed
    {
        if (is_string($subscriber)) {
            return $this->container->make($subscriber);
        }

        return $subscriber;
    }

    /**
     * Fire an event until the first non-null response is returned.
     */
    public function until(object|string $event, mixed $payload = []): mixed
    {
        return $this->dispatch($event, $payload, true);
    }

    /**
     * Fire an event and call the listeners.
     */
    public function dispatch(object|string $event, mixed $payload = [], bool $halt = false): mixed
    {
        // When the given "event" is actually an object, we will assume it is an event
        // object, and use the class as the event name and this event itself as the
        // payload to the handler, which makes object-based events quite simple.
        [$parsedEvent, $parsedPayload] = $this->parseEventAndPayload($event, $payload);

        // Unlike Laravel, marked events skip deferral. Connection lifecycle events use this, since
        // delayed setup or cleanup could act on the connection's next borrower.
        if ($this->shouldDeferEvent($parsedEvent) && ! $event instanceof ShouldNotBeDeferred) {
            CoroutineContext::override($this->deferredEventsContextKey, function (?array $events) use ($event, $payload, $halt) {
                $events = $events ?? [];
                $events[] = [$event, $payload, $halt];

                return $events;
            });

            return null;
        }

        // If the event is not intended to be dispatched unless the current database
        // transaction is successful, we'll register a callback which will handle
        // dispatching this event on the next successful DB transaction commit.
        if (is_object($event)
            && $parsedPayload[0] instanceof ShouldDispatchAfterCommit
            && ! is_null($transactions = $this->resolveTransactionManager())) {
            $transactions->addCallback(function () use ($parsedEvent, $parsedPayload, $halt) {
                $this->invokeListenersAndObservers($parsedEvent, $parsedPayload, $halt);
            });

            return null;
        }

        // A model fires many events with no active listeners. Passive observers still
        // receive them, and a dispatcher subclass may supply listeners of its own.
        if (static::class === self::class
            && ! isset($this->listeners[$parsedEvent])
            && $this->wildcards === []
            && $this->interfaceListeners === []
            && ! (($parsedPayload[0] ?? null) instanceof ShouldBroadcast)) {
            if ($this->observerWildcards !== [] || isset($this->observers[$parsedEvent])) {
                $this->invokeObservers($parsedEvent, $parsedPayload);
            }

            return $halt ? null : [];
        }

        return $this->invokeListenersAndObservers($parsedEvent, $parsedPayload, $halt);
    }

    /**
     * Broadcast an event and call its listeners.
     *
     * @param array<array-key, mixed> $payload
     */
    protected function invokeListeners(string $event, array $payload, bool $halt = false): mixed
    {
        if ($this->shouldBroadcast($payload)) {
            // Broadcasting is a dispatch side effect, not a listener. Broadcast
            // events should be dispatched directly instead of guarded by hasListeners().
            $this->broadcastEvent($payload[0]);
        }

        $responses = [];

        foreach ($this->getListeners($event) as $listener) {
            $response = $listener($event, $payload);

            // If a response is returned from the listener and event halting is enabled
            // we will just return this response, and not call the rest of the event
            // listeners. Otherwise we will add the response on the response list.
            if ($halt && ! is_null($response)) {
                return $response;
            }

            // If a boolean false is returned from a listener, we will stop propagating
            // the event to any further listeners down in the chain, else we keep on
            // looping through the listeners and firing every one in our sequence.
            if ($response === false) {
                break;
            }

            $responses[] = $response;
        }

        return $halt ? null : $responses;
    }

    /**
     * Invoke active listeners followed by passive observers.
     *
     * An ordinary active listener failure remains primary after every observer is
     * attempted. Cancellation from either path stops observation and escapes.
     *
     * @param array<array-key, mixed> $payload
     */
    protected function invokeListenersAndObservers(string $event, array $payload, bool $halt = false): mixed
    {
        try {
            $result = $this->invokeListeners($event, $payload, $halt);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            try {
                $this->invokeObservers($event, $payload);
            } catch (Throwable $observerException) {
                if (Coroutine::causedByCancellation($observerException)) {
                    throw $observerException;
                }

                // An observer failure must not replace the active listener failure.
            }

            throw $exception;
        }

        if (static::class !== self::class || $this->observerWildcards !== [] || isset($this->observers[$event])) {
            $this->invokeObservers($event, $payload);
        }

        return $result;
    }

    /**
     * Invoke passive observers for the event.
     *
     * Observers do not participate in halt or propagation-stop semantics.
     * Every observer is attempted after ordinary failure, their return values are
     * ignored, and the first ordinary failure is rethrown. Cancellation stops the
     * observer sequence immediately.
     *
     * @param array<array-key, mixed> $payload
     */
    protected function invokeObservers(string $event, array $payload): void
    {
        $firstException = null;

        foreach ($this->getObservers($event) as $observer) {
            try {
                $observer($event, $payload);
            } catch (Throwable $exception) {
                if (Coroutine::causedByCancellation($exception)) {
                    throw $exception;
                }

                $firstException ??= $exception;
            }
        }

        if ($firstException !== null) {
            throw $firstException;
        }
    }

    /**
     * Parse the given event and payload and prepare them for dispatching.
     *
     * @return array{string, array<array-key, mixed>}
     */
    protected function parseEventAndPayload(object|string $event, mixed $payload): array
    {
        if (is_object($event)) {
            return [$event::class, [$event]];
        }

        return [$event, Arr::wrap($payload)];
    }

    /**
     * Determine if the payload has a broadcastable event.
     *
     * @param array<array-key, mixed> $payload
     */
    protected function shouldBroadcast(array $payload): bool
    {
        return isset($payload[0])
            && $payload[0] instanceof ShouldBroadcast
            && $this->broadcastWhen($payload[0]);
    }

    /**
     * Check if the event should be broadcasted by the condition.
     */
    protected function broadcastWhen(object $event): bool
    {
        return method_exists($event, 'broadcastWhen')
            ? $event->broadcastWhen()
            : true;
    }

    /**
     * Broadcast the given event class.
     */
    protected function broadcastEvent(ShouldBroadcast $event): void
    {
        $this->container->make(BroadcastFactory::class)->queue($event);
    }

    /**
     * Get all of the listeners for a given event name.
     */
    public function getListeners(string $eventName): array
    {
        if (static::class === self::class && $this->wildcards === [] && $this->interfaceListeners === []) {
            return $this->preparedListeners[$eventName] ?? $this->prepareListeners($eventName);
        }

        $listeners = $this->prepareListeners($eventName);
        $wildcardListeners = $this->getWildcardListeners($eventName);

        if ($wildcardListeners !== []) {
            $listeners = $listeners === [] ? $wildcardListeners : array_merge($listeners, $wildcardListeners);
        }

        return $this->shouldResolveInterfaceListeners($eventName)
            ? $this->addInterfaceListeners($eventName, $listeners)
            : $listeners;
    }

    /**
     * Get the wildcard listeners for the event.
     *
     * @return list<Closure>
     */
    protected function getWildcardListeners(string $eventName): array
    {
        return $this->matchingWildcards($eventName, observers: false);
    }

    /**
     * Collect matching callbacks in registration order.
     *
     * @return list<Closure>
     */
    private function matchingWildcards(string $eventName, bool $observers): array
    {
        $patterns = $observers ? $this->observerWildcards : $this->wildcards;
        $matches = [];

        foreach ($patterns as $key => $_) {
            $prefix = $this->wildcardPrefixes[$key] ?? null;

            if ($prefix !== null) {
                if (! str_starts_with($eventName, $prefix) || ! mb_check_encoding($eventName, 'UTF-8')) {
                    continue;
                }
            } elseif ($key !== '*' && preg_match($this->compiledWildcardPatterns[$key], $eventName) !== 1) {
                continue;
            }

            $callbacks = $observers ? $this->prepareWildcardObservers($key) : $this->prepareWildcardListeners($key);

            if ($matches === []) {
                $matches = $callbacks;
            } else {
                array_push($matches, ...$callbacks);
            }
        }

        return $matches;
    }

    /**
     * Prepare the listeners for a registered wildcard pattern.
     *
     * @return list<Closure>
     */
    protected function prepareWildcardListeners(string $eventName): array
    {
        if (! isset($this->preparedWildcardListeners[$eventName])) {
            $this->preparedWildcardListeners[$eventName] = [];

            foreach ($this->wildcards[$eventName] as $listener) {
                $this->preparedWildcardListeners[$eventName][] = $this->makeListener($listener, true);
            }
        }

        return $this->preparedWildcardListeners[$eventName];
    }

    /**
     * Add the listeners for the event's interfaces to the given array.
     *
     * @param class-string $eventName
     * @param list<Closure> $listeners
     * @return list<Closure>
     */
    protected function addInterfaceListeners(string $eventName, array $listeners = []): array
    {
        foreach (class_implements($eventName) as $interface) {
            if (isset($this->interfaceListeners[$interface])) {
                $callbacks = $this->prepareListeners($interface);

                if ($listeners === []) {
                    $listeners = $callbacks;
                } else {
                    array_push($listeners, ...$callbacks);
                }
            }
        }

        return $listeners;
    }

    /**
     * Prepare the listeners for a given event.
     *
     * @return list<Closure>
     */
    protected function prepareListeners(string $eventName): array
    {
        if (! isset($this->listeners[$eventName])) {
            return [];
        }

        if (! isset($this->preparedListeners[$eventName])) {
            $this->preparedListeners[$eventName] = [];

            foreach ($this->listeners[$eventName] as $listener) {
                $this->preparedListeners[$eventName][] = $this->makeListener($listener);
            }
        }

        return $this->preparedListeners[$eventName];
    }

    /**
     * Get all observers for a given event name.
     *
     * @return list<Closure>
     */
    public function getObservers(string $eventName): array
    {
        if (static::class === self::class && $this->observerWildcards === []) {
            return $this->preparedObservers[$eventName] ?? $this->prepareObservers($eventName);
        }

        $observers = $this->prepareObservers($eventName);
        $wildcardObservers = $this->getWildcardObservers($eventName);

        if ($observers === []) {
            return $wildcardObservers;
        }

        return $wildcardObservers === [] ? $observers : array_merge($observers, $wildcardObservers);
    }

    /**
     * Prepare the observers for a given event.
     *
     * @return list<Closure>
     */
    protected function prepareObservers(string $eventName): array
    {
        if (! isset($this->observers[$eventName])) {
            return [];
        }

        if (! isset($this->preparedObservers[$eventName])) {
            $this->preparedObservers[$eventName] = [];

            foreach ($this->observers[$eventName] as $observer) {
                $this->preparedObservers[$eventName][] = $this->makeObserver($observer);
            }
        }

        return $this->preparedObservers[$eventName];
    }

    /**
     * Get the wildcard observers for the event.
     *
     * @return list<Closure>
     */
    protected function getWildcardObservers(string $eventName): array
    {
        return $this->matchingWildcards($eventName, observers: true);
    }

    /**
     * Prepare the observers for a registered wildcard pattern.
     *
     * @return list<Closure>
     */
    protected function prepareWildcardObservers(string $eventName): array
    {
        if (! isset($this->preparedWildcardObservers[$eventName])) {
            $this->preparedWildcardObservers[$eventName] = [];

            foreach ($this->observerWildcards[$eventName] as $observer) {
                $this->preparedWildcardObservers[$eventName][] = $this->makeObserver($observer);
            }
        }

        return $this->preparedWildcardObservers[$eventName];
    }

    /**
     * Register an event listener with the dispatcher.
     *
     * @param array{class-string|object, string}|callable|string $listener
     */
    public function makeListener(array|callable|string $listener, bool $wildcard = false): Closure
    {
        if (is_string($listener)) {
            return $this->createClassListener($listener, $wildcard);
        }

        if (is_array($listener) && isset($listener[0]) && is_string($listener[0])) {
            return $this->createClassListener($listener, $wildcard);
        }

        return function ($event, $payload) use ($listener, $wildcard) {
            if ($wildcard) {
                // @phpstan-ignore callable.nonCallable (object-method pairs can use dynamic names resolved by __call)
                return $listener($event, $payload);
            }

            // @phpstan-ignore callable.nonCallable (object-method pairs can use dynamic names resolved by __call)
            return $listener(...array_values($payload));
        };
    }

    /**
     * Create a callable for the given observer.
     *
     * Unlike makeListener(), this never consults queue or after-commit logic.
     * Observers are always invoked synchronously and always receive the
     * wildcard-style (string $event, array $payload) arguments.
     *
     * @param array{class-string|object, string}|callable|string $observer
     */
    protected function makeObserver(array|callable|string $observer): Closure
    {
        if (static::class === self::class && is_string($observer)) {
            $observer = $this->parseClassCallable($observer);
        }

        if (is_string($observer) || (is_array($observer) && isset($observer[0]) && is_string($observer[0]))) {
            return function ($event, $payload) use ($observer) {
                [$class, $method] = is_array($observer) ? $observer : $this->parseClassCallable($observer);
                // @phpstan-ignore argument.type (only strings and pairs starting with a class string enter this closure)
                $this->container->make($class)->{$method}($event, $payload);
            };
        }

        // @phpstan-ignore callable.nonCallable (object-method pairs can use dynamic names resolved by __call)
        return fn ($event, $payload) => $observer($event, $payload);
    }

    /**
     * Create a class based listener using the IoC container.
     *
     * @param array{class-string, string}|string $listener
     */
    public function createClassListener(array|string $listener, bool $wildcard = false): Closure
    {
        // EventFake and Telescope inspect the original listener captured by the closure.
        $parsed = static::class === self::class && is_string($listener)
            ? $this->parseClassCallable($listener)
            : null;

        return function ($event, $payload) use ($listener, $wildcard, $parsed) {
            $callable = $this->createClassCallable($parsed ?? $listener);

            return $wildcard ? $callable($event, $payload) : $callable(...array_values($payload));
        };
    }

    /**
     * Create the class based event callable.
     *
     * @param array{class-string, string}|string $listener
     */
    protected function createClassCallable(array|string $listener): callable
    {
        [$class, $method] = is_array($listener)
            ? $listener
            : $this->parseClassCallable($listener);

        if (! method_exists($class, $method)) {
            $method = '__invoke';
        }

        if ($this->handlerShouldBeQueued($class)) {
            return $this->createQueuedHandlerCallable($class, $method);
        }

        $listener = $this->container->make($class);

        if (! method_exists($listener, $method)) {
            throw new Error("Call to undefined method {$class}::{$method}()");
        }

        // @phpstan-ignore return.type (method_exists confirmed the listener method)
        return $this->handlerShouldBeDispatchedAfterDatabaseTransactions($listener)
                && ! in_array($method, ['creating', 'updating', 'saving', 'deleting', 'restoring', 'forceDeleting'])
            ? $this->createCallbackForListenerRunningAfterCommits($listener, $method)
            : [$listener, $method];
    }

    /**
     * Parse the class listener into class and method.
     *
     * @return array{class-string, string}
     */
    protected function parseClassCallable(string $listener): array
    {
        // @phpstan-ignore return.type (a class listener string names a class)
        return Str::parseCallback($listener, 'handle');
    }

    /**
     * Determine if the event handler class should be queued.
     *
     * @param class-string $class
     *
     * @phpstan-assert-if-true class-string<ShouldQueue> $class
     */
    protected function handlerShouldBeQueued(string $class): bool
    {
        return is_a($class, ShouldQueue::class, true);
    }

    /**
     * Create a callable for putting an event handler on the queue.
     *
     * @param class-string $class
     * @return Closure(): void
     */
    protected function createQueuedHandlerCallable(string $class, string $method): Closure
    {
        return function () use ($class, $method): void {
            $arguments = array_map(function ($a) {
                return is_object($a) && ! $a instanceof UnitEnum ? clone $a : $a;
            }, func_get_args());

            if ($this->handlerWantsToBeQueued($class, $arguments)) {
                $this->queueHandler($class, $method, $arguments);
            }
        };
    }

    /**
     * Determine if the given event handler should be dispatched after the open parent database transactions have committed.
     */
    protected function handlerShouldBeDispatchedAfterDatabaseTransactions(mixed $listener): bool
    {
        return (($listener->afterCommit ?? null)
            || $listener instanceof ShouldHandleEventsAfterCommit)
            && $this->resolveTransactionManager();
    }

    /**
     * Create a callable for dispatching a listener after database transactions.
     */
    protected function createCallbackForListenerRunningAfterCommits(mixed $listener, string $method): Closure
    {
        return function () use ($method, $listener) {
            $payload = func_get_args();

            // @phpstan-ignore method.nonObject (the database service provider sets the transaction manager resolver)
            $this->resolveTransactionManager()->addCallback(
                function () use ($listener, $method, $payload) {
                    $listener->{$method}(...$payload);
                }
            );
        };
    }

    /**
     * Determine if the event handler wants to be queued.
     *
     * @param class-string $class
     * @param array<int, mixed> $arguments
     */
    protected function handlerWantsToBeQueued(string $class, array $arguments): bool
    {
        $instance = $this->container->make($class);

        if (method_exists($instance, 'shouldQueue')) {
            // An empty payload leaves hook defaults intact. An explicit null is still an argument.
            return array_key_exists(0, $arguments) ? $instance->shouldQueue($arguments[0]) : $instance->shouldQueue();
        }

        return true;
    }

    /**
     * Queue the handler class.
     *
     * @param class-string $class
     * @param array<int, mixed> $arguments
     */
    protected function queueHandler(string $class, string $method, array $arguments): void
    {
        [$listener, $job] = $this->createListenerAndJob($class, $method, $arguments);

        /** @var ?int $debounceFor */
        $debounceFor = $this->getAttributeValue($listener, DebounceFor::class, 'debounceFor');

        if ($debounceFor !== null && $job->shouldBeUnique) {
            throw new LogicException('A debounced listener cannot also implement ShouldBeUnique.');
        }

        $connectionName = method_exists($listener, 'viaConnection')
            ? (array_key_exists(0, $arguments) ? $listener->viaConnection($arguments[0]) : $listener->viaConnection())
            : $this->getAttributeValue($listener, Connection::class, 'connection');

        if ($connectionName instanceof UnitEnum) {
            $connectionName = (string) enum_value($connectionName);
        }

        $queue = method_exists($listener, 'viaQueue')
            ? (array_key_exists(0, $arguments) ? $listener->viaQueue($arguments[0]) : $listener->viaQueue())
            : $this->getAttributeValue($listener, QueueAttribute::class, 'queue');

        $queue ??= $this->resolveQueueFromQueueRoute($listener);

        if ($queue instanceof UnitEnum) {
            $queue = (string) enum_value($queue);
        }

        $resolvedConnection = $connectionName ?? $this->resolveConnectionFromQueueRoute($listener, $queue);

        if ($job->shouldBeUnique
            && ! (new UniqueLock($this->container->make(Cache::class), $resolvedConnection))->acquireForDispatch($job)) {
            $isUniqueJobSkipped = ($arguments[0] ?? null) instanceof UniqueJobSkipped
                || (($arguments[0] ?? null) === UniqueJobSkipped::class
                    && is_array($arguments[1] ?? null)
                    && ($arguments[1][0] ?? null) instanceof UniqueJobSkipped);

            if (! $isUniqueJobSkipped && $this->hasListeners(UniqueJobSkipped::class)) {
                $this->dispatch(new UniqueJobSkipped($job));
            }

            return;
        }

        $ownsDispatchLocks = $job->shouldBeUnique || $debounceFor !== null;

        try {
            $delay = method_exists($listener, 'withDelay')
                ? (array_key_exists(0, $arguments) ? $listener->withDelay($arguments[0]) : $listener->withDelay())
                : $this->getAttributeValue($listener, Delay::class, 'delay');

            $connection = $this->resolveQueue()->connection($resolvedConnection);

            if ($debounceFor !== null) {
                $debounceLock = new DebounceLock($this->container->make(Cache::class), $resolvedConnection);

                $debounce = $debounceLock->acquireForDispatch(
                    $job,
                    $debounceFor,
                    $debounceLock->getMaxDebounceWait($listener),
                );

                $delay ??= $debounce['maxWaitExceeded'] ? 0 : $debounceFor;
            }

            is_null($delay)
                ? $connection->pushOn($queue, $job)
                : $connection->laterOn($queue, $delay, $job);
        } finally {
            if ($ownsDispatchLocks) {
                DispatchLockContext::release($job);
            }
        }
    }

    /**
     * Create the listener and job for a queued listener.
     *
     * @template TListener of object
     *
     * @param class-string<TListener> $class
     * @param array<int, mixed> $arguments
     * @return array{TListener, CallQueuedListener}
     *
     * @throws ReflectionException
     */
    protected function createListenerAndJob(string $class, string $method, array $arguments): array
    {
        $listener = (new ReflectionClass($class))->newInstanceWithoutConstructor();

        return [$listener, $this->propagateListenerOptions(
            $listener,
            new CallQueuedListener($class, $method, $arguments)
        )];
    }

    /**
     * Propagate listener options to the job.
     */
    protected function propagateListenerOptions(object $listener, CallQueuedListener $job): CallQueuedListener
    {
        return tap($job, function ($job) use ($listener) {
            $data = array_values($job->data);

            if ($listener instanceof ShouldQueueAfterCommit) {
                $job->afterCommit = true;
            } else {
                $job->afterCommit = property_exists($listener, 'afterCommit') ? ($listener->afterCommit ?? null) : null;
            }

            if (isset($listener->viaOutbox)) {
                $job->viaOutbox = $listener->viaOutbox;
            } elseif ($listener instanceof ShouldQueueViaOutbox) {
                $job->viaOutbox = true;
            }

            if (isset($listener->outboxDatabase)) {
                $job->outboxDatabase = $listener->outboxDatabase;
            }

            $job->backoff = method_exists($listener, 'backoff') ? $listener->backoff(...$data) : $this->getAttributeValue($listener, Backoff::class, 'backoff');
            $job->maxExceptions = $this->getAttributeValue($listener, MaxExceptions::class, 'maxExceptions');
            $job->retryUntil = method_exists($listener, 'retryUntil')
                ? $listener->retryUntil(...$data)
                : $this->retryForDeadline($listener);
            $job->shouldBeEncrypted = $listener instanceof ShouldBeEncrypted;
            $job->timeout = $this->getAttributeValue($listener, Timeout::class, 'timeout');
            $job->failOnTimeout = $this->getAttributeValue($listener, FailOnTimeout::class, 'failOnTimeout') ?? false;
            $job->countCrashesAsExceptions = $this->getAttributeValue($listener, CountCrashesAsExceptions::class, 'countCrashesAsExceptions') ?? false;
            $job->deleteWhenMissingModels = $this->getAttributeValue($listener, DeleteWhenMissingModels::class, 'deleteWhenMissingModels') ?? false;
            $job->tries = method_exists($listener, 'tries') ? $listener->tries(...$data) : $this->getAttributeValue($listener, Tries::class, 'tries');
            $job->messageGroup = method_exists($listener, 'messageGroup') ? $listener->messageGroup(...$data) : ($listener->messageGroup ?? null);
            $job->withDeduplicator(
                method_exists($listener, 'deduplicator')
                ? $listener->deduplicator(...$data)
                : (method_exists($listener, 'deduplicationId') ? $listener->deduplicationId(...) : null)
            );

            $job->through(array_merge(
                method_exists($listener, 'middleware') ? $listener->middleware(...$data) : [],
                $listener->middleware ?? []
            ));

            $job->shouldBeUnique = $listener instanceof ShouldBeUnique;
            $job->shouldBeUniqueUntilProcessing = $listener instanceof ShouldBeUniqueUntilProcessing;

            if ($job->shouldBeUnique) {
                $job->uniqueId = method_exists($listener, 'uniqueId')
                    ? $listener->uniqueId(...$data)
                    : ($listener->uniqueId ?? null);

                $job->uniqueFor = method_exists($listener, 'uniqueFor')
                    ? $listener->uniqueFor(...$data)
                    : ($this->getAttributeValue($listener, UniqueFor::class, 'uniqueFor') ?? 0);
            }

            if ($this->getAttributeValue($listener, DebounceFor::class, 'debounceFor') !== null) {
                $job->debounceId = method_exists($listener, 'debounceId')
                    ? $listener->debounceId(...$data)
                    : ($listener->debounceId ?? null);
            }
        });
    }

    /**
     * Remove a set of listeners from the dispatcher.
     *
     * The listener registry persists on the singleton Dispatcher for the
     * worker lifetime; per-request removal races across coroutines and can
     * remove application listeners for other requests.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forget(string $event): void
    {
        if (str_contains($event, '*')) {
            unset(
                $this->wildcards[$event],
                $this->observerWildcards[$event],
                $this->compiledWildcardPatterns[$event],
                $this->wildcardPrefixes[$event],
                $this->preparedWildcardListeners[$event],
                $this->preparedWildcardObservers[$event],
            );
        } else {
            unset(
                $this->listeners[$event],
                $this->observers[$event],
                $this->interfaceListeners[$event],
                $this->preparedListeners[$event],
                $this->preparedObservers[$event],
            );
        }
    }

    /**
     * Forget all events queued via push() in the current coroutine.
     */
    public function forgetPushed(): void
    {
        CoroutineContext::set($this->pushedEventsContextKey, []);
    }

    /**
     * Get the queue implementation from the resolver.
     */
    protected function resolveQueue(): QueueFactory
    {
        return call_user_func($this->queueResolver);
    }

    /**
     * Get the container that owns the queue routes.
     */
    protected function queueRoutesContainer(): ContainerContract
    {
        return $this->container;
    }

    /**
     * Set the queue resolver implementation.
     *
     * The resolver persists on the singleton Dispatcher for the worker lifetime
     * and is consulted whenever a queued listener is dispatched.
     *
     * @param callable(): QueueFactory $resolver
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setQueueResolver(callable $resolver): static
    {
        $this->queueResolver = $resolver;

        return $this;
    }

    /**
     * Get the database transaction manager implementation from the resolver.
     */
    protected function resolveTransactionManager(): ?DatabaseTransactionsManager
    {
        if ($this->transactionManagerResolver === null) {
            return null;
        }

        return call_user_func($this->transactionManagerResolver);
    }

    /**
     * Set the database transaction manager resolver implementation.
     *
     * The resolver persists on the singleton Dispatcher for the worker
     * lifetime and is consulted for every transaction-aware dispatch.
     *
     * @param callable(): ?DatabaseTransactionsManager $resolver
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setTransactionManagerResolver(callable $resolver): static
    {
        $this->transactionManagerResolver = $resolver;

        return $this;
    }

    /**
     * Execute the given callback while deferring events, then dispatch all deferred events.
     */
    public function defer(callable $callback, ?array $events = null): mixed
    {
        $wasDeferring = CoroutineContext::get($this->deferringContextKey, false);
        $previousDeferredEvents = CoroutineContext::get($this->deferredEventsContextKey, []);
        $previousEventsToDefer = CoroutineContext::get($this->eventsToDeferContextKey);

        CoroutineContext::set($this->deferringContextKey, true);
        CoroutineContext::set($this->deferredEventsContextKey, []);
        CoroutineContext::set($this->eventsToDeferContextKey, $events);

        try {
            $result = $callback();

            CoroutineContext::set($this->deferringContextKey, false);

            foreach (CoroutineContext::get($this->deferredEventsContextKey, []) as $args) {
                $this->dispatch(...$args);
            }

            return $result;
        } finally {
            CoroutineContext::set($this->deferringContextKey, $wasDeferring);
            CoroutineContext::set($this->deferredEventsContextKey, $previousDeferredEvents);
            CoroutineContext::set($this->eventsToDeferContextKey, $previousEventsToDefer);
        }
    }

    /**
     * Determine if events are being deferred in the current coroutine.
     */
    public function isDeferring(): bool
    {
        return CoroutineContext::get($this->deferringContextKey, false);
    }

    /**
     * Determine if the given event should be deferred.
     */
    protected function shouldDeferEvent(string $event): bool
    {
        if (! CoroutineContext::get($this->deferringContextKey, false)) {
            return false;
        }

        $eventsToDefer = CoroutineContext::get($this->eventsToDeferContextKey);

        return $eventsToDefer === null || in_array($event, $eventsToDefer);
    }

    /**
     * Get the raw, unprepared listeners.
     *
     * @return array<string, array<int, array{class-string|object, string}|callable|string>>
     */
    public function getRawListeners(): array
    {
        return $this->listeners;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
