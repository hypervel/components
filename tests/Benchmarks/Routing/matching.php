#!/usr/bin/env php
<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Routing;

use Hypervel\Container\Container;
use Hypervel\Events\Dispatcher;
use Hypervel\Http\Request;
use Hypervel\Routing\CompiledRouteCollection;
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

foreach (['mixed', 'ports'] as $table) {
    $container = new Container;
    $router = new Router(new Dispatcher($container), $container);
    $router->get('items', static fn (): string => 'index')->name('index');
    $reader = $table === 'ports' ? $router->port(8001) : $router;
    $writer = $table === 'ports' ? $router->port(8002) : $router;
    $reader->get('items/{id}', $action)->name('show');
    $writer->post('items/{id}', $action)->name('update');
    $router->match(['PROPFIND'], 'items/{id}', $action)->name('custom');

    $compiled = $router->getRoutes()->compile();
    $scenarios["{$table}-construct"] = static function (int $operations) use ($compiled): void {
        for ($index = 0; $index < $operations; ++$index) {
            new CompiledRouteCollection($compiled['compiled'], $compiled['attributes']);
        }
    };

    $router->setCompiledRoutes($compiled);
    $router->warmUp();
    $routes = $router->getRoutes();

    foreach ([
        'index' => ['GET', '8001/items'],
        'show' => ['GET', '8001/items/42'],
        'update' => ['POST', '8002/items/42'],
        'custom' => ['PROPFIND', '8003/items/42'],
    ] as $name => [$method, $target]) {
        $request = Request::create("http://example.test:{$target}", $method);
        $route = $routes->match($request);
        if ($route->getName() !== $name || $route->parameters() !== ($name === 'index' ? [] : ['id' => '42'])) {
            throw new RuntimeException("Unexpected route for [{$table}-{$name}].");
        }

        $scenarios["{$table}-{$name}"] = static function (int $operations) use ($routes, $request): void {
            for ($index = 0; $index < $operations; ++$index) {
                $routes->match($request);
            }
        };
    }
}

MicroBenchmark::run($scenarios);
