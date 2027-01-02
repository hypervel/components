<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Concerns;

use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Attributes\ObservedBy;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Events\Dispatcher as EventDispatcher;
use Hypervel\Events\NullDispatcher;
use Hypervel\Events\QueuedClosure;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Collection;
use InvalidArgumentException;
use ReflectionClass;

use function array_diff;
use function array_filter;
use function array_merge;
use function array_unique;
use function class_exists;
use function func_get_args;
use function get_parent_class;
use function is_array;
use function is_null;
use function is_object;
use function is_subclass_of;
use function method_exists;

trait HasEvents
{
    /**
     * The event map for the model.
     *
     * Allows for object-based events for native Eloquent events.
     *
     * @var array<string, class-string>
     */
    protected array $dispatchesEvents = [];

    /**
     * User exposed observable events.
     *
     * These are extra user-defined events observers may subscribe to.
     *
     * @var string[]
     */
    protected array $observables = [];

    /**
     * Boot the has event trait for a model.
     */
    public static function bootHasEvents(): void
    {
        static::whenBooted(function () {
            $observers = static::resolveObserveAttributes();

            if (! empty($observers)) {
                static::observe($observers);
            }
        });
    }

    /**
     * Resolve the observe class names from the attributes.
     *
     * @return array<int, class-string>
     */
    public static function resolveObserveAttributes(): array
    {
        $reflectionClass = new ReflectionClass(static::class);

        $isEloquentGrandchild = is_subclass_of(static::class, Model::class)
            && get_parent_class(static::class) !== Model::class;

        return (new Collection($reflectionClass->getAttributes(ObservedBy::class)))
            ->map(fn ($attribute) => $attribute->getArguments())
            ->flatten()
            ->when($isEloquentGrandchild, function (Collection $attributes) {
                // @phpstan-ignore staticMethod.nonObject ($isEloquentGrandchild guarantees parent exists and is Model subclass)
                return (new Collection(get_parent_class(static::class)::resolveObserveAttributes()))
                    ->merge($attributes);
            })
            ->all();
    }

    /**
     * Register observers with the model.
     *
     * Observer listeners are registered on the worker-wide event dispatcher
     * and persist for the worker lifetime; runtime use leaks listeners
     * across every subsequent request.
     *
     * @param array<class-string>|class-string|object $classes
     *
     * @throws InvalidArgumentException
     */
    #[BootOnly]
    public static function observe(object|array|string $classes): void
    {
        $instance = new static;

        foreach (Arr::wrap($classes) as $class) {
            $instance->registerObserver($class);
        }
    }

    /**
     * Register a single observer with the model.
     *
     * Observer listeners persist on the worker-wide event dispatcher for the
     * worker lifetime; runtime use leaks listeners across every subsequent
     * request.
     *
     * @param class-string|object $class
     *
     * @throws InvalidArgumentException
     */
    #[BootOnly]
    protected function registerObserver(object|string $class): void
    {
        $className = $this->resolveObserverClassName($class);

        // When registering a model observer, we will spin through the possible events
        // and determine if this observer has that method. If it does, we will hook
        // it into the model's event system, making it convenient to watch these.
        foreach ($this->getObservableEvents() as $event) {
            if (method_exists($class, $event)) {
                static::registerModelEvent($event, $className . '@' . $event);
            }
        }
    }

    /**
     * Resolve the observer's class name from an object or string.
     *
     * @param class-string|object $class
     * @return class-string
     *
     * @throws InvalidArgumentException
     */
    private function resolveObserverClassName(object|string $class): string
    {
        if (is_object($class)) {
            return $class::class;
        }

        if (class_exists($class)) {
            return $class;
        }

        throw new InvalidArgumentException('Unable to find observer: ' . $class);
    }

