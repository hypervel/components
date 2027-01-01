<?php

declare(strict_types=1);

use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Events\Dispatcher;
use Hypervel\Events\NullDispatcher;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Testing\Fakes\EventFake;

use function PHPStan\Testing\assertType;

function assertEventDispatcherContractTypes(
    DispatcherContract $contract,
    Dispatcher $concrete,
    NullDispatcher $nullDispatcher,
    EventFake $fake,
    callable $listener,
): void {
    assertType('list<Closure>', $contract->getListeners('order.placed'));
    assertType('list<Closure>', $concrete->getListeners('order.placed'));
    assertType('list<Closure>', $nullDispatcher->getListeners('order.placed'));
    assertType('list<Closure>', $fake->getListeners('order.placed'));
    assertType('list<Closure>', Event::getListeners('order.placed'));

    $contract->listen('order.placed', $listener);
    $contract->observe('order.*', $listener);
    Event::listen('order.placed', $listener);
    $contract->listen(['order.placed', 'order.cancelled'], [stdClass::class, 'handle']);
    $contract->listen('order.placed', static function (): void {
    });
    $contract->observe(['order.*', '*'], static function (string $event, array $payload): void {
    });
}
