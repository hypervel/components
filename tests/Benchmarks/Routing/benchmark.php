#!/usr/bin/env php
<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Routing;

use Hypervel\Container\Attributes\Give;
use Hypervel\Container\Container;
use Hypervel\Context\RequestContext;
use Hypervel\Http\Request;
use Hypervel\Routing\CallableDispatcher;
use Hypervel\Routing\ControllerDispatcher;
use Hypervel\Routing\Route;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use RuntimeException;

use function dirname;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

class Service
{
}

class Article
{
    public int $id = 42;
}

class ArticleController
{
    /**
     * Return a fixed value without reading parameters.
     */
    public function index(): int
    {
        return 42;
    }

    /**
     * Accept a scalar route parameter.
     */
    public function show(int $id): int
    {
        return $id;
    }

    /**
     * Read the current request.
     */
    public function request(Request $request): int
    {
        return $request->isMethod('GET') ? 42 : 0;
    }

    /**
     * Mix a service, a scalar and a default.
     */
    public function mixed(Service $service, int $id, string $format = 'json'): int
    {
        return $format === 'json' ? $id : 0;
    }

    /**
     * Resolve a service through a contextual attribute.
     */
    public function attribute(#[Give(Service::class)] Service $service, int $id): int
    {
        return $id;
    }

    /**
     * Accept an object already bound to the route.
     */
    public function bound(Article $article): int
    {
        return $article->id;
    }
}

$container = new Container;
$container->bind('request', static fn () => RequestContext::getOrNull());
$container->alias('request', Request::class);
$controllers = new ControllerDispatcher($container);
$callables = new CallableDispatcher($container);
$controller = new ArticleController;
$article = new Article;
$scenarios = [];

foreach (['index', 'show', 'request', 'mixed', 'attribute', 'bound'] as $method) {
    $uri = match ($method) {
        'index', 'request' => '/articles',
        'bound' => '/articles/{article}',
        default => '/articles/{id}',
    };
    $request = Request::create($uri === '/articles' ? $uri : '/articles/42');
    $route = new Route('GET', $uri, [ArticleController::class, $method]);
    $action = $controller->{$method}(...);

    // MicroBenchmark runs the timed loops in a different coroutine from the checks below.
    $prepare = static function () use ($route, $request, $method, $article): void {
        RequestContext::set($request);

        if (! $route->hasParameters()) {
            $route->bind($request);

            if ($method === 'bound') {
                $route->setParameter('article', $article);
            }
        }
    };
    $prepare();

    if ($controllers->dispatch($route, $controller, $method) !== 42 || $callables->dispatch($route, $action) !== 42) {
        throw new RuntimeException("Unexpected result for [{$method}].");
    }

    $scenarios["controller-{$method}"] = static function (int $operations) use ($prepare, $controllers, $route, $controller, $method): void {
        $prepare();

        for ($index = 0; $index < $operations; ++$index) {
            $controllers->dispatch($route, $controller, $method);
        }
    };
    $scenarios["closure-{$method}"] = static function (int $operations) use ($prepare, $callables, $route, $action): void {
        $prepare();

        for ($index = 0; $index < $operations; ++$index) {
            $callables->dispatch($route, $action);
        }
    };

    if ($method === 'mixed') {
        $scenarios['controller-cold'] = static function (int $operations) use ($prepare, $controllers, $route, $controller): void {
            $prepare();

            for ($index = 0; $index < $operations; ++$index) {
                ControllerDispatcher::flushCache();
                $controllers->dispatch($route, $controller, 'mixed');
            }
        };
    }
}

$request = Request::create('/articles/42');
$route = new Route('GET', '/articles/{article}', [ArticleController::class, 'bound']);
$match = ['article' => '42'];
$scenarios['bind-and-dispatch'] = static function (int $operations) use ($route, $request, $match, $article, $controllers, $controller): void {
    for ($index = 0; $index < $operations; ++$index) {
        $route->bindFromCompiledMatch($match, $request);
        $route->setParameter('article', $article);
        $controllers->dispatch($route, $controller, 'bound');
    }
};

MicroBenchmark::run($scenarios);
