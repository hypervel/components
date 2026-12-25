<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Closure;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Testing\Fakes\EventFake;

use function in_array;

/**
 * @method static Closure createClassListener(array{class-string, string}|string $listener, bool $wildcard = false)
 * @method static TResult defer<TResult>((callable(): TResult) $callback, null|array<array-key, string> $events = null)
 * @method static ($halt is true ? mixed : null|array<int, mixed>) dispatch(object|string $event, mixed $payload = [], bool $halt = false)
 * @method static void flush(string $event)
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static void forget(string $event)
 * @method static void forgetPushed()
 * @method static array<int, Closure> getListeners(string $eventName)
 * @method static array<int, Closure> getObservers(string $eventName)
 * @method static array<string, array<int, null|array{class-string|object, string}|callable|string>> getRawListeners()
 * @method static bool hasListeners(string $eventName)
 * @method static bool hasMacro(string $name)
 * @method static bool hasWildcardListeners(string $eventName)
 * @method static bool isDeferring()
 * @method static void listen(array<array-key, string>|Closure|\Hypervel\Events\QueuedClosure|string $events, null|array{class-string|object, string}|callable|\Hypervel\Events\QueuedClosure|string $listener = null)
 * @method static void macro(string $name, callable $macro)
 * @method static Closure makeListener(array{class-string|object, string}|callable|string $listener, bool $wildcard = false)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static void observe(array<array-key, string>|string $events, array{class-string|object, string}|callable|string $observer)
 * @method static void push(string $event, mixed $payload = [])
 * @method static string|null resolveConnectionFromQueueRoute(object $queueable, null|string|\UnitEnum $queue = null)
 * @method static string|null resolveQueueFromQueueRoute(object $queueable)
 * @method static \Hypervel\Events\Dispatcher setQueueResolver((callable(): \Hypervel\Contracts\Queue\Factory) $resolver)
 * @method static \Hypervel\Events\Dispatcher setTransactionManagerResolver((callable(): ?\Hypervel\Database\DatabaseTransactionsManager) $resolver)
 * @method static void subscribe(object|string $subscriber)
 * @method static mixed until(object|string $event, mixed $payload = [])
 * @method static void assertDispatched(Closure|string $event, null|array<string, mixed>|callable|int $callback = null)
 * @method static void assertDispatchedOnce(string $event)
 * @method static void assertDispatchedTimes(string $event, int $times = 1)
 * @method static void assertListening(string $expectedEvent, array{class-string|object, string}|string $expectedListener)
 * @method static void assertNotDispatched(Closure|string $event, null|array<string, mixed>|callable $callback = null)
 * @method static void assertNothingDispatched()
 * @method static \Hypervel\Support\Collection<int, array<int, mixed>> dispatched(string $event, null|array<string, mixed>|callable $callback = null)
 * @method static array<string, array<int, array<int, mixed>>> dispatchedEvents()
 * @method static \Hypervel\Support\Testing\Fakes\EventFake except(array<array-key, Closure|string>|string $eventsToDispatch)
 * @method static bool hasDispatched(string $event)
 *
 * @see \Hypervel\Events\Dispatcher
 * @see \Hypervel\Support\Testing\Fakes\EventFake
 */
class Event extends Facade
{
    /**
     * Replace the bound instance with a fake.
     *
     * Swaps the resolved facade instance for the worker lifetime.
     *
     * @param array<array-key, Closure|string>|string $eventsToFake
     */
    #[TestsOnly]
    public static function fake(array|string $eventsToFake = []): EventFake
    {
        $actualDispatcher = static::isFake()
            ? static::getFacadeRoot()->dispatcher
            : static::getFacadeRoot();

        return tap(new EventFake($actualDispatcher, $eventsToFake), function ($fake) {
            static::swap($fake);

            Model::setEventDispatcher($fake);
            Cache::refreshEventDispatcher();
        });
    }

    /**
     * Replace the bound instance with a fake that fakes all events except the given events.
     *
     * Swaps the resolved facade instance for the worker lifetime.
     *
     * @param array<array-key, string>|string $eventsToAllow
     */
    #[TestsOnly]
    public static function fakeExcept(array|string $eventsToAllow): EventFake
    {
        return static::fake([
            function ($eventName) use ($eventsToAllow) {
                return ! in_array($eventName, (array) $eventsToAllow);
            },
        ]);
    }

    /**
     * Replace the bound instance with a fake during the given callable's execution.
     *
     * Swaps the resolved facade instance worker-wide until the callable returns.
     *
     * @param array<array-key, Closure|string> $eventsToFake
     */
    #[TestsOnly]
    public static function fakeFor(callable $callable, array $eventsToFake = []): mixed
    {
        $originalDispatcher = static::getFacadeRoot();

        static::fake($eventsToFake);

        try {
            return $callable();
        } finally {
            static::swap($originalDispatcher);

            Model::setEventDispatcher($originalDispatcher);
            Cache::refreshEventDispatcher();
        }
    }

    /**
     * Replace the bound instance with a fake during the given callable's execution.
     *
     * Swaps the resolved facade instance worker-wide until the callable returns.
     *
     * @param array<array-key, string> $eventsToAllow
     */
    #[TestsOnly]
    public static function fakeExceptFor(callable $callable, array $eventsToAllow = []): mixed
    {
        $originalDispatcher = static::getFacadeRoot();

        static::fakeExcept($eventsToAllow);

        try {
            return $callable();
        } finally {
            static::swap($originalDispatcher);

            Model::setEventDispatcher($originalDispatcher);
            Cache::refreshEventDispatcher();
        }
    }

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'events';
    }
}
