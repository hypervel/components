<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Queue\WorkCommandTest;

use Hypervel\Bus\Queueable;
use Hypervel\Cache\Repository;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Database\UniqueConstraintViolationException;
use Hypervel\Foundation\Bus\Dispatchable;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Queue\Worker;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\Exceptions;
use Hypervel\Support\Facades\Queue;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Tests\Integration\Queue\QueueTestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use RuntimeException;

use function array_filter;
use function array_map;
use function array_values;
use function explode;
use function json_decode;
use function sleep;
use function substr_count;

#[WithMigration]
#[WithMigration('queue')]
class WorkCommandTest extends QueueTestCase
{
    use VerifiesDoubles;

    /**
     * Define the test environment.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('queue.default', env('QUEUE_CONNECTION', 'database'));
    }

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        $this->beforeApplicationDestroyed(function (): void {
            FirstJob::$ran = false;
            SecondJob::$ran = false;
            ThirdJob::$ran = false;
        });

        parent::setUp();

        $this->markTestSkippedWhenUsingSyncQueueDriver();
    }

    public function testRunningOneJob(): void
    {
        Queue::push(new FirstJob);
        Queue::push(new SecondJob);

        $this->artisan('queue:work', [
            '--once' => true,
            '--memory' => 1024,
        ])->assertExitCode(0);

        $this->assertSame(1, Queue::size());
        $this->assertTrue(FirstJob::$ran);
        $this->assertFalse(SecondJob::$ran);
    }

    public function testQueueOptionPreservesZeroAndDefaultsEmptyString(): void
    {
        Queue::push(new FirstJob, queue: '0');
        Queue::push(new SecondJob);

        $this->artisan('queue:work', [
            '--once' => true,
            '--memory' => 1024,
            '--queue' => '0',
        ])->assertExitCode(0);

        $this->assertTrue(FirstJob::$ran);
        $this->assertFalse(SecondJob::$ran);

        $this->artisan('queue:work', [
            '--once' => true,
            '--memory' => 1024,
            '--queue' => '',
        ])->assertExitCode(0);

        $this->assertTrue(SecondJob::$ran);
    }

    public function testConnectionArgumentPreservesZero(): void
    {
        config(['queue.connections.0' => config('queue.connections.database')]);

        Queue::connection('0')->push(new FirstJob);

        $this->artisan('queue:work', [
            'connection' => '0',
            '--once' => true,
            '--memory' => 1024,
        ])->assertExitCode(0);

        $this->assertTrue(FirstJob::$ran);
    }

    public function testOnceDoesNotRunInMaintenanceModeUnlessForced(): void
    {
        Queue::push(new FirstJob);

        try {
            $this->artisan('down')->assertExitCode(0);

            $this->artisan('queue:work', [
                '--once' => true,
                '--sleep' => 0,
                '--memory' => 1024,
            ])->assertExitCode(0);

            $this->assertSame(1, Queue::size());
            $this->assertFalse(FirstJob::$ran);

            $this->artisan('queue:work', [
                '--once' => true,
                '--force' => true,
                '--sleep' => 0,
                '--memory' => 1024,
            ])->assertExitCode(0);

            $this->assertSame(0, Queue::size());
            $this->assertTrue(FirstJob::$ran);
        } finally {
            if ($this->app->isDownForMaintenance()) {
                $this->artisan('up')->assertExitCode(0);
            }
        }
    }

    public function testRunTimestampOutputWithDefaultAppTimezone(): void
    {
        // queue.output_timezone not set at all
        $this->travelTo(CarbonImmutable::create(2023, 1, 18, 10, 10, 11));
        Queue::push(new FirstJob);

        $this->artisan('queue:work', [
            '--once' => true,
            '--memory' => 1024,
        ])->expectsOutputToContain('2023-01-18 10:10:11')
            ->assertExitCode(0);
    }

    public function testRunTimestampOutputWithDifferentLogTimezone(): void
    {
        config(['queue.output_timezone' => 'Europe/Helsinki']);

        $this->travelTo(CarbonImmutable::create(2023, 1, 18, 10, 10, 11));
        Queue::push(new FirstJob);

        $this->artisan('queue:work', [
            '--once' => true,
            '--memory' => 1024,
        ])->expectsOutputToContain('2023-01-18 12:10:11')
            ->assertExitCode(0);
    }

    public function testRunTimestampOutputWithSameAppDefaultAndQueueLogDefault(): void
    {
        config(['queue.output_timezone' => 'UTC']);

        $this->travelTo(CarbonImmutable::create(2023, 1, 18, 10, 10, 11));
        Queue::push(new FirstJob);

        $this->artisan('queue:work', [
            '--once' => true,
            '--memory' => 1024,
        ])->expectsOutputToContain('2023-01-18 10:10:11')
            ->assertExitCode(0);
    }

    public function testDaemon(): void
    {
        Queue::push(new FirstJob);
        Queue::push(new SecondJob);

        $this->artisan('queue:work', [
            '--daemon' => true,
            '--stop-when-empty' => true,
            '--memory' => 1024,
        ])->assertExitCode(0);

        $this->assertSame(0, Queue::size());
        $this->assertTrue(FirstJob::$ran);
        $this->assertTrue(SecondJob::$ran);
    }

    // REMOVED: testWorkerFlushesStickyConnectionsByDefault and testWorkerCanOptOutOfFlushingStickyConnections.
    // Daemon jobs always own independent routing state; WorkerResourceLifetimeTest covers the real pool.

    public function testDaemonWritesOutputFromJobCoroutine(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['redis', 'beanstalkd']);

        Queue::push(new FirstJob);

        $this->assertSame(0, $this->withoutMockingConsoleOutput()->artisan('queue:work', [
            '--daemon' => true,
            '--stop-when-empty' => true,
            '--max-jobs' => 1,
            '--memory' => 1024,
            '--sleep' => 0,
        ]));

        $this->assertStringContainsString(FirstJob::class, Artisan::output());
    }

    public function testMemoryExceeded(): void
    {
        Queue::push(new FirstJob);
        Queue::push(new SecondJob);

        $this->artisan('queue:work', [
            '--daemon' => true,
            '--stop-when-empty' => true,
            '--memory' => 1,
        ])->assertExitCode(12);

        // Memory limit isn't checked until after the first job is attempted.
        $this->assertSame(1, Queue::size());
        $this->assertTrue(FirstJob::$ran);
        $this->assertFalse(SecondJob::$ran);
    }

    public function testMaxJobsExceeded(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['redis', 'beanstalkd']);

        Queue::push(new FirstJob);
        Queue::push(new SecondJob);

        $this->artisan('queue:work', [
            '--daemon' => true,
            '--stop-when-empty' => true,
            '--max-jobs' => 1,
            '--memory' => 1024,
        ])->assertExitCode(0);

        $this->assertSame(1, Queue::size());
        $this->assertTrue(FirstJob::$ran);
        $this->assertFalse(SecondJob::$ran);
    }

    public function testMaxTimeExceeded(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['redis', 'beanstalkd']);

        Queue::push(new ThirdJob);
        Queue::push(new FirstJob);
        Queue::push(new SecondJob);

        $this->artisan('queue:work', [
            '--daemon' => true,
            '--stop-when-empty' => true,
            '--max-time' => 1,
            '--memory' => 1024,
        ])->assertExitCode(0);

        $this->assertSame(2, Queue::size());
        $this->assertTrue(ThirdJob::$ran);
        $this->assertFalse(FirstJob::$ran);
        $this->assertFalse(SecondJob::$ran);
    }

    public function testMemoryExitCode(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['redis', 'beanstalkd']);

        Worker::$memoryExceededExitCode = 0;

        Queue::push(new FirstJob);
        Queue::push(new SecondJob);

        $this->artisan('queue:work', [
            '--memory' => 1,
        ])->assertExitCode(0);

        // Memory limit isn't checked until after the first job is attempted.
        $this->assertSame(1, Queue::size());
        $this->assertTrue(FirstJob::$ran);
        $this->assertFalse(SecondJob::$ran);

        Worker::$memoryExceededExitCode = null;
    }

    public function testDisableLastRestartCheck(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['redis', 'beanstalkd']);

        Worker::$restartable = false;

        $cache = Double::for(Repository::class)->strict();
        $cache->expects('get')->with(Worker::RESTART_SIGNAL_CACHE_KEY)->never();
        $cache->expects('get')->with('illuminate:queues:paused', false)->returns(false);
        $cache->expects('get')
            ->with(['illuminate:queue:paused:database:default'])
            ->returns(['illuminate:queue:paused:database:default' => false]);

        Cache::expects('store')->twice()->andReturn($cache);
        Cache::shouldNotReceive('driver');

        Queue::push(new FirstJob);

        $this->artisan('queue:work', [
            '--max-jobs' => 1,
            '--stop-when-empty' => true,
            '--memory' => 1024,
        ])->assertExitCode(0);

        $this->assertSame(0, Queue::size());
        $this->assertTrue(FirstJob::$ran);

        Worker::$restartable = true;
    }

    public function testDisablePauseQueueCheck(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['redis', 'beanstalkd']);

        Worker::$pausable = false;

        $cache = Double::for(Repository::class)->strict();

        $cache->expects('get')->times(2)->with(Worker::RESTART_SIGNAL_CACHE_KEY)->returns(null);

        Cache::expects('store')->andReturn($cache);
        Cache::shouldNotReceive('driver');

        Queue::push(new FirstJob);

        $this->artisan('queue:work', [
            '--max-jobs' => 1,
            '--stop-when-empty' => true,
            '--memory' => 1024,
        ])->assertExitCode(0);

        $this->assertSame(0, Queue::size());
        $this->assertTrue(FirstJob::$ran);

        Worker::$pausable = true;
    }

    public function testFailedJobListenerOnlyRunsOnce(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['redis', 'beanstalkd']);

        Exceptions::fake();

        Queue::push(new FirstJob);
        $this->withoutMockingConsoleOutput()->artisan('queue:work', ['--once' => true, '--sleep' => 0]);

        Queue::push(new JobWillFail);
        $this->withoutMockingConsoleOutput()->artisan('queue:work', ['--once' => true]);
        Exceptions::assertNotReported(UniqueConstraintViolationException::class);
        $this->assertSame(2, substr_count(Artisan::output(), JobWillFail::class));
    }

    public function testReleasedJobIsWrittenAsReleased(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['beanstalkd']);

        Queue::push(new ReleasingJob);

        $this->artisan('queue:work', [
            '--once' => true,
            '--memory' => 1024,
        ])->expectsOutputToContain('RELEASED')
            ->doesntExpectOutputToContain('DONE')
            ->assertExitCode(0);
    }

    public function testManuallyFailedJobIsOnlyWrittenAsFailed(): void
    {
        $this->markTestSkippedWhenUsingQueueDrivers(['beanstalkd']);

        Queue::push(new ManuallyFailingJob);

        $this->artisan('queue:work', [
            '--once' => true,
            '--memory' => 1024,
        ])->expectsOutputToContain('FAIL')
            ->doesntExpectOutputToContain('DONE')
            ->assertExitCode(0);
    }

    public function testStopReasonIsWritten(): void
    {
        Queue::push(new FirstJob);
        Queue::push(new SecondJob);

        $this->artisan('queue:work', [
            '--daemon' => true,
            '--stop-when-empty' => true,
            '--memory' => 1024,
        ])->expectsOutputToContain('Queue empty')
            ->assertExitCode(0);
    }

    public function testStopReasonIsWrittenAsJson(): void
    {
        Queue::push(new FirstJob);
        Queue::push(new SecondJob);

        $connection = $this->app->make('config')->string('queue.default');

        $this->artisan('queue:work', [
            '--daemon' => true,
            '--stop-when-empty' => true,
            '--memory' => 1,
            '--queue' => 'high,default',
            '--json' => true,
        ])->expectsOutputToContain('"connection":"' . $connection . '","queue":"high,default","status":"stopped","reason":"memory","exit_code":12')
            ->assertExitCode(12);
    }

    #[WithConfig('cache.default', 'worker-array')]
    public function testPausedQueueStatusIsWrittenAsJson(): void
    {
        $connection = $this->app->make('config')->string('queue.default');

        Queue::pause('high', $connection);

        Queue::push(new FirstJob);

        $this->artisan('queue:work', [
            '--daemon' => true,
            '--stop-when-empty' => true,
            '--memory' => 1024,
            '--queue' => 'high,default',
            '--json' => true,
        ])->expectsOutputToContain('"connection":"' . $connection . '","queue":"high","status":"paused"')
            ->assertExitCode(0);

        $this->assertTrue(FirstJob::$ran);
    }

    public function testFailedJobMessageIsWrittenAsJson(): void
    {
        Exceptions::fake();

        Queue::push(new JobFailsWithMessage);
        $this->withoutMockingConsoleOutput()->artisan('queue:work', ['--once' => true, '--json' => true]);

        $logs = array_map(
            static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_filter(explode("\n", Artisan::output()))
        );
        $failed = array_values(array_filter($logs, static fn (array $log): bool => $log['status'] === 'failed'));

        $this->assertCount(1, $failed);
        $this->assertSame("<info>Upstream</info> returned \u{FFFD} for a\\>b", $failed[0]['message']);
    }
}

class FirstJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public static bool $ran = false;

    /**
     * Handle the first job.
     */
    public function handle(): void
    {
        static::$ran = true;
    }
}

class SecondJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public static bool $ran = false;

    /**
     * Handle the second job.
     */
    public function handle(): void
    {
        static::$ran = true;
    }
}

class ThirdJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public static bool $ran = false;

    /**
     * Handle the slow job.
     */
    public function handle(): void
    {
        sleep(1);

        static::$ran = true;
    }
}

class ReleasingJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * Release the job back onto the queue.
     */
    public function handle(): void
    {
        $this->release(30);
    }
}

class ManuallyFailingJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * Mark the job as failed without throwing.
     */
    public function handle(): void
    {
        $this->fail('Manually failed.');
    }
}

class JobWillFail implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /**
     * Fail while handling the job.
     */
    public function handle(): never
    {
        throw new RuntimeException;
    }
}

class JobFailsWithMessage implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /**
     * Fail with a message containing console markup and an invalid UTF-8 byte.
     */
    public function handle(): never
    {
        throw new RuntimeException("<info>Upstream</info> returned \xFF for a\\>b");
    }
}
