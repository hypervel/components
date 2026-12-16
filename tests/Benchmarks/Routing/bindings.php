#!/usr/bin/env php
<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Routing;

use Hypervel\Container\Container;
use Hypervel\Contracts\Routing\UrlRoutable;
use Hypervel\Events\Dispatcher;
use Hypervel\Http\Request;
use Hypervel\Routing\ImplicitRouteBinding;
use Hypervel\Routing\Router;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use RuntimeException;

use function array_last;
use function dirname;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

enum Section: string
{
    case News = 'news';
}

class Entry implements UrlRoutable
{
    /**
     * Get the route key.
     */
    public function getRouteKey(): int
    {
        return 42;
    }

    /**
     * Get the route key name.
     */
    public function getRouteKeyName(): string
    {
        return 'id';
    }

    /**
     * Resolve the entry without making a database query.
     */
    public function resolveRouteBinding(mixed $value, ?string $field = null): ?self
    {
        return $value === '42' ? $this : null;
    }

    /**
     * Resolve a scoped child without making a database query.
     */
    public function resolveChildRouteBinding(string $childType, mixed $value, ?string $field): ?self
    {
        return $childType === 'sub_entry' && $value === '77' ? new self : null;
    }
}

$container = new Container;
$request = Request::create('/entries/42');
$entry = static fn (Entry $entry): Entry => $entry;
$scenarios = [];

foreach ([
    'empty' => ['entries', static fn (): null => null, [], null],
    'scalar' => ['entries/{id}', static fn (int $id): int => $id, ['id' => '42'], '42'],
    'entry' => ['entries/{entry}', $entry, ['entry' => '42'], Entry::class],
    'cold' => ['entries/{entry}', $entry, ['entry' => '42'], Entry::class],
    'scoped' => ['entries/{entry}/{sub_entry}', static fn (Entry $entry, Entry $subEntry): Entry => $subEntry, ['entry' => '42', 'sub_entry' => '77'], Entry::class],
    'enum' => ['sections/{section}', static fn (Section $section): Section => $section, ['section' => 'news'], Section::News],
] as $name => [$uri, $action, $parameters, $expected]) {
    $router = new Router(new Dispatcher($container), $container);
    $route = $router->get($uri, $action);
    if ($name === 'scoped') {
        $route->scopeBindings();
    }

    $scenarios[$name] = static function (int $operations) use ($name, $request, $router, $route, $parameters): void {
        for ($index = 0; $index < $operations; ++$index) {
            if ($name === 'cold') {
                ImplicitRouteBinding::flushCache();
            }

            $route->bindFromCompiledMatch($parameters, $request);
            $router->substituteBindings($route);
            $router->substituteImplicitBindings($route);
        }
    };

    $scenarios[$name](1);
    $value = array_last($route->parameters());
    if ($expected === Entry::class ? ! $value instanceof Entry : $value !== $expected) {
        throw new RuntimeException("Unexpected binding for [{$name}].");
    }
}

MicroBenchmark::run($scenarios);
