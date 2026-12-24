<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Events;

use Closure;
use Hypervel\Events\QueuedClosure;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;

interface Dispatcher
{
    /**
     * Register an event listener with the dispatcher.
     *
     * @param array<array-key, string>|Closure|QueuedClosure|string $events
     * @param null|array{class-string|object, string}|callable|QueuedClosure|string $listener
     */
    #[BootOnly(whenShared: true)]
    public function listen(
        array|Closure|QueuedClosure|string $events,
        array|callable|QueuedClosure|string|null $listener = null
    ): void;

    /**
     * Register a passive event observer.
     *
     * Observers receive dispatched events but are not counted by hasListeners().
     *
     * @param array<array-key, string>|string $events
     * @param array{class-string|object, string}|callable|string $observer
     */
    #[BootOnly(whenShared: true)]
    public function observe(array|string $events, array|callable|string $observer): void;

    /**
     * Determine if a given event has listeners.
     */
    public function hasListeners(string $eventName): bool;

    /**
     * Register an event subscriber with the dispatcher.
     */
    #[BootOnly(whenShared: true)]
    public function subscribe(object|string $subscriber): void;

    /**
     * Dispatch an event until the first non-null response is returned.
     */
    public function until(object|string $event, mixed $payload = []): mixed;

    /**
     * Dispatch an event and call the listeners.
     *
     * @return ($halt is true ? mixed : null|list<mixed>)
     */
    public function dispatch(object|string $event, mixed $payload = [], bool $halt = false): mixed;

    /**
     * Get all of the listeners for a given event name.
     *
     * @return list<Closure>
     */
    public function getListeners(string $eventName): array;

    /**
     * Execute the given callback while deferring events, then dispatch all deferred events.
     *
     * @template TResult
     *
     * @param callable(): TResult $callback
     * @param null|array<array-key, string> $events
     * @return TResult
     */
    public function defer(callable $callback, ?array $events = null): mixed;

    /**
     * Determine if events are being deferred in the current coroutine.
     */
    public function isDeferring(): bool;

    /**
     * Register an event and payload to be fired later.
     */
    public function push(string $event, mixed $payload = []): void;

    /**
     * Flush a set of pushed events.
     */
    public function flush(string $event): void;

    /**
     * Remove a set of listeners from the dispatcher.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forget(string $event): void;

    /**
     * Forget all events queued via push() in the current coroutine.
     */
    public function forgetPushed(): void;
}