    /**
     * Get the observable event names.
     *
     * @return string[]
     */
    public function getObservableEvents(): array
    {
        return array_merge(
            [
                'retrieved', 'creating', 'created', 'updating', 'counterUpdated', 'updated',
                'saving', 'saved', 'restoring', 'restored', 'replicating',
                'trashed', 'deleting', 'deleted', 'forceDeleting', 'forceDeleted',
            ],
            $this->observables
        );
    }

    /**
     * Set the observable event names.
     *
     * @param string[] $observables
     * @return $this
     */
    public function setObservableEvents(array $observables): static
    {
        $this->observables = $observables;

        return $this;
    }

    /**
     * Add an observable event name.
     *
     * @param string|string[] $observables
     */
    public function addObservableEvents(array|string $observables): void
    {
        $this->observables = array_unique(array_merge(
            $this->observables,
            is_array($observables) ? $observables : func_get_args()
        ));
    }

    /**
     * Remove an observable event name.
     *
     * @param string|string[] $observables
     */
    public function removeObservableEvents(array|string $observables): void
    {
        $this->observables = array_diff(
            $this->observables,
            is_array($observables) ? $observables : func_get_args()
        );
    }

    /**
     * Register a model event with the dispatcher.
     *
     * Listener persists on the worker-wide event dispatcher for the worker
     * lifetime; runtime use leaks listeners across every subsequent request.
     *
     * @param array{class-string|object, string}|callable|QueuedClosure|string $callback
     */
    #[BootOnly]
    protected static function registerModelEvent(string $event, array|callable|QueuedClosure|string $callback): void
    {
        if (isset(static::$dispatcher)) {
            $name = static::class;

            static::$dispatcher->listen("eloquent.{$event}: {$name}", $callback);
        }
    }

    /**
     * Fire the given event for the model.
     */
    protected function fireModelEvent(string $event, bool $halt = true): mixed
    {
        if (! isset(static::$dispatcher) || static::eventsDisabled()) {
            return true;
        }

        // First, we will get the proper method to call on the event dispatcher, and then we
        // will attempt to fire a custom, object based event for the given event. If that
        // returns a result we can return that result, or we'll call the string events.
        $method = $halt ? 'until' : 'dispatch';

        $result = $this->filterModelEventResults(
            $this->fireCustomModelEvent($event, $method)
        );

        if ($result === false) {
            return false;
        }

        return ! empty($result) ? $result : static::$dispatcher->{$method}(
            "eloquent.{$event}: " . static::class,
            $this
        );
    }

    /**
     * Determine whether firing the given model event is sure to do nothing.
     *
     * Hydration asks this once for a batch of rows and skips the event for each of them.
     */
    protected function ignoresModelEvent(string $event): bool
    {
        if (! (static::$defaultEventFiring[static::class] ??= static::inheritsModelMethods(['fireModelEvent', 'fireCustomModelEvent', 'filterModelEventResults']))) {
            return false;
        }

        if (! isset(static::$dispatcher)) {
            return true;
        }

        return (! isset($this->dispatchesEvents[$event])
            // The dispatcher broadcasts a payload that is a broadcast event, with or without listeners.
            && ! $this instanceof ShouldBroadcast
            // A fake or another dispatcher records or handles events in its own way.
            && static::$dispatcher instanceof EventDispatcher
            && static::$dispatcher->ignores("eloquent.{$event}: " . static::class))
            // Asked last: it reads coroutine context, and an event nothing listens to never needs the answer.
            || static::eventsDisabled();
    }

    /**
     * Fire a custom model event for the given event.
     *
     * @param 'dispatch'|'until' $method
     */
    protected function fireCustomModelEvent(string $event, string $method): mixed
    {
        if (! isset($this->dispatchesEvents[$event])) {
            return null;
        }

        // @phpstan-ignore method.nonObject (the caller checks that a dispatcher is set), method.nonObject (the caller checks that a dispatcher is set)
        $result = static::$dispatcher->{$method}(new $this->dispatchesEvents[$event]($this));

        if (! is_null($result)) {
            return $result;
        }

        return null;
    }

