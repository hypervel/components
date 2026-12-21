<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing\PHPUnit\Fixtures;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Tests\TestCase;
use SebastianBergmann\Invoker\TimeoutException;
use Swoole\Coroutine\Channel;

use function file_put_contents;
use function getenv;
use function getmypid;
use function pcntl_alarm;
use function pcntl_signal_dispatch;
use function spl_autoload_register;
use function spl_autoload_unregister;

class TimeLimitAlarmFixture extends TestCase
{
    public function testAlarmAtCancellationIsReportedAsTimeout(): void
    {
        Coroutine::create(static function (): void {
            try {
                (new Channel(1))->pop(30);
            } finally {
                posix_kill(getmypid(), SIGALRM);
                pcntl_signal_dispatch();
                file_put_contents((string) getenv('TIME_LIMIT_FIXTURE_LOG'), 'alarm delivered' . PHP_EOL, FILE_APPEND);
            }
        });
    }

    public function testAlarmDuringTimeoutExceptionAutoloadIsReportedAsTimeout(): void
    {
        // Keep the native alarm behind the watchdog so the watchdog is the one that autoloads the exception.
        pcntl_alarm(5);

        $autoloader = static function (string $class): void {
            if ($class === TimeoutException::class) {
                posix_kill(getmypid(), SIGALRM);
                pcntl_signal_dispatch();
            }
        };

        spl_autoload_register($autoloader, prepend: true);

        try {
            (new Channel(1))->pop(30);
        } finally {
            spl_autoload_unregister($autoloader);
        }
    }
}
