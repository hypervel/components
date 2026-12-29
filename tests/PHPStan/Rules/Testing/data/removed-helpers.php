<?php

declare(strict_types=1);

namespace LocalHelpers;

function optional(): void {}

optional();
\optional(null);

namespace HelperConsumer;

use function LocalHelpers\optional as custom;
use function throw_if as reject;

custom();
optional(null);
object_get(new \stdClass, 'name');
reject(true);
throw_unless(false);
sleep(1);

namespace ConsoleConsumer;

use Hypervel\Console\Command;
use Hypervel\Console\CommandMutex;
use Hypervel\Console\Scheduling\CacheEventMutex;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\SchedulingMutex;

function locks(CommandMutex $commands, Command $command, ?CacheEventMutex $events, Event $event, SchedulingMutex $schedule): void
{
    $commands->create($command);
    $commands->forget($command);
    $event->mutex->create($event);
    $events?->forget($event);
    $event->shouldSkipDueToOverlapping();
    $schedule->create($event, new \DateTimeImmutable);
    $commands->acquire($command)?->release();
}

namespace HorizonConsumer;

use Hypervel\Horizon\Supervisor;

function countWorkers(Supervisor $supervisor): int
{
    return $supervisor->totalSystemProcessCount();
}

namespace QueueConsumer;

use Hypervel\Queue\Middleware\WithoutOverlapping;

$lock = new WithoutOverlapping('orders', lockSeconds: 180);
$lock->expireAfter(180);
new WithoutOverlapping('orders', 30, 180);

namespace CacheConsumer;

use Hypervel\Cache\Console\ClearCommand;
use Hypervel\Cache\RedisStore;
use Hypervel\Support\Collection;

function flushable(RedisStore $store): bool
{
    return $store->hasSeparateLockStore();
}

function proxies(ClearCommand $command): void
{
    $command->flushProxies();
    Collection::flushProxies();
}
