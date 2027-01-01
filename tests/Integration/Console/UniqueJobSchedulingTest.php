<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Console\UniqueJobSchedulingTest;

use Hypervel\Bus\DispatchLockContext;
use Hypervel\Bus\Queueable;
use Hypervel\Bus\UniqueLock;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Queue\ShouldBeUnique;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Bus\Dispatchable;
use Hypervel\Queue\Connectors\ConnectorInterface;
use Hypervel\Queue\Events\UniqueJobSkipped;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Queue\NullQueue;
use Hypervel\Queue\Queue as BaseQueue;
use Hypervel\Support\Facades\Bus;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Queue;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use RuntimeException;
use UnitEnum;

class UniqueJobSchedulingTest extends TestCase
{
    use VerifiesDoubles;

    public function testJobsPushedToQueue(): void
    {
        Queue::fake();
        $this->dispatchJobs(
            TestJob::class,
            TestJob::class,
            TestJob::class,
            TestJob::class
        );

        Queue::assertPushed(TestJob::class, 4);
    }

    public function testUniqueJobsPushedToQueue(): void
    {
        Queue::fake();
        $this->dispatchJobs(
            UniqueTestJob::class,
            UniqueTestJob::class,
            UniqueTestJob::class,
            UniqueTestJob::class
        );

        Queue::assertPushed(UniqueTestJob::class, 1);
    }

    public function testUniqueJobSkippedEventIsDispatchedWhenUniqueJobIsSkipped(): void
    {
        Queue::fake();
        Event::fake([UniqueJobSkipped::class]);

        $this->dispatchJobs(
            UniqueTestJob::class,
            UniqueTestJob::class
        );

        Queue::assertPushed(UniqueTestJob::class, 1);
        Event::assertDispatchedTimes(UniqueJobSkipped::class, 1);
    }

    public function testUniqueLockIsReleasedWhenPushingToTheQueueFails(): void
    {
        Queue::extend('failing', fn () => new class implements ConnectorInterface {
            /**
             * Establish a queue connection.
             */
            public function connect(array $config): BaseQueue
            {
                return new class extends NullQueue {
                    /**
                     * Push a new job onto the queue.
                     */
                    public function push(object|string $job, mixed $data = '', UnitEnum|string|null $queue = null): never
                    {
                        throw new RuntimeException('Queue unavailable.');
                    }
                };
            }
        });

        config()->set('queue.connections.failing', ['driver' => 'failing']);

        $event = (new Schedule($this->app->make('cache')))->job(UniqueTestJob::class, null, 'failing')->name('')->everyMinute();
        $caught = null;

        try {
            $event->run($this->app);
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertSame('Queue unavailable.', $caught->getMessage());

        Queue::fake();
        $this->dispatchJobs(UniqueTestJob::class);

        Queue::assertPushed(UniqueTestJob::class, 1);
    }

    public function testUniqueJobsRemainLockedWhenRecordedByBusFake(): void
    {
        Bus::fake();

        $this->dispatchJobs(UniqueTestJob::class, UniqueTestJob::class);

        Bus::assertDispatchedTimes(UniqueTestJob::class, 1);
    }

    public function testUniqueJobsTransferLockOwnershipToTheFakeQueue(): void
    {
        Queue::fake();

        $this->dispatchJobs(UniqueTestJob::class);

        Queue::assertPushed(UniqueTestJob::class, function (UniqueTestJob $job): bool {
            $this->assertNotSame('', $job->uniqueLockOwner);
            $this->assertNull(DispatchLockContext::peekPayloadMetadata($job));

            return true;
        });
    }

    public function testUniqueLockIsReleasedWhenDispatchFailsBeforePayloadCreation(): void
    {
        $exception = new RuntimeException('Dispatch failed before payload creation.');
        $calls = 0;

        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('dispatch')
            ->times(2)
            ->resolves(function (UniqueTestJob $job) use (&$calls, $exception): void {
                $metadata = DispatchLockContext::peekPayloadMetadata($job);
                $this->assertNotNull($metadata);
                $this->assertSame(UniqueLock::getKey($job), $metadata['hypervel:queue:unique:key']);
                $this->assertNotSame('', $metadata['hypervel:queue:unique:owner']);

                if (++$calls === 1) {
                    throw $exception;
                }
            });

        $this->app->instance(Dispatcher::class, $dispatcher);

        $schedule = $this->scheduleUniqueJobs(2);

        try {
            $schedule->events()[0]->run($this->app);
            $this->fail('Expected the first dispatch to fail.');
        } catch (RuntimeException $throwable) {
            $this->assertSame($exception, $throwable);
        }

        $schedule->events()[1]->run($this->app);
    }

    private function dispatchJobs(string ...$jobs): void
    {
        $scheduler = new Schedule($this->app->make('cache'));
        foreach ($jobs as $job) {
            $scheduler->job($job)->name('')->everyMinute();
        }
        $events = $scheduler->events();
        foreach ($events as $event) {
            $event->run($this->app);
        }
    }

    private function scheduleUniqueJobs(int $count): Schedule
    {
        $schedule = new Schedule($this->app->make('cache'));

        for ($index = 0; $index < $count; ++$index) {
            $schedule->job(UniqueTestJob::class)->name('')->everyMinute();
        }

        return $schedule;
    }
}

class TestJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
}

class UniqueTestJob extends TestJob implements ShouldBeUnique
{
}
