<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue\Outbox;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\SignalRegistry;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Queue\Outbox\DatabaseOutboxRepository;
use Hypervel\Queue\Outbox\OutboxMessage;
use Hypervel\Queue\Outbox\OutboxRelay;
use Hypervel\Queue\Outbox\OutboxWorker;
use Hypervel\Queue\Outbox\OutboxWorkerOptions;
use Hypervel\Queue\Worker;
use Hypervel\Support\Sleep;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use WeakReference;

use function array_column;
use function ini_get;
use function ini_set;
use function max;
use function memory_get_usage;
use function usleep;

class OutboxWorkerTest extends TestCase
{
    use VerifiesDoubles;

    protected OutboxRelay&DoubleInterface $relay;

    protected Cache&DoubleInterface $cache;

    protected ExceptionHandler&DoubleInterface $exceptions;

    protected Closure $signalHandler;

    public function testRoundRobinClaimsHaveAnExactJobLimitAndConcurrentPublication(): void
    {
        $worker = $this->worker(['primary', 'secondary']);
        $releaseFirst = new Channel(1);
        $running = 0;
        $peak = 0;
        $finished = 0;
        $this->relay->expects('claim')->with('primary', 2)->returns([$this->message(1), $this->message(2)]);
        $this->relay->expects('claim')->with('secondary', 1)->returns([$this->message(3)]);
        $this->relay->expects('deliver')->times(2)->resolves(function (string $database, array $messages) use ($releaseFirst, &$running, &$peak, &$finished): bool {
            $peak = max($peak, ++$running);

            try {
                if ($database === 'primary') {
                    $this->assertTrue($releaseFirst->pop(2));
                } else {
                    $releaseFirst->push(true);
                }

                $this->assertSame($database === 'primary' ? [1, 2] : [3], array_column($messages, 'id'));
                ++$finished;

                return true;
            } finally {
                --$running;
            }
        });

        $this->assertSame(Worker::EXIT_SUCCESS, $worker->run(null, new OutboxWorkerOptions(batch: 2, concurrency: 2, maxJobs: 3, memory: 1024)));
        $this->assertSame(2, $peak);
        $this->assertSame(2, $finished);
        $this->assertSame(0, $running);
    }

    public function testFailedSourceCoolsDownWithoutDelayingHealthySources(): void
    {
        Sleep::fake();
        $worker = $this->worker(['broken', 'healthy']);
        $failure = new RuntimeException('Connection refused.');
        $this->relay->expects('claim')->with('broken', 1)->throws($failure);
        $this->relay->expects('claim')->with('healthy', 1)->times(3)->returns([$this->message(1)]);
        $this->relay->expects('deliver')->with('healthy', Argument::type('array'))->times(3)->returns(true);
        $this->exceptions->expects('report')->with(Argument::same($failure), ['outbox_database' => 'broken']);

        $this->assertSame(0, $worker->run(null, new OutboxWorkerOptions(batch: 1, sleep: 60, maxJobs: 3, memory: 1024)));
        Sleep::assertNeverSlept();
    }

    public function testStopWhenEmptyTreatsFailedSourcesAsEmptyAndDoesNotRecheckAfterJoining(): void
    {
        Sleep::fake();
        $worker = $this->worker(['broken', 'empty']);
        $failure = new RuntimeException('Missing table.');
        $this->relay->expects('claim')->with('broken', 100)->throws($failure);
        $this->relay->expects('claim')->with('empty', 100)->returns([]);
        $this->exceptions->expects('report')->with(Argument::same($failure), ['outbox_database' => 'broken']);

        $this->assertSame(0, $worker->run(null, new OutboxWorkerOptions(memory: 1024, stopWhenEmpty: true)));
        Sleep::assertNeverSlept();
    }

    public function testOnceVisitsEverySourceWithoutSleepingEvenWhenDeliveryFails(): void
    {
        Sleep::fake();
        $worker = $this->worker(['first', 'second']);
        $this->relay->expects('claim')->with('first', 100)->returns([$this->message(1)]);
        $this->relay->expects('claim')->with('second', 100)->returns([]);
        $this->relay->expects('deliver')->with('first', Argument::type('array'))->returns(false);

        $this->assertSame(0, $worker->run(null, new OutboxWorkerOptions(memory: 1024, once: true)));
        Sleep::assertNeverSlept();
    }

