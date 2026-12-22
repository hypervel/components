<?php

declare(strict_types=1);

namespace Hypervel\Watcher;

use Hypervel\Coroutine\Coroutine as FrameworkCoroutine;
use Hypervel\Coroutine\WaitGroup;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine;
use Hypervel\Watcher\Driver\DriverInterface;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class Watcher
{
    public function __construct(
        protected DriverInterface $driver,
        protected OutputInterface $output,
        protected ?RestartStrategy $strategy = null,
    ) {
    }

    /**
     * Start watching for file changes.
     */
    public function run(): void
    {
        /** @var Channel<string> $channel */
        $channel = new Channel(999);
        $driverFinished = new WaitGroup(1);
        $driverFailure = null;
        $driverStarted = false;
        $exception = null;
        $restartPending = false;
        $capture = static function (callable $callback) use (&$exception): void {
            try {
                $callback();
            } catch (Throwable $throwable) {
                $exception = FrameworkCoroutine::preferCancellation($exception, $throwable);
            }
        };

        try {
            $this->strategy?->start();

            // @phpstan-ignore hypervel.rawCoroutine (the callback catches every Throwable, including cancellation, and the command rethrows it)
            Coroutine::create(function () use ($channel, $driverFinished, &$driverFailure, &$driverStarted): void {
                $driverStarted = true;

                try {
                    $this->driver->watch($channel);
                } catch (Throwable $throwable) {
                    $driverFailure = $throwable;
                } finally {
                    try {
                        $channel->close();
                    } finally {
                        $driverFinished->done();
                    }
                }
            });

            while (true) {
                $file = $channel->pop($restartPending ? 0.001 : -1);

                if ($file === false) {
                    if ($channel->wasCanceled()) {
                        throw new CanceledException('Waiting for file changes was canceled.');
                    }

                    if ($channel->timedOut()) {
                        $restartPending = false;
                        $this->strategy?->restart();

                        continue;
                    }

                    break;
                }

                if ($driverFailure !== null) {
                    throw $driverFailure;
                }

                $this->output->writeln('<info>File changed:</info> ' . $file);
                $restartPending = true;
            }

            if ($driverFailure !== null) {
                throw $driverFailure;
            }

            if ($restartPending) {
                $this->strategy?->restart();
            }
        } catch (Throwable $throwable) {
            $exception = $throwable;
        } finally {
            $capture(fn () => $this->driver->stop());
            $capture(fn () => $this->strategy?->stop());
            $capture(fn () => $channel->close());

            if ($exception === null || ! FrameworkCoroutine::causedByCancellation($exception)) {
                $capture(function () use ($driverStarted, $driverFinished): void {
                    if ($driverStarted && ! $driverFinished->wait(1.0)) {
                        throw new RuntimeException('The file watcher did not stop within one second.');
                    }
                });
            }
        }

        if ($exception !== null) {
            throw $exception;
        }
    }
}
