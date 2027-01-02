<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Support;

use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Support\ActivityBuffer;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Database\QueryException;
use Hypervel\Queue\Events\JobAttempted;
use Hypervel\Queue\Jobs\FakeJob;
use Hypervel\Queue\Jobs\SyncJob;
use Hypervel\Queue\WorkerOptions;
use Hypervel\Tests\ActivityLog\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use RuntimeException;
use Throwable;

use function Hypervel\Coroutine\parallel;
use function str_contains;

class ActivityLogLifecycleTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Enable buffering for every lifecycle test.
     */
    protected function setUpInCoroutine(): void
    {
        parent::setUpInCoroutine();

        config()->set('activity-log.buffer.enabled', true);
    }

    public function testCoroutineFallbackFlushesRowsAddedAfterApplicationTermination(): void
    {
        $lateCallbackRan = false;
        $sameBuffer = false;
        $this->app->terminating(function () use (&$lateCallbackRan, &$sameBuffer): void {
            if ($lateCallbackRan) {
                return;
            }

            $lateCallbackRan = true;
            $buffer = ActivityBuffer::current();
            activity()->log('late terminating activity');
            $sameBuffer = $buffer === ActivityBuffer::current();
        });

        parallel([
            'request' => function (): void {
                activity()->log('application boundary activity');
                $this->app->terminate();

                $this->assertSame(
                    ['application boundary activity'],
                    Activity::query()->pluck('description')->all(),
                );
                $this->assertSame(1, ActivityBuffer::current()?->count());
            },
        ]);

        $this->assertTrue($lateCallbackRan);
        $this->assertTrue($sameBuffer);
        $this->assertSame([
            'application boundary activity',
            'late terminating activity',
        ], Activity::query()->orderBy('id')->pluck('description')->all());
    }

    public function testJobAttemptedFlushesAFailedAsynchronousAttempt(): void
    {
        $job = new class(connectionName: 'database') extends FakeJob {
            public function fire(): void
            {
                activity()->log('failed job activity');

                throw new RuntimeException('job failed');
            }
        };

        try {
            $this->app->make('queue.worker')->process('database', $job, new WorkerOptions);
            $this->fail('Expected the job to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($job->failedWith, $exception);
        }

        $this->assertSame(
            ['failed job activity'],
            Activity::query()->pluck('description')->all(),
        );
        $this->assertSame(0, ActivityBuffer::current()?->count());
    }

    public function testInlineJobLeavesTheBufferToTheEnclosingBackgroundJob(): void
    {
        $background = new SyncJob($this->app, '{}', 'background', 'default', runsInline: false);
        activity()->log('sync job activity');
        $syncJob = new SyncJob($this->app, '{}', 'sync', 'sync');

        $this->app->make('events')->dispatch(new JobAttempted('sync', $syncJob));

        $this->assertSame(0, Activity::query()->count());
        $this->assertSame(1, ActivityBuffer::current()?->count());

        $this->app->make('events')->dispatch(new JobAttempted('background', $background));

        $this->assertSame(
            ['sync job activity'],
            Activity::query()->pluck('description')->all(),
        );
    }

    public function testPassiveObserverFlushesAfterAListenerStopsPropagation(): void
    {
        $this->app->make('events')->listen(
            JobAttempted::class,
            static fn (): false => false,
        );
        activity()->log('stopped listener activity');

        $this->app->make('events')->dispatch(new JobAttempted(
            'test',
            Double::for(Job::class)->strict(),
        ));

        $this->assertSame(
            ['stopped listener activity'],
            Activity::query()->pluck('description')->all(),
        );
    }

    public function testActiveListenerFailureRemainsPrimaryWhenObserverFlushAlsoFails(): void
    {
        $this->failActivityInserts();
        $listenerFailure = new RuntimeException('active listener failed');
        $this->app->make('events')->listen(
            JobAttempted::class,
            static function () use ($listenerFailure): never {
                throw $listenerFailure;
            },
        );
        activity()->log('observer failure activity');

        try {
            $this->app->make('events')->dispatch(new JobAttempted(
                'test',
                Double::for(Job::class)->strict(),
            ));
            $this->fail('Expected the active listener to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($listenerFailure, $exception);
        }

        $this->assertSame(0, Activity::query()->count());
        $this->assertSame(0, ActivityBuffer::current()?->count());
    }

    public function testObserverFlushFailurePropagatesWithoutAnActiveFailure(): void
    {
        $this->failActivityInserts();
        activity()->log('propagated observer failure');

        try {
            $this->app->make('events')->dispatch(new JobAttempted(
                'test',
                Double::for(Job::class)->strict(),
            ));
            $this->fail('Expected the observer flush to fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('lifecycle activity failed', $exception->getMessage());
        }

        $this->assertSame(0, Activity::query()->count());
        $this->assertSame(0, ActivityBuffer::current()?->count());
    }

    public function testAdHocCoroutineFallbackReportsPersistenceFailure(): void
    {
        $this->failActivityInserts();
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')
            ->with(Argument::satisfies(
                static fn (Throwable $exception): bool => $exception instanceof QueryException
                    && str_contains($exception->getMessage(), 'lifecycle activity failed'),
            ));
        $this->app->instance(ExceptionHandler::class, $exceptions);

        parallel([
            'ad hoc' => static function (): void {
                activity()->log('deferred failure activity');
            },
        ]);

        $this->assertSame(0, Activity::query()->count());
        $this->assertNull(ActivityBuffer::current());
    }

    /**
     * Make every activity insert fail for this test.
     */
    protected function failActivityInserts(): void
    {
        (new Activity)->getConnection()->statement(<<<'SQL'
            CREATE TRIGGER fail_lifecycle_activity_insert
            BEFORE INSERT ON activity_log
            BEGIN
                SELECT RAISE(FAIL, 'lifecycle activity failed');
            END
            SQL);
    }
}
