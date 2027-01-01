# Task Scheduling

- [Introduction](#introduction)
- [Defining Schedules](#defining-schedules)
    - [Scheduling Artisan Commands](#scheduling-artisan-commands)
    - [Scheduling Queued Jobs](#scheduling-queued-jobs)
    - [Scheduling Shell Commands](#scheduling-shell-commands)
    - [Schedule Frequency Options](#schedule-frequency-options)
    - [Timezones](#timezones)
    - [Preventing Task Overlaps](#preventing-task-overlaps)
    - [Running Tasks on One Server](#running-tasks-on-one-server)
    - [Background Tasks](#background-tasks)
    - [Maintenance Mode](#maintenance-mode)
    - [Pausing Scheduled Tasks](#pausing-scheduled-tasks)
    - [Schedule Groups](#schedule-groups)
- [Running the Scheduler](#running-the-scheduler)
    - [Cron-Style Invocation](#cron-style-invocation)
    - [Background Task Concurrency](#background-task-concurrency)
    - [Sub-Minute Scheduled Tasks](#sub-minute-scheduled-tasks)
    - [Stopping the Scheduler](#stopping-the-scheduler)
    - [Running the Scheduler Locally](#running-the-scheduler-locally)
    - [Testing Scheduled Tasks](#testing-scheduled-tasks)
- [Task Output](#task-output)
- [Task Hooks](#task-hooks)
- [Events](#events)

<a name="introduction"></a>
## Introduction

In the past, you may have written a cron configuration entry for each task you needed to schedule on your server. However, this can quickly become a pain because your task schedule is no longer in source control and you must SSH into your server to view your existing cron entries or add additional entries.

Hypervel's command scheduler offers a fresh approach to managing scheduled tasks on your server. The scheduler allows you to fluently and expressively define your command schedule within your Hypervel application itself. When using the scheduler, only a single long-running scheduler process is needed on your server. Your task schedule is typically defined in your application's `routes/console.php` file.

<a name="defining-schedules"></a>
## Defining Schedules

You may define all of your scheduled tasks in your application's `routes/console.php` file. To get started, let's take a look at an example. In this example, we will schedule a closure to be called every day at midnight. Within the closure we will execute a database query to clear a table:

```php
<?php

use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schedule;

Schedule::call(function () {
    DB::table('recent_users')->delete();
})->daily();
```

In addition to scheduling using closures, you may also schedule [invokable objects](https://secure.php.net/manual/en/language.oop5.magic.php#object.invoke). Invokable objects are simple PHP classes that contain an `__invoke` method:

```php
Schedule::call(new DeleteRecentUsers)->daily();
```

If you prefer to reserve your `routes/console.php` file for command definitions only, you may use the `withSchedule` method in your application's `bootstrap/app.php` file to define your scheduled tasks. This method accepts a closure that receives an instance of the scheduler:

```php
use Hypervel\Console\Scheduling\Schedule;

->withSchedule(function (Schedule $schedule) {
    $schedule->call(new DeleteRecentUsers)->daily();
})
```

If you would like to view an overview of your scheduled tasks and the next time they are scheduled to run, you may use the `schedule:list` Artisan command:

```shell
php artisan schedule:list
```

The `schedule:list` command also supports `--timezone`, `--environment`, `--next`, and `--json` options for customizing the displayed timezone, filtering by environment, sorting by the next due date, or returning the schedule as JSON. JSON output includes an `on_one_server` field indicating whether each task is configured to run on one server. The `--environment` option may be repeated to include tasks from multiple environments:

```shell
php artisan schedule:list --environment=staging --environment=production
```

<a name="scheduling-artisan-commands"></a>
### Scheduling Artisan Commands

In addition to scheduling closures, you may also schedule [Artisan commands](/docs/{{version}}/artisan) and system commands. For example, you may use the `command` method to schedule an Artisan command using either the command's name or class.

When scheduling Artisan commands using the command's class name, you may pass an array of additional command-line arguments that should be provided to the command when it is invoked:

```php
use App\Console\Commands\SendEmailsCommand;
use Hypervel\Support\Facades\Schedule;

Schedule::command('emails:send John --force')->daily();

Schedule::command(SendEmailsCommand::class, ['John', '--force'])->daily();
```

Each array value reaches the command exactly as written, with no shell or string parsing. Pass a value that contains a backslash, a quote or a space in the array, since a command-line string is parsed like a shell line and removes unquoted backslashes. Give an argument or a flag as a list entry and an option's value under its long name, such as `['--queue' => 'mail']`. Any other string key, including a shortcut such as `-Q`, is rejected when the task is declared. Put a `'--'` entry before an argument that starts with a dash. A list repeats its option, and an empty list is rejected too:

```php
use App\Models\Audit;
use App\Models\Session;

Schedule::command('model:prune', ['--model' => [Audit::class, Session::class]])->daily();
```

Scheduled commands and closures run within the scheduler process, so static and singleton state persists between tasks. If a command needs a separate process, schedule it with `Schedule::exec('php artisan emails:send John --force')` instead.

<a name="scheduling-artisan-closure-commands"></a>
#### Scheduling Artisan Closure Commands

If you want to schedule an Artisan command defined by a closure, you may chain the scheduling related methods after the command's definition:

```php
Artisan::command('delete:recent-users', function () {
    DB::table('recent_users')->delete();
})->purpose('Delete recent users')->daily();
```

If you need to pass arguments to the closure command, you may provide them to the `schedule` method:

```php
Artisan::command('emails:send {user} {--force}', function ($user) {
    // ...
})->purpose('Send emails to the specified user')->schedule(['John', '--force'])->daily();
```

<a name="scheduling-queued-jobs"></a>
### Scheduling Queued Jobs

The `job` method may be used to schedule a [queued job](/docs/{{version}}/queues). This method provides a convenient way to schedule queued jobs without using the `call` method to define closures to queue the job:

```php
use App\Jobs\Heartbeat;
use Hypervel\Support\Facades\Schedule;

Schedule::job(new Heartbeat)->everyFiveMinutes();
```

Optional second and third arguments may be provided to the `job` method which specifies the queue name and queue connection that should be used to queue the job:

```php
use App\Jobs\Heartbeat;
use Hypervel\Support\Facades\Schedule;

// Dispatch the job to the "heartbeats" queue on the "sqs" connection...
Schedule::job(new Heartbeat, 'heartbeats', 'sqs')->everyFiveMinutes();
```

When you pass a job class string, Hypervel resolves it through the container for every due firing. Explicit container lifetimes remain authoritative, so a job registered as a singleton is dispatched as that same instance on every firing.

<a name="scheduling-shell-commands"></a>
### Scheduling Shell Commands

The `exec` method may be used to issue a command to the operating system:

```php
use Hypervel\Support\Facades\Schedule;

Schedule::exec('node /path/to/script.js')->daily();
```

If the shell command launches a Hypervel Artisan command, the child command receives the task's visible and hidden [context](/docs/{{version}}/context).

Scheduled tasks run as the scheduler's OS user. To run a task as another user, use `exec` with an explicit command, such as `sudo -u reports -- /usr/local/bin/generate-reports`.

<a name="schedule-frequency-options"></a>
### Schedule Frequency Options

We've already seen a few examples of how you may configure a task to run at specified intervals. However, there are many more task schedule frequencies that you may assign to a task:

<div class="overflow-auto">

| Method                             | Description                                              |
| ---------------------------------- | -------------------------------------------------------- |
| `->cron('* * * * *');`             | Run the task on a custom cron schedule.                  |
| `->everySecond();`                 | Run the task every second.                               |
| `->everyTwoSeconds();`             | Run the task every two seconds.                          |
| `->everyFiveSeconds();`            | Run the task every five seconds.                         |
| `->everyTenSeconds();`             | Run the task every ten seconds.                          |
| `->everyFifteenSeconds();`         | Run the task every fifteen seconds.                      |
| `->everyTwentySeconds();`          | Run the task every twenty seconds.                       |
| `->everyThirtySeconds();`          | Run the task every thirty seconds.                       |
| `->everyMinute();`                 | Run the task every minute.                               |
| `->everyTwoMinutes();`             | Run the task every two minutes.                          |
| `->everyThreeMinutes();`           | Run the task every three minutes.                        |
| `->everyFourMinutes();`            | Run the task every four minutes.                         |
| `->everyFiveMinutes();`            | Run the task every five minutes.                         |
| `->everyTenMinutes();`             | Run the task every ten minutes.                          |
| `->everyFifteenMinutes();`         | Run the task every fifteen minutes.                      |
| `->everyThirtyMinutes();`          | Run the task every thirty minutes.                       |
| `->hourly();`                      | Run the task every hour.                                 |
| `->hourlyAt(17);`                  | Run the task every hour at 17 minutes past the hour.     |
| `->everyOddHour($minutes = 0);`    | Run the task every odd hour.                             |
| `->everyTwoHours($minutes = 0);`   | Run the task every two hours.                            |
| `->everyThreeHours($minutes = 0);` | Run the task every three hours.                          |
| `->everyFourHours($minutes = 0);`  | Run the task every four hours.                           |
| `->everySixHours($minutes = 0);`   | Run the task every six hours.                            |
| `->daily();`                       | Run the task every day at midnight.                      |
| `->dailyAt('13:00');`              | Run the task every day at 13:00.                         |
| `->twiceDaily(1, 13);`             | Run the task daily at 1:00 & 13:00.                      |
| `->twiceDailyAt(1, 13, 15);`       | Run the task daily at 1:15 & 13:15.                      |
| `->daysOfMonth([1, 10, 20]);`      | Run the task on specific days of the month.              |
| `->weekly();`                      | Run the task every Sunday at 00:00.                      |
| `->weeklyOn(1, '8:00');`           | Run the task every week on Monday at 8:00.               |
| `->monthly();`                     | Run the task on the first day of every month at 00:00.   |
| `->monthlyOn(4, '15:00');`         | Run the task every month on the 4th at 15:00.            |
| `->twiceMonthly(1, 16, '13:00');`  | Run the task monthly on the 1st and 16th at 13:00.       |
| `->lastDayOfMonth('15:00');`       | Run the task on the last day of the month at 15:00.      |
| `->quarterly();`                   | Run the task on the first day of every quarter at 00:00. |
| `->quarterlyOn(4, '14:00');`       | Run the task every quarter on the 4th at 14:00.          |
| `->yearly();`                      | Run the task on the first day of every year at 00:00.    |
| `->yearlyOn(6, 1, '17:00');`       | Run the task every year on June 1st at 17:00.            |
| `->timezone('America/New_York');`  | Set the timezone for the task.                           |

</div>

Times are 24-hour clock times such as `9`, `9:30` or `21:05:00`. Tasks start on the minute, so these methods ignore any seconds.

An invalid cron expression, time or out-of-range value, such as `->hourlyAt(70)` or `->dailyAt('2:30pm')`, throws `InvalidArgumentException` when the task is registered. In `cron()`, write month and weekday ranges and steps with numbers, such as `1-5` for Monday to Friday. A name such as `MON` is accepted on its own or in a list, and `MON-FRI` or `MON/2` is rejected. A stepped weekday range must increase within one week, from 0 to 6 or 1 to 7, such as `5-7/2`.

These methods may be combined with additional constraints to create even more finely tuned schedules that only run on certain days of the week. For example, you may schedule a command to run weekly on Monday:

```php
use Hypervel\Support\Facades\Schedule;

// Run once per week on Monday at 1 PM...
Schedule::call(function () {
    // ...
})->weekly()->mondays()->at('13:00');

// Run hourly from 8 AM to 5 PM on weekdays...
Schedule::command('foo')
    ->weekdays()
    ->hourly()
    ->timezone('America/Chicago')
    ->between('8:00', '17:00');
```

A list of additional schedule constraints may be found below:

<div class="overflow-auto">

| Method                                   | Description                                            |
| ---------------------------------------- | ------------------------------------------------------ |
| `->weekdays();`                          | Limit the task to weekdays.                            |
| `->weekends();`                          | Limit the task to weekends.                            |
| `->sundays();`                           | Limit the task to Sunday.                              |
| `->mondays();`                           | Limit the task to Monday.                              |
| `->tuesdays();`                          | Limit the task to Tuesday.                             |
| `->wednesdays();`                        | Limit the task to Wednesday.                           |
| `->thursdays();`                         | Limit the task to Thursday.                            |
| `->fridays();`                           | Limit the task to Friday.                              |
| `->saturdays();`                         | Limit the task to Saturday.                            |
| `->days(array\|mixed);`                  | Limit the task to specific days.                       |
| `->between($startTime, $endTime);`       | Limit the task to run between start and end times.     |
| `->unlessBetween($startTime, $endTime);` | Limit the task to not run between start and end times. |
| `->when(Closure);`                       | Limit the task based on a truth test.                  |
| `->environments($env);`                  | Limit the task to specific environments.               |

</div>

<a name="day-constraints"></a>
#### Day Constraints

The `days` method may be used to limit the execution of a task to specific days of the week. For example, you may schedule a command to run hourly on Sundays and Wednesdays:

```php
use Hypervel\Support\Facades\Schedule;

Schedule::command('emails:send')
    ->hourly()
    ->days([0, 3]);
```

Alternatively, you may use the constants available on the `Hypervel\Console\Scheduling\Schedule` class when defining the days on which a task should run:

```php
use Hypervel\Support\Facades;
use Hypervel\Console\Scheduling\Schedule;

Facades\Schedule::command('emails:send')
    ->hourly()
    ->days([Schedule::SUNDAY, Schedule::WEDNESDAY]);
```

<a name="between-time-constraints"></a>
#### Between Time Constraints

The `between` method may be used to limit the execution of a task based on the time of day:

```php
Schedule::command('emails:send')
    ->hourly()
    ->between('7:00', '22:00');
```

Similarly, the `unlessBetween` method can be used to exclude the execution of a task for a period of time:

```php
Schedule::command('emails:send')
    ->hourly()
    ->unlessBetween('23:00', '4:00');
```

Both methods take 24-hour clock times such as `7:00` or `22:30:15` and compare them in the task's timezone. A window that ends before it starts runs past midnight. Any other format throws `InvalidArgumentException` when the task is registered.

<a name="truth-test-constraints"></a>
#### Truth Test Constraints

The `when` method may be used to limit the execution of a task based on the result of a given truth test. In other words, if the given closure returns `true`, the task will execute as long as no other constraining conditions prevent the task from running:

```php
Schedule::command('emails:send')->daily()->when(function () {
    return true;
});
```

The `skip` method may be seen as the inverse of `when`. If the `skip` method returns `true`, the scheduled task will not be executed:

```php
Schedule::command('emails:send')->daily()->skip(function () {
    return true;
});
```

When using chained `when` methods, the scheduled command will only execute if all `when` conditions return `true`.

<a name="environment-constraints"></a>
#### Environment Constraints

The `environments` method may be used to execute tasks only on the given environments (as defined by the `APP_ENV` [environment variable](/docs/{{version}}/configuration#environment-configuration)):

```php
Schedule::command('emails:send')
    ->daily()
    ->environments(['staging', 'production']);
```

<a name="timezones"></a>
### Timezones

Using the `timezone` method, you may specify that a scheduled task's time should be interpreted within a given timezone:

```php
use Hypervel\Support\Facades\Schedule;

Schedule::command('report:generate')
    ->timezone('America/New_York')
    ->at('2:00');
```

If you are repeatedly assigning the same timezone to all of your scheduled tasks, you can specify which timezone should be assigned to all schedules by defining a `schedule_timezone` option within your application's `app` configuration file:

```php
'timezone' => 'UTC',

'schedule_timezone' => 'America/Chicago',
```

When this option is omitted, scheduled tasks use the application timezone. An unknown timezone name throws `DateInvalidTimeZoneException` when it is set.

> [!WARNING]
> Remember that some timezones utilize daylight saving time. When daylight saving time changes occur, your scheduled task may run twice or even not run at all. For this reason, we recommend avoiding timezone scheduling when possible.

Without `--timezone`, `schedule:list --json` displays each task's next due date in the task's own timezone. When using `schedule:list --timezone`, the next due date is displayed in the requested timezone while the cron expression remains in the timezone in which it is evaluated. If these timezones differ, the CLI displays the expression timezone beside the expression. JSON output provides the display timezone as `timezone` and the expression timezone as `expression_timezone`.

<a name="preventing-task-overlaps"></a>
### Preventing Task Overlaps

By default, scheduled tasks will be run even if the previous instance of the task is still running. To prevent this, you may use the `withoutOverlapping` method:

```php
use Hypervel\Support\Facades\Schedule;

Schedule::command('emails:send')->withoutOverlapping();
```

In this example, the `emails:send` [Artisan command](/docs/{{version}}/artisan) will be run every minute if it is not already running. The `withoutOverlapping` method is especially useful if you have tasks that vary drastically in their execution time, preventing you from predicting exactly how long a given task will take.

Set the lock lifetime with `withoutOverlapping()` in positive whole minutes. The default is 1440 minutes (24 hours).

```php
Schedule::command('emails:send')->withoutOverlapping(10);
```

Set the expiry longer than the longest expected run. After expiry another run can start. Each run releases only its own lock. Use `schedule:clear-cache` only when no tasks are running. It forcibly releases locks for tasks currently configured with `withoutOverlapping()`, even if a task is still active.

Use `createMutexNameUsing()` to set a custom lock key. Pass a string or a closure that returns a stable key for the task. Give callbacks a nonempty [name](#naming-unique-jobs) before `withoutOverlapping()` or `onOneServer()`. You cannot clear it while locking is enabled.

`withoutOverlapping()`, `onOneServer()`, pause and interrupt signals use the [coordination store](/docs/{{version}}/cache#coordination-store). The default is `database-coordination`. On one host, use a file cache or a database store backed by a shared SQLite file.

<a name="running-tasks-on-one-server"></a>
### Running Tasks on One Server

> [!WARNING]
> Point all schedulers at the same shared database or Redis store.

If your application's scheduler is running on multiple servers, you may limit a scheduled job to only execute on a single server. For instance, assume you have a scheduled task that generates a new report every Friday night. If the task scheduler is running on three worker servers, the scheduled task will run on all three servers and generate the report three times. Not good!

To indicate that the task should run on only one server, use the `onOneServer` method when defining the scheduled task. The first server to obtain the task will secure an atomic lock on the job to prevent other servers from running the same task at the same time:

```php
use Hypervel\Support\Facades\Schedule;

Schedule::command('report:generate')
    ->fridays()
    ->at('17:00')
    ->onOneServer();
```

To apply `onOneServer` to all scheduled tasks, you may call the `alwaysOnOneServer` method in the `boot` method of your application's `AppServiceProvider`:

```php
use Hypervel\Console\Scheduling\Schedule;

public function boot(): void
{
    Schedule::alwaysOnOneServer();
}
```

Scheduled callbacks without a [name](#naming-unique-jobs), including closures and invokable objects, are excluded and will continue to run on every server. The global setting also limits file session and file failed-job cleanup to one server. If each server stores its own files, use `onOneServer()` on individual shared tasks instead.

<a name="naming-unique-jobs"></a>
#### Naming Single Server Jobs

Sometimes you may need to schedule the same job to be dispatched with different parameters, while still instructing Hypervel to run each permutation of the job on a single server. To accomplish this, you may assign each schedule definition a unique name via the `name` method:

```php
Schedule::job(new CheckUptime('https://hypervel.org'))
    ->name('check_uptime:hypervel.org')
    ->everyFiveMinutes()
    ->onOneServer();

Schedule::job(new CheckUptime('https://sonicstack.io'))
    ->name('check_uptime:sonicstack.io')
    ->everyFiveMinutes()
    ->onOneServer();
```

Similarly, scheduled closures must be assigned a name if they are intended to be run on one server:

```php
Schedule::call(fn () => User::resetApiRequestCount())
    ->name('reset-api-request-count')
    ->daily()
    ->onOneServer();
```

<a name="background-tasks"></a>
### Background Tasks

By default, multiple tasks scheduled at the same time will execute sequentially based on the order they are defined in your `schedule` method. If you have long-running tasks, this may cause subsequent tasks to start much later than anticipated. If you would like to run tasks in the background so that they may all run simultaneously, you may use the `runInBackground` method:

```php
use Hypervel\Support\Facades\Schedule;

Schedule::command('analytics:report')
    ->daily()
    ->runInBackground();
```

> [!WARNING]
> The `runInBackground` method may only be used when scheduling tasks via the `command` and `exec` methods.

Hypervel starts background tasks as coroutines inside the `schedule:run` process. This is well suited to I/O-bound work such as HTTP calls, queries, and file or network I/O because coroutines yield while waiting. For CPU-bound work, coroutines offer limited benefit. In those cases, schedule the task using `exec` so the operating system runs it in a separate process:

```php
Schedule::exec('php artisan reports:compute')
    ->daily()
    ->runInBackground();
```

Unlike Laravel's detached background processes, Hypervel observes the exit status of background tasks. A non-zero exit dispatches a `ScheduledTaskFailed` event and is reported through the exception handler.

<a name="maintenance-mode"></a>
### Maintenance Mode

Your application's scheduled tasks will not run when the application is in [maintenance mode](/docs/{{version}}/configuration#maintenance-mode), since we don't want your tasks to interfere with any unfinished maintenance you may be performing on your server. However, if you would like to force a task to run even in maintenance mode, you may call the `evenInMaintenanceMode` method when defining the task:

```php
Schedule::command('emails:send')->evenInMaintenanceMode();
```

<a name="pausing-scheduled-tasks"></a>
### Pausing Scheduled Tasks

You may temporarily pause scheduled task processing without changing your deployed code by using the `schedule:pause` Artisan command:

```shell
php artisan schedule:pause
```

While the scheduler is paused, no scheduled tasks will run. You may resume scheduled task processing using the `schedule:resume` command:

```shell
php artisan schedule:resume
```

The `schedule:continue` command is also available as an alias for `schedule:resume`.

If a task should still run while the scheduler is paused, you may mark it with the `evenWhenPaused` method:

```php
Schedule::command('emails:send')->evenWhenPaused();
```

<a name="schedule-groups"></a>
### Schedule Groups

When defining multiple scheduled tasks with similar configurations, you can use Hypervel's task grouping feature to avoid repeating the same settings for each task. Grouping tasks simplifies your code and ensures consistency across related tasks.

To create a group of scheduled tasks, invoke the desired task configuration methods, followed by the `group` method. The `group` method accepts a closure that is responsible for defining the tasks that share the specified configuration:

```php
use Hypervel\Support\Facades\Schedule;

Schedule::daily()
    ->onOneServer()
    ->timezone('America/New_York')
    ->withAttributes(['team' => 'mail'])
    ->group(function () {
        Schedule::command('emails:send --force');
        Schedule::command('emails:prune');
    });
```

You may also apply event callbacks, output handlers, and event macros to every task in a group. These methods may appear before or after the group's frequency settings:

```php
Schedule::daily()
    ->after(function () {
        // ...
    })
    ->group(function () {
        Schedule::command('reports:send');
        Schedule::command('reports:prune');
    });
```

<a name="running-the-scheduler"></a>
## Running the Scheduler

Packages register their maintenance commands when you run the scheduler. Use `php artisan schedule:list` to see the tasks enabled for your app. Their times use `app.schedule_timezone`, falling back to `app.timezone` (UTC by default). If the early morning is busy for your app, change the task's `schedule` in its package config. Set its `enabled` option to `false` to manage it yourself.

Cache and rate limiter maintenance always uses each store’s configured connection. For tasks that follow the application database, such as session cleanup with no explicit connection, schedule the command inside `DB::usingConnection()` for each database.

> [!WARNING]
> Keep the scheduler running when it owns cleanup. Expired cache rows, stale Redis tag references and expired tokens can continue to accumulate even though the application no longer uses them.

Now that we have learned how to define scheduled tasks, let's discuss how to actually run them on our server. Hypervel's `schedule:run` Artisan command is a long-running coroutine-based process by default. It evaluates all due events, dispatches background tasks in coroutines, and continues polling for upcoming tasks.

You should run this command as a supervised process using a process monitor such as systemd, Supervisor, or your container orchestrator:

```shell
php artisan schedule:run
```

If you do not know how to manage long-running PHP processes on your server, consider using [SonicStack](https://sonicstack.io) which can manage the scheduled task execution for you. Using SonicStack is also a great way to support ongoing Hypervel development.

<a name="cron-style-invocation"></a>
### Cron-Style Invocation

If you prefer to invoke the scheduler from a traditional cron entry, pass the `--once` option so the scheduler evaluates due events and exits immediately:

```shell
* * * * * cd /path-to-your-project && php artisan schedule:run --once >> /dev/null 2>&1
```

<a name="background-task-concurrency"></a>
### Background Task Concurrency

The `--concurrency` option controls how many `runInBackground` tasks may execute simultaneously as coroutines. By default, Hypervel allows 60 background tasks to run at the same time:

```shell
php artisan schedule:run --concurrency=100
```

<a name="sub-minute-scheduled-tasks"></a>
### Sub-Minute Scheduled Tasks

On most operating systems, cron jobs are limited to running a maximum of once per minute. However, Hypervel's scheduler allows you to schedule tasks to run at more frequent intervals, even as often as once per second:

```php
use Hypervel\Support\Facades\Schedule;

Schedule::call(function () {
    DB::table('recent_users')->delete();
})->everySecond();
```

Because `schedule:run` is a long-running process, sub-minute tasks fire as soon as they become due without any additional configuration.

Since sub-minute tasks that take longer than expected to run could delay the execution of later sub-minute tasks, it is recommended that all sub-minute tasks dispatch queued jobs or background commands to handle the actual task processing:

```php
use App\Jobs\DeleteRecentUsers;

Schedule::job(new DeleteRecentUsers)->everyTenSeconds();

Schedule::command('users:delete')->everyTenSeconds()->runInBackground();
```

<a name="stopping-the-scheduler"></a>
### Stopping the Scheduler

When the long-running `schedule:run` process receives `SIGTERM`, `SIGINT`, or `SIGQUIT`, it stops starting new tasks and waits for running tasks to finish. A second termination signal stops the process immediately and releases its owned overlap locks, unless the task disables `releaseOnTerminationSignals`. Configure your process manager's shutdown timeout to allow your longest task to finish. A forced `SIGKILL` cannot release overlap locks; they remain until they expire or you run `schedule:clear-cache`.

When deploying your application, you may also use `schedule:interrupt` to stop the scheduler so that the next invocation picks up your newly deployed code. This command records an interruption timestamp in the cache. Schedulers started before the interruption finish the current set of due events and wait for running background tasks before exiting. Schedulers started afterward are unaffected.

This command should be invoked after your application is finished deploying:

```shell
php artisan schedule:interrupt
```

Long-running scheduled commands may check for an interruption between units of work using `Schedule::hasBeenInterruptedSince`. Record the command's start time and pass it to this method:

```php
use Hypervel\Support\Facades\Schedule;

$startedAt = now();

foreach ($items as $item) {
    if (Schedule::hasBeenInterruptedSince($startedAt)) {
        break;
    }

    // Process the item...
}
```

If you do not want the scheduler to poll for pause or interrupt signals, call `Schedule::withoutInterruptionPolling()` during boot. The `schedule:pause` command will then fail instead of pausing the scheduler, and `Schedule::hasBeenInterruptedSince` will return `false`. Operating-system termination signals still stop the scheduler.

<a name="running-the-scheduler-locally"></a>
### Running the Scheduler Locally

No separate local development command is needed. The `schedule:run` command runs in the foreground as a long-running process. Press Control+C to stop after running tasks finish, or press it again to stop immediately:

```shell
php artisan schedule:run
```

<a name="testing-scheduled-tasks"></a>
### Testing Scheduled Tasks

Run a task immediately with `php artisan schedule:test`. To skip the prompt, pass `--name` with the exact callback name or command including its arguments. For Artisan commands, omit the `php artisan` prefix.

A named task must match exactly once. Missing or ambiguous names exit 1 without running a task. Otherwise, the command returns the task's exit code. A callback fails only when it returns `false` or throws. An overlap lock produces `SKIPPED` and exit code 0.

<a name="task-output"></a>
## Task Output

The Hypervel scheduler provides several convenient methods for working with the output generated by scheduled tasks. First, using the `sendOutputTo` method, you may send the output to a file for later inspection:

```php
use Hypervel\Support\Facades\Schedule;

Schedule::command('emails:send')
    ->daily()
    ->sendOutputTo($filePath);
```

If you would like to append the output to a given file, you may use the `appendOutputTo` method:

```php
Schedule::command('emails:send')
    ->daily()
    ->appendOutputTo($filePath);
```

Using the `emailOutputTo` method, you may email the output to an email address of your choice. Before emailing the output of a task, you should configure Hypervel's [email services](/docs/{{version}}/mail):

```php
Schedule::command('report:generate')
    ->daily()
    ->sendOutputTo($filePath)
    ->emailOutputTo('john@example.com');
```

If you only want to email the output if the scheduled Artisan or system command terminates with a non-zero exit code, use the `emailOutputOnFailure` method:

```php
Schedule::command('report:generate')
    ->daily()
    ->emailOutputOnFailure('john@example.com');
```

> [!WARNING]
> The `emailOutputTo`, `emailOutputOnFailure`, `sendOutputTo`, and `appendOutputTo` methods are exclusive to the `command` and `exec` methods.

<a name="task-hooks"></a>
## Task Hooks

Using the `before` and `after` methods, you may specify code to be executed before and after the scheduled task is executed:

```php
use Hypervel\Support\Facades\Schedule;

Schedule::command('emails:send')
    ->daily()
    ->before(function () {
        // The task is about to execute...
    })
    ->after(function () {
        // The task has executed...
    });
```

Scheduled task constraint and lifecycle callbacks are invoked through the service container, so you may type-hint dependencies. You may also type-hint `Hypervel\Console\Scheduling\Event` to receive the current scheduled event:

```php
use App\Services\Metrics;
use Hypervel\Console\Scheduling\Event;

Schedule::command('emails:send')
    ->daily()
    ->before(function (Event $event, Metrics $metrics) {
        $metrics->recordStarting($event);
    });
```

The `onSuccess` and `onFailure` methods allow you to specify code to be executed if the scheduled task succeeds or fails. A failure indicates that the scheduled Artisan or system command terminated with a non-zero exit code:

```php
Schedule::command('emails:send')
    ->daily()
    ->onSuccess(function () {
        // The task succeeded...
    })
    ->onFailure(function () {
        // The task failed...
    });
```

If output is available from your command, you may access it in your `after`, `onSuccess` or `onFailure` hooks by type-hinting a `Hypervel\Support\Stringable` instance as the `$output` argument of your hook's closure definition:

```php
use Hypervel\Support\Stringable;

Schedule::command('emails:send')
    ->daily()
    ->onSuccess(function (Stringable $output) {
        // The task succeeded...
    })
    ->onFailure(function (Stringable $output) {
        // The task failed...
    });
```

<a name="pinging-urls"></a>
#### Pinging URLs

Using the `pingBefore` and `thenPing` methods, the scheduler can automatically ping a given URL before or after a task is executed. This method is useful for notifying an external service, such as [Healthchecks](https://healthchecks.io/), that your scheduled task is beginning or has finished execution:

```php
Schedule::command('emails:send')
    ->daily()
    ->pingBefore($url)
    ->thenPing($url);
```

The `pingOnSuccess` and `pingOnFailure` methods may be used to ping a given URL only if the task succeeds or fails. A failure indicates that the scheduled Artisan or system command terminated with a non-zero exit code:

```php
Schedule::command('emails:send')
    ->daily()
    ->pingOnSuccess($successUrl)
    ->pingOnFailure($failureUrl);
```

The `pingBeforeIf`,`thenPingIf`,`pingOnSuccessIf`, and `pingOnFailureIf` methods may be used to ping a given URL only if a given condition is `true`:

```php
Schedule::command('emails:send')
    ->daily()
    ->pingBeforeIf($condition, $url)
    ->thenPingIf($condition, $url);

Schedule::command('emails:send')
    ->daily()
    ->pingOnSuccessIf($condition, $successUrl)
    ->pingOnFailureIf($condition, $failureUrl);
```

<a name="events"></a>
## Events

Hypervel dispatches a variety of [events](/docs/{{version}}/events) during the scheduling process. You may [define listeners](/docs/{{version}}/events) for any of the following events:

<div class="overflow-auto">

| Event Name                                                  |
| ----------------------------------------------------------- |
| `Hypervel\Console\Events\ScheduledTaskStarting`           |
| `Hypervel\Console\Events\ScheduledTaskFinished`           |
| `Hypervel\Console\Events\ScheduledBackgroundTaskFinished` |
| `Hypervel\Console\Events\ScheduledTaskSkipped`            |
| `Hypervel\Console\Events\ScheduledTaskFailed`             |
| `Hypervel\Console\Events\ScheduledTaskCanceled`           |

</div>

Read `ScheduledTaskSkipped::$reason` as a `Hypervel\Console\Scheduling\ScheduledTaskSkipReason` (`Paused`, `ConditionNotMet`, `Overlapping` or `RanOnAnotherServer`). The scheduler evaluates `when()` and `skip()` before checking the overlap lock. Use `schedule:run -v` to see which tasks skipped because a lock was held. If another run acquires the lock after that check, `ScheduledTaskFinished` reports the skip through `$event->task->wasSkippedDueToOverlapping()`.

The `ScheduledTaskFailed` event's `runtime` property contains the elapsed execution time in seconds, or `null` when the runtime is unavailable. A failure before the task runs, such as an exception thrown by a `ScheduledTaskStarting` listener, dispatches `ScheduledTaskFailed` without a runtime and still stops `schedule:run`.

Hypervel dispatches `ScheduledTaskCanceled` when coroutine cancellation interrupts a task or its completion event's listeners after `ScheduledTaskStarting`. The event exposes the `task`, the `cancellation` and any earlier task failure as `exception`. Its `runtime` is available only if the task finished running. Cancellation still propagates after the event.

If you would like to be notified when a scheduled task takes too long to run, you may use the `whenTaskRunsLongerThan` method in your application's `routes/console.php` file. Provide a threshold in seconds, or a `CarbonInterval`, and a closure that receives the task and the number of seconds it ran. The closure is invoked once for each run that exceeds the threshold, including runs that fail:

```php
use Hypervel\Console\Scheduling\Event;
use Hypervel\Support\Facades\Schedule;

Schedule::whenTaskRunsLongerThan(60, function (Event $task, float $runtime) {
    // Notify the development team...
});
```
