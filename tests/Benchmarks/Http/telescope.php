#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\HttpServer\Events\RequestHandled;
use Hypervel\Support\Collection;
use Hypervel\Support\Redactor;
use Hypervel\Support\Str;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Storage\DatabaseEntriesRepository;
use Hypervel\Telescope\Telescope;
use Hypervel\Telescope\TelescopeServiceProvider;
use Hypervel\Telescope\Watchers\EventWatcher;
use Hypervel\Telescope\Watchers\ModelWatcher;
use Hypervel\Telescope\Watchers\QueryWatcher;
use Hypervel\Telescope\Watchers\RequestWatcher;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\Eloquent\Fixtures\Chirp;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use Swoole\Runtime;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

/**
 * Put a run of ignored application frames above the first eligible caller.
 */
function telescopeCaller(int $depth, Closure $lookup): ?array
{
    return $depth === 0 ? $lookup([0, 1]) : telescopeCaller($depth - 1, $lookup);
}

Bootstrapper::bootstrap();
$application = Application::create(options: ['load_environment_variables' => false]);
$flags = Runtime::getHookFlags();

try {
    Runtime::setHookFlags($flags & ~SWOOLE_HOOK_PDO_SQLITE);
    $application->make('config')->set([
        'cache.default' => 'array',
        'database.connections.benchmark' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'pool' => ['testing_enabled' => true, 'max_connections' => 1],
        ],
        'telescope.enabled' => true,
        'telescope.storage.database.connection' => 'benchmark',
        'telescope.watchers' => [ModelWatcher::class => ['hydrations' => true]],
    ]);
    $application->register(TelescopeServiceProvider::class);

    $request = Request::create('/items?q=book');
    $event = new RequestHandled($request, new Response('ok'));
    $redactor = $application->make(Redactor::class);
    $requestWatcher = new RequestWatcher($redactor);
    $queryWatcher = $application->make(QueryWatcher::class)->setOptions(['ignore_paths' => [__FILE__]]);
    $caller = (new ReflectionMethod($queryWatcher, 'getCallerFromStackTrace'))->getClosure($queryWatcher);
    $ignore = (new ReflectionMethod(EventWatcher::class, 'shouldIgnore'))->getClosure(new EventWatcher($redactor));
    $method = (new ReflectionMethod($requestWatcher, 'shouldIgnoreHttpMethod'))->getClosure($requestWatcher);
    $headers = $redactor->headers(...);
    $session = (new ReflectionMethod($requestWatcher, 'sessionVariables'))->getClosure($requestWatcher);
    $hide = (new ReflectionMethod($requestWatcher, 'payload'))->getClosure($requestWatcher);
    $values = $request->headers->all();

    $scenarios = [];
    foreach ([
        'ignore-model' => static fn () => $ignore('eloquent.retrieved: ' . Chirp::class),
        'ignore-app' => static fn () => $ignore('App\Events\Shipped'),
        'stack-short' => static fn () => $caller(),
        'stack-deep' => static fn () => telescopeCaller(30, $caller),
        'method' => static fn () => $method($event),
        'headers' => static fn () => $headers($values),
        'session' => static fn () => $session($request),
        'empty' => static fn () => $hide([]),
        'plain' => static fn () => $hide(['q' => 'book']),
        'nested' => static fn () => $hide(['profile' => ['password' => 'secret']]),
    ] as $name => $operation) {
        $scenarios[$name] = static function (int $operations) use ($operation): void {
            for ($index = 0; $index < $operations; ++$index) {
                $operation();
            }
        };
    }

    $watcher = new ModelWatcher($redactor, ['hydrations' => true]);
    $models = [new Chirp];
    $scenarios['retrieved'] = static function (int $operations) use ($watcher, $models, $application): void {
        Telescope::startRecording($application->make('cache'));
        for ($index = 0; $index < $operations; ++$index) {
            $watcher->recordAction('eloquent.retrieved: ' . Chirp::class, $models);
        }

        if ($watcher->getHydration(Chirp::class)->content['count'] !== $operations) {
            throw new RuntimeException('Unexpected number of model hydrations.');
        }

        Telescope::stopRecording();
        Telescope::flushEntries();
        $watcher->flushHydrations();
    };

    $repository = new DatabaseEntriesRepository('benchmark');
    $batch = (string) Str::orderedUuid();
    $migrated = false;
    foreach ([0, 1, 100] as $size) {
        $scenarios["write-{$size}"] = static function (int $operations) use ($size, $application, $repository, $batch, &$migrated): void {
            $database = $application->make('db')->connection('benchmark');

            if (! $migrated) {
                (require dirname(__DIR__, 3) . '/src/telescope/database/migrations/2025_02_08_000000_create_telescope_entries_table.php')->up();
                $migrated = true;
            }

            $database->beginTransaction();

            try {
                for ($index = 0; $index < $operations; ++$index) {
                    $entries = [];
                    for ($row = 0; $row < max(1, $size); ++$row) {
                        $entry = IncomingEntry::make(['action' => 'updated', 'model' => 'Order'])->type(EntryType::MODEL)->batchId($batch);
                        if ($size > 0) {
                            $entry->tags(["order:{$row}", 'warehouse:7']);
                        }

                        $entries[] = $entry;
                    }

                    $repository->store(new Collection($entries));
                }
            } finally {
                $database->rollBack();
            }
        };
    }

    MicroBenchmark::run($scenarios);
} finally {
    Runtime::setHookFlags($flags);

    try {
        $application->terminate();
    } finally {
        HandleExceptions::release($application);
    }
}
