<?php

namespace EventDispatcherTypes;

use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Events\Dispatcher;
use Hypervel\Support\Facades\Event;
use function PHPStan\Testing\assertType;

function dispatch(Dispatcher $dispatcher, DispatcherContract $contract): void
{
    assertType('null', $dispatcher->dispatch('event'));
    assertType('null', $contract->dispatch('event'));
    assertType('null', Event::dispatch('event'));
    assertType('null', $dispatcher->dispatchBefore('event'));
    assertType('null', $contract->dispatchBefore('event'));
    assertType('null', Event::dispatchBefore(new \stdClass()));
}

function fake(): void
{
    assertType('Hypervel\Support\Collection<int, list<mixed>>', Event::dispatched('event'));
    assertType('bool', Event::hasDispatched('event'));
    assertType('array<string, list<list<mixed>>>', Event::dispatchedEvents());
    assertType('Hypervel\Support\Testing\Fakes\EventFake', Event::except('event'));
    assertType('null', Event::assertDispatched('event'));
}
