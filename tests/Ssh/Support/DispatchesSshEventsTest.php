<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Support;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Ssh\Support\DispatchesSshEvents;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use stdClass;

class DispatchesSshEventsTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert events are not constructed when nothing listens.
     */
    public function testEventIsNotConstructedWithoutListeners(): void
    {
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('hasListeners')->with(stdClass::class)->returns(false);
        $dispatcher->expects('dispatch')->never();

        $harness = new DispatchesSshEventsHarness($dispatcher);
        $constructed = false;

        $harness->dispatch(stdClass::class, function () use (&$constructed) {
            $constructed = true;

            return new stdClass;
        });

        $this->assertFalse($constructed);
    }

    /**
     * Assert events are dispatched when listeners exist.
     */
    public function testEventIsDispatchedWithListeners(): void
    {
        $event = new stdClass;
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('hasListeners')->with(stdClass::class)->returns(true);
        $dispatcher->expects('dispatch')->with(Argument::same($event));

        $harness = new DispatchesSshEventsHarness($dispatcher);

        $harness->dispatch(stdClass::class, fn () => $event);
    }
}

class DispatchesSshEventsHarness
{
    use DispatchesSshEvents;

    public function __construct(?Dispatcher $dispatcher)
    {
        $this->setEventDispatcher($dispatcher);
    }

    /**
     * Dispatch an event through the protected helper.
     */
    public function dispatch(string $eventClass, callable $event): void
    {
        $this->dispatchIfListening($eventClass, $event(...));
    }
}
