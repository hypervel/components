<?php

declare(strict_types=1);

namespace Hypervel\Events;

use ArgumentCountError;
use Closure;
use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Support\Traits\ForwardsCalls;

use function func_num_args;

class NullDispatcher implements DispatcherContract
{
    use ForwardsCalls;

    /**
     * The underlying event dispatcher instance.
     */
    protected DispatcherContract $dispatcher;

    /**
     * Create a new event dispatcher instance that does not fire.
     */
    public function __construct(DispatcherContract $dispatcher)
    {
        $this->dispatcher = $dispatcher;
    }

    /**
     * Don't fire an event.
     */
    public function dispatch(object|string $event, mixed $payload = []): void
    {
        if (func_num_args() > 2) {
            throw new ArgumentCountError('Event dispatch no longer accepts a halt flag. Use a before event to control the operation.');
        }
    }

    /**
     * Don't register an event and payload to be fired later.
     */
    public function push(string $event, mixed $payload = []): void
    {
    }

    /**
     * Don't dispatch an event.
     */
    public function dispatchBefore(object|string $event, mixed $payload = []): void
    {
    }

    /**
     * Register an event listener with the dispatcher.
     *
     * This changes the wrapped dispatcher, which is usually the application's worker-shared dispatcher.
     */
    public function listen(array|Closure|QueuedClosure|string $events, array|callable|QueuedClosure|string|null $listener = null): void
    {
        $this->dispatcher->listen($events, $listener);
    }

    /**
     * Register a passive event observer with the dispatcher.
     *
     * This changes the wrapped dispatcher, which is usually the application's worker-shared dispatcher.
     */
    public function observe(array|string $events, array|callable|string $observer): void
    {
        $this->dispatcher->observe($events, $observer);
    }

    /**
     * Determine if a given event has listeners.
     */
    public function hasListeners(string $eventName): bool
    {
        return $this->dispatcher->hasListeners($eventName);
    }

    /**
     * Get all of the listeners for a given event name.
     */
    public function getListeners(string $eventName): array
    {
        return $this->dispatcher->getListeners($eventName);
    }

    /**
     * Execute the given callback while deferring events, then dispatch all deferred events.
     */
    public function defer(callable $callback, ?array $events = null): mixed
    {
        return $this->dispatcher->defer($callback, $events);
    }

    /**
     * Determine if events are being deferred in the current coroutine.
     */
    public function isDeferring(): bool
    {
        return $this->dispatcher->isDeferring();
    }

    /**
     * Register an event subscriber with the dispatcher.
     *
     * This changes the wrapped dispatcher, which is usually the application's worker-shared dispatcher.
     */
    public function subscribe(object|string $subscriber): void
    {
        $this->dispatcher->subscribe($subscriber);
    }

    /**
     * Flush a set of pushed events.
     */
    public function flush(string $event): void
    {
        $this->dispatcher->flush($event);
    }

    /**
     * Remove a set of listeners from the dispatcher.
     *
     * This changes the wrapped dispatcher, which is usually the application's worker-shared dispatcher.
     */
    public function forget(string $event): void
    {
        $this->dispatcher->forget($event);
    }

    /**
     * Forget all events queued via push() in the current coroutine.
     */
    public function forgetPushed(): void
    {
        $this->dispatcher->forgetPushed();
    }

    /**
     * Dynamically pass method calls to the underlying dispatcher.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->forwardDecoratedCallTo($this->dispatcher, $method, $parameters);
    }
}
