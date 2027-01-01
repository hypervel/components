<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Doctor\Diagnostics\ApplicationTimezoneIsValid;
use Hypervel\Doctor\Diagnostics\ScheduledTasksRequireScheduler;
use Hypervel\Doctor\Doctor;
use Hypervel\Doctor\Results\Link;
use Hypervel\Tests\Doctor\TestCase;
use RuntimeException;

class ScheduledTasksRequireSchedulerTest extends TestCase
{
    public function testPassesWhenNoScheduledTasksAreRegistered(): void
    {
        $this->app->instance(Schedule::class, new Schedule($this->app->make('cache')));

        $result = $this->app->makeTransient(ScheduledTasksRequireScheduler::class)->check();

        $this->assertSame('pass', $result->status->value);
        $this->assertSame('The application does not have scheduled tasks.', $result->summary);
    }

    public function testNoticesWhenScheduledTasksAreRegistered(): void
    {
        $schedule = new Schedule($this->app->make('cache'));
        $schedule->call(fn (): bool => true)->everyMinute();

        $this->app->instance(Schedule::class, $schedule);

        $result = $this->app->makeTransient(ScheduledTasksRequireScheduler::class)->check();

        $this->assertSame('notice', $result->status->value);
        $this->assertSame('The application has scheduled tasks.', $result->summary);
        $this->assertSame('Keep `php artisan schedule:run` running; supervise this long-running process in production.', $result->remediation);
        $this->assertEquals([Link::docs('scheduling', 'running-the-scheduler')], $result->links);
    }

    public function testBuildsTheScheduleOnlyWhenChecked(): void
    {
        $this->app->bind(Schedule::class, static fn () => throw new RuntimeException('The scheduling code failed.'));
        $doctor = $this->app->make(Doctor::class);

        $this->assertCount(1, $doctor->only(ApplicationTimezoneIsValid::class)->run()->diagnostics());

        $result = $doctor->only(ScheduledTasksRequireScheduler::class)->run()->diagnostics()[0]->result;

        $this->assertSame('error', $result->status->value);
        $this->assertSame('The scheduling code failed.', $result->summary);
    }
}