    /**
     * Filter the model event results.
     */
    protected function filterModelEventResults(mixed $result): mixed
    {
        if (is_array($result)) {
            $result = array_filter($result, fn ($response) => ! is_null($response));
        }

        return $result;
    }

    /**
     * Register a retrieved model event with the dispatcher.
     *
     * Listener persists on the worker-wide event dispatcher for the worker
     * lifetime; runtime use leaks listeners across every subsequent request.
     *
     * @param array{class-string|object, string}|callable|QueuedClosure|string $callback
     */
    #[BootOnly]
    public static function retrieved(array|callable|QueuedClosure|string $callback): void
    {
        static::registerModelEvent('retrieved', $callback);
    }

    /**
     * Register a saving model event with the dispatcher.
     *
     * Listener persists on the worker-wide event dispatcher for the worker
     * lifetime; runtime use leaks listeners across every subsequent request.
     *
     * @param array{class-string|object, string}|callable|QueuedClosure|string $callback
     */
    #[BootOnly]
    public static function saving(array|callable|QueuedClosure|string $callback): void
    {
        static::registerModelEvent('saving', $callback);
    }

    /**
     * Register a saved model event with the dispatcher.
     *
     * Listener persists on the worker-wide event dispatcher for the worker
     * lifetime; runtime use leaks listeners across every subsequent request.
     *
     * @param array{class-string|object, string}|callable|QueuedClosure|string $callback
     */
    #[BootOnly]
    public static function saved(array|callable|QueuedClosure|string $callback): void
    {
        static::registerModelEvent('saved', $callback);
    }

    /**
     * Register an updating model event with the dispatcher.
     *
     * Listener persists on the worker-wide event dispatcher for the worker
     * lifetime; runtime use leaks listeners across every subsequent request.
     *
     * @param array{class-string|object, string}|callable|QueuedClosure|string $callback
     */
    #[BootOnly]
    public static function updating(array|callable|QueuedClosure|string $callback): void
    {
        static::registerModelEvent('updating', $callback);
    }

    /**
     * Runs before updated for instance counter writes. Register at boot because the
     * listener persists across requests for the lifetime of the worker.
     *
     * @param array{class-string|object, string}|callable|QueuedClosure|string $callback
     */
    #[BootOnly]
    public static function counterUpdated(array|callable|QueuedClosure|string $callback): void
    {
        static::registerModelEvent('counterUpdated', $callback);
    }

    /**
     * Register an updated model event with the dispatcher.
     *
     * Listener persists on the worker-wide event dispatcher for the worker
     * lifetime; runtime use leaks listeners across every subsequent request.
     *
     * @param array{class-string|object, string}|callable|QueuedClosure|string $callback
     */
    #[BootOnly]
    public static function updated(array|callable|QueuedClosure|string $callback): void
    {
        static::registerModelEvent('updated', $callback);
    }

    /**
     * Register a creating model event with the dispatcher.
     *
     * Listener persists on the worker-wide event dispatcher for the worker
     * lifetime; runtime use leaks listeners across every subsequent request.
     *
     * @param array{class-string|object, string}|callable|QueuedClosure|string $callback
     */
    #[BootOnly]
    public static function creating(array|callable|QueuedClosure|string $callback): void
    {
        static::registerModelEvent('creating', $callback);
    }

    /**
     * Register a created model event with the dispatcher.
     *
     * Listener persists on the worker-wide event dispatcher for the worker
     * lifetime; runtime use leaks listeners across every subsequent request.
     *
     * @param array{class-string|object, string}|callable|QueuedClosure|string $callback
     */
    #[BootOnly]
    public static function created(array|callable|QueuedClosure|string $callback): void
    {
        static::registerModelEvent('created', $callback);
    }

