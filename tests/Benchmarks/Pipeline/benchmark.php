#!/usr/bin/env php
<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Pipeline;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Pipeline\PipeDescriptor;
use Hypervel\Pipeline\Pipeline;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use RuntimeException;

use function array_fill;
use function dirname;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

class Increment
{
    /**
     * Advance the value by one or by the amount configured on the pipe.
     */
    public function handle(int $value, Closure $next, string $amount = '1'): int
    {
        return $next($value + (int) $amount);
    }
}

class InvokableIncrement
{
    /**
     * Advance the value by one.
     */
    public function __invoke(int $value, Closure $next): int
    {
        return $next($value + 1);
    }
}

$container = new Container;
$destination = static fn (int $value): int => $value;
$closure = static fn (int $value, Closure $next): int => $next($value + 1);
$parameterized = Increment::class . ':2';

$scenarios = [];
foreach ([
    'empty' => [[], 0],
    'single' => [[Increment::class], 1],
    'classes' => [array_fill(0, 5, Increment::class), 5],
    'descriptors' => [array_fill(0, 5, new PipeDescriptor(Increment::class)), 5],
    'arguments' => [array_fill(0, 5, $parameterized), 10],
    'parameters' => [array_fill(0, 5, PipeDescriptor::fromString($parameterized)), 10],
    'objects' => [array_fill(0, 5, new Increment), 5],
    'invokable' => [array_fill(0, 5, new InvokableIncrement), 5],
    'closures' => [array_fill(0, 5, $closure), 5],
    'mixed' => [[Increment::class, $closure, [new Increment, 'handle'], new Increment, $parameterized], 6],
] as $name => [$pipes, $expected]) {
    $pipeline = (new Pipeline($container))->through($pipes);
    $run = $pipeline->toClosure($destination);

    if ($run(0) !== $expected || $run(1) !== $expected + 1 || $pipeline->send(0)->then($destination) !== $expected) {
        throw new RuntimeException("Unexpected result for [{$name}].");
    }

    $scenarios["run-{$name}"] = static function (int $operations) use ($run): void {
        for ($index = 0; $index < $operations; ++$index) {
            $run(0);
        }
    };
    $scenarios["once-{$name}"] = static function (int $operations) use ($pipeline, $destination): void {
        for ($index = 0; $index < $operations; ++$index) {
            $pipeline->send(0)->then($destination);
        }
    };
}

MicroBenchmark::run($scenarios);
