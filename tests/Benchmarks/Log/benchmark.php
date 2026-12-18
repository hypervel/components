#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Coordinator\Constants;
use Hypervel\Coordinator\CoordinatorManager;
use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\HttpServer\Server;
use Hypervel\Log\Logger;
use Hypervel\Log\Processors\UidProcessor;
use Hypervel\Support\Facades\Log;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\Http\Fixtures\NullResponse;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use Monolog\Level;
use Monolog\LogRecord;
use Psr\Log\NullLogger;
use Swoole\Coroutine;
use Swoole\Http\Request;

use function Hypervel\Coroutine\parallel;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

Bootstrapper::bootstrap();
$path = tempnam(sys_get_temp_dir(), 'hypervel-log-');
if ($path === false) {
    throw new RuntimeException('Cannot create the benchmark log file.');
}

$application = null;

try {
    $application = Application::create(options: ['load_environment_variables' => false]);
    $application->make('config')->set([
        'logging.default' => 'stack',
        'logging.channels.stack' => ['driver' => 'stack', 'channels' => ['single']],
        'logging.channels.single' => [
            'driver' => 'single',
            'path' => $path,
            'level' => 'info',
            'replace_placeholders' => true,
        ],
    ]);
    $application->make('router')->get('/log', static function (): array {
        Log::info('Read entry {id}', ['id' => 42]);

        return ['ok' => true];
    });

    $server = new Server($application);
    $server->bootstrapForServer('http');
    CoordinatorManager::until(Constants::WORKER_START)->resume();

    $request = Request::create();
    $raw = "GET /log HTTP/1.1\r\nHost: example.test\r\n\r\n";
    if ($request->parse($raw) !== strlen($raw) || ! $request->isCompleted()) {
        throw new RuntimeException('The log request did not parse.');
    }

    $response = new NullResponse;
    $serve = static fn () => $server->onRequest($request, $response);
    $scenarios['request-log'] = static function (int $operations) use ($serve): void {
        for ($index = 0; $index < $operations; ++$index) {
            $coroutine = Coroutine::create($serve);

            if (Coroutine::exists($coroutine)) {
                Coroutine::join([$coroutine]);
            }
        }
    };

    MicroBenchmark::runInCoroutine(static fn () => $scenarios['request-log'](1));
    if ($response->status !== 200 || $response->content !== '{"ok":true}' || ! str_contains(file_get_contents($path), 'Read entry 42')) {
        throw new RuntimeException('The log request did not write the expected record.');
    }

    $manager = $application->make('log');
    $logger = $manager->channel('stack');
    $handler = $logger->getLogger()->getHandlers()[0];
    $formatter = $handler->getFormatter();
    $record = new LogRecord(new DateTimeImmutable, 'test', Level::Info, 'Read entry 42', ['id' => 42]);
    $processor = new UidProcessor;
    $silent = new Logger(new NullLogger);
    $writers = array_fill(0, 16, static function () use ($logger): void {
        for ($index = 0; $index < 20; ++$index) {
            $logger->info('Read entry {id}', ['id' => 42]);
        }
    });

    foreach ([
        'default-channel' => static fn () => $manager->channel(),
        'named-channel' => static fn () => $manager->channel('single'),
        'filtered' => static fn () => $manager->debug('not logged'),
        'wrapper' => static fn () => $silent->info('hello'),
        'uid' => static fn () => $processor->getUid(),
        'format' => static fn () => $formatter->format($record),
        'handler' => static fn () => $handler->handle(clone $record),
        'write' => static fn () => $logger->info('Read entry {id}', ['id' => 42]),
        'facade' => static fn () => Log::info('Read entry {id}', ['id' => 42]),
        'concurrent-320' => static fn () => parallel($writers),
    ] as $name => $callback) {
        $scenarios[$name] = static function (int $operations) use ($callback): void {
            for ($index = 0; $index < $operations; ++$index) {
                $callback();
            }
        };
    }

    MicroBenchmark::run($scenarios);
} finally {
    try {
        $application?->terminate();
    } finally {
        if ($application !== null) {
            HandleExceptions::release($application);
        }

        unlink($path);
    }
}