    /**
     * Register a replicating model event with the dispatcher.
     *
     * Listener persists on the worker-wide event dispatcher for the worker
     * lifetime; runtime use leaks listeners across every subsequent request.
     *
     * @param array{class-string|object, string}|callable|QueuedClosure|string $callback
     */
    #[BootOnly]
    public static function replicating(array|callable|QueuedClosure|string $callback): void
    {
        static::registerModelEvent('replicating', $callback);
    }

    /**
     * Register a deleting model event with the dispatcher.
     *
     * Listener persists on the worker-wide event dispatcher for the worker
     * lifetime; runtime use leaks listeners across every subsequent request.
     *
     * @param array{class-string|object, string}|callable|QueuedClosure|string $callback
     */
    #[BootOnly]
    public static function deleting(array|callable|QueuedClosure|string $callback): void
    {
        static::registerModelEvent('deleting', $callback);
    }

    /**
     * Register a deleted model event with the dispatcher.
     *
     * Listener persists on the worker-wide event dispatcher for the worker
     * lifetime; runtime use leaks listeners across every subsequent request.
     *
     * @param array{class-string|object, string}|callable|QueuedClosure|string $callback
     */
    #[BootOnly]
    public static function deleted(array|callable|QueuedClosure|string $callback): void
    {
        static::registerModelEvent('deleted', $callback);
    }

    /**
     * Remove all the event listeners for the model.
     *
     * Removes listeners from the worker-wide event dispatcher;
     * concurrent coroutines lose model events mid-request.
     */
    #[BootOrTestsOnly]
    public static function flushEventListeners(): void
    {
        if (! isset(static::$dispatcher)) {
            return;
        }

        $instance = new static;

        foreach ($instance->getObservableEvents() as $event) {
            static::$dispatcher->forget("eloquent.{$event}: " . static::class);
        }

        foreach ($instance->dispatchesEvents as $event) {
            static::$dispatcher->forget($event);
        }
    }

    /**
     * Get the event map for the model.
     *
     * @return array<string, class-string>
     */
    public function dispatchesEvents(): array
    {
        return $this->dispatchesEvents;
    }

    /**
     * Get the event dispatcher instance.
     *
     * Inside withoutEvents(), a NullDispatcher suppresses manual dispatch() calls too.
     */
    public static function getEventDispatcher(): ?Dispatcher
    {
        if (static::eventsDisabled() && static::$dispatcher !== null) {
            return new NullDispatcher(static::$dispatcher);
        }

        return static::$dispatcher;
    }

    /**
     * Set the event dispatcher instance.
     *
     * The dispatcher persists in a static property for the worker lifetime
     * and is used by every model event firing across all coroutines.
     */
    #[BootOnly]
    public static function setEventDispatcher(Dispatcher $dispatcher): void
    {
        static::$dispatcher = $dispatcher;
    }

    /**
     * Unset the event dispatcher for models.
     *
     * Clears the worker-wide event dispatcher shared by every coroutine;
     * concurrent model operations will not fire events.
     */
    #[TestsOnly]
    public static function unsetEventDispatcher(): void
    {
        static::$dispatcher = null;
    }

    /**
     * Execute a callback without firing any model events for any model type.
     *
     * Uses Context for coroutine-safe event disabling, ensuring concurrent
     * requests don't interfere with each other's event handling.
     *
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     * @return TReturn
     */
    public static function withoutEvents(callable $callback): mixed
    {
        $wasDisabled = CoroutineContext::get(self::EVENTS_DISABLED_CONTEXT_KEY, false);
        CoroutineContext::set(self::EVENTS_DISABLED_CONTEXT_KEY, true);

        try {
            return $callback();
        } finally {
            CoroutineContext::set(self::EVENTS_DISABLED_CONTEXT_KEY, $wasDisabled);
        }
    }

    /**
     * Determine if model events are currently disabled for this coroutine.
     */
    public static function eventsDisabled(): bool
    {
        return (bool) CoroutineContext::get(self::EVENTS_DISABLED_CONTEXT_KEY, false);
    }
}
