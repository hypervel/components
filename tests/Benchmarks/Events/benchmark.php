#!/usr/bin/env php
<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Events;

use Closure;
use Hypervel\Broadcasting\BroadcastEvent;
use Hypervel\Container\Container;
use Hypervel\Events\Dispatcher;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use RuntimeException;

use function dirname;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

class OrderListener
{
    /**
     * Accept an order event.
     */
    public function handle(): void
    {
    }

    /**
     * Receive the event name and payload.
     */
    public function record(string $event, array $payload): void
    {
    }
}

class OrderBroadcast extends BroadcastEvent
{
    /**
     * Prepare the outgoing fields without contacting a broadcaster.
     */
    public function payload(): array
    {
        return $this->getPayloadFromEvent($this->event);
    }
}

$order = new class {
    public int $id = 42;

    public int $total = 300;

    public string $currency = 'USD';

    public string $note;

    private string $internal = 'paid';
};

if ((new OrderBroadcast($order))->payload() !== ['id' => 42, 'total' => 300, 'currency' => 'USD']) {
    throw new RuntimeException('Unexpected broadcast payload.');
}

$container = new Container;
$container->instance(OrderListener::class, new OrderListener);

$dispatch = static fn (Dispatcher $events): Closure => static function (int $operations) use ($events): void {
    for ($index = 0; $index < $operations; ++$index) {
        $events->dispatch('orders.paid');
    }
};

$scenarios = [
    'broadcast' => static function (int $operations) use ($order): void {
        for ($index = 0; $index < $operations; ++$index) {
            (new OrderBroadcast($order))->payload();
        }
    },
    'unhandled' => $dispatch(new Dispatcher($container)),
    'first-dispatch' => static function (int $operations) use ($container): void {
        for ($index = 0; $index < $operations; ++$index) {
            $events = new Dispatcher($container);
            $events->listen('orders.paid', OrderListener::class . '@handle');
            $events->dispatch('orders.paid');
            $events->forget('orders.paid');
        }
    },
];

foreach ([
    'class' => OrderListener::class,
    'class-method' => OrderListener::class . '@handle',
    'class-array' => [OrderListener::class, 'handle'],
    'closure' => static function (): void {},
] as $name => $listener) {
    $events = new Dispatcher($container);
    $events->listen('orders.paid', $listener);
    $scenarios[$name] = $dispatch($events);
}

$events = new Dispatcher($container);
$events->listen('orders.*', OrderListener::class . '@record');
$scenarios['wildcard'] = $dispatch($events);

$events = new Dispatcher($container);
$events->observe('orders.paid', OrderListener::class . '@record');
$scenarios['observer'] = $dispatch($events);

$events = new Dispatcher($container);
$events->observe('*', static function (): void {});
$scenarios['observe-all'] = $dispatch($events);

$events = new Dispatcher($container);
$events->observe('*', static function (): void {});
$events->observe('orders.*', static function (): void {});
$scenarios['observe-overlap'] = $dispatch($events);

foreach ([1, 12] as $count) {
    $events = new Dispatcher($container);

    for ($index = 0; $index < $count; ++$index) {
        $events->listen("module{$index}.*", static function (): void {});
    }

    $scenarios["prefix-miss-{$count}"] = $dispatch($events);
    $scenarios["prefix-hit-{$count}"] = static function (int $operations) use ($events): void {
        for ($index = 0; $index < $operations; ++$index) {
            $events->dispatch('module0.created');
        }
    };
    $scenarios["has-prefix-{$count}"] = static function (int $operations) use ($events): void {
        for ($index = 0; $index < $operations; ++$index) {
            $events->hasListeners('orders.paid');
        }
    };
}

$events = new Dispatcher($container);
$events->listen(['orders.*', '*.paid'], static function (): void {});
$scenarios['overlap'] = $dispatch($events);

MicroBenchmark::run($scenarios);
