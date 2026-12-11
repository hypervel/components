#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Container\Container;
use Hypervel\Tests\Benchmarks\Container\Fixtures\Service;
use Hypervel\Tests\Benchmarks\Container\Fixtures\ServiceContract;
use Hypervel\Tests\Benchmarks\MicroBenchmark;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

$container = new Container;
$container->singleton('service', static fn (): Service => new Service);
$container->alias('service', ServiceContract::class);
$container->scoped('scoped', static fn (): Service => new Service);
$container->bind('fresh', static fn (): Service => new Service);

// Two resolved singletons that still go through the whole lookup on every call, each in a container
// of its own so the scenarios above stay free of them: a contextual binding replaces the first for
// some class, and a before-resolving callback has to run for the second. The contextual container
// also holds a singleton no binding touches, which pays for the contextual check all the same.
$contextual = new Container;
$contextual->singleton('service', static fn (): Service => new Service);
$contextual->singleton('untouched', static fn (): Service => new Service);
$contextual->when(Service::class)->needs('service')->give(static fn (): Service => new Service);

$watched = new Container;
$watched->singleton('service', static fn (): Service => new Service);
$watched->beforeResolving(static function (): void {
});

$make = static fn (Container $container, string $abstract): Closure => static function (int $operations) use ($container, $abstract): void {
    for ($index = 0; $index < $operations; ++$index) {
        $container->make($abstract);
    }
};

MicroBenchmark::run([
    'make-singleton' => $make($container, 'service'),
    'make-alias' => $make($container, ServiceContract::class),
    'make-auto-singleton' => $make($container, Service::class),
    'get-singleton' => static function (int $operations) use ($container): void {
        for ($index = 0; $index < $operations; ++$index) {
            $container->get('service');
        }
    },
    'make-scoped' => $make($container, 'scoped'),
    'make-bound' => $make($container, 'fresh'),
    'make-singleton-with-contextual' => $make($contextual, 'untouched'),
    'make-contextual-target' => $make($contextual, 'service'),
    'make-before-resolving' => $make($watched, 'service'),
]);
