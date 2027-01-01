<?php

declare(strict_types=1);

namespace Hypervel\Server\Entry;

use ArgumentCountError;
use Closure;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Events\QueuedClosure;

use function func_num_args;

/**
 * No-op fallback dispatcher used by ServerFactory when no real dispatcher is set.
 */
class EventDispatcher implements Dispatcher
{
    public function listen(array|Closure|QueuedClosure|string $events, array|callable|QueuedClosure|string|null $listener = null): void
    {
    }

    public function observe(array|string $events, array|callable|string $observer): void
    {
    }

    public function hasListeners(string $eventName): bool
    {
        return false;
    }

    public function subscribe(object|string $subscriber): void
    {
    }

    public function dispatchBefore(object|string $event, mixed $payload = []): void
    {
    }

    public function dispatch(object|string $event, mixed $payload = []): void
    {
        if (func_num_args() > 2) {
            throw new ArgumentCountError('Event dispatch no longer accepts a halt flag. Use a before event to control the operation.');
        }
    }

    /**
     * Get all of the listeners for a given event name.
     */
    public function getListeners(string $eventName): array
    {
        return [];
    }

    /**
     * Execute the given callback while deferring events, then dispatch all deferred events.
     */
    public function defer(callable $callback, ?array $events = null): mixed
    {
        return $callback();
    }

    /**
     * Determine if events are being deferred in the current coroutine.
     */
    public function isDeferring(): bool
    {
        return false;
    }

    public function push(string $event, mixed $payload = []): void
    {
    }

    public function flush(string $event): void
    {
    }

    public function forget(string $event): void
    {
    }

    public function forgetPushed(): void
    {
    }
}
