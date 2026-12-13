#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Container\Attributes\Give;
use Hypervel\Container\Container;
use Hypervel\Tests\Benchmarks\Container\Fixtures\AttributedConsumer;
use Hypervel\Tests\Benchmarks\Container\Fixtures\CallTarget;
use Hypervel\Tests\Benchmarks\Container\Fixtures\CustomContainer;
use Hypervel\Tests\Benchmarks\Container\Fixtures\CustomPage;
use Hypervel\Tests\Benchmarks\Container\Fixtures\Page;
use Hypervel\Tests\Benchmarks\Container\Fixtures\PageSize;
use Hypervel\Tests\Benchmarks\Container\Fixtures\PageWithService;
use Hypervel\Tests\Benchmarks\Container\Fixtures\Service;
use Hypervel\Tests\Benchmarks\Container\Fixtures\ServiceConsumer;
use Hypervel\Tests\Benchmarks\Container\Fixtures\ServiceContract;
use Hypervel\Tests\Benchmarks\MicroBenchmark;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

$container = new Container;
$container->singleton('service', static fn (): Service => new Service);
$container->alias('service', ServiceContract::class);
$container->scoped('scoped', static fn (): Service => new Service);
$container->bind('fresh', static fn (): Service => new Service);
$container->alias('fresh', 'fresh-alias');

// Two resolved singletons that still go through the whole lookup on every call, each in a container
// of its own so the scenarios above stay free of them: a contextual binding replaces the first for
// some class, and a before-resolving callback has to run for the second. The contextual container
// also holds a singleton no binding touches, which pays for the contextual check all the same.
$contextual = new Container;
$contextual->singleton('service', static fn (): Service => new Service);
$contextual->singleton('untouched', static fn (): Service => new Service);
$contextual->scoped('scoped', static fn (): Service => new Service);
$contextual->bind(PageSize::class);
$contextual->when(Service::class)->needs('service')->give(static fn (): Service => new Service);

$watched = new Container;
$watched->singleton('service', static fn (): Service => new Service);
$watched->beforeResolving(static function (): void {
});

// After-resolving callbacks for seven other types, as an application holds once its providers have
// booted: two loaded classes, three that are not loaded, and two names that are no class.
$otherTypes = [Page::class, CustomPage::class, 'Missing\First', 'Missing\Second', 'Missing\Third', 'view', 'url'];

$observed = new Container;
$observed->bind('fresh', static fn (): Service => new Service);

foreach ($otherTypes as $type) {
    $observed->afterResolving($type, static function (): void {
    });
}

class_exists(CustomPage::class);

// The same container with one more callback, which does apply to the service.
$matched = new Container;
$matched->bind('fresh', static fn (): Service => new Service);

foreach ([...$otherTypes, Service::class] as $type) {
    $matched->afterResolving($type, static function (): void {
    });
}

// Bound services the container has to take through every step on every call: one with an extender,
// and one in a container class that customizes a step of the resolution.
$extended = new Container;
$extended->bind('fresh', static fn (): Service => new Service);
$extended->extend('fresh', static fn (Service $service): Service => $service);

$custom = new CustomContainer;
$custom->bind('fresh', static fn (): Service => new Service);

// An application that binds its own class for one the framework builds with parameters, as a
// custom paginator is bound.
$customized = new Container;
$customized->bind(Page::class, CustomPage::class);

$page = ['items' => [1, 2, 3], 'total' => 3, 'perPage' => 50, 'currentPage' => 1, 'options' => ['path' => '/']];

$calls = new Container;
$target = $calls->make(CallTarget::class);
$calls->instance(Page::class, new Page(...$page));
$calls->instance(PageWithService::class, new PageWithService($calls->make(Service::class), 50));
$bound = new Container;
$bound->bindMethod([CallTarget::class, 'run'], static function (): void {
});

$builds = new Container;
$builds->bind(ServiceContract::class, Service::class);
$builds->bind(ServiceConsumer::class);
$builds->bind(PageSize::class);
$builds->instance(Page::class, new Page(...$page));
$builds->instance(PageWithService::class, new PageWithService($builds->make(Service::class), 50));

$miss = clone $builds;
$miss->when(CallTarget::class)->needs(Service::class)->give(static fn (): Service => new Service);
$miss->when(CallTarget::class)->needs('$limit')->give(25);

