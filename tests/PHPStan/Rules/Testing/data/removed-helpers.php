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
use Hypervel\Console\Scheduling\EventMutex;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\SchedulingMutex;

function locks(CommandMutex $commands, Command $command, ?EventMutex $events, Event $event, SchedulingMutex $schedule): void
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

namespace RedisConsumer;

use Hypervel\Doctor\Support\RedisConnections;
use Hypervel\Redis\RedisRequirements;

RedisRequirements::hashFieldExpirationClientError('6.4.0');
RedisRequirements::hashFieldExpirationServerError(['redis_version' => '8.0.0']);
RedisConnections::selectors();

namespace QueueConsumer;

use Hypervel\Queue\Middleware\WithoutOverlapping;

$lock = new WithoutOverlapping('orders', lockSeconds: 180);
$lock->expireAfter(180);
new WithoutOverlapping('orders', 30, 180);

namespace CacheConsumer;

use Hypervel\Cache\CacheManager;
use Hypervel\Cache\Console\ClearCommand;
use Hypervel\Cache\RedisStore;
use Hypervel\Contracts\Cache\Repository;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Cache;

function flushable(RedisStore $store): bool
{
    return $store->hasSeparateLockStore();
}

function proxies(ClearCommand $command): void
{
    $command->flushProxies();
    Collection::flushProxies();
}

function refresh(Repository $repository, CacheManager $manager): void
{
    $repository->flexible('key', [5, 10], fn () => 1);
    $manager->flexibleNullable('key', [5, 10], fn () => null);
    Cache::flexible('key', [5, 10], fn () => 1);
}

function resetStore(CacheManager $cache): void
{
    $cache->purge('array');
    Cache::purge('array');
    $cache->forgetDriver();
    Cache::forgetDriver('array');
    $cache->setDefaultDriver('array');
    Cache::setDefaultDriver('array');
    $cache->getDefaultDriver();
    Cache::getDefaultDriver();
    $cache->setStore('redis');
}

namespace CoordinationConsumer;

use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\EventMutex;
use Hypervel\Doctor\Results\DiagnosticOutcome;
use Hypervel\Queue\Worker;
use Hypervel\Support\Facades\Schedule;

function coordinate(Worker $worker, Event $event, EventMutex $mutex, DiagnosticOutcome $outcome): void
{
    $worker->setCache('redis');
    Schedule::useCache('redis');
    $event->preventOverlapsUsing($mutex);
    $mutex->useStore('redis');
    $outcome->fixRequiresOption();
    $outcome->result->fixOptions([]);
}

namespace PipelineConsumer;

use Hypervel\Contracts\Pipeline\Pipeline as PipelineContract;
use Hypervel\Pipeline\Pipeline;
use Hypervel\Support\Facades\Pipeline as PipelineFacade;

function transact(PipelineContract $contract, Pipeline $pipeline): void
{
    $contract->withinTransaction();
    $pipeline->withinTransaction('reports');
    PipelineFacade::withinTransaction();
}

namespace ReportingConsumer;

use Hypervel\Foundation\Configuration\Exceptions;
use Hypervel\Foundation\Exceptions\Handler;

function configure(Exceptions $exceptions, Handler $handler): void
{
    report_if(true, 'failure');
    report_unless(false, 'failure');
    $exceptions->reportable(static fn (\Throwable $exception) => null);
    $exceptions->renderable(static fn (\Throwable $exception) => null);
    $handler->dontReportDuplicates();
    $handler->reportable(static fn (\Throwable $exception) => null)->withoutDefaultLogging();
    $exceptions->report(static fn (\Throwable $exception) => null)->stop();
}

namespace ModelAndFileConsumer;

use Hypervel\Ai\Contracts\Files\HasProviderId;
use Hypervel\Database\Eloquent\Model;

function read(Model $model, HasProviderId $file): void
{
    $model->setDateFormat('Y-m-d');
    $file->id();
}