    public function testPinnedSourceDoesNotClaimFromOtherConfiguredDatabases(): void
    {
        $worker = $this->worker(['first', 'second']);
        $this->relay->expects('claim')->with('second', 100)->returns([]);

        $this->assertSame(0, $worker->run('second', new OutboxWorkerOptions(memory: 1024, once: true)));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testBatchIsReleasedDuringPauseOrFailureBackoff(bool $delivered): void
    {
        Sleep::fake();

        // A double would retain the messages in its call history.
        $relay = new class extends OutboxRelay {
            public WeakReference $message;

            public ?Closure $pause = null;

            public function __construct()
            {
            }

            public function claim(string $database, int $limit): array
            {
                $message = new OutboxMessage(1, 'job', 'lease', 1, 'redis', 'default', '{}', [], null, 1, 1);
                $this->message = WeakReference::create($message);

                return [$message];
            }

            public function deliver(string $database, array $messages): bool
            {
                if ($this->pause === null) {
                    usleep(1000);

                    return false;
                }

                ($this->pause)();

                return true;
            }
        };

        $worker = $this->worker(relay: $relay);
        if ($delivered) {
            $relay->pause = fn () => ($this->signalHandler)(SIGUSR2);
        }

        Sleep::whenFakingSleep(function () use ($relay): void {
            ($this->signalHandler)(SIGTERM);
            $this->assertNull($relay->message->get());
        });

        $this->assertSame(0, $worker->run(null, new OutboxWorkerOptions(maxJobs: $delivered ? 2 : 1, memory: 1024)));
        Sleep::assertSleptTimes(1);
    }

    public function testFailureSleepKeepsThePublicationSlotOccupied(): void
    {
        Sleep::fake();
        $worker = $this->worker();
        $claims = 0;
        $this->relay->expects('claim')->times(2)->resolves(function () use (&$claims): array {
            return [$this->message(++$claims)];
        });
        $this->relay->expects('deliver')->times(2)->returns(false, true);
        Sleep::whenFakingSleep(function () use (&$claims): void {
            $this->assertSame(1, $claims);
        });

        $this->assertSame(0, $worker->run(null, new OutboxWorkerOptions(batch: 1, sleep: 0.25, maxJobs: 2, memory: 1024)));
        Sleep::assertSequence([Sleep::usleep(250_000)]);
    }

    public function testEmptyPassSleepsOnceAndSignalStopsFurtherAdmission(): void
    {
        Sleep::fake();
        $worker = $this->worker(['first', 'second']);
        $this->relay->expects('claim')->with('first', 100)->returns([]);
        $this->relay->expects('claim')->with('second', 100)->returns([]);
        Sleep::whenFakingSleep(function (): void { ($this->signalHandler)(SIGTERM); });

        $this->assertSame(0, $worker->run(null, new OutboxWorkerOptions(sleep: 0.25, memory: 1024)));
        Sleep::assertSequence([Sleep::usleep(250_000)]);
    }

    public function testPauseStopsAdmissionUntilTheResumeSignal(): void
    {
        Sleep::fake();
        $worker = $this->worker();
        $claims = 0;
        $sleeps = 0;
        $this->relay->expects('claim')->times(2)->resolves(function () use (&$claims): array {
            return ++$claims === 1 ? [] : [$this->message(1)];
        });
        $this->relay->expects('deliver')->returns(true);
        Sleep::whenFakingSleep(function () use (&$claims, &$sleeps): void {
            $this->assertSame(1, $claims);
            ($this->signalHandler)(++$sleeps === 1 ? SIGUSR2 : SIGCONT);
        });

        $this->assertSame(0, $worker->run(null, new OutboxWorkerOptions(sleep: 0.25, maxJobs: 1, memory: 1024)));
        Sleep::assertSequence([Sleep::usleep(250_000), Sleep::usleep(250_000)]);
    }

    public function testRestartReadsEndTheirCoroutineBeforeClaimingAndRestartStopsAdmission(): void
    {
        $worker = $this->worker();
        CoroutineContext::set('request-only', true);
        $borrowed = false;
        $reads = 0;
        $this->cache->allows('get')->with(Worker::RESTART_SIGNAL_CACHE_KEY)->resolves(function () use (&$borrowed, &$reads): int {
            $this->assertFalse(CoroutineContext::has('request-only'));
            $borrowed = true;
            Coroutine::defer(static function () use (&$borrowed): void { $borrowed = false; });

            return ++$reads === 3 ? 2 : 1;
        });
        $this->relay->expects('claim')->resolves(function () use (&$borrowed): array {
            $this->assertFalse($borrowed);

            return [$this->message(1)];
        });
        $this->relay->expects('deliver')->returns(true);

        $this->assertSame(0, $worker->run(null, new OutboxWorkerOptions(memory: 1024)));
        $this->assertFalse($borrowed);
        $this->cache->received('get')->with(Worker::RESTART_SIGNAL_CACHE_KEY)->times(3);
    }

    public function testRestartSignalIsNotReadWithoutInterruptionPolling(): void
    {
        Worker::$restartable = false;
        $worker = $this->worker();
        $this->relay->expects('claim')->returns([$this->message(1)]);
        $this->relay->expects('deliver')->returns(true);

        $this->assertSame(0, $worker->run(null, new OutboxWorkerOptions(maxJobs: 1, memory: 1024)));
        $this->cache->received('get')->never();
    }

    public function testEscapingTaskFailureStopsAdmissionAndPropagates(): void
    {
        $worker = $this->worker();
        $failure = new RuntimeException('Reporter unavailable.');
        $this->relay->expects('claim')->returns([$this->message(1)]);
        $this->relay->expects('deliver')->throws($failure);

        try {
            $worker->run(null, new OutboxWorkerOptions(memory: 1024));
            $this->fail('Task failure must reach the command.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    public function testCancellationJoinsTaskCleanupBeforeReturningToTheCaller(): void
    {
        $worker = $this->worker();
        $started = new Channel(1);
        $blocker = new Channel(1);
        $released = false;
        $caught = null;
        $this->relay->expects('claim')->returns([$this->message(1)]);
        $this->relay->expects('deliver')->resolves(static function () use ($started, $blocker, &$released): bool {
            Coroutine::defer(static function () use (&$released): void { $released = true; });
            $started->push(true);
            $blocker->pop(5);

            return true;
        });
        $coordinator = Coroutine::create(static function () use ($worker, &$caught): void {
            try {
                $worker->run(null, new OutboxWorkerOptions(maxJobs: 1, memory: 1024));
            } catch (CanceledException $exception) {
                $caught = $exception;
            }
        });

        try {
            $this->assertTrue($started->pop(2));
            EngineCoroutine::cancelById($coordinator, throwException: true);
            Coroutine::join([$coordinator], 2);
            $this->assertFalse(Coroutine::exists($coordinator));
            $this->assertInstanceOf(CanceledException::class, $caught);
            $this->assertTrue($released);
        } finally {
            $blocker->close();
            Coroutine::join([$coordinator], 5);
        }
    }

    public function testMemoryLimitStopsBeforeClaiming(): void
    {
        $this->assertSame(Worker::EXIT_MEMORY_LIMIT, $this->worker()->run(null, new OutboxWorkerOptions(memory: 1)));
    }

    public function testPercentageMemoryLimitControlsAdmission(): void
    {
        $originalLimit = ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) * 4));

        try {
            $worker = $this->worker();
            $this->relay->expects('claim')->with('primary', 100)->returns([]);

            $this->assertSame(Worker::EXIT_SUCCESS, $worker->run(null, new OutboxWorkerOptions(memory: '50%', once: true)));
            $this->assertSame(Worker::EXIT_MEMORY_LIMIT, $this->worker()->run(null, new OutboxWorkerOptions(memory: '1%')));
        } finally {
            ini_set('memory_limit', $originalLimit);
        }
    }

    /**
     * Construct an isolated worker with observable dependencies and signal ownership.
     */
    protected function worker(array $databases = ['primary'], ?OutboxRelay $relay = null): OutboxWorker
    {
        $repository = Double::for(DatabaseOutboxRepository::class)->strict();
        $repository->allows('getDatabases')->returns($databases);
        $this->relay = Double::for(OutboxRelay::class)->strict();
        $this->exceptions = Double::for(ExceptionHandler::class)->strict();
        $this->cache = Double::for(Cache::class)->strict();
        $this->cache->allows('get')->with(Worker::RESTART_SIGNAL_CACHE_KEY)->returns(null);
        $cacheFactory = Double::for(CacheFactory::class)->strict();
        $cacheFactory->allows('store')->returns($this->cache);
        $signals = Double::for(SignalRegistry::class)->strict();
        $signals->expects('register')->resolves(function (object $owner, array $signals, Closure $callback): void {
            $this->assertSame($owner, $callback);
            $this->signalHandler = $callback;
        });
        $signals->expects('unregister')->with(Argument::satisfies(fn (object $owner): bool => $owner === $this->signalHandler));

        return new OutboxWorker($repository, $relay ?? $this->relay, $cacheFactory, $this->exceptions, $signals);
    }

    /**
     * Create a claimed message for worker admission tests.
     */
    protected function message(int $id): OutboxMessage
    {
        return new OutboxMessage($id, "job-{$id}", 'lease', 1, 'redis', 'default', '{}', [], null, 1, 1);
    }
}