$hit = clone $builds;
$hit->when(ServiceConsumer::class)->needs(Service::class)->give(static fn (): Service => new Service);
$hit->when(PageSize::class)->needs('$limit')->give(25);

$aliasMiss = clone $miss;
$aliasHit = clone $hit;

foreach ([$aliasMiss, $aliasHit] as $aliased) {
    $aliased->instance('service', new Service);
    $aliased->alias('service', 'client');
    $aliased->alias('service', ServiceContract::class);
    $aliased->alias('service', Service::class);
}

$attributes = clone $builds;
$attributes->afterResolvingAttribute(Give::class, static function (): void {
});

$call = static fn (Container $container, callable|string $callback): Closure => static function (int $operations) use ($container, $callback): void {
    for ($index = 0; $index < $operations; ++$index) {
        $container->call($callback);
    }
};

$make = static fn (Container $container, string $abstract): Closure => static function (int $operations) use ($container, $abstract): void {
    for ($index = 0; $index < $operations; ++$index) {
        $container->make($abstract);
    }
};

$build = static fn (Container $container, string $concrete): Closure => static function (int $operations) use ($container, $concrete): void {
    for ($index = 0; $index < $operations; ++$index) {
        $container->build($concrete);
    }
};

$makeWith = static fn (Container $container, string $abstract, array $parameters): Closure => static function (int $operations) use ($container, $abstract, $parameters): void {
    for ($index = 0; $index < $operations; ++$index) {
        $container->make($abstract, $parameters);
    }
};

MicroBenchmark::run([
    'call-closure-empty' => $call($calls, static function (): void {
    }),
    'call-closure' => $call($calls, static fn (Service $service): Service => $service),
    'call-closure-new' => static function (int $operations) use ($calls): void {
        for ($index = 0; $index < $operations; ++$index) {
            $calls->call(static fn (Service $service): int => $index);
        }
    },
    'call-array' => $call($calls, [$target, 'run']),
    'call-array-three' => $call($calls, [$target, 'handle']),
    'call-string' => $call($calls, CallTarget::class . '@handle'),
    'call-bound' => $call($bound, [$target, 'run']),
    'call-bound-string' => $call($bound, CallTarget::class . '@run'),
    'call-first-class' => $call($calls, $target->handle(...)),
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
    'make-bound-class' => $make($builds, ServiceContract::class),
    'make-bound-three' => $make($builds, ServiceConsumer::class),
    'make-bound-three-miss' => $make($miss, ServiceConsumer::class),
    'make-bound-three-hit' => $make($hit, ServiceConsumer::class),
    'make-bound-three-alias-miss' => $make($aliasMiss, ServiceConsumer::class),
    'make-bound-three-alias-hit' => $make($aliasHit, ServiceConsumer::class),
    'make-bound-default' => $make($builds, PageSize::class),
    'make-bound-default-unrelated' => $make($contextual, PageSize::class),
    'make-bound-default-miss' => $make($miss, PageSize::class),
    'make-bound-default-hit' => $make($hit, PageSize::class),
    'build-attributes' => $build($builds, AttributedConsumer::class),
    'build-attributes-listener' => $build($attributes, AttributedConsumer::class),
    'make-singleton-with-contextual' => $make($contextual, 'untouched'),
    'make-scoped-with-contextual' => $make($contextual, 'scoped'),
    'make-contextual-target' => $make($contextual, 'service'),
    'make-before-resolving' => $make($watched, 'service'),
    'make-bound-alias' => $make($container, 'fresh-alias'),
    'make-bound-after-resolving' => $make($observed, 'fresh'),
    'make-bound-resolving-match' => $make($matched, 'fresh'),
    'make-bound-extended' => $make($extended, 'fresh'),
    'make-bound-custom-container' => $make($custom, 'fresh'),
    'make-transient' => static function (int $operations) use ($container): void {
        for ($index = 0; $index < $operations; ++$index) {
            $container->makeTransient(Service::class);
        }
    },
    'make-with-parameters' => $makeWith($container, Page::class, $page),
    'make-with-parameters-bound' => $makeWith($customized, Page::class, $page),
    'make-with-dependency' => $makeWith($container, PageWithService::class, ['perPage' => 50]),
    'build-with-parameters' => static function (int $operations) use ($container, $page): void {
        for ($index = 0; $index < $operations; ++$index) {
            $container->buildWith(Page::class, $page);
        }
    },
]);
