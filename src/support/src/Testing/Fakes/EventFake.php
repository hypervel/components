<?php

declare(strict_types=1);

namespace Hypervel\Support\Testing\Fakes;

use ArgumentCountError;
use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Contracts\Events\ShouldDispatchAfterCommit;
use Hypervel\Events\QueuedClosure;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\ForwardsCalls;
use Hypervel\Support\Traits\ReflectsClosures;
use LogicException;
use PHPUnit\Framework\Assert as PHPUnit;
use ReflectionFunction;

use function array_merge;
use function count;
use function func_num_args;
use function is_int;
use function is_object;
use function is_string;
use function method_exists;
use function print_r;
use function sprintf;

class EventFake implements Fake, DispatcherContract
{
    use ForwardsCalls;
    use MatchesProperties;
    use ReflectsClosures;

    /**
     * The original event dispatcher.
     */
    public DispatcherContract $dispatcher;

    /**
     * The event types that should be intercepted instead of dispatched.
     *
     * @var array<array-key, Closure|string>
     */
    protected array $eventsToFake = [];

    /**
     * The event types that should be dispatched instead of intercepted.
     *
     * @var array<array-key, Closure|string>
     */
    protected array $eventsToDispatch = [];

    /**
     * All of the events that have been intercepted keyed by type.
     *
     * @var array<string, list<list<mixed>>>
     */
    protected array $events = [];

    /**
     * Create a new event fake instance.
     *
     * @param array<array-key, Closure|string>|string $eventsToFake
     */
    public function __construct(DispatcherContract $dispatcher, array|string $eventsToFake = [])
    {
        $this->dispatcher = $dispatcher;

        $this->eventsToFake = Arr::wrap($eventsToFake);
    }

    /**
     * Specify the events that should be dispatched instead of faked.
     *
     * @param array<array-key, Closure|string>|string $eventsToDispatch
     * @return $this
     */
    public function except(array|string $eventsToDispatch): static
    {
        $this->eventsToDispatch = array_merge(
            $this->eventsToDispatch,
            Arr::wrap($eventsToDispatch)
        );

        return $this;
    }

    /**
     * Assert if an event has a listener attached to it.
     *
     * @param array{class-string|object, string}|string $expectedListener
     */
    public function assertListening(string $expectedEvent, array|string $expectedListener): void
    {
        foreach ($this->dispatcher->getListeners($expectedEvent) as $listenerClosure) {
            $actualListener = (new ReflectionFunction($listenerClosure))
                ->getStaticVariables()['listener'];

            $normalizedListener = $expectedListener;

            if (is_string($actualListener) && Str::contains($actualListener, '@')) {
                $actualListener = Str::parseCallback($actualListener);

                if (is_string($expectedListener)) {
                    if (Str::contains($expectedListener, '@')) {
                        $normalizedListener = Str::parseCallback($expectedListener);
                    } else {
                        $normalizedListener = [
                            $expectedListener,
                            method_exists($expectedListener, 'handle') ? 'handle' : '__invoke',
                        ];
                    }
                }
            }

            if ($actualListener === $normalizedListener
                || ($actualListener instanceof Closure
                    && $normalizedListener === Closure::class)) {
                PHPUnit::assertTrue(true); // @phpstan-ignore staticMethod.alreadyNarrowedType (intentional for assertion count)

                return;
            }
        }

        PHPUnit::assertTrue( // @phpstan-ignore staticMethod.impossibleType (intentional test failure)
            false,
            sprintf(
                'Event [%s] does not have the [%s] listener attached to it',
                $expectedEvent,
                print_r($expectedListener, true)
            )
        );
    }

    /**
     * Assert if an event was dispatched based on a truth-test callback.
     *
     * @param null|array<string, mixed>|callable|int $callback
     */
    public function assertDispatched(Closure|string $event, callable|array|int|null $callback = null): void
    {
        if ($event instanceof Closure) {
            [$event, $callback] = [$this->firstClosureParameterType($event), $event];
        }

        if (is_int($callback)) {
            $this->assertDispatchedTimes($event, $callback);
            return;
        }

        PHPUnit::assertTrue(
            $this->dispatched($event, $callback)->isNotEmpty(),
            "The expected [{$event}] event was not dispatched."
        );
    }

    /**
     * Assert if an event was dispatched exactly once.
     */
    public function assertDispatchedOnce(string $event): void
    {
        $this->assertDispatchedTimes($event, 1);
    }

    /**
     * Assert if an event was dispatched a number of times.
     */
    public function assertDispatchedTimes(string $event, int $times = 1): void
    {
        $count = $this->dispatched($event)->count();

        PHPUnit::assertSame(
            $times,
            $count,
            sprintf(
                "The expected [{$event}] event was dispatched {$count} %s instead of {$times} %s.",
                Str::plural('time', $count),
                Str::plural('time', $times)
            )
        );
    }

    /**
     * Determine if an event was dispatched based on a truth-test callback.
     *
     * @param null|array<string, mixed>|callable $callback
     */
    public function assertNotDispatched(Closure|string $event, callable|array|null $callback = null): void
    {
        if ($event instanceof Closure) {
            [$event, $callback] = [$this->firstClosureParameterType($event), $event];
        }

        PHPUnit::assertCount(
            0,
            $this->dispatched($event, $callback),
            "The unexpected [{$event}] event was dispatched."
        );
    }

