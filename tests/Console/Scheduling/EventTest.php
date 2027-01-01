<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console\Scheduling;

use Closure;
use DateInvalidTimeZoneException;
use DateTimeZone;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\EventMutex;
use Hypervel\Container\Container;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Console\Kernel as KernelContract;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Mail\Mailer;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Mail\Message;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Mime\Email;
use Symfony\Component\Process\Process;
use Throwable;

use function array_map;
use function array_shift;
use function date_default_timezone_get;
use function date_default_timezone_set;
use function hash;
use function strlen;

enum EventTestTimezoneStringEnum: string
{
    case NewYork = 'America/New_York';
    case London = 'Europe/London';
}

enum EventTestTimezoneIntEnum: int
{
    case Zone1 = 1;
    case Zone2 = 2;
}

enum EventTestTimezoneUnitEnum
{
    case UTC;
    case EST;
}

enum ScheduledEventTestEnvironment: string
{
    case Local = 'local';
    case Production = 'production';
}

class EventTest extends TestCase
{
    use VerifiesDoubles;

    protected ?Container $container = null;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->container = new Application;
        Container::setInstance($this->container);
        $this->container->instance(Filesystem::class, new Filesystem);
    }

    public function testSendOutputTo(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -v');

        $event->sendOutputTo($output = 'test.log');

        $kernel = Double::for(KernelContract::class)->strict();
        $kernel->expects('output')
            ->returns($result = 'PHP 8.3.17 (cli) (built: Feb 11 2025 22:03:03) (NTS)');

        $filesystem = Double::for(Filesystem::class)->strict();
        $filesystem->expects('put')
            ->with($output, $result)
            ->returns(strlen($result));

        $this->container->instance(KernelContract::class, $kernel);
        $this->container->instance(Filesystem::class, $filesystem);

        $event->writeOutput($this->container);
    }

    public function testDaysOfMonthMethod(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');

        $event->daysOfMonth(1, 15);
        $this->assertSame('0 0 1,15 * *', $event->getExpression());

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');
        $event->daysOfMonth([1, 10, 20, 30]);
        $this->assertSame('0 0 1,10,20,30 * *', $event->getExpression());

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');
        $event->daysOfMonth(days: [1, 15]);
        $this->assertSame('0 0 1,15 * *', $event->getExpression());

        $event->daysOfMonth([1, 2], 15);
        $this->assertSame('0 0 1,2,15 * *', $event->getExpression());
    }

    public function testEventDoesNotRunWhenPausedByDefault(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');

        $this->assertFalse($event->runsWhenPaused());
    }

    public function testEventRunsWhenMarkedAsEvenWhenPaused(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');
        $event->evenWhenPaused();

        $this->assertTrue($event->runsWhenPaused());
    }

    public function testNeverCheckedRepeatableEventIsNotReadyToRepeat(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');
        $event->repeatSeconds = 1;

        $this->assertFalse($event->shouldRepeatNow());
    }

    public function testRunIndicatesWhenSkippedBecauseOverlapping(): void
    {
        $beforeCallbackCalled = false;
        $event = new class(new EventMutex(CoordinationCache::make()), 'php -i') extends Event {
            public bool $executed = false;

            /**
             * Run the command process.
             */
            protected function execute(ContainerContract $container): int
            {
                $this->executed = true;

                return 0;
            }
        };

        $event->withoutOverlapping();
        $this->assertNotNull($event->mutex->acquire($event));
        $event->before(function () use (&$beforeCallbackCalled): void {
            $beforeCallbackCalled = true;
        });

        $this->assertNull($event->run($this->container));
        $this->assertTrue($event->skippedBecauseOverlapping);
        $this->assertFalse($event->executed);
        $this->assertFalse($beforeCallbackCalled);
    }

    public function testRunResetsSkippedBecauseOverlapping(): void
    {
        $lock = Double::for(Lock::class)->strict();
        $eventMutex = new EventMutex(CoordinationCache::withLock($lock));
        $event = new class($eventMutex, 'php -i') extends Event {
            public int $executions = 0;

            /**
             * Run the command process.
             */
            protected function execute(ContainerContract $container): int
            {
                ++$this->executions;

                return 0;
            }
        };

        $lock->expects('acquire')->times(2)->returns(false, true);
        $lock->expects('release')->returns(true);
        $event->withoutOverlapping();

        $this->assertNull($event->run($this->container));
        $this->assertTrue($event->skippedBecauseOverlapping);

        $event->run($this->container);

        $this->assertFalse($event->skippedBecauseOverlapping);
        $this->assertSame(1, $event->executions);
    }

    public function testReusedEventClearsCurrentExitCodeWhenSkippedOrBeforeCallbackThrows(): void
    {
        $lock = Double::for(Lock::class)->strict();
        $eventMutex = new EventMutex(CoordinationCache::withLock($lock));
        $throwBefore = false;
        $event = new class($eventMutex, 'php -i') extends Event {
            /** @var list<int> */
            public array $codes = [1, 0];

            /**
             * Run the command process.
             */
            protected function execute(ContainerContract $container): int
            {
                return array_shift($this->codes) ?? 0;
            }
        };

        $lock->expects('acquire')->times(4)->returns(true, false, true, true);
        $lock->expects('release')->times(3)->returns(true);
        $event->withoutOverlapping();
        $event->before(function () use (&$throwBefore): void {
            if ($throwBefore) {
                throw new RuntimeException('before callback failed');
            }
        });

        $event->run($this->container);
        $this->assertSame(1, $event->exitCode());
        $this->assertSame(1, $event->exitCode);

        $event->run($this->container);
        $this->assertTrue($event->wasSkippedDueToOverlapping());
        $this->assertNull($event->exitCode());
        $this->assertSame(1, $event->exitCode);

        $throwBefore = true;

        try {
            $event->run($this->container);
            $this->fail('The before callback exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('before callback failed', $exception->getMessage());
        }

        $this->assertNull($event->exitCode());
        $this->assertSame(1, $event->exitCode);

        $throwBefore = false;
        $event->run($this->container);
        $this->assertFalse($event->wasSkippedDueToOverlapping());
        $this->assertSame(0, $event->exitCode());
        $this->assertSame(0, $event->exitCode);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTerminationReleasesAnOwnedLockOnceUnlessDisabled(bool $releaseOnSignal): void
    {
        $lock = Double::for(Lock::class)->strict();
        $mutex = new EventMutex(CoordinationCache::withLock($lock));
        $lock->expects('acquire')->returns(true);
        $released = false;
        $lock->expects('release')->resolves(static function () use (&$released): bool {
            $released = true;

            return true;
        });

        $event = new EventTestExecutableEvent($mutex);
        $event->withoutOverlapping(releaseOnTerminationSignals: $releaseOnSignal);
        $event->releaseMutexOnTerminationSignal();
        $this->assertFalse($released);

        $event->before(function () use ($event, $releaseOnSignal, &$released): void {
            $event->releaseMutexOnTerminationSignal();
            $this->assertSame($releaseOnSignal, $released);
        });

        $event->run($this->container);
        $this->assertTrue($released);
    }

    public function testStartFailureRemainsPrimaryWhenMutexCleanupFails(): void
    {
        $lock = Double::for(Lock::class)->strict();
        $mutex = new EventMutex(CoordinationCache::withLock($lock));
        $lock->expects('acquire')->returns(true);
        $lock->expects('release')->throws(new RuntimeException('mutex cleanup failed'));

        $event = new Event($mutex, 'php -i');
        $event->withoutOverlapping();
        $event->before(fn () => throw new RuntimeException('before callback failed'));

        try {
            $event->run($this->container);
            $this->fail('The before callback exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('before callback failed', $exception->getMessage());
        }

        $event->releaseMutexOnTerminationSignal();
    }

    public function testOutputFailureStillRunsAfterCallbacksAndReleasesMutex(): void
    {
        $afterCalled = false;
        $lock = Double::for(Lock::class)->strict();
        $mutex = new EventMutex(CoordinationCache::withLock($lock));
        $lock->expects('acquire')->returns(true);
        $lock->expects('release')->returns(true);

        $event = new EventTestExecutableEvent($mutex);
        $event->withoutOverlapping();
        $event->sendOutputTo($output = 'test.log');
        $event->after(function () use (&$afterCalled): void {
            $afterCalled = true;
        });

        $filesystem = Double::for(Filesystem::class)->strict();
        $filesystem->expects('put')->with($output, 'output')->returns(false);
        $this->container->instance(Filesystem::class, $filesystem);

        try {
            $event->run($this->container);
            $this->fail('The output exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to write the scheduled event output to [test.log].', $exception->getMessage());
        }

        $this->assertTrue($afterCalled);
        $this->assertSame(0, $event->exitCode());
    }

    public function testAfterCallbackFailureRemainsPrimaryWhenMutexCleanupFails(): void
    {
        $lock = Double::for(Lock::class)->strict();
        $mutex = new EventMutex(CoordinationCache::withLock($lock));
        $lock->expects('acquire')->returns(true);
        $lock->expects('release')->throws(new RuntimeException('mutex cleanup failed'));

        $event = new EventTestExecutableEvent($mutex);
        $event->withoutOverlapping();
        $event->after(fn () => throw new RuntimeException('after callback failed'));

        try {
            $event->run($this->container);
            $this->fail('The after callback exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('after callback failed', $exception->getMessage());
        }

        $event->releaseMutexOnTerminationSignal();
    }

    #[TestWith(['start', false])]
    #[TestWith(['start', true])]
    #[TestWith(['after', false])]
    #[TestWith(['after', true])]
    #[TestWith(['output', false])]
    #[TestWith(['output', true])]
    public function testCancellationDuringCleanupSupersedesAnEarlierFailure(string $failurePhase, bool $cleanupThrows): void
    {
        $cancellation = new CanceledException('Cleanup canceled.');
        $cleanup = $cleanupThrows ? new RuntimeException('Cleanup failed.') : null;
        $cancel = static function () use ($cancellation, $cleanup): never {
            try {
                throw $cancellation;
            } finally {
                if ($cleanup !== null) {
                    throw $cleanup;
                }
            }
        };
        $lock = Double::for(Lock::class)->strict();
        $mutex = new EventMutex(CoordinationCache::withLock($lock));
        $lock->expects('acquire')->returns(true);
        $event = new EventTestExecutableEvent($mutex);
        $event->withoutOverlapping();

        if ($failurePhase === 'output') {
            $event->sendOutputTo('test.log')->after($cancel);
            $filesystem = Double::for(Filesystem::class)->strict();
            $filesystem->expects('put')->with('test.log', 'output')->returns(false);
            $this->container->instance(Filesystem::class, $filesystem);
            $lock->expects('release')->returns(true);
        } else {
            $event->{$failurePhase === 'start' ? 'before' : 'after'}(static fn () => throw new RuntimeException('Earlier failure.'));
            $lock->expects('release')->resolves($cancel);
        }

        try {
            $event->run($this->container);
            $this->fail('Expected cancellation to supersede the earlier failure.');
        } catch (Throwable $exception) {
            $this->assertSame($cleanup ?? $cancellation, $exception);
        }

        $event->releaseMutexOnTerminationSignal();
    }

    public function testExitPublicationFailureStillRunsCallbacksAndReleasesMutex(): void
    {
        $afterCalled = false;
        $lock = Double::for(Lock::class)->strict();
        $mutex = new EventMutex(CoordinationCache::withLock($lock));
        $lock->expects('acquire')->returns(true);
        $lock->expects('release')->returns(true);

        $event = new EventTestFailingExitCodeEvent($mutex);
        $event->withoutOverlapping();
        $event->after(function () use (&$afterCalled): void {
            $afterCalled = true;
        });

        try {
            $event->run($this->container);
            $this->fail('The exit publication exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('exit publication failed', $exception->getMessage());
        }

        $this->assertTrue($afterCalled);
    }

    public function testAppendOutput(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -v');

        $event->appendOutputTo($output = 'test.log');

        $kernel = Double::for(KernelContract::class)->strict();
        $kernel->expects('output')
            ->returns($result = 'PHP 8.3.17 (cli) (built: Feb 11 2025 22:03:03) (NTS)');

        $filesystem = Double::for(Filesystem::class)->strict();
        $filesystem->expects('append')
            ->with($output, $result)
            ->returns(strlen($result));

        $this->container->instance(KernelContract::class, $kernel);
        $this->container->instance(Filesystem::class, $filesystem);

        $event->writeOutput($this->container);
    }

    public function testWriteOutputRejectsFailedWrites(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -v');
        $event->sendOutputTo($output = 'test.log');

        $kernel = Double::for(KernelContract::class)->strict();
        $kernel->expects('output')->returns($result = 'output');

        $filesystem = Double::for(Filesystem::class)->strict();
        $filesystem->expects('put')->with($output, $result)->returns(false);

        $this->container->instance(KernelContract::class, $kernel);
        $this->container->instance(Filesystem::class, $filesystem);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Unable to write the scheduled event output to [test.log].');

        $event->writeOutput($this->container);
    }

    public function testWriteOutputRejectsPartialWrites(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -v');
        $event->appendOutputTo($output = 'test.log');

        $kernel = Double::for(KernelContract::class)->strict();
        $kernel->expects('output')->returns($result = 'output');

        $filesystem = Double::for(Filesystem::class)->strict();
        $filesystem->expects('append')->with($output, $result)->returns(3);

        $this->container->instance(KernelContract::class, $kernel);
        $this->container->instance(Filesystem::class, $filesystem);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Unable to write the scheduled event output to [test.log].');

        $event->writeOutput($this->container);
    }

    public function testOutputCallbackSurfacesReadFailureAfterFileCheck(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -v');
        $event->sendOutputTo($output = 'test.log');
        $event->thenWithOutput(fn (Stringable $output) => $output);

        $filesystem = Double::for(Filesystem::class)->strict();
        $filesystem->expects('isFile')->with($output)->returns(true);
        $filesystem->expects('get')->with($output)->throws(
            new FileNotFoundException("Unable to read file at path {$output}.")
        );

        $this->container->instance(Filesystem::class, $filesystem);

        $this->expectException(FileNotFoundException::class);
        $this->expectExceptionMessageIs('Unable to read file at path test.log.');

        $event->finish($this->container, 0);
    }

    #[TestWith(['0', '0'])]
    #[TestWith(['', 'Scheduled Job Output For [php -v]'])]
    #[TestWith([null, 'Scheduled Job Output For [php -v]'])]
    public function testEmailOutputUsesTheMailContractCallback(?string $description, string $subject): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -v');
        $event->sendOutputTo($output = 'test.log');
        if ($description !== null) {
            $event->description($description);
        }
        $event->emailOutputTo($addresses = ['taylor@example.com']);

        $filesystem = Double::for(Filesystem::class)->strict();
        $filesystem->expects('isFile')->with($output)->returns(true);
        $filesystem->expects('get')->with($output)->returns('captured output');

        $mailer = Double::for(Mailer::class)->strict();
        $mailer->expects('raw')
            ->with('captured output', Argument::type(Closure::class))
            ->resolves(function (string $text, Closure $callback) use ($addresses, $subject) {
                $message = new Message(new Email);
                $callback($message);

                $this->assertSame('captured output', $text);
                $this->assertSame($addresses, array_map(
                    static fn ($address) => $address->getAddress(),
                    $message->getSymfonyMessage()->getTo()
                ));
                $this->assertSame($subject, $message->getSymfonyMessage()->getSubject());

                return null;
            });

        $this->container->instance(Filesystem::class, $filesystem);
        $this->container->instance(Mailer::class, $mailer);

        $event->callAfterCallbacks($this->container);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testOutputCancellationReleasesTheMutexWithoutRunningAfterCallbacks(bool $cleanupThrows): void
    {
        $cancellation = new CanceledException('Output write canceled.');
        $cleanup = $cleanupThrows ? new RuntimeException('Output cleanup failed.') : null;
        $afterCalled = false;
        $lock = Double::for(Lock::class)->strict();
        $mutex = new EventMutex(CoordinationCache::withLock($lock));
        $lock->expects('acquire')->returns(true);
        $lock->expects('release')->returns(true);
        $event = new EventTestExecutableEvent($mutex);
        $event->withoutOverlapping()->sendOutputTo('test.log');
        $event->after(static function () use (&$afterCalled): void {
            $afterCalled = true;
        });
        $filesystem = Double::for(Filesystem::class)->strict();
        $filesystem->expects('put')->with('test.log', 'output')->resolves(
            static function () use ($cancellation, $cleanup): never {
                try {
                    throw $cancellation;
                } finally {
                    if ($cleanup !== null) {
                        throw $cleanup;
                    }
                }
            }
        );
        $this->container->instance(Filesystem::class, $filesystem);

        try {
            $event->run($this->container);
            $this->fail('Expected output cancellation to escape.');
        } catch (Throwable $exception) {
            $this->assertSame($cleanup ?? $cancellation, $exception);
        }

        $this->assertFalse($afterCalled);
        $event->releaseMutexOnTerminationSignal();
    }

    public function testNextRunDate(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');
        $event->dailyAt('10:15');

        $this->assertSame('10:15:00', $event->nextRunDate()->toTimeString());
    }

    public function testNextRunDateWithTimezoneObject(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');
        $event->dailyAt('10:15')->timezone(new DateTimeZone('Asia/Tokyo'));

        $nextRunDate = $event->nextRunDate();

        $this->assertSame('10:15:00', $nextRunDate->toTimeString());
        $this->assertSame('Asia/Tokyo', $nextRunDate->getTimezone()->getName());
    }

    public function testCustomMutexName(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');
        $event->description('Fancy command description');

        $this->assertSame(
            'framework' . DIRECTORY_SEPARATOR . 'schedule-' . hash('xxh128', $event->getExpression() . Event::normalizeCommand('php -i')),
            $event->mutexName()
        );

        $event->createMutexNameUsing(function (Event $event): string {
            return Str::slug($event->description);
        });

        $this->assertSame('fancy-command-description', $event->mutexName());
    }

    public function testBeforeAndAfterCallbacksCanReceiveEvent(): void
    {
        $beforeEvent = null;
        $afterEvent = null;
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');

        $event->before(function (Event $event) use (&$beforeEvent): void {
            $beforeEvent = $event;
        });
        $event->after(function (Event $event) use (&$afterEvent): void {
            $afterEvent = $event;
        });

        $event->callBeforeCallbacks($this->container);
        $event->callAfterCallbacks($this->container);

        $this->assertSame($event, $beforeEvent);
        $this->assertSame($event, $afterEvent);
    }

    public function testFilterCallbacksCanReceiveEvent(): void
    {
        $filterEvent = null;
        $rejectEvent = null;
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');

        $event->when(function (Event $event) use (&$filterEvent): bool {
            $filterEvent = $event;

            return true;
        });
        $event->skip(function (Event $event) use (&$rejectEvent): bool {
            $rejectEvent = $event;

            return false;
        });

        $this->assertTrue($event->filtersPass($this->container));
        $this->assertSame($event, $filterEvent);
        $this->assertSame($event, $rejectEvent);
    }

    public function testEventCallbackResolvesByTypeRegardlessOfParameterName(): void
    {
        $beforeEvent = null;
        $filterEvent = null;
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');

        $event->before(function (Event $scheduledEvent) use (&$beforeEvent): void {
            $beforeEvent = $scheduledEvent;
        });
        $event->when(function (Event $scheduledEvent) use (&$filterEvent): bool {
            $filterEvent = $scheduledEvent;

            return true;
        });

        $event->callBeforeCallbacks($this->container);
        $this->assertTrue($event->filtersPass($this->container));

        $this->assertSame($event, $beforeEvent);
        $this->assertSame($event, $filterEvent);
    }

    public function testEventCallbackDoesNotInjectIntoUnrelatedTypedParameters(): void
    {
        $value = new Stringable('injected-string');
        $received = null;
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');

        $this->container->instance(Stringable::class, $value);
        $event->before(function (Stringable $string) use (&$received): void {
            $received = $string;
        });

        $event->callBeforeCallbacks($this->container);

        $this->assertSame($value, $received);
    }

    public function testFilterCallbacksMayBeInvokableObjects(): void
    {
        $filter = new EventTestInvokableFilter(true);
        $reject = new EventTestInvokableFilter(false);
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');

        $event->when($filter);
        $event->skip($reject);

        $this->assertTrue($event->filtersPass($this->container));
        $this->assertSame(1, $filter->calls);
        $this->assertSame(1, $reject->calls);
    }

    public function testSuccessFailureAndOutputCallbacksCanReceiveEvent(): void
    {
        $successEvent = null;
        $failureEvent = null;
        $outputEvent = null;
        $outputValue = null;
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');
        $event->sendOutputTo($output = 'test.log');

        $filesystem = Double::for(Filesystem::class)->strict();
        $filesystem->expects('isFile')->times(2)->with($output)->returns(true);
        $filesystem->expects('get')->times(2)->with($output)->returns('captured output');
        $this->container->instance(Filesystem::class, $filesystem);

        $event->onSuccess(function (Event $scheduledEvent) use (&$successEvent): void {
            $successEvent = $scheduledEvent;
        });
        $event->onFailure(function (Event $scheduledEvent) use (&$failureEvent): void {
            $failureEvent = $scheduledEvent;
        });
        $event->thenWithOutput(function (Event $scheduledEvent, Stringable $output) use (&$outputEvent, &$outputValue): void {
            $outputEvent = $scheduledEvent;
            $outputValue = (string) $output;
        });

        $event->finish($this->container, 0);

        $this->assertSame($event, $successEvent);
        $this->assertNull($failureEvent);
        $this->assertSame($event, $outputEvent);
        $this->assertSame('captured output', $outputValue);

        $event->finish($this->container, 1);

        $this->assertSame($event, $failureEvent);
    }

    public function testTimezoneAcceptsStringBackedEnum(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');

        $event->timezone(EventTestTimezoneStringEnum::NewYork);

        // String-backed enum value should be used
        $this->assertSame('America/New_York', $event->timezone);
    }

    public function testTimezoneAcceptsUnitEnum(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');

        $event->timezone(EventTestTimezoneUnitEnum::UTC);

        // Unit enum name should be used
        $this->assertSame('UTC', $event->timezone);
    }

    public function testTimezoneRejectsAnUnknownZoneWhenItIsSet(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');

        $this->expectException(DateInvalidTimeZoneException::class);

        $event->timezone(EventTestTimezoneIntEnum::Zone1);
    }

    public function testTimezoneAcceptsDateTimeZoneObject(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');

        $tz = new DateTimeZone('UTC');
        $event->timezone($tz);

        // DateTimeZone object should be preserved
        $this->assertSame($tz, $event->timezone);
    }

    public function testBasicCronCompilation(): void
    {
        $appDouble = Double::for(ApplicationContract::class, override: true)->strict();
        $app = $appDouble->instance();
        $appDouble->expects('isDownForMaintenance')->times(3)->returns(false);
        $appDouble->expects('environment')->times(3)->returns('production');
        $appDouble->allows('call')->resolves(fn (callable $callback): bool => $callback());

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo');
        $this->assertSame('* * * * *', $event->getExpression());
        $this->assertTrue($event->isDue($app));
        $this->assertTrue($event->skip(function (): bool {
            return true;
        })->isDue($app));
        $this->assertFalse($event->skip(function (): bool {
            return true;
        })->filtersPass($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo');
        $this->assertSame('* * * * *', $event->getExpression());
        $this->assertFalse($event->environments('local')->isDue($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo');
        $this->assertSame('* * * * *', $event->getExpression());
        $this->assertFalse($event->when(function (): bool {
            return false;
        })->filtersPass($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo');
        $this->assertSame('* * * * *', $event->getExpression());
        $this->assertFalse($event->when(false)->filtersPass($app));

        // chained rules should be commutative
        $eventA = new Event(new EventMutex(CoordinationCache::make()), 'php foo');
        $eventB = new Event(new EventMutex(CoordinationCache::make()), 'php foo');
        $this->assertEquals(
            $eventA->daily()->hourly()->getExpression(),
            $eventB->hourly()->daily()->getExpression()
        );

        $eventA = new Event(new EventMutex(CoordinationCache::make()), 'php foo');
        $eventB = new Event(new EventMutex(CoordinationCache::make()), 'php foo');
        $this->assertEquals(
            $eventA->weekdays()->hourly()->getExpression(),
            $eventB->hourly()->weekdays()->getExpression()
        );
    }

    public function testEventIsDueCheck(): void
    {
        $appDouble = Double::for(ApplicationContract::class, override: true)->strict();
        $app = $appDouble->instance();
        $appDouble->expects('isDownForMaintenance')->times(2)->returns(false);
        $appDouble->expects('environment')->times(2)->returns('production');
        CarbonImmutable::setTestNow(CarbonImmutable::create(2015, 1, 1, 0, 0, 0));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo');
        $this->assertSame('* * * * 4', $event->thursdays()->getExpression());
        $this->assertTrue($event->isDue($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo');
        $this->assertSame('0 19 * * 3', $event->wednesdays()->at('19:00')->timezone('EST')->getExpression());
        $this->assertTrue($event->isDue($app));
    }

    public function testEventIsDueAtUsesGivenTime(): void
    {
        $appDouble = Double::for(ApplicationContract::class, override: true)->strict();
        $app = $appDouble->instance();
        $appDouble->allows('isDownForMaintenance')->returns(false);
        $appDouble->allows('environment')->returns('production');

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-29 13:00:00'));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo');
        $event->dailyAt('13:00');

        $this->assertFalse($event->isDueAt($app, CarbonImmutable::parse('2026-05-29 12:59:59')));
        $this->assertTrue($event->isDueAt($app, CarbonImmutable::parse('2026-05-29 13:00:00')));
    }

    public function testEventIsDueAtUsesEventTimezone(): void
    {
        $appDouble = Double::for(ApplicationContract::class, override: true)->strict();
        $app = $appDouble->instance();
        $appDouble->allows('isDownForMaintenance')->returns(false);
        $appDouble->allows('environment')->returns('production');

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo');
        $event->dailyAt('09:00')->timezone('America/New_York');

        $this->assertTrue($event->isDueAt($app, CarbonImmutable::parse('2026-05-29 13:00:00', 'UTC')));
        $this->assertFalse($event->isDueAt($app, CarbonImmutable::parse('2026-05-29 12:59:59', 'UTC')));
    }

    public function testEventTimezoneIsKeptDuringApplicationTimezoneClockChange(): void
    {
        $appDouble = Double::for(ApplicationContract::class, override: true)->strict();
        $app = $appDouble->instance();
        $appDouble->allows('isDownForMaintenance')->returns(false);
        $appDouble->allows('environment')->returns('production');

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo');
        $event->dailyAt('02:30')->timezone('UTC');

        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Vienna');

        try {
            $this->assertTrue($event->isDueAt($app, CarbonImmutable::parse('2026-03-29 02:30:00', 'UTC')));
            $this->assertFalse($event->isDueAt($app, CarbonImmutable::parse('2026-03-29 03:30:00', 'UTC')));
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }

    public function testTimeBetweenChecks(): void
    {
        $app = $this->container;

        CarbonImmutable::setTestNow(CarbonImmutable::today()->addHours(9));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertTrue($event->between('8:00', '10:00')->filtersPass($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertTrue($event->between('9:00', '9:00')->filtersPass($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertTrue($event->between('23:00', '10:00')->filtersPass($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertTrue($event->between('8:00', '6:00')->filtersPass($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertFalse($event->between('10:00', '11:00')->filtersPass($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertFalse($event->between('10:00', '8:00')->filtersPass($app));
    }

    public function testTimeBetweenIsEvaluatedUsingTheCurrentTime(): void
    {
        $appDouble = Double::for(ApplicationContract::class, override: true)->strict();
        $app = $appDouble->instance();
        $appDouble->allows('call')->resolves(fn (callable $callback, array $parameters): bool => $callback(...$parameters));

        CarbonImmutable::setTestNow('2026-05-29 09:00:00');

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $event->between('8:00', '10:00');

        $this->assertTrue($event->filtersPass($app));

        CarbonImmutable::setTestNow('2026-05-29 11:00:00');

        $this->assertFalse($event->filtersPass($app));
    }

    public function testTimeBetweenComparesSeconds(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-29 09:00:30', 'UTC'));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertTrue($event->between('9:00:30', '9:01')->filtersPass($this->container));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertFalse($event->between('9:00:31', '9:01')->filtersPass($this->container));
    }

    #[TestWith(['9am'])]
    #[TestWith(['24:00'])]
    #[TestWith(['2026-05-29 09:00'])]
    public function testTimeBetweenRejectsAnInvalidTimeWhenItIsDeclared(string $time): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs("The time [{$time}] must be a 24-hour clock time such as 9:30 or 21:05:00.");

        $event->between('8:00', $time);
    }

    public function testTimeBetweenChecksTimezoneCallOrder(): void
    {
        $app = $this->container;

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2024-07-01 09:00:00', 'UTC'));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertTrue($event->timezone('Europe/Rome')->between('10:00', '12:00')->filtersPass($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertTrue($event->between('10:00', '12:00')->timezone('Europe/Rome')->filtersPass($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertFalse($event->timezone('Europe/Rome')->unlessBetween('10:00', '12:00')->filtersPass($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertFalse($event->unlessBetween('10:00', '12:00')->timezone('Europe/Rome')->filtersPass($app));
    }

    public function testTimeUnlessBetweenChecks(): void
    {
        $app = $this->container;

        CarbonImmutable::setTestNow(CarbonImmutable::today()->addHours(9));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertFalse($event->unlessBetween('8:00', '10:00')->filtersPass($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertFalse($event->unlessBetween('9:00', '9:00')->filtersPass($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertFalse($event->unlessBetween('23:00', '10:00')->filtersPass($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertFalse($event->unlessBetween('8:00', '6:00')->filtersPass($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertTrue($event->unlessBetween('10:00', '11:00')->filtersPass($app));

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo', 'UTC');
        $this->assertTrue($event->unlessBetween('10:00', '8:00')->filtersPass($app));
    }

    public function testEnvironmentsWithEnums(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php foo');

        $event->environments(ScheduledEventTestEnvironment::Production);
        $this->assertSame(['production'], $event->environments);
        $this->assertTrue($event->runsInEnvironment('production'));
        $this->assertFalse($event->runsInEnvironment('local'));

        $event->environments([ScheduledEventTestEnvironment::Local, 'staging']);
        $this->assertSame(['local', 'staging'], $event->environments);

        $event->environments(ScheduledEventTestEnvironment::Local, ScheduledEventTestEnvironment::Production);
        $this->assertSame(['local', 'production'], $event->environments);
    }
}

class EventTestInvokableFilter
{
    public int $calls = 0;

    /**
     * Create a new filter instance.
     */
    public function __construct(protected bool $result)
    {
    }

    /**
     * Evaluate the filter.
     */
    public function __invoke(): bool
    {
        ++$this->calls;

        return $this->result;
    }
}

class EventTestExecutableEvent extends Event
{
    /**
     * Create a new executable event.
     */
    public function __construct(EventMutex $mutex)
    {
        parent::__construct($mutex, 'test:command');
    }

    /**
     * Execute the event successfully.
     */
    protected function execute(ContainerContract $container): int
    {
        return 0;
    }

    /**
     * Get the event output.
     */
    public function getOutput(ContainerContract $container): ?string
    {
        return 'output';
    }
}

class EventTestFailingExitCodeEvent extends EventTestExecutableEvent
{
    /**
     * Fail when publishing the exit code.
     */
    protected function setExitCode(int $exitCode): void
    {
        throw new RuntimeException('exit publication failed');
    }
}
