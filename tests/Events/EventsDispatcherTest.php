<?php

declare(strict_types=1);

namespace Hypervel\Tests\Events\EventsDispatcherTest;

use ArrayObject;
use Closure;
use Error;
use Exception;
use Hypervel\Container\Container;
use Hypervel\Contracts\Events\ShouldDispatchAfterCommit;
use Hypervel\Contracts\Events\ShouldNotBeDeferred;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Database\DatabaseTransactionsManager;
use Hypervel\Events\Dispatcher;
use Hypervel\Events\NullDispatcher;
use Hypervel\Foundation\Events\Dispatchable;
use Hypervel\Tests\Events\Fixtures\CacheInvalidationEvent;
use Hypervel\Tests\Events\Fixtures\ChildListenerEvent;
use Hypervel\Tests\Events\Fixtures\ExampleEvent;
use Hypervel\Tests\Events\Fixtures\InterfaceListenerEvent;
use Hypervel\Tests\Events\Fixtures\ListenerContract;
use Hypervel\Tests\Events\Fixtures\ParentListenerEvent;
use Hypervel\Tests\Events\Fixtures\StringDispatchedInterfaceEvent;
use Hypervel\Tests\Events\Fixtures\UnlistenedEvent;
use Hypervel\Tests\Events\Fixtures\UnlistenedStringEvent;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use RuntimeException;
use Swoole\Coroutine\CanceledException;

use function class_exists;
use function count;
use function is_array;
use function ksort;

class EventsDispatcherTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Each test needs a fresh container to prevent auto-singletoned
        // listener instances from leaking between tests.
        Container::setInstance(new Container);
    }

    public function testBasicEventExecution(): void
    {
        unset($_SERVER['__event.test']);
        $d = new Dispatcher;
        $d->listen('foo', function ($foo) {
            $_SERVER['__event.test'] = $foo;
        });
        $response = $d->dispatch('foo', ['bar']);

        $this->assertEquals([null], $response);
        $this->assertSame('bar', $_SERVER['__event.test']);

        // we can still add listeners after the event has fired
        $d->listen('foo', function ($foo) {
            $_SERVER['__event.test'] .= $foo;
        });

        $d->dispatch('foo', ['bar']);
        $this->assertSame('barbar', $_SERVER['__event.test']);
    }

    public function testDeferEventExecution(): void
    {
        unset($_SERVER['__event.test']);
        $d = new Dispatcher;
        $d->listen('foo', function ($foo) {
            $_SERVER['__event.test'] = $foo;
        });

        $result = $d->defer(function () use ($d) {
            $d->dispatch('foo', ['bar']);
            $this->assertArrayNotHasKey('__event.test', $_SERVER);

            return 'callback_result';
        });

        $this->assertSame('callback_result', $result);
        $this->assertSame('bar', $_SERVER['__event.test']);
    }

    public function testDeferredEventReachesAListenerRegisteredBeforeReplay(): void
    {
        $d = new Dispatcher;
        $received = [];

        $d->defer(function () use ($d, &$received) {
            $this->assertNull($d->dispatch('foo', ['bar']));

            $d->listen('foo', function ($foo) use (&$received) {
                $received[] = $foo;
            });
        });

        $this->assertSame(['bar'], $received);
    }

    public function testDeferMultipleEvents(): void
    {
        $_SERVER['__event.test'] = [];
        $d = new Dispatcher;
        $d->listen('foo', function ($value) {
            $_SERVER['__event.test'][] = $value;
        });
        $d->listen('bar', function ($value) {
            $_SERVER['__event.test'][] = $value;
        });
        $d->defer(function () use ($d) {
            $d->dispatch('foo', ['foo']);
            $d->dispatch('bar', ['bar']);
            $this->assertSame([], $_SERVER['__event.test']);
        });

        $this->assertSame(['foo', 'bar'], $_SERVER['__event.test']);
    }

    public function testDeferNestedEvents(): void
    {
        $_SERVER['__event.test'] = [];
        $d = new Dispatcher;
        $d->listen('foo', function ($foo) {
            $_SERVER['__event.test'][] = $foo;
        });

        $d->defer(function () use ($d) {
            $d->dispatch('foo', ['outer1']);

            $d->defer(function () use ($d) {
                $d->dispatch('foo', ['inner']);
                $this->assertSame([], $_SERVER['__event.test']);
            });

            $this->assertSame(['inner'], $_SERVER['__event.test']);
            $d->dispatch('foo', ['outer2']);
        });

        $this->assertSame(['inner', 'outer1', 'outer2'], $_SERVER['__event.test']);
    }

    public function testDeferSpecificEvents(): void
    {
        $_SERVER['__event.test'] = [];
        $d = new Dispatcher;

        $d->listen('foo', function ($foo) {
            $_SERVER['__event.test'][] = $foo;
        });

        $d->listen('bar', function ($bar) {
            $_SERVER['__event.test'][] = $bar;
        });

        $d->defer(function () use ($d) {
            $d->dispatch('foo', ['deferred']);
            $d->dispatch('bar', ['immediate']);

            $this->assertSame(['immediate'], $_SERVER['__event.test']);
        }, ['foo']);

        $this->assertSame(['immediate', 'deferred'], $_SERVER['__event.test']);
    }

    public function testDeferSpecificNestedEvents(): void
    {
        $_SERVER['__event.test'] = [];
        $d = new Dispatcher;

        $d->listen('foo', function ($foo) {
            $_SERVER['__event.test'][] = $foo;
        });

        $d->listen('bar', function ($bar) {
            $_SERVER['__event.test'][] = $bar;
        });

        $d->defer(function () use ($d) {
            $d->dispatch('foo', ['outer-deferred']);
            $d->dispatch('bar', ['outer-immediate']);

            $this->assertSame(['outer-immediate'], $_SERVER['__event.test']);

            $d->defer(function () use ($d) {
                $d->dispatch('foo', ['inner-deferred']);
                $d->dispatch('bar', ['inner-immediate']);

                $this->assertSame(['outer-immediate', 'inner-immediate'], $_SERVER['__event.test']);
            }, ['foo']);

            $this->assertSame(['outer-immediate', 'inner-immediate', 'inner-deferred'], $_SERVER['__event.test']);
        }, ['foo']);

        $this->assertSame(['outer-immediate', 'inner-immediate', 'inner-deferred', 'outer-deferred'], $_SERVER['__event.test']);
    }

    public function testDeferSpecificObjectEvents(): void
    {
        $_SERVER['__event.test'] = [];
        $d = new Dispatcher;

        $d->listen(DeferTestEvent::class, function () {
            $_SERVER['__event.test'][] = 'DeferTestEvent';
        });

        $d->listen(ImmediateTestEvent::class, function () {
            $_SERVER['__event.test'][] = 'ImmediateTestEvent';
        });

        $d->defer(function () use ($d) {
            $d->dispatch(new DeferTestEvent);
            $d->dispatch(new ImmediateTestEvent);

            $this->assertSame(['ImmediateTestEvent'], $_SERVER['__event.test']);
        }, [DeferTestEvent::class]);

        $this->assertSame(['ImmediateTestEvent', 'DeferTestEvent'], $_SERVER['__event.test']);
    }

    public function testDeferDispatchesEventsThatShouldNotBeDeferredImmediately(): void
    {
        $_SERVER['__event.test'] = [];
        $d = new Dispatcher;

        $d->listen(DeferTestEvent::class, function () {
            $_SERVER['__event.test'][] = 'DeferTestEvent';
        });

        $d->listen(NotDeferredTestEvent::class, function () {
            $_SERVER['__event.test'][] = 'NotDeferredTestEvent';
        });

        $d->defer(function () use ($d) {
            $d->dispatch(new DeferTestEvent);
            $d->dispatch(new NotDeferredTestEvent);

            $this->assertSame(['NotDeferredTestEvent'], $_SERVER['__event.test']);
        });

        $this->assertSame(['NotDeferredTestEvent', 'DeferTestEvent'], $_SERVER['__event.test']);

        $_SERVER['__event.test'] = [];

        $d->defer(function () use ($d) {
            $d->dispatch(new NotDeferredTestEvent);

            $this->assertSame(['NotDeferredTestEvent'], $_SERVER['__event.test']);
        }, [NotDeferredTestEvent::class]);
    }

    public function testHaltingEventExecution(): void
    {
        unset($_SERVER['__event.test']);
        $d = new Dispatcher;
        $d->listen('foo', fn ($foo) => $foo);
        $d->listen('foo', function ($foo) {
            throw new Exception('should not be called');
        });

        $response = $d->dispatch('foo', ['bar'], true);
        $this->assertSame('bar', $response);

        $response = $d->until('foo', ['bar']);
        $this->assertSame('bar', $response);
    }

    public function testResponseWhenNoListenersAreSet(): void
    {
        $d = new Dispatcher;
        $response = $d->dispatch('foo');

        $this->assertSame([], $response);

        $response = $d->dispatch('foo', [], true);
        $this->assertNull($response);
    }

    public function testListenersSuppliedByASubclassRunWhenNoneAreRegistered(): void
    {
        $d = new class extends Dispatcher {
            public function getListeners(string $eventName): array
            {
                return [fn () => 'supplied'];
            }
        };

        $this->assertSame(['supplied'], $d->dispatch('foo'));
    }

    public function testReturningFalseStopsPropagation(): void
    {
        unset($_SERVER['__event.test']);
        $d = new Dispatcher;
        $d->listen('foo', function ($foo) {
            return $foo;
        });

        $d->listen('foo', function ($foo) {
            $_SERVER['__event.test'] = $foo;

            return false;
        });

        $d->listen('foo', function ($foo) {
            throw new Exception('should not be called');
        });

        $response = $d->dispatch('foo', ['bar']);

        $this->assertSame('bar', $_SERVER['__event.test']);
        $this->assertEquals(['bar'], $response);
    }

    public function testReturningFalsyValuesContinuesPropagation(): void
    {
        unset($_SERVER['__event.test']);
        $d = new Dispatcher;
        $d->listen('foo', function () {
            return 0;
        });
        $d->listen('foo', function () {
            return [];
        });
        $d->listen('foo', function () {
            return '';
        });
        $d->listen('foo', function () {
        });

        $response = $d->dispatch('foo', ['bar']);

        $this->assertEquals([0, [], '', null], $response);
    }

    public function testContainerResolutionOfEventHandlersWithDefaultMethods(): void
    {
        $d = new Dispatcher(new Container);
        $d->listen('foo', TestEventListener::class);
        $response = $d->dispatch('foo', ['foo', 'bar']);
        $this->assertEquals(['baz'], $response);
    }

    public function testQueuedEventsAreFired(): void
    {
        unset($_SERVER['__event.test']);
        $d = new Dispatcher;
        $d->listen('update', function ($name) {
            $_SERVER['__event.test'] = $name;
        });
        $d->push('update', ['name' => 'taylor']);
        $d->listen('update', function ($name) {
            $_SERVER['__event.test'] .= '_' . $name;
        });

        $this->assertFalse(isset($_SERVER['__event.test']));
        $d->flush('update');
        $d->listen('update', function ($name) {
            $_SERVER['__event.test'] .= $name;
        });
        $this->assertSame('taylor_taylor', $_SERVER['__event.test']);
    }

    public function testQueuedEventsCanBeForgotten(): void
    {
        $_SERVER['__event.test'] = 'unset';
        $d = new Dispatcher;
        $d->push('update', ['name' => 'taylor']);
        $d->listen('update', function ($name) {
            $_SERVER['__event.test'] = $name;
        });

        $d->forgetPushed();
        $d->flush('update');
        $this->assertSame('unset', $_SERVER['__event.test']);
    }

    public function testMultiplePushedEventsWillGetFlushed(): void
    {
        $_SERVER['__event.test'] = '';
        $d = new Dispatcher;
        $d->push('update', ['name' => 'taylor ']);
        $d->push('update', ['name' => 'otwell']);
        $d->listen('update', function ($name) {
            $_SERVER['__event.test'] .= $name;
        });

        $d->flush('update');
        $this->assertSame('taylor otwell', $_SERVER['__event.test']);
    }

    public function testPushedEventsCanBeFlushedRepeatedly(): void
    {
        $_SERVER['__event.test'] = '';
        $d = new Dispatcher;
        $d->push('update', ['name' => 'taylor']);
        $d->listen('update', function ($name) {
            $_SERVER['__event.test'] .= $name;
        });

        $d->flush('update');
        $d->flush('update');

        $this->assertSame('taylortaylor', $_SERVER['__event.test']);
    }

    public function testPushMethodCanAcceptObjectAsPayload(): void
    {
        unset($_SERVER['__event.test']);
        $d = new Dispatcher;
        $d->push(ExampleEvent::class, $e = new ExampleEvent);
        $d->listen(ExampleEvent::class, function ($payload) {
            $_SERVER['__event.test'] = $payload;
        });

        $d->flush(ExampleEvent::class);

        $this->assertSame($e, $_SERVER['__event.test']);
    }

    public function testFlushStateClearsMacros(): void
    {
        Dispatcher::macro('testMacro', function () {
            return 'test';
        });

        $this->assertTrue(Dispatcher::hasMacro('testMacro'));

        Dispatcher::flushState();

        $this->assertFalse(Dispatcher::hasMacro('testMacro'));
    }

    public function testWildcardListeners(): void
    {
        unset($_SERVER['__event.test']);
        $d = new Dispatcher;
        $d->listen('foo.bar', function () {
            $_SERVER['__event.test'] = 'regular';
        });
        $d->listen('foo.*', function () {
            $_SERVER['__event.test'] = 'wildcard';
        });
        $d->listen('bar.*', function () {
            $_SERVER['__event.test'] = 'nope';
        });

        $response = $d->dispatch('foo.bar');

        $this->assertEquals([null, null], $response);
        $this->assertSame('wildcard', $_SERVER['__event.test']);
    }

    public function testWildcardListenersWithResponses(): void
    {
        unset($_SERVER['__event.test']);
        $d = new Dispatcher;
        $d->listen('foo.bar', function () {
            return 'regular';
        });
        $d->listen('foo.*', function () {
            return 'wildcard';
        });
        $d->listen('bar.*', function () {
            return 'nope';
        });

        $response = $d->dispatch('foo.bar');

        $this->assertEquals(['regular', 'wildcard'], $response);
    }

    public function testWildcardListenersCacheFlushing(): void
    {
        unset($_SERVER['__event.test']);
        $d = new Dispatcher;
        $d->listen('foo.*', function () {
            $_SERVER['__event.test'] = 'cached_wildcard';
        });
        $d->dispatch('foo.bar');
        $this->assertSame('cached_wildcard', $_SERVER['__event.test']);

        $d->listen('foo.*', function () {
            $_SERVER['__event.test'] = 'new_wildcard';
        });
        $d->dispatch('foo.bar');
        $this->assertSame('new_wildcard', $_SERVER['__event.test']);
    }

    public function testListenersCanBeRemoved(): void
    {
        unset($_SERVER['__event.test']);
        $d = new Dispatcher;
        $d->listen('foo', function () {
            $_SERVER['__event.test'] = 'foo';
        });
        $d->forget('foo');
        $d->dispatch('foo');

        $this->assertFalse(isset($_SERVER['__event.test']));
    }

    public function testWildcardListenersCanBeRemoved(): void
    {
        unset($_SERVER['__event.test']);
        $d = new Dispatcher;
        $d->listen('foo.*', function () {
            $_SERVER['__event.test'] = 'foo';
        });
        $d->forget('foo.*');
        $d->dispatch('foo.bar');

        $this->assertFalse(isset($_SERVER['__event.test']));
    }

    public function testWildcardCacheIsClearedWhenListenersAreRemoved(): void
    {
        unset($_SERVER['__event.test']);

        $d = new Dispatcher;
        $d->listen('foo*', function () {
            $_SERVER['__event.test'] = 'foo';
        });
        $d->dispatch('foo');

        $this->assertSame('foo', $_SERVER['__event.test']);

        unset($_SERVER['__event.test']);

        $d->forget('foo*');
        $d->dispatch('foo');

        $this->assertFalse(isset($_SERVER['__event.test']));
    }

    public function testHasWildcardListeners(): void
    {
        $d = new Dispatcher;
        $d->listen('foo', 'listener1');
        $this->assertFalse($d->hasWildcardListeners('foo'));

        $d->listen('foo*', 'listener1');
        $this->assertTrue($d->hasWildcardListeners('foo'));
    }

    public function testWildcardMatchingPreservesEscapingAnchoringCaseAndMultilineSemantics(): void
    {
        $dispatcher = new Dispatcher;
        $dispatcher->listen('foo.*', static function (): void {});
        $dispatcher->listen('hash#*', static function (): void {});

        $this->assertTrue($dispatcher->hasWildcardListeners('foo.bar'));
        $this->assertTrue($dispatcher->hasWildcardListeners("foo.\nbar"));
        $this->assertFalse($dispatcher->hasWildcardListeners("foo.\xFF"));
        $this->assertSame([], $dispatcher->dispatch("foo.\xFF"));
        $this->assertTrue($dispatcher->hasWildcardListeners('hash#event'));
        $this->assertFalse($dispatcher->hasWildcardListeners('fooXbar'));
        $this->assertFalse($dispatcher->hasWildcardListeners('prefix.foo.bar'));
        $this->assertFalse($dispatcher->hasWildcardListeners('Foo.bar'));

        $endAnchoredDispatcher = new Dispatcher;
        $endAnchoredDispatcher->listen('*.bar', static function (): void {});

        $this->assertTrue($endAnchoredDispatcher->hasWildcardListeners('foo.bar'));
        $this->assertFalse($endAnchoredDispatcher->hasWildcardListeners('foo.barbaz'));

        $observed = [];
        $dispatcher->observe('*', static function (string $event) use (&$observed): void {
            $observed[] = $event;
        });
        $dispatcher->dispatch("line\nbreak");

        $this->assertSame(["line\nbreak"], $observed);
    }

    public function testOverlappingWildcardsKeepTheirOwnPreparedListeners(): void
    {
        $dispatcher = new Dispatcher;
        $dispatcher->listen('orders.**', static fn () => 'prefix');
        $dispatcher->listen('*.paid', static fn () => 'suffix');

        $this->assertSame(['prefix', 'suffix'], $dispatcher->dispatch('orders.paid'));
        $this->assertSame(['prefix'], $dispatcher->dispatch('orders.created'));
        $this->assertSame(['suffix'], $dispatcher->dispatch('invoices.paid'));
    }

    public function testCustomWildcardCompilerControlsTrailingStarPatterns(): void
    {
        $dispatcher = new class extends Dispatcher {
            /**
             * Match event names regardless of case.
             */
            protected function compileWildcardPattern(string $pattern): string
            {
                return parent::compileWildcardPattern($pattern) . 'i';
            }
        };
        $dispatcher->listen('orders.*', static fn () => 'matched');

        $this->assertTrue($dispatcher->hasListeners('Orders.paid'));
        $this->assertSame(['matched'], $dispatcher->dispatch('Orders.paid'));
    }

    public function testListenersCanBeFound(): void
    {
        $d = new Dispatcher;
        $this->assertFalse($d->hasListeners('foo'));

        $d->listen('foo', function () {
        });
        $this->assertTrue($d->hasListeners('foo'));
    }

    public function testWildcardListenersCanBeFound(): void
    {
        $d = new Dispatcher;
        $this->assertFalse($d->hasListeners('foo.*'));

        $d->listen('foo.*', function () {
        });
        $this->assertTrue($d->hasListeners('foo.*'));
        $this->assertTrue($d->hasListeners('foo.bar'));
    }

    public function testInterfaceListenersCanBeFoundForConcreteEventClasses(): void
    {
        $d = new Dispatcher;
        $d->listen(SomeEventInterface::class, function () {});

        $this->assertTrue($d->hasListeners(AnotherEvent::class));
        $this->assertNotEmpty($d->getListeners(AnotherEvent::class));
    }

    public function testStringEventWithDifferentCaseFromAnInterfaceOnlyMatchesItsExactName(): void
    {
        $dispatcher = new Dispatcher;
        $dispatcher->listen('countable', static fn () => 'exact');

        $this->assertSame(['exact'], $dispatcher->dispatch('countable'));
        $this->assertFalse($dispatcher->hasListeners(ArrayObject::class));
        $this->assertTrue($dispatcher->ignores(ArrayObject::class));
        $this->assertSame([], $dispatcher->dispatch(new ArrayObject));
    }

    public function testInterfaceListenerLookupAutoloadsEventClasses(): void
    {
        $d = new Dispatcher;
        $d->listen(ListenerContract::class, function () {});

        $this->assertFalse(class_exists(InterfaceListenerEvent::class, false));
        $this->assertTrue($d->hasListeners(InterfaceListenerEvent::class));
        $this->assertTrue(class_exists(InterfaceListenerEvent::class, false));
    }

    public function testStringDispatchedEventClassesResolveInterfaceListenersWhenUnloaded(): void
    {
        $d = new Dispatcher;
        $handled = false;

        $d->listen(ListenerContract::class, function () use (&$handled) {
            $handled = true;
        });

        $this->assertFalse(class_exists(StringDispatchedInterfaceEvent::class, false));

        $d->dispatch(StringDispatchedInterfaceEvent::class);

        $this->assertTrue($handled);
        $this->assertTrue(class_exists(StringDispatchedInterfaceEvent::class, false));
    }

    public function testHasListenersDoesNotAutoloadEventClassesWithoutInterfaceListeners(): void
    {
        $d = new Dispatcher;

        $this->assertFalse(class_exists(UnlistenedEvent::class, false));
        $this->assertFalse($d->hasListeners(UnlistenedEvent::class));
        $this->assertFalse(class_exists(UnlistenedEvent::class, false));
    }

    public function testStringDispatchedEventClassesDoNotAutoloadWithoutInterfaceListeners(): void
    {
        $d = new Dispatcher;

        $this->assertFalse(class_exists(UnlistenedStringEvent::class, false));

        $d->dispatch(UnlistenedStringEvent::class);

        $this->assertFalse(class_exists(UnlistenedStringEvent::class, false));
    }

    public function testHasListenersReflectsInterfaceListenerRegistrationAndRemoval(): void
    {
        $d = new Dispatcher;

        $this->assertFalse($d->hasListeners(CacheInvalidationEvent::class));

        $d->listen(ListenerContract::class, function () {});
        $this->assertTrue($d->hasListeners(CacheInvalidationEvent::class));

        $d->forget(ListenerContract::class);
        $this->assertFalse($d->hasListeners(CacheInvalidationEvent::class));
    }

    public function testParentClassListenersAreNotCountedForChildEventClasses(): void
    {
        $d = new Dispatcher;
        $d->listen(ParentListenerEvent::class, function () {});

        $this->assertFalse($d->hasListeners(ChildListenerEvent::class));
        $this->assertEmpty($d->getListeners(ChildListenerEvent::class));
    }

    public function testCatchAllWildcardIsRoutedThroughObserverPipeline(): void
    {
        $d = new Dispatcher;
        $d->listen('*', function () {});

        // listen('*') is routed through the observer pipeline — fully passive
        $this->assertFalse($d->hasListeners('Foo'));
        $this->assertFalse($d->hasWildcardListeners('Foo'));
        $this->assertEmpty($d->getListeners('Foo'));

        // Adding a real listener makes it true
        $d->listen('Foo', function () {});
        $this->assertTrue($d->hasListeners('Foo'));
    }

    public function testCatchAllWildcardStillReceivesDispatchedEvents(): void
    {
        $d = new Dispatcher;
        $received = false;

        $d->listen('*', function () use (&$received) {
            $received = true;
        });

        $d->dispatch('Foo');
        $this->assertTrue($received);
    }

    public function testListenCatchAllClassStringIsSynchronous(): void
    {
        TestQueueableObserver::$invoked = false;

        $d = new Dispatcher;
        $d->listen('*', TestQueueableObserver::class);
        $d->dispatch('foo');

        $this->assertTrue(TestQueueableObserver::$invoked);
    }

    public function testTargetedWildcardIsNotPassiveForHasListeners(): void
    {
        $d = new Dispatcher;
        $d->listen('App\Events\*', function () {});

        // Targeted wildcard is counted
        $this->assertTrue($d->hasListeners('App\Events\UserCreated'));
        $this->assertTrue($d->hasWildcardListeners('App\Events\UserCreated'));

        // But not for non-matching events
        $this->assertFalse($d->hasListeners('Other\Event'));
    }

    public function testHasListenersReflectsExactListenerRegistrationAndRemoval(): void
    {
        $d = new Dispatcher;

        $this->assertFalse($d->hasListeners('bar'));
        $d->listen('bar', function () {});
        $this->assertTrue($d->hasListeners('bar'));
        $d->forget('bar');
        $this->assertFalse($d->hasListeners('bar'));
    }

    public function testHasListenersReflectsWildcardListenerRegistrationAndRemoval(): void
    {
        $d = new Dispatcher;

        $this->assertFalse($d->hasListeners('ns.event'));
        $d->listen('ns.*', function () {});
        $this->assertTrue($d->hasListeners('ns.event'));
        $d->forget('ns.*');
        $this->assertFalse($d->hasListeners('ns.event'));
    }

    public function testHasListenersAsksADispatcherClassWithItsOwnWildcardCheck(): void
    {
        $d = new class extends Dispatcher {
            public function hasWildcardListeners(string $eventName): bool
            {
                return $eventName === 'ns.event';
            }
        };

        $this->assertTrue($d->hasListeners('ns.event'));
        $this->assertFalse($d->hasListeners('ns.other'));
    }

    public function testHasListenersChecksEachEventNameIndependently(): void
    {
        $d = new Dispatcher;
        $d->listen('app.*', function () {});
        $d->listen('exists', function () {});

        $this->assertTrue($d->hasListeners('app.started'));
        $this->assertTrue($d->hasListeners('app.stopped'));
        $this->assertTrue($d->hasListeners('exists'));
        $this->assertFalse($d->hasListeners('does_not_exist'));
    }

    public function testEventPassedFirstToWildcards(): void
    {
        $d = new Dispatcher;
        $d->listen('foo.*', function ($event, $data) {
            $this->assertSame('foo.bar', $event);
            $this->assertEquals(['first', 'second'], $data);
        });
        $d->dispatch('foo.bar', ['first', 'second']);

        $d = new Dispatcher;
        $d->listen('foo.bar', function ($first, $second) {
            $this->assertSame('first', $first);
            $this->assertSame('second', $second);
        });
        $d->dispatch('foo.bar', ['first', 'second']);
    }

    public function testClassesWork(): void
    {
        unset($_SERVER['__event.test']);
        $d = new Dispatcher;
        $d->listen(ExampleEvent::class, function () {
            $_SERVER['__event.test'] = 'baz';
        });
        $d->dispatch(new ExampleEvent);

        $this->assertSame('baz', $_SERVER['__event.test']);
    }

    public function testClassesWorkWithAnonymousListeners(): void
    {
        unset($_SERVER['__event.test']);
        $d = new Dispatcher;
        $d->listen(function (ExampleEvent $event) {
            $_SERVER['__event.test'] = 'qux';
        });
        $d->dispatch(new ExampleEvent);

        $this->assertSame('qux', $_SERVER['__event.test']);
    }

    public function testEventClassesArePayload(): void
    {
        unset($_SERVER['__event.test']);
        $d = new Dispatcher;
        $d->listen(ExampleEvent::class, function ($payload) {
            $_SERVER['__event.test'] = $payload;
        });
        $d->dispatch($e = new ExampleEvent, ['foo']);

        $this->assertSame($e, $_SERVER['__event.test']);
    }

    public function testInterfacesWork(): void
    {
        unset($_SERVER['__event.test']);
        $d = new Dispatcher;
        $d->listen(SomeEventInterface::class, function () {
            $_SERVER['__event.test'] = 'bar';
        });
        $d->dispatch(new AnotherEvent);

        $this->assertSame('bar', $_SERVER['__event.test']);
    }

    public function testBothClassesAndInterfacesWork(): void
    {
        unset($_SERVER['__event.test']);
        $_SERVER['__event.test'] = [];
        $d = new Dispatcher;
        $d->listen(AnotherEvent::class, function ($p) {
            $_SERVER['__event.test'][] = $p;
            $_SERVER['__event.test1'] = 'fooo';
        });
        $d->listen(SomeEventInterface::class, function ($p) {
            $_SERVER['__event.test'][] = $p;
            $_SERVER['__event.test2'] = 'baar';
        });
        $d->dispatch($e = new AnotherEvent, ['foo']);

        $this->assertSame($e, $_SERVER['__event.test'][0]);
        $this->assertSame($e, $_SERVER['__event.test'][1]);
        $this->assertSame('fooo', $_SERVER['__event.test1']);
        $this->assertSame('baar', $_SERVER['__event.test2']);

        unset($_SERVER['__event.test1'], $_SERVER['__event.test2']);
    }

    public function testNestedEvent(): void
    {
        $_SERVER['__event.test'] = [];
        $d = new Dispatcher;

        $d->listen('event', function () use ($d) {
            $d->listen('event', function () {
                $_SERVER['__event.test'][] = 'fired 1';
            });
            $d->listen('event', function () {
                $_SERVER['__event.test'][] = 'fired 2';
            });
        });

        $d->dispatch('event');
        $this->assertSame([], $_SERVER['__event.test']);
        $d->dispatch('event');
        $this->assertEquals(['fired 1', 'fired 2'], $_SERVER['__event.test']);
    }

    public function testDuplicateListenersWillFire(): void
    {
        $d = new Dispatcher;
        $d->listen('event', TestListener::class);
        $d->listen('event', TestListener::class);
        $d->listen('event', TestListener::class . '@handle');
        $d->listen('event', TestListener::class . '@handle');
        $d->dispatch('event');

        $this->assertEquals(4, TestListener::$counter);
        TestListener::$counter = 0;
    }

    public function testGetListeners(): void
    {
        $d = new Dispatcher;
        $d->listen(ExampleEvent::class, 'Listener1');
        $d->listen(ExampleEvent::class, 'Listener2');
        $listeners = $d->getListeners(ExampleEvent::class);
        $this->assertCount(2, $listeners);

        $d->listen(ExampleEvent::class, 'Listener3');
        $listeners = $d->getListeners(ExampleEvent::class);
        $this->assertCount(3, $listeners);
    }

    public function testRegisteredHandlerBucketsArePreparedLazilyOnceAndReused(): void
    {
        $dispatcher = new PreparationCountingDispatcher;
        $dispatcher->listen('exact.event', static function (): void {});
        $dispatcher->listen('orders.*', static function (): void {});
        $dispatcher->listen(SomeEventInterface::class, static function (): void {});
        $dispatcher->observe('exact.observer', static function (): void {});
        $dispatcher->observe('metrics.*', static function (): void {});

        $this->assertSame(0, $dispatcher->listenerPreparationCount);
        $this->assertSame(0, $dispatcher->observerPreparationCount);

        $exactListeners = $dispatcher->getListeners('exact.event');
        $this->assertSame($exactListeners, $dispatcher->getListeners('exact.event'));
        $firstWildcardListeners = $dispatcher->getListeners('orders.created');
        $secondWildcardListeners = $dispatcher->getListeners('orders.shipped');
        $this->assertSame($firstWildcardListeners[0], $secondWildcardListeners[0]);
        $interfaceListeners = $dispatcher->getListeners(AnotherEvent::class);
        $this->assertSame($interfaceListeners, $dispatcher->getListeners(AnotherEvent::class));

        $exactObservers = $dispatcher->getObservers('exact.observer');
        $this->assertSame($exactObservers, $dispatcher->getObservers('exact.observer'));
        $firstWildcardObservers = $dispatcher->getObservers('metrics.first');
        $secondWildcardObservers = $dispatcher->getObservers('metrics.second');
        $this->assertSame($firstWildcardObservers[0], $secondWildcardObservers[0]);

        $this->assertSame(3, $dispatcher->listenerPreparationCount);
        $this->assertSame(2, $dispatcher->observerPreparationCount);
    }

    public function testPreparedClassListenersAndObserversResolveTheCurrentInstance(): void
    {
        $container = new Container;
        $dispatcher = new Dispatcher($container);
        $first = new class {
            public int $calls = 0;

            /**
             * Record each invocation.
             */
            public function handle(): void
            {
                ++$this->calls;
            }
        };
        $second = clone $first;
        $dispatcher->listen('order', $first::class);
        $dispatcher->observe('order', $first::class);

        $container->instance($first::class, $first);
        $dispatcher->dispatch('order');
        $container->instance($first::class, $second);
        $dispatcher->dispatch('order');

        $this->assertSame(2, $first->calls);
        $this->assertSame(2, $second->calls);
    }

    public function testCustomClassParsingRunsOnEachListenerAndObserverInvocation(): void
    {
        $dispatcher = new class extends Dispatcher {
            public array $parsed = [];

            /**
             * Record the class strings passed to the parser.
             */
            protected function parseClassCallable(string $listener): array
            {
                $this->parsed[] = $listener;

                return [TestEventListener::class, 'handle'];
            }
        };
        $dispatcher->listen('order', 'active');
        $dispatcher->observe('order', 'passive');

        $dispatcher->dispatch('order', ['foo', 'bar']);
        $dispatcher->dispatch('order', ['foo', 'bar']);

        $this->assertSame(['active', 'passive', 'active', 'passive'], $dispatcher->parsed);
    }

    public function testListenersAndObserversRetainTheirResolutionOrder(): void
    {
        $dispatcher = new Dispatcher;
        $order = [];
        $dispatcher->listen(AnotherEvent::class, static function () use (&$order): void {
            $order[] = 'exact-listener';
        });
        $dispatcher->listen(__NAMESPACE__ . '\*', static function () use (&$order): void {
            $order[] = 'wildcard-listener';
        });
        $dispatcher->listen(SomeEventInterface::class, static function () use (&$order): void {
            $order[] = 'interface-listener';
        });
        $dispatcher->observe(AnotherEvent::class, static function () use (&$order): void {
            $order[] = 'exact-observer';
        });
        $dispatcher->observe(__NAMESPACE__ . '\*', static function () use (&$order): void {
            $order[] = 'wildcard-observer';
        });

        $dispatcher->dispatch(new AnotherEvent);

        $this->assertSame([
            'exact-listener',
            'wildcard-listener',
            'interface-listener',
            'exact-observer',
            'wildcard-observer',
        ], $order);
    }

    public function testInterfaceListenersFollowDirectImplementsClauseOrder(): void
    {
        $dispatcher = new Dispatcher;
        $order = [];
        $dispatcher->listen(SecondOrderedEventInterface::class, static function () use (&$order): void {
            $order[] = 'second';
        });
        $dispatcher->listen(FirstOrderedEventInterface::class, static function () use (&$order): void {
            $order[] = 'first';
        });

        $dispatcher->dispatch(new OrderedInterfaceEvent);

        $this->assertSame(['first', 'second'], $order);
    }

    public function testRuntimeEventNamesDoNotGrowDispatcherState(): void
    {
        $dispatcher = new Dispatcher;
        $dispatcher->listen('fixed.event', static function (): void {});
        $dispatcher->listen('dynamic.*', static function (): void {});
        $dispatcher->listen(SomeEventInterface::class, static function (): void {});
        $dispatcher->observe('fixed.observer', static function (): void {});
        $dispatcher->observe('observed.*', static function (): void {});

        $dispatcher->getListeners('fixed.event');
        $dispatcher->getListeners('dynamic.warm');
        $dispatcher->getListeners(AnotherEvent::class);
        $dispatcher->getObservers('fixed.observer');
        $dispatcher->getObservers('observed.warm');

        $state = $this->arrayPropertyEntryCounts($dispatcher);

        for ($index = 0; $index < 200; ++$index) {
            $dispatcher->hasListeners("dynamic.{$index}");
            $dispatcher->getListeners("dynamic.{$index}");
            $dispatcher->getListeners("unmatched.{$index}");
            $dispatcher->getListeners("Dynamic\\Missing\\Event{$index}");
            $dispatcher->dispatch("dynamic.{$index}");
            $dispatcher->dispatch("observed.{$index}");
        }

        $this->assertSame($state, $this->arrayPropertyEntryCounts($dispatcher));
    }

    public function testListenersObjectsCreationOrder(): void
    {
        $_SERVER['__event.test'] = [];
        $d = new Dispatcher;
        $d->listen(TestEvent::class, TestListener1::class);
        $d->listen(TestEvent::class, TestListener2::class);
        $d->listen(TestEvent::class, TestListener3::class);

        // Attaching events does not make any objects.
        $this->assertSame([], $_SERVER['__event.test']);

        $d->dispatch(TestEvent::class);

        // Dispatching event does not make an object of the event class.
        $this->assertEquals([
            'cons-1',
            'handle-1',
            'cons-2',
            'handle-2',
            'cons-3',
            'handle-3',
        ], $_SERVER['__event.test']);

        $d->dispatch(TestEvent::class);

        // Listener objects are auto-singletoned by Hypervel's container for Swoole
        // performance. On second dispatch, cached instances are reused — constructors
        // are NOT called again, only handle methods.
        $this->assertEquals([
            'cons-1',
            'handle-1',
            'cons-2',
            'handle-2',
            'cons-3',
            'handle-3',
            'handle-1',
            'handle-2',
            'handle-3',
        ], $_SERVER['__event.test']);

        unset($_SERVER['__event.test']);
    }

    public function testListenerObjectCreationIsLazy(): void
    {
        $d = new Dispatcher;
        $d->listen(TestEvent::class, TestListener1::class);
        $d->listen(TestEvent::class, TestListener2Falser::class);
        $d->listen(TestEvent::class, TestListener3::class);
        $d->listen(ExampleEvent::class, TestListener2::class);

        $_SERVER['__event.test'] = [];
        $d->dispatch(ExampleEvent::class);

        // It only resolves relevant listeners not all.
        $this->assertEquals(['cons-2', 'handle-2'], $_SERVER['__event.test']);

        $_SERVER['__event.test'] = [];
        $d->dispatch(TestEvent::class);

        $this->assertEquals([
            'cons-1',
            'handle-1',
            'cons-2-falser',
            'handle-2-falser',
        ], $_SERVER['__event.test']);

        unset($_SERVER['__event.test']);

        // Halting dispatch stops after first listener returns a non-null value.
        // TestListener1 was already auto-singletoned above, so only handle runs.
        $d = new Dispatcher;
        $d->listen(TestEvent::class, TestListener1::class);
        $d->listen(TestEvent::class, TestListener2Falser::class);
        $d->listen(TestEvent::class, TestListener3::class);

        $_SERVER['__event.test'] = [];
        $d->dispatch(TestEvent::class, halt: true);

        $this->assertEquals([
            'handle-1',
        ], $_SERVER['__event.test']);

        unset($_SERVER['__event.test']);
    }

    public function testInvokeIsCalled(): void
    {
        // Only "handle" is called when both "handle" and "__invoke" exist on listener.
        $_SERVER['__event.test'] = [];
        $d = new Dispatcher;
        $d->listen('myEvent', TestListenerInvokeyHandler::class);
        $d->dispatch('myEvent');
        $this->assertEquals(['__construct', 'handle'], $_SERVER['__event.test']);

        // "__invoke" is called when there is no handle.
        // TestListenerInvokeyHandler was auto-singletoned above — no constructor on reuse.
        // TestListenerInvokey is new — constructor runs.
        $_SERVER['__event.test'] = [];
        $d = new Dispatcher;
        $d->listen('myEvent', TestListenerInvokey::class);
        $d->listen('myEvent', TestListenerInvokeyHandler::class);
        $d->dispatch('myEvent', 'somePayload');
        $this->assertEquals(['__construct', '__invoke_somePayload'], $_SERVER['__event.test']);

        // It falls back to __invoke if the referenced method is not found.
        // TestListenerInvokey was auto-singletoned above — no constructor on reuse.
        $_SERVER['__event.test'] = [];
        $d = new Dispatcher;
        $d->listen('myEvent', [TestListenerInvokey::class, 'someAbsentMethod']);
        $d->dispatch('myEvent', 'somePayload');
        $this->assertEquals(['__invoke_somePayload'], $_SERVER['__event.test']);

        // It throws an "Error" when there is no method to be called.
        $d = new Dispatcher;
        $d->listen('myEvent', TestListenerLean::class);

        $this->expectException(Error::class);
        $this->expectExceptionMessageIs('Call to undefined method ' . TestListenerLean::class . '::__invoke()');

        $d->dispatch('myEvent', 'somePayload');

        unset($_SERVER['__event.test']);
    }

    public function testIgnoresAnEventThatNothingCanReceive(): void
    {
        $events = new Dispatcher;
        $events->listen('bar', function () {});
        $events->observe('baz', function () {});
        $events->listen('heard.*', function () {});
        $events->observe('watched.*', function () {});
        $events->listen(SomeEventInterface::class, function () {});

        $this->assertTrue($events->ignores('foo'));
        $this->assertTrue($events->ignores(TestEvent::class));
        $this->assertFalse($events->ignores('bar'));
        $this->assertFalse($events->ignores('baz'));
        $this->assertFalse($events->ignores('heard.once'));
        $this->assertFalse($events->ignores('watched.once'));
        $this->assertFalse($events->ignores(AnotherEvent::class));
        $this->assertTrue($events->defer(fn () => $events->ignores('foo'), ['bar']));
        $this->assertFalse($events->defer(fn () => $events->ignores('foo')));
        $this->assertFalse((new PreparationCountingDispatcher)->ignores('foo'));
    }

    public function testIgnoresNoEventWhileACatchAllListenerIsRegistered(): void
    {
        $events = new Dispatcher;
        $events->listen('*', function () {});

        $this->assertFalse($events->ignores('foo'));
    }

    public function testObserverDoesNotCountAsListener(): void
    {
        $d = new Dispatcher;
        $d->observe('foo', function ($event, $payload) {});

        $this->assertFalse($d->hasListeners('foo'));

        $d->listen('foo', function () {});
        $this->assertTrue($d->hasListeners('foo'));
    }

    public function testObserverReceivesDispatchedEvents(): void
    {
        $d = new Dispatcher;
        $receivedEvent = null;
        $receivedPayload = null;

        $d->observe('foo', function ($event, $payload) use (&$receivedEvent, &$receivedPayload) {
            $receivedEvent = $event;
            $receivedPayload = $payload;
        });

        $d->dispatch('foo', ['bar']);

        $this->assertSame('foo', $receivedEvent);
        $this->assertSame(['bar'], $receivedPayload);
    }

    public function testWildcardObserverDoesNotCountAsListener(): void
    {
        $d = new Dispatcher;
        $d->observe('composing:*', function ($event, $payload) {});

        $this->assertFalse($d->hasListeners('composing: welcome'));
        $this->assertFalse($d->hasWildcardListeners('composing: welcome'));
    }

    public function testWildcardObserverReceivesMatchingEvents(): void
    {
        $d = new Dispatcher;
        $received = [];

        $d->observe('composing:*', function ($event, $payload) use (&$received) {
            $received[] = $event;
        });

        $d->dispatch('composing: welcome');
        $d->dispatch('composing: dashboard');
        $d->dispatch('other.event');

        $this->assertSame(['composing: welcome', 'composing: dashboard'], $received);
    }

    public function testCatchAllObserverReceivesAllEvents(): void
    {
        $d = new Dispatcher;
        $received = [];

        $d->observe('*', function ($event, $payload) use (&$received) {
            $received[] = $event;
        });

        $d->dispatch('foo');
        $d->dispatch('bar');

        $this->assertSame(['foo', 'bar'], $received);
        $this->assertFalse($d->hasListeners('foo'));
    }

    public function testThrowingCatchAllListenerDoesNotSuppressLaterCatchAllObserver(): void
    {
        $dispatcher = new Dispatcher;
        $observerFailure = new RuntimeException('Observer failed.');
        $order = [];

        $dispatcher->listen('*', function () use (&$order, $observerFailure): void {
            $order[] = 'listen:*';

            throw $observerFailure;
        });
        $dispatcher->observe('*', function () use (&$order): void {
            $order[] = 'observe:*';
        });

        $thrown = null;

        try {
            $dispatcher->dispatch('foo');
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        $this->assertSame(['listen:*', 'observe:*'], $order);
        $this->assertSame($observerFailure, $thrown);
    }

    public function testObserverRunsAfterActiveListenersHalt(): void
    {
        $d = new Dispatcher;
        $observerInvoked = false;

        $d->listen('foo', fn () => 'halted');
        $d->observe('foo', function () use (&$observerInvoked) {
            $observerInvoked = true;
        });

        $result = $d->until('foo');

        $this->assertSame('halted', $result);
        $this->assertTrue($observerInvoked);
    }

    public function testObserverRunsAfterActiveListenerReturnsFalse(): void
    {
        $d = new Dispatcher;
        $secondListenerInvoked = false;
        $observerInvoked = false;

        $d->listen('foo', fn () => false);
        $d->listen('foo', function () use (&$secondListenerInvoked) {
            $secondListenerInvoked = true;
        });
        $d->observe('foo', function () use (&$observerInvoked) {
            $observerInvoked = true;
        });

        $d->dispatch('foo');

        $this->assertFalse($secondListenerInvoked);
        $this->assertTrue($observerInvoked);
    }

    public function testObserverRunsWhenActiveListenerThrows(): void
    {
        $dispatcher = new Dispatcher;
        $listenerFailure = new RuntimeException('Listener failed.');
        $observerInvoked = false;

        $dispatcher->listen('foo', fn () => throw $listenerFailure);
        $dispatcher->observe('foo', function () use (&$observerInvoked): void {
            $observerInvoked = true;
        });

        $thrown = null;

        try {
            $dispatcher->dispatch('foo');
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        $this->assertSame($listenerFailure, $thrown);
        $this->assertTrue($observerInvoked);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testListenerCancellationSkipsObservers(bool $cleanupThrows): void
    {
        $dispatcher = new Dispatcher;
        $cancellation = new CanceledException('canceled');
        $failure = $cleanupThrows ? new RuntimeException('Cleanup failed.', previous: $cancellation) : $cancellation;
        $observerInvoked = false;

        $dispatcher->listen('foo', fn () => throw $failure);
        $dispatcher->observe('foo', function () use (&$observerInvoked): void {
            $observerInvoked = true;
        });

        try {
            $dispatcher->dispatch('foo');
            $this->fail('Expected listener cancellation to escape.');
        } catch (Exception $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertFalse($observerInvoked);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testObserverCancellationSupersedesEarlierFailuresAndStopsLaterObservers(bool $cleanupThrows): void
    {
        $dispatcher = new Dispatcher;
        $cancellation = new CanceledException('canceled');
        $failure = $cleanupThrows ? new RuntimeException('Cleanup failed.', previous: $cancellation) : $cancellation;
        $order = [];

        $dispatcher->listen('foo', function () use (&$order): void {
            $order[] = 'listener';

            throw new RuntimeException('listener failed');
        });
        $dispatcher->observe('foo', function () use (&$order): void {
            $order[] = 'first observer';

            throw new RuntimeException('observer failed');
        });
        $dispatcher->observe('foo', function () use (&$order, $failure): void {
            $order[] = 'cancelling observer';

            throw $failure;
        });
        $dispatcher->observe('foo', function () use (&$order): void {
            $order[] = 'later observer';
        });

        try {
            $dispatcher->dispatch('foo');
            $this->fail('Expected observer cancellation to escape.');
        } catch (Exception $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(['listener', 'first observer', 'cancelling observer'], $order);
    }

    public function testIndependentChildCancellationKeepsOrdinaryObserverFailureRules(): void
    {
        $dispatcher = new Dispatcher;
        $listenerFailure = new ChildCancellationException(previous: new CanceledException);
        $observerFailure = new ChildCancellationException(previous: new CanceledException);
        $order = [];
        $dispatcher->listen('foo', static fn () => throw $listenerFailure);
        $dispatcher->observe('foo', static function () use (&$order, $observerFailure): never {
            $order[] = 'first';
            throw $observerFailure;
        });
        $dispatcher->observe('foo', static function () use (&$order): void {
            $order[] = 'second';
        });

        try {
            $dispatcher->dispatch('foo');
            $this->fail('Expected the original listener failure.');
        } catch (ChildCancellationException $exception) {
            $this->assertSame($listenerFailure, $exception);
        }

        $this->assertSame(['first', 'second'], $order);
    }

    public function testLaterObserverRunsWhenEarlierObserverThrows(): void
    {
        $dispatcher = new Dispatcher;
        $observerFailure = new RuntimeException('Observer failed.');
        $order = [];

        $dispatcher->observe('foo', function () use (&$order, $observerFailure): void {
            $order[] = 'first';

            throw $observerFailure;
        });
        $dispatcher->observe('foo', function () use (&$order): void {
            $order[] = 'second';
        });

        $thrown = null;

        try {
            $dispatcher->dispatch('foo');
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        $this->assertSame(['first', 'second'], $order);
        $this->assertSame($observerFailure, $thrown);
    }

    public function testActiveListenerFailureRemainsPrimaryWhenObserverAlsoThrows(): void
    {
        $dispatcher = new Dispatcher;
        $listenerFailure = new RuntimeException('Listener failed.');
        $secondObserverInvoked = false;

        $dispatcher->listen('foo', fn () => throw $listenerFailure);
        $dispatcher->observe('foo', fn () => throw new RuntimeException('Observer failed.'));
        $dispatcher->observe('foo', function () use (&$secondObserverInvoked): void {
            $secondObserverInvoked = true;
        });

        $thrown = null;

        try {
            $dispatcher->dispatch('foo');
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        $this->assertSame($listenerFailure, $thrown);
        $this->assertTrue($secondObserverInvoked);
    }

    public function testObserverRunsWhenAfterCommitListenerThrows(): void
    {
        $dispatcher = new Dispatcher;
        $listenerFailure = new RuntimeException('Listener failed.');
        $observerInvoked = false;
        $event = new class implements ShouldDispatchAfterCommit {};

        $dispatcher->setTransactionManagerResolver(fn (): DatabaseTransactionsManager => new DatabaseTransactionsManager);
        $dispatcher->listen($event::class, fn () => throw $listenerFailure);
        $dispatcher->observe($event::class, function () use (&$observerInvoked): void {
            $observerInvoked = true;
        });

        $thrown = null;

        try {
            $dispatcher->dispatch($event);
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        $this->assertSame($listenerFailure, $thrown);
        $this->assertTrue($observerInvoked);
    }

    public function testObserverReturnValueIsIgnored(): void
    {
        $d = new Dispatcher;
        $d->observe('foo', fn ($event, $payload) => 'should-be-ignored');

        $result = $d->dispatch('foo');

        $this->assertSame([], $result);
    }

    public function testObserverRunsForDeferredEvents(): void
    {
        unset($_SERVER['__observer.deferred']);
        $d = new Dispatcher;

        $d->observe('foo', function () {
            $_SERVER['__observer.deferred'] = true;
        });

        $d->defer(function () use ($d) {
            $d->dispatch('foo');
            $this->assertArrayNotHasKey('__observer.deferred', $_SERVER);
        });

        $this->assertTrue($_SERVER['__observer.deferred']);
        unset($_SERVER['__observer.deferred']);
    }

    public function testForgetClearsObservers(): void
    {
        $d = new Dispatcher;
        $invoked = false;

        $d->observe('foo', function () use (&$invoked) {
            $invoked = true;
        });

        $d->forget('foo');
        $d->dispatch('foo');

        $this->assertFalse($invoked);
    }

    public function testForgetClearsWildcardObservers(): void
    {
        $d = new Dispatcher;
        $invoked = false;

        $d->observe('composing:*', function () use (&$invoked) {
            $invoked = true;
        });

        $d->forget('composing:*');
        $d->dispatch('composing: welcome');

        $this->assertFalse($invoked);
    }

    public function testGetListenersExcludesObservers(): void
    {
        $d = new Dispatcher;
        $d->listen('foo', function () {});
        $d->observe('foo', function () {});

        $this->assertCount(1, $d->getListeners('foo'));
    }

    public function testGetRawListenersExcludesObservers(): void
    {
        $d = new Dispatcher;
        $d->listen('foo', function () {});
        $d->observe('foo', function () {});

        $this->assertCount(1, $d->getRawListeners()['foo']);

        $d2 = new Dispatcher;
        $d2->observe('bar', function () {});

        $this->assertArrayNotHasKey('bar', $d2->getRawListeners());
    }

    public function testAddingObserverChangesResolvedObservers(): void
    {
        $d = new Dispatcher;
        $first = false;
        $second = false;

        $d->observe('foo', function () use (&$first) {
            $first = true;
        });

        $d->dispatch('foo');
        $this->assertTrue($first);

        $d->observe('foo', function () use (&$second) {
            $second = true;
        });

        $first = false;
        $d->dispatch('foo');

        $this->assertTrue($first);
        $this->assertTrue($second);
    }

    public function testObserversDoNotAffectHasListeners(): void
    {
        $d = new Dispatcher;

        $this->assertFalse($d->hasListeners('foo'));

        $d->observe('foo', function () {});

        $this->assertFalse($d->hasListeners('foo'));
    }

    public function testObserverAndActiveListenerCoexist(): void
    {
        $d = new Dispatcher;
        $order = [];

        $d->listen('foo', function () use (&$order) {
            $order[] = 'listener';
        });
        $d->observe('foo', function () use (&$order) {
            $order[] = 'observer';
        });

        $d->dispatch('foo');

        $this->assertSame(['listener', 'observer'], $order);
    }

    public function testClassStringObserverIsAlwaysSynchronous(): void
    {
        TestQueueableObserver::$invoked = false;

        $d = new Dispatcher;
        $d->observe('foo', TestQueueableObserver::class);
        $d->dispatch('foo');

        $this->assertTrue(TestQueueableObserver::$invoked);
    }

    public function testClassArrayObserverIsAlwaysSynchronous(): void
    {
        TestQueueableObserver::$invoked = false;

        $d = new Dispatcher;
        $d->observe('foo', [TestQueueableObserver::class, 'handle']);
        $d->dispatch('foo');

        $this->assertTrue(TestQueueableObserver::$invoked);
    }

    public function testEventDispatchesUsingNamedArguments(): void
    {
        $events = new Dispatcher;
        Container::getInstance()->instance('events', $events);

        $captured = null;
        $events->listen(DispatchableNamedArgumentsEvent::class, function (DispatchableNamedArgumentsEvent $event) use (&$captured): string {
            $captured = $event;

            return 'dispatched';
        });

        $this->assertSame(
            ['dispatched'],
            DispatchableNamedArgumentsEvent::dispatch(second: 'second-value', first: 'first-value')
        );
        $this->assertInstanceOf(DispatchableNamedArgumentsEvent::class, $captured);
        $this->assertSame('first-value', $captured->first);
        $this->assertSame('second-value', $captured->second);
    }

    public function testClosureListenerRejectsAnUntypedFirstParameterInsteadOfUsingALaterType(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('The first parameter of the given Closure is missing a type hint.');

        (new Dispatcher)->listen(function ($untyped, ExampleEvent $event): void {});
    }

    public function testListeningForAnEventNameWithoutAListenerThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('A listener is required when listening for events by name.');

        (new Dispatcher)->listen('foo');
    }

    public function testClosureListenerRegistersEveryTypeFromAFirstParameterUnion(): void
    {
        $events = [];
        $dispatcher = new Dispatcher;
        $dispatcher->listen(function (ExampleEvent|DeferTestEvent $event) use (&$events): void {
            $events[] = $event;
        });

        $dispatcher->dispatch($first = new ExampleEvent);
        $dispatcher->dispatch($second = new DeferTestEvent);

        $this->assertSame([$first, $second], $events);
    }

    public function testNullDispatcherForwardsGetListenersAndDefer(): void
    {
        $dispatcher = new Dispatcher;
        $received = [];
        $dispatcher->listen('foo', function () use (&$received): void {
            $received[] = 'fired';
        });

        $nullDispatcher = new NullDispatcher($dispatcher);

        $this->assertCount(1, $nullDispatcher->getListeners('foo'));

        $result = $nullDispatcher->defer(function () use ($dispatcher, &$received): string {
            $dispatcher->dispatch('foo');
            $this->assertSame([], $received);

            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertSame(['fired'], $received);
    }

    private function arrayPropertyEntryCounts(Dispatcher $dispatcher): array
    {
        $counts = [];

        foreach ((new ReflectionClass($dispatcher))->getProperties() as $property) {
            if ($property->isStatic() || ! $property->isInitialized($dispatcher)) {
                continue;
            }

            $value = $property->getValue($dispatcher);

            if (is_array($value)) {
                $counts[$property->getName()] = count($value, COUNT_RECURSIVE);
            }
        }

        ksort($counts);

        return $counts;
    }
}

class PreparationCountingDispatcher extends Dispatcher
{
    public int $listenerPreparationCount = 0;

    public int $observerPreparationCount = 0;

    public function makeListener(array|callable|string $listener, bool $wildcard = false): Closure
    {
        ++$this->listenerPreparationCount;

        return parent::makeListener($listener, $wildcard);
    }

    protected function makeObserver(array|callable|string $observer): Closure
    {
        ++$this->observerPreparationCount;

        return parent::makeObserver($observer);
    }
}

class TestListenerLean
{
}

class TestListenerInvokeyHandler
{
    public function __construct()
    {
        $_SERVER['__event.test'][] = '__construct';
    }

    public function __invoke()
    {
        $_SERVER['__event.test'][] = '__invoke';
    }

    public function handle()
    {
        $_SERVER['__event.test'][] = 'handle';
    }
}

class TestListenerInvokey
{
    public function __construct()
    {
        $_SERVER['__event.test'][] = '__construct';
    }

    public function __invoke($payload)
    {
        $_SERVER['__event.test'][] = '__invoke_' . $payload;

        return false;
    }
}

interface SomeEventInterface
{
}

class AnotherEvent implements SomeEventInterface
{
}

interface FirstOrderedEventInterface
{
}

interface SecondOrderedEventInterface
{
}

class OrderedInterfaceEvent implements FirstOrderedEventInterface, SecondOrderedEventInterface
{
}

class TestEventListener
{
    public function handle($foo, $bar)
    {
        return 'baz';
    }

    public function onFooEvent($foo, $bar)
    {
        return 'baz';
    }
}

class TestListener
{
    public static int $counter = 0;

    public function handle()
    {
        ++self::$counter;
    }
}

class TestEvent
{
    public function __construct()
    {
        $_SERVER['__event.test'][] = 'cons-event-1';
    }
}

class TestListener1
{
    public function __construct()
    {
        $_SERVER['__event.test'][] = 'cons-1';
    }

    public function handle()
    {
        $_SERVER['__event.test'][] = 'handle-1';

        return 'resp-1';
    }
}

class TestListener2
{
    public function __construct()
    {
        $_SERVER['__event.test'][] = 'cons-2';
    }

    public function handle()
    {
        $_SERVER['__event.test'][] = 'handle-2';

        return 'resp-2';
    }
}

class TestListener2Falser
{
    public function __construct()
    {
        $_SERVER['__event.test'][] = 'cons-2-falser';
    }

    public function handle()
    {
        $_SERVER['__event.test'][] = 'handle-2-falser';

        return false;
    }
}

class TestListener3
{
    public function __construct()
    {
        $_SERVER['__event.test'][] = 'cons-3';
    }

    public function handle()
    {
        $_SERVER['__event.test'][] = 'handle-3';
    }
}

class DeferTestEvent
{
}

class ImmediateTestEvent
{
}

class NotDeferredTestEvent implements ShouldNotBeDeferred
{
}

class DispatchableNamedArgumentsEvent
{
    use Dispatchable;

    public function __construct(
        public string $first,
        public string $second,
    ) {
    }
}

class TestQueueableObserver implements ShouldQueue
{
    public static bool $invoked = false;

    public function handle(string $event, array $payload): void
    {
        static::$invoked = true;
    }
}
