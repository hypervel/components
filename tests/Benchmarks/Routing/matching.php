#!/usr/bin/env php
<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Routing;

use Hypervel\Container\Container;
use Hypervel\Events\Dispatcher;
use Hypervel\Http\Request;
use Hypervel\Routing\Router;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function count;
use function dirname;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

$scenarios = [];
$action = static fn (string $id): string => $id;

foreach (['plain', 'domains'] as $table) {
    $container = new Container;
    $router = new Router(new Dispatcher($container), $container);

    for ($number = 0; $number < 500; ++$number) {
        $registrar = $table === 'domains' && $number % 10 === 1 ? $router->domain('docs.test') : $router;
        $registrar->get("api/v1/resource-{$number}/{id}", $action)->whereNumber('id')->name("resource.{$number}");
    }

    $live = $router->getRoutes();
    $live->refreshNameLookups();
    $router->compileAndWarm();

    foreach (['live' => $live, 'compiled' => $router->getRoutes()] as $mode => $routes) {
        foreach (['first' => 0, 'middle' => 250, 'last' => 499] as $position => $number) {
            $request = Request::create("https://example.test/api/v1/resource-{$number}/42");
            $route = $routes->match($request);
            if ($route->getName() !== "resource.{$number}" || $route->parameters() !== ['id' => '42']) {
                throw new RuntimeException("Unexpected route for [{$position}].");
            }

            $scenarios["{$table}-{$mode}-{$position}"] = static function (int $operations) use ($routes, $request): void {
                for ($index = 0; $index < $operations; ++$index) {
                    $routes->match($request);
                }
            };
        }

        $missing = Request::create('https://example.test/api/v1/missing/42');
        $scenarios["{$table}-{$mode}-miss"] = static function (int $operations) use ($routes, $missing): void {
            for ($index = 0; $index < $operations; ++$index) {
                try {
                    $routes->match($missing);
                } catch (NotFoundHttpException) {
                    continue;
                }

                throw new RuntimeException('Matched a missing resource.');
            }
        };

        if (count($routes->get('GET')) !== 500) {
            throw new RuntimeException('Incomplete GET index.');
        }
        $scenarios["{$table}-{$mode}-index"] = static function (int $operations) use ($routes): void {
            for ($index = 0; $index < $operations; ++$index) {
                $routes->get('GET');
            }
        };
    }
}

MicroBenchmark::run($scenarios);
