#!/usr/bin/env php
<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Queue;

use Closure;
use Hypervel\Bus\Dispatcher;
use Hypervel\Bus\Queueable;
use Hypervel\Container\Container;
use Hypervel\Queue\CallQueuedHandler;
use Hypervel\Queue\Jobs\FakeJob;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use RuntimeException;

use function dirname;
use function serialize;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

class Command
{
    use Queueable;

    /**
     * Return a value so each sample can check that dispatch reached the command.
     */
    public function handle(): string
    {
        return 'command';
    }
}

class CommandWithMiddleware extends Command
{
    /**
     * Forward the command through a single middleware.
     *
     * @return list<ForwardCommand>
     */
    public function middleware(): array
    {
        return [new ForwardCommand];
    }
}

class ForwardCommand
{
    /**
     * Pass the command to the next pipe.
     */
    public function handle(Command $command, Closure $next): mixed
    {
        return $next($command);
    }
}

$container = new Container;
$scenarios = [];
$worker = new CallQueuedHandler(new Dispatcher($container), $container);

foreach ([
    'plain' => new Command,
    'declared' => new CommandWithMiddleware,
    'attached' => (new Command)->through(new ForwardCommand),
    'both' => (new CommandWithMiddleware)->through(new ForwardCommand),
] as $name => $command) {
    $data = ['command' => serialize($command)];

    $scenarios["queue-{$name}"] = static function (int $operations) use ($worker, $data): void {
        for ($index = 0; $index < $operations; ++$index) {
            $worker->call(new FakeJob, $data);
        }
    };
}

$command = new Command;
$handler = static fn (Command $command): string => 'handler';

foreach ([
    'self' => [null, []],
    'handler' => [$handler, []],
    'pipe' => [null, [new ForwardCommand]],
    'handler-pipe' => [$handler, [new ForwardCommand]],
    'three' => [null, [new ForwardCommand, new ForwardCommand, new ForwardCommand]],
] as $name => [$destination, $pipes]) {
    $bus = (new Dispatcher($container))->pipeThrough($pipes);
    $expected = $destination === null ? 'command' : 'handler';

    $scenarios["bus-{$name}"] = static function (int $operations) use ($bus, $command, $destination, $expected): void {
        for ($index = 0; $index < $operations; ++$index) {
            $result = $bus->dispatchNow($command, $destination);
        }

        if ($result !== $expected) {
            throw new RuntimeException('Unexpected dispatch result.');
        }
    };
}

$scenarios['bus-first'] = static function (int $operations) use ($container, $command): void {
    for ($index = 0; $index < $operations; ++$index) {
        (new Dispatcher($container))->pipeThrough([new ForwardCommand])->dispatchNow($command);
    }
};

MicroBenchmark::run($scenarios);
