<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon\Unit;

use Hyperf\Coroutine\Coroutine;
use Hypervel\Foundation\Testing\Concerns\RunTestsInCoroutine;
use Hypervel\Horizon\ListensForSignals;
use Hypervel\Tests\Horizon\UnitTestCase;

/**
 * @internal
 * @coversNothing
 */
class ListensForSignalsTest extends UnitTestCase
{
    use RunTestsInCoroutine;

    public function testSignalsAreQueuedAndProcessed()
    {
        $listener = new class {
            use ListensForSignals;

            public array $calls = [];

            public function __call(string $method, array $arguments): void
            {
                $this->calls[] = $method;
            }

            public function listen(): void
            {
                $this->listenForSignals();
            }

            public function process(): void
            {
                $this->processPendingSignals();
            }
        };

        $listener->listen();

        $signals = [SIGUSR2 => 'pause', SIGCONT => 'continue', SIGUSR1 => 'restart', SIGTERM => 'terminate'];

        foreach ($signals as $signal => $action) {
            posix_kill(getmypid(), $signal);

            for ($i = 0; $i < 100 && end($listener->calls) !== $action; ++$i) {
                Coroutine::sleep(0.01);
                $listener->process();
            }
        }

        $this->assertSame(array_values($signals), $listener->calls);
    }
}