    /**
     * Assert that no events were dispatched.
     */
    public function assertNothingDispatched(): void
    {
        $count = count(Arr::flatten($this->events));

        $eventNames = (new Collection($this->events))
            ->map(fn ($events, $eventName) => sprintf(
                '%s dispatched %s %s',
                $eventName,
                count($events),
                Str::plural('time', count($events)),
            ))
            ->join("\n- ");

        PHPUnit::assertSame(
            0,
            $count,
            "{$count} unexpected events were dispatched:\n\n- {$eventNames}\n"
        );
    }

    /**
     * Get all of the events matching a truth-test callback.
     *
     * @param null|array<string, mixed>|callable $callback
     * @return Collection<int, list<mixed>>
     */
    public function dispatched(string $event, callable|array|null $callback = null): Collection
    {
        if (! $this->hasDispatched($event)) {
            return new Collection;
        }

        $callback = $this->resolveTruthTest($callback) ?: function () {
            return true;
        };

        return (new Collection($this->events[$event]))->filter(function ($arguments) use ($callback) {
            return $callback(...$arguments);
        });
    }

    /**
     * Determine if the given event has been dispatched.
     */
    public function hasDispatched(string $event): bool
    {
        return isset($this->events[$event]) && ! empty($this->events[$event]);
    }

    /**
     * Register an event listener with the dispatcher.
     *
     * This changes the wrapped dispatcher, which is usually the application's worker-shared dispatcher.
     */
    public function listen(
        array|Closure|QueuedClosure|string $events,
        array|callable|QueuedClosure|string|null $listener = null
    ): void {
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
        if ($this->dispatcher->hasListeners($eventName)) {
            return true;
        }

        if ($this->eventsToFake === []) {
            if ($this->eventsToDispatch === []) {
                return true;
            }

            foreach ($this->eventsToDispatch as $event) {
                if ($event instanceof Closure) {
                    return true;
                }

                if ($event === $eventName) {
                    return false;
                }
            }

            return true;
        }

        foreach ($this->eventsToFake as $event) {
            if ($event instanceof Closure || $event === $eventName) {
                return true;
            }
        }

        return false;
    }

    /**
     * Register an event and payload to be dispatched later.
     */
    public function push(string $event, mixed $payload = []): void
    {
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
    }

    public function dispatch(object|string $event, mixed $payload = []): void
    {
        if (func_num_args() > 2) {
            throw new ArgumentCountError('Event dispatch no longer accepts a halt flag. Use a before event to control the operation.');
        }

        $name = is_object($event) ? $event::class : $event;

        if ($this->shouldFakeEvent($name, $payload)) {
            $this->fakeEvent($event, $name, func_num_args() === 1 ? [$event] : [$event, $payload]);

            return;
        }

        $this->dispatcher->dispatch($event, $payload);
    }

    public function dispatchBefore(object|string $event, mixed $payload = []): void
    {
        if ($event instanceof ShouldDispatchAfterCommit) {
            throw new LogicException('A before event cannot implement ShouldDispatchAfterCommit.');
        }

        $name = is_object($event) ? $event::class : $event;

        if ($this->shouldFakeEvent($name, $payload)) {
            $this->events[$name][] = func_num_args() === 1 ? [$event] : [$event, $payload];

            return;
        }

        $this->dispatcher->dispatchBefore($event, $payload);
    }

    /**
     * Determine if an event should be faked or actually dispatched.
     */
    protected function shouldFakeEvent(string $eventName, mixed $payload): bool
    {
        if ($this->shouldDispatchEvent($eventName, $payload)) {
            return false;
        }

        if (empty($this->eventsToFake)) {
            return true;
        }

        return (new Collection($this->eventsToFake))
            ->contains(function (mixed $event) use ($eventName, $payload): mixed {
                return $event instanceof Closure
                    ? $event($eventName, $payload)
                    : $event === $eventName;
            });
    }

    /**
     * Push the event onto the fake events array immediately or after the next database transaction.
     *
     * @param list<mixed> $arguments
     */
    protected function fakeEvent(object|string $event, string $name, array $arguments): void
    {
        if ($event instanceof ShouldDispatchAfterCommit && Container::getInstance()->bound('db.transactions')) {
            Container::getInstance()->make('db.transactions')
                ->addCallback(fn () => $this->events[$name][] = $arguments);

            return;
        }

        $this->events[$name][] = $arguments;
    }

    /**
     * Determine whether an event should be dispatched or not.
     */
    protected function shouldDispatchEvent(string $eventName, mixed $payload): bool
    {
        if (empty($this->eventsToDispatch)) {
            return false;
        }

        return (new Collection($this->eventsToDispatch))
            ->contains(function (mixed $event) use ($eventName, $payload): mixed {
                return $event instanceof Closure
                    ? $event($eventName, $payload)
                    : $event === $eventName;
            });
    }

    /**
     * Remove a set of listeners from the dispatcher.
     */
    public function forget(string $event): void
    {
    }

    /**
     * Forget all events queued via push() in the current coroutine.
     */
    public function forgetPushed(): void
    {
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
     * Get the events that have been dispatched.
     *
     * @return array<string, list<list<mixed>>>
     */
    public function dispatchedEvents(): array
    {
        return $this->events;
    }

    /**
     * Handle dynamic method calls to the dispatcher.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->forwardCallTo($this->dispatcher, $method, $parameters);
    }
}
