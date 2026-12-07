<?php

declare(strict_types=1);

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Bus\QueueingDispatcher;
use Hypervel\Support\Facades\Bus;

/**
 * Check Bus contract and facade PHPDoc parameter types do not over-narrow valid inputs.
 */
function assertBusContractTypes(
    Dispatcher $dispatcher,
    QueueingDispatcher $queueingDispatcher,
): void {
    // pipeThrough() accepts closures, pipe objects, and class/parameter strings.
    $dispatcher->pipeThrough([static fn (mixed $job, Closure $next): mixed => $next($job), new stdClass, 'Pipe:arg']);
    Bus::pipeThrough([static fn (mixed $job, Closure $next): mixed => $next($job), new stdClass, 'Pipe:arg']);

    // map() values accept container binding aliases as well as class-strings.
    $dispatcher->map([stdClass::class => 'command.handler']);
    Bus::map([stdClass::class => 'command.handler']);

    // bulk() accepts non-array iterables of job objects (including closures).
    $jobs = (static function (): Generator {
        yield new stdClass;
        yield static fn (): null => null;
    })();
    $queueingDispatcher->bulk($jobs);
    Bus::bulk($jobs);
}
