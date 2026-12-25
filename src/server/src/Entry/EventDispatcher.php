<?php

declare(strict_types=1);

namespace Hypervel\Server\Entry;

use Closure;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Events\QueuedClosure;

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

    public function until(object|string $event, mixed $payload = []): mixed
    {
        return null;
    }

    public function dispatch(object|string $event, mixed $payload = [], bool $halt = false): mixed
    {
        return null;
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
