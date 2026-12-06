<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing\PHPUnit\Fixtures;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Tests\TestCase;
use Swoole\Coroutine\Channel;

use function file_put_contents;
use function getenv;
use function getmypid;
use function pcntl_signal_dispatch;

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
}
