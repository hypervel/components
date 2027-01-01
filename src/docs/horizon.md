# Hypervel Horizon

- [Introduction](#introduction)
- [Installation](#installation)
    - [Configuration](#configuration)
    - [Content Security Policy (CSP) Nonce](#content-security-policy-csp-nonce)
    - [Dashboard Authorization](#dashboard-authorization)
    - [Max Job Attempts](#max-job-attempts)
    - [Job Timeout](#job-timeout)
    - [Job Backoff](#job-backoff)
    - [Other Worker Options](#other-worker-options)
    - [Silenced Jobs](#silenced-jobs)
- [Balancing Strategies](#balancing-strategies)
    - [Concurrency](#concurrency)
    - [Auto Balancing](#auto-balancing)
    - [Simple Balancing](#simple-balancing)
    - [No Balancing](#no-balancing)
- [Upgrading Horizon](#upgrading-horizon)
- [Running Horizon](#running-horizon)
    - [Deploying Horizon](#deploying-horizon)
- [Tags](#tags)
- [Notifications](#notifications)
- [Metrics](#metrics)
- [Deleting Failed Jobs](#deleting-failed-jobs)
- [Clearing Jobs From Queues](#clearing-jobs-from-queues)
- [Credits](#credits)

<a name="introduction"></a>
## Introduction

> [!NOTE]
> Before digging into Hypervel Horizon, you should familiarize yourself with Hypervel's base [queue services](/docs/{{version}}/queues). Horizon augments Hypervel's queue with additional features that may be confusing if you are not already familiar with the basic queue features offered by Hypervel.

[Hypervel Horizon](https://github.com/hypervel/horizon) provides a beautiful dashboard and code-driven configuration for your Hypervel-powered [Redis queues](/docs/{{version}}/queues). Horizon allows you to easily monitor key metrics of your queue system such as job throughput, runtime, and job failures.

When using Horizon, all of your queue worker configuration is stored in a single, simple configuration file. By defining your application's worker configuration in a version controlled file, you may easily scale or modify your application's queue workers when deploying your application.

<a name="installation"></a>
## Installation

> [!WARNING]
> Hypervel Horizon requires that you use [Redis](https://redis.io) to power your queue. Therefore, you should ensure that your queue connection is set to `redis` in your application's `config/queue.php` configuration file.

You may install Horizon into your project using the Composer package manager:

```shell
composer require hypervel/horizon
```

After installing Horizon, publish its assets using the `horizon:install` Artisan command:

```shell
php artisan horizon:install
```

<a name="configuration"></a>
### Configuration

After publishing Horizon's assets, its primary configuration file will be located at `config/horizon.php`. This configuration file allows you to configure the queue worker options for your application. Each configuration option includes a description of its purpose, so be sure to thoroughly explore this file.

> [!WARNING]
> Horizon creates an internal Redis connection named `horizon` using the Redis connection specified by the `use` option in your `horizon.php` configuration file. The `horizon` connection name is reserved and should not be assigned to another Redis connection in your `database.php` configuration file or used as the value of the `use` option.

<a name="content-security-policy-csp-nonce"></a>
#### Content Security Policy (CSP) Nonce

If you would like to use a [nonce attribute](https://developer.mozilla.org/en-US/docs/Web/HTML/Reference/Global_attributes/nonce) on the script and style tags used in Horizon views as part of your [Content Security Policy](https://developer.mozilla.org/en-US/docs/Web/HTTP/CSP), you may use the `Horizon::cspNonce` method to specify the nonce to use. Because the nonce is scoped to the current request, invoke this method within middleware so that a new nonce is assigned for each request:

```php
use Closure;
use Hypervel\Horizon\Horizon;
use Hypervel\Http\Request;
use Hypervel\Support\Str;
use Symfony\Component\HttpFoundation\Response;

public function handle(Request $request, Closure $next): Response
{
    $nonce = Str::random(40);

    Horizon::cspNonce($nonce);

    return $next($request)->withHeaders([
        'Content-Security-Policy' => "script-src 'nonce-{$nonce}'; style-src 'nonce-{$nonce}'",
    ]);
}
```

You may add this middleware to the `middleware` option in your application's `config/horizon.php` configuration file:

```php
'middleware' => [
    'web',
    App\Http\Middleware\AddHorizonCspNonce::class,
],
```

You may also customize the name displayed in the Horizon dashboard and notifications using the `name` configuration option or `HORIZON_NAME` environment variable. If no name is configured, Horizon will use your application's name.

<a name="environments"></a>
#### Environments

After installation, the primary Horizon configuration option that you should familiarize yourself with is the `environments` configuration option. This configuration option is an array of environments that your application runs on and defines the worker process options for each environment. By default, this entry contains a `production` and `local` environment. However, you are free to add more environments as needed:

```php
'environments' => [
    'production' => [
        'supervisor-1' => [
            'maxProcesses' => 10,
            'balanceMaxShift' => 1,
            'balanceCooldown' => 3,
        ],
    ],

    'local' => [
        'supervisor-1' => [
            'maxProcesses' => 3,
        ],
    ],
],
```

You may also define a wildcard environment (`*`) which will be used when no other matching environment is found:

```php
'environments' => [
    // ...

    '*' => [
        'supervisor-1' => [
            'maxProcesses' => 3,
        ],
    ],
],
```

When you start Horizon, it will use the worker process configuration options for the environment that your application is running on. Typically, the environment is determined by the value of the `APP_ENV` [environment variable](/docs/{{version}}/configuration#determining-the-current-environment). For example, the default `local` Horizon environment is configured to start three worker processes and automatically balance the number of worker processes assigned to each queue. The default `production` environment is configured to start a maximum of 10 worker processes and automatically balance the number of worker processes assigned to each queue.

For advanced deployments, the top-level `env` option or `HORIZON_ENV` environment variable may select a Horizon provisioning environment independently of `app.env`. Set it to null to inherit the application environment. The `horizon` command's `--environment` option takes precedence over both values.

> [!WARNING]
> You should ensure that the `environments` portion of your `horizon` configuration file contains an entry for each [environment](/docs/{{version}}/configuration#environment-configuration) on which you plan to run Horizon.

<a name="supervisors"></a>
#### Supervisors

Each key under an environment names a supervisor, such as `supervisor-1`. Use a non-empty key without a colon. Horizon adds the master prefix automatically and rejects a nested `name` option. Give queues separate supervisors when they need different balancing strategies or worker counts.

<a name="maintenance-mode"></a>
#### Maintenance Mode

While your application is in [maintenance mode](/docs/{{version}}/configuration#maintenance-mode), queued jobs will not be processed by Horizon unless the supervisor's `force` option is defined as `true` within the Horizon configuration file:

```php
'environments' => [
    'production' => [
        'supervisor-1' => [
            // ...
            'force' => true,
        ],
    ],
],
```

<a name="default-values"></a>
#### Default Values

Within Horizon's default configuration file, you will notice a `defaults` configuration option. This configuration option specifies the default values for your application's [supervisors](#supervisors). The supervisor's default configuration values will be merged into the supervisor's configuration for each environment, allowing you to avoid unnecessary repetition when defining your supervisors.

If the `defaults` option is omitted, Horizon applies no shared supervisor options.

<a name="dashboard-authorization"></a>
### Dashboard Authorization

The Horizon dashboard may be accessed via the `/horizon` route. By default, you will only be able to access this dashboard in the `local` environment. However, within your `app/Providers/HorizonServiceProvider.php` file, there is an [authorization gate](/docs/{{version}}/authorization#gates) definition. This authorization gate controls access to Horizon in **non-local** environments. You are free to modify this gate as needed to restrict access to your Horizon installation:

```php
/**
 * Register the Horizon gate.
 *
 * This gate determines who can access Horizon in non-local environments.
 */
protected function gate(): void
{
    Gate::define('viewHorizon', function ($user = null) {
        return in_array($user?->email, [
            'example@example.com',
        ], true);
    });
}
```

Since the dashboard doesn't require a login in the `local` environment, Horizon rejects local dashboard requests that a [trusted proxy](/docs/{{version}}/requests#configuring-trusted-proxies) forwards on behalf of a public IP address, such as visitors arriving through an ngrok or Expose tunnel. Until you configure trusted proxies, requests to ngrok and Expose hostnames fail with an error, since Horizon can't see the visitor's address. To share the dashboard through a tunnel, run the application in a non-local environment so the gate protects it.

The required `path` option controls the routes registered by the application. The required `proxy_path` option only prefixes URLs generated by the dashboard when a reverse proxy strips an external subdirectory before forwarding requests. Set `proxy_path` to an empty string when no external prefix is needed.

<a name="alternative-authentication-strategies"></a>
#### Alternative Authentication Strategies

Hypervel automatically passes the authenticated user to the gate closure when one is available. If your application is providing Horizon security via another method, such as IP restrictions, your Horizon users may not need to "login"; therefore, the generated gate accepts a nullable user by default.

<a name="max-job-attempts"></a>
### Max Job Attempts

> [!NOTE]
> Before refining these options, make sure you are familiar with Hypervel's default [queue services](/docs/{{version}}/queues#max-job-attempts-and-timeout) and the concept of 'attempts'.

You can define the maximum number of attempts a job can consume within a supervisor's configuration:

```php
'environments' => [
    'production' => [
        'supervisor-1' => [
            // ...
            'tries' => 10,
        ],
    ],
],
```

> [!NOTE]
> This option is similar to the `--tries` option when using the Artisan command to process queues.

Adjusting the `tries` option is essential when using middlewares such as `WithoutOverlapping` or `RateLimited` because they consume attempts. To handle this, adjust the `tries` configuration value either at the supervisor level or by defining the `$tries` property on the job class.

If you don't set the `tries` option, Horizon defaults to a single attempt, unless the job class defines `$tries`, which takes precedence over the Horizon configuration.

Setting `tries` or `$tries` to 0 allows unlimited attempts, which is ideal when the number of attempts is uncertain. To prevent endless failures, you can limit the number of exceptions allowed by setting the `$maxExceptions` property on the job class.

<a name="job-timeout"></a>
### Job Timeout

Similarly, you can set a `timeout` value at the supervisor level, which specifies how many seconds a worker process can run a job before it's forcefully terminated. Once terminated, the job will either be retried or marked as failed, depending on your queue configuration:

```php
'environments' => [
    'production' => [
        'supervisor-1' => [
            // ...
            'timeout' => 60,
        ],
    ],
],
```

> [!WARNING]
> When using the `auto` balancing strategy, Horizon will consider in-progress workers as "hanging" and force-kill them after the Horizon timeout during scale down. Always ensure the Horizon timeout is greater than any job-level timeout, otherwise jobs may be terminated mid-execution. In addition, the `timeout` value should always be at least a few seconds shorter than the `retry_after` value defined in your `config/queue.php` configuration file. Otherwise, your jobs may be processed twice.

<a name="job-backoff"></a>
### Job Backoff

You can define the `backoff` value at the supervisor level to specify how long Horizon should wait before retrying a job that encounters an unhandled exception:

```php
'environments' => [
    'production' => [
        'supervisor-1' => [
            // ...
            'backoff' => 10,
        ],
    ],
],
```

You may also configure "exponential" backoffs by using an array for the `backoff` value. In this example, the retry delay will be 1 second for the first retry, 5 seconds for the second retry, 10 seconds for the third retry, and 10 seconds for every subsequent retry if there are more attempts remaining:

```php
'environments' => [
    'production' => [
        'supervisor-1' => [
            // ...
            'backoff' => [1, 5, 10],
        ],
    ],
],
```

<a name="other-worker-options"></a>
### Other Worker Options

In addition to `tries`, `timeout`, and `backoff`, each supervisor accepts several other options that control how its worker processes behave and when they are automatically restarted. Periodically restarting workers is a good practice for long-running processes, as it helps guard against memory leaks:

```php
'environments' => [
    'production' => [
        'supervisor-1' => [
            // ...
            'memory' => 128,
            'maxJobs' => 1000,
            'maxTime' => 3600,
            'sleep' => 3,
            'rest' => 0,
            'nice' => 0,
            'json' => false,
        ],
    ],
],
```

<div class="content-list" markdown="1">

- `memory` defines the maximum amount of memory, in megabytes, that a single worker process may consume before it is restarted. By default, this value is `128`.
- `maxJobs` defines the number of jobs a worker should process before restarting. A value of `0` indicates that workers should not be restarted based on the number of jobs processed. By default, this value is `0`.
- `maxTime` defines the number of seconds a worker should run before restarting. A value of `0` indicates that workers should not be restarted based on time. By default, this value is `0`.
- `sleep` defines the number of seconds a worker should wait when no job is available before polling the queue for new jobs again. By default, this value is `3`.
- `rest` defines the number of seconds to pause between processing each job. By default, this value is `0`.
- `nice` defines the "niceness" (scheduling priority) of the worker processes. A higher value gives the process a lower priority. By default, this value is `0`.
- `json` determines if worker processes output their job updates and stop information as JSON, like the `queue:work` command's [`--json` option](/docs/{{version}}/queues#the-queue-work-command). By default, this value is `false`.

</div>

<a name="silenced-jobs"></a>
### Silenced Jobs

Sometimes, you may not be interested in viewing certain jobs dispatched by your application or third-party packages. Instead of these jobs taking up space in your "Completed Jobs" list, you can silence them. To get started, add the job's class name to the `silenced` configuration option in your application's `horizon` configuration file:

```php
'silenced' => [
    App\Jobs\ProcessPodcast::class,
],
```

In addition to silencing individual job classes, Horizon also supports silencing jobs based on [tags](#tags). This can be useful if you want to hide multiple jobs that share a common tag:

```php
'silenced_tags' => [
    'notifications'
],
```

For [encrypted jobs](/docs/{{version}}/queues#encrypted-jobs), Horizon skips model tags and never calls `tags()`. Silence these jobs by class or by tags already in the queue metadata, such as tenant tags. These tags remain readable.

If either silencing option is omitted, Horizon treats it as an empty list.

Alternatively, the job you wish to silence can implement the `Hypervel\Horizon\Contracts\Silenced` interface. If a job implements this interface, it will automatically be silenced, even if it is not present in the `silenced` configuration array:

```php
use Hypervel\Horizon\Contracts\Silenced;

class ProcessPodcast implements ShouldQueue, Silenced
{
    use Queueable;

    // ...
}
```

<a name="balancing-strategies"></a>
## Balancing Strategies

Each supervisor can process one or more queues. Horizon allows you to choose from three worker balancing strategies: `auto`, `simple`, and `false`.

Each supervisor counts its own workers. After a crash or a restart with `fast_termination` enabled, old workers can still be running when replacements start. Allow for this overlap when budgeting memory.

<a name="concurrency"></a>
### Concurrency

Hypervel queue workers support coroutine concurrency. In addition to controlling the number of worker processes with the `minProcesses` and `maxProcesses` configuration options, you may control how many jobs each worker process may run at once using the `concurrency` option:

```php
'environments' => [
    'production' => [
        'supervisor-1' => [
            // ...
            'maxProcesses' => 10,
            'concurrency' => 10,
        ],
    ],
],
```

In this example, Horizon may start up to 10 worker processes, and each process may run 10 jobs concurrently, for a total concurrent capacity of 100 jobs. If the `concurrency` option is not defined, each worker process will run one job at a time.

Horizon's balancing strategies still scale worker processes across queues. Concurrency controls how many jobs each of those worker processes may run at the same time. The Horizon dashboard displays each supervisor's configured concurrency in the supervisor table.

<a name="auto-balancing"></a>
### Auto Balancing

The `auto` strategy, which is the default strategy, adjusts the number of worker processes per queue based on the current workload of the queue. For example, if your `notifications` queue has 1,000 pending jobs while your `default` queue is empty, Horizon will allocate more workers to your `notifications` queue until the queue is empty.

When using the `auto` strategy, you may also configure the `minProcesses` and `maxProcesses` configuration options:

<div class="content-list" markdown="1">

- `minProcesses` defines the minimum number of worker processes per queue. This value must be greater than or equal to 1.
- `maxProcesses` defines the maximum total number of worker processes Horizon may scale up to across all queues. This value should typically be greater than the number of queues multiplied by the `minProcesses` value. To prevent the supervisor from spawning any processes, you may set this value to 0.

</div>

For example, you may configure Horizon to maintain at least one process per queue and scale up to a total of 10 worker processes:

```php
'environments' => [
    'production' => [
        'supervisor-1' => [
            'connection' => 'redis',
            'queue' => ['default', 'notifications'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'minProcesses' => 1,
            'maxProcesses' => 10,
            'balanceMaxShift' => 1,
            'balanceCooldown' => 3,
        ],
    ],
],
```

The `autoScalingStrategy` configuration option determines how Horizon will assign more worker processes to queues. You can choose between three strategies:

<div class="content-list" markdown="1">

- The `time` strategy will assign workers based on the total estimated amount of time it will take to clear the queue.
- The `size` strategy will assign workers based on the total number of jobs on the queue.
- The `log` strategy will assign workers based on the logarithm of the number of jobs on the queue. This prevents a significantly larger queue from receiving a disproportionately large share of workers.

</div>

The `balanceMaxShift` and `balanceCooldown` configuration values determine how quickly Horizon will scale to meet worker demand. In the example above, a maximum of one new process will be created or destroyed every three seconds. You are free to tweak these values as necessary based on your application's needs.

<a name="auto-queue-priorities"></a>
#### Queue Priorities and Auto Balancing

When using the `auto` balancing strategy, Horizon does not enforce strict priority between queues. The order of queues in a supervisor's configuration does not affect how worker processes are assigned. Instead, Horizon relies on the selected `autoScalingStrategy` to dynamically allocate worker processes based on queue load.

For example, in the following configuration, the high queue is not prioritized over the default queue, despite appearing first in the list:

```php
'environments' => [
    'production' => [
        'supervisor-1' => [
            // ...
            'queue' => ['high', 'default'],
            'minProcesses' => 1,
            'maxProcesses' => 10,
        ],
    ],
],
```

If you need to enforce a relative priority between queues, you may define multiple supervisors and explicitly allocate processing resources:

```php
'environments' => [
    'production' => [
        'supervisor-1' => [
            // ...
            'queue' => ['default'],
            'minProcesses' => 1,
            'maxProcesses' => 10,
        ],
        'supervisor-2' => [
            // ...
            'queue' => ['images'],
            'minProcesses' => 1,
            'maxProcesses' => 1,
        ],
    ],
],
```

In this example, the default `queue` can scale up to 10 processes, while the `images` queue is limited to one process. This configuration ensures that your queues can scale independently.

> [!NOTE]
> When dispatching resource-intensive jobs, it's sometimes best to assign them to a dedicated queue with a limited `maxProcesses` value. Otherwise, these jobs could consume excessive CPU resources and overload your system.

<a name="simple-balancing"></a>
### Simple Balancing

The `simple` strategy distributes worker processes evenly across the specified queues. With this strategy, Horizon does not automatically scale the number of worker processes. Rather, it uses a fixed number of processes:

```php
'environments' => [
    'production' => [
        'supervisor-1' => [
            // ...
            'queue' => ['default', 'notifications'],
            'balance' => 'simple',
            'processes' => 10,
        ],
    ],
],
```

In the example above, Horizon will assign 5 processes to each queue, splitting the total of 10 evenly.

If you'd like to control the number of worker processes assigned to each queue individually, you can define multiple supervisors:

```php
'environments' => [
    'production' => [
        'supervisor-1' => [
            // ...
            'queue' => ['default'],
            'balance' => 'simple',
            'processes' => 10,
        ],
        'supervisor-notifications' => [
            // ...
            'queue' => ['notifications'],
            'balance' => 'simple',
            'processes' => 2,
        ],
    ],
],
```

With this configuration, Horizon will assign 10 processes to the `default` queue and 2 processes to the `notifications` queue.

<a name="no-balancing"></a>
### No Balancing

When the `balance` option is set to `false`, Horizon processes queues strictly in the order they're listed, similar to Hypervel's default queue system. However, it will still scale the number of worker processes if jobs begin to accumulate:

```php
'environments' => [
    'production' => [
        'supervisor-1' => [
            // ...
            'queue' => ['default', 'notifications'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 10,
        ],
    ],
],
```

In the example above, jobs in the `default` queue are always prioritized over jobs in the `notifications` queue. For instance, if there are 1,000 jobs in `default` and only 10 in `notifications`, Horizon will fully process all `default` jobs before handling any from `notifications`.

You can control Horizon's ability to scale worker processes using the `minProcesses` and `maxProcesses` options:

<div class="content-list" markdown="1">

- `minProcesses` defines the minimum number of worker processes in total. This value must be greater than or equal to 1.
- `maxProcesses` defines the maximum total number of worker processes Horizon may scale up to.

</div>

<a name="upgrading-horizon"></a>
## Upgrading Horizon

When upgrading to a new major version of Horizon, it's important that you carefully review [the release notes](https://github.com/hypervel/horizon/releases).

<a name="running-horizon"></a>
## Running Horizon

Once you have configured your supervisors and workers in your application's `config/horizon.php` configuration file, you may start Horizon using the `horizon` Artisan command. This single command will start all of the configured worker processes for the current environment:

```shell
php artisan horizon
```

Horizon reserves the next job in the same Redis operation that moves due jobs onto the queue. If a `JobsMigrated` listener throws, a job reserved by that operation stays reserved until its reservation expires.

You may pause the Horizon process and instruct it to continue processing jobs using the `horizon:pause` and `horizon:continue` Artisan commands:

```shell
php artisan horizon:pause

php artisan horizon:continue
```

You may also pause and continue specific Horizon [supervisors](#supervisors) using the `horizon:pause-supervisor` and `horizon:continue-supervisor` Artisan commands:

```shell
php artisan horizon:pause-supervisor supervisor-1

php artisan horizon:continue-supervisor supervisor-1
```

You may check the current status of the Horizon process using the `horizon:status` Artisan command:

```shell
php artisan horizon:status
```

You may check the current status of a specific Horizon [supervisor](#supervisors) using the `horizon:supervisor-status` Artisan command:

```shell
php artisan horizon:supervisor-status supervisor-1
```

Run `horizon:terminate` to signal the local Horizon masters and publish the restart signal for queue workers. The command returns after sending the signals.

```shell
php artisan horizon:terminate
```

By default, supervisors wait for their workers to finish current jobs. With `horizon.fast_termination` enabled, supervisors can exit while workers finish. Use `horizon:terminate --wait` to make supervisors wait for this shutdown. A process manager can send `SIGQUIT` to the master for the same wait behavior. `SIGTERM` follows the configured policy. Worker timeouts still apply.

If a master exits and leaves workers running, use your process manager or operating system to stop the workers that belong to your application.

<a name="automatically-restarting-horizon"></a>
#### Automatically Restarting Horizon

During local development, you may run the `horizon:listen` command. When using the `horizon:listen` command, you don't have to manually restart Horizon when you want to reload your updated code:

```shell
php artisan horizon:listen
```

When running within Docker or Vagrant, you should use the `--poll` option:

```shell
php artisan horizon:listen --poll
```

You may configure the directories and files that should be watched using the `watch` configuration option within your application's `config/horizon.php` configuration file. If this value is not set, Horizon will use your application's `config/watcher.php` configuration:

```php
'watch' => [
    'app',
    'bootstrap',
    'config/**/*.php',
    'database/**/*.php',
    'public/**/*.php',
    'resources/**/*.php',
    'routes',
    'composer.lock',
    'composer.json',
    '.env',
],
```

For more information about configuring watch paths, consult the [file watching documentation](/docs/{{version}}/watcher#watch-paths).

<a name="deploying-horizon"></a>
### Deploying Horizon

When you're ready to deploy Horizon to your application's actual server, you should configure a process monitor to monitor the `php artisan horizon` command and restart it if it exits unexpectedly. Don't worry, we'll discuss how to install a process monitor below.

During your application's deployment process, you should instruct the Horizon process to terminate so that it will be restarted by your process monitor and receive your code changes:

```shell
php artisan horizon:terminate
```

<a name="installing-supervisor"></a>
#### Installing Supervisor

Supervisor is a process monitor for the Linux operating system and will automatically restart your `horizon` process if it stops executing. To install Supervisor on Ubuntu, you may use the following command. If you are not using Ubuntu, you can likely install Supervisor using your operating system's package manager:

```shell
sudo apt-get install supervisor
```

> [!NOTE]
> If configuring Supervisor yourself sounds overwhelming, consider using [SonicStack](https://sonicstack.io), the Hypervel team's deployment platform, which can manage background processes for your Hypervel applications. Running your Hypervel applications on SonicStack also supports the framework's continued development.

<a name="supervisor-configuration"></a>
#### Supervisor Configuration

Supervisor configuration files are typically stored within your server's `/etc/supervisor/conf.d` directory. Within this directory, you may create any number of configuration files that instruct supervisor how your processes should be monitored. For example, let's create a `horizon.conf` file that starts and monitors a `horizon` process:

```ini
[program:horizon]
process_name=%(program_name)s
command=php /var/www/example.com/artisan horizon
autostart=true
autorestart=true
user=www-data
redirect_stderr=true
stdout_logfile=/var/www/example.com/storage/logs/horizon.log
stopwaitsecs=3600
```

When defining your Supervisor configuration, you should ensure that the value of `stopwaitsecs` is greater than the number of seconds consumed by your longest running job. Otherwise, Supervisor may kill the job before it is finished processing.

> [!NOTE]
> While the examples above are valid for Ubuntu based servers, the location and file extension expected of Supervisor configuration files may vary between other server operating systems. Please consult your server's documentation for more information.

<a name="starting-supervisor"></a>
#### Starting Supervisor

Once the configuration file has been created, you may update the Supervisor configuration and start the monitored processes using the following commands:

```shell
sudo supervisorctl reread

sudo supervisorctl update

sudo supervisorctl start horizon
```

> [!NOTE]
> For more information on running Supervisor, consult the [Supervisor documentation](http://supervisord.org/index.html).

<a name="tags"></a>
## Tags

Horizon allows you to assign "tags" to jobs, including mailables, broadcast events, notifications, and queued event listeners. In fact, Horizon will intelligently and automatically tag most jobs depending on the Eloquent models that are attached to the job. For example, take a look at the following job:

```php
<?php

namespace App\Jobs;

use App\Models\Video;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Queue\Queueable;

class RenderVideo implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public Video $video,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        // ...
    }
}
```

If this job is queued with an `App\Models\Video` instance that has an `id` attribute of `1`, it will automatically receive the tag `App\Models\Video:1`. This is because Horizon will search the job's properties for any Eloquent models. If Eloquent models are found, Horizon will intelligently tag the job using the model's class name and primary key:

```php
use App\Jobs\RenderVideo;
use App\Models\Video;

$video = Video::find(1);

RenderVideo::dispatch($video);
```

Horizon skips static properties and properties with a PHP `get` hook when looking for models. To tag a job using one of these properties, define the tag in the job's `tags` method.

<a name="manually-tagging-jobs"></a>
#### Manually Tagging Jobs

If you would like to manually define the tags for one of your queueable objects, you may define a `tags` method on the class:

```php
class RenderVideo implements ShouldQueue
{
    /**
     * Get the tags that should be assigned to the job.
     *
     * @return array<int, string>
     */
    public function tags(): array
    {
        return ['render', 'video:'.$this->video->id];
    }
}
```

<a name="manually-tagging-event-listeners"></a>
#### Manually Tagging Event Listeners

When retrieving the tags for a queued event listener, Horizon will automatically pass the event instance to the `tags` method, allowing you to add event data to the tags:

```php
class SendRenderNotifications implements ShouldQueue
{
    /**
     * Get the tags that should be assigned to the listener.
     *
     * @return array<int, string>
     */
    public function tags(VideoRendered $event): array
    {
        return ['video:'.$event->video->id];
    }
}
```

When `hypervel/tenancy` is enabled, Horizon appends a `tenant:{uuid}` tag to tenant-scoped job payloads and preserves stored tags across retries and outbox relays; see [Tenancy Horizon](/docs/{{version}}/tenancy#horizon).

<a name="notifications"></a>
## Notifications

> [!NOTE]
> When configuring Horizon to send Slack notifications, you should review the [prerequisites for the relevant notification channel](/docs/{{version}}/notifications).

If you would like to be notified when one of your queues has a long wait time, you may use the `Horizon::routeMailNotificationsTo` and `Horizon::routeSlackNotificationsTo` methods. You may call these methods from the `boot` method of your application's `App\Providers\HorizonServiceProvider`:

```php
/**
 * Bootstrap any application services.
 */
public function boot(): void
{
    parent::boot();

    Horizon::routeMailNotificationsTo('example@example.com');
    Horizon::routeSlackNotificationsTo('slack-webhook-url', '#channel');
}
```

<a name="configuring-notification-wait-time-thresholds"></a>
#### Configuring Notification Wait Time Thresholds

You may configure how many seconds are considered a "long wait" within your application's `config/horizon.php` configuration file. The `waits` configuration option within this file allows you to control the long wait threshold for each connection / queue combination. Any undefined connection / queue combinations will default to a long wait threshold of 60 seconds:

```php
'waits' => [
    'redis:critical' => 30,
    'redis:default' => 60,
    'redis:batch' => 120,
],
```

Setting a queue's threshold to `0` will disable long wait notifications for that queue.

<a name="metrics"></a>
## Metrics

Horizon schedules `horizon:snapshot` every five minutes to populate its metrics dashboard. In `config/horizon.php`, set `metrics.snapshots.schedule` to change the cadence or `metrics.snapshots.enabled` to `false` to turn it off. You can also run `php artisan horizon:snapshot` manually.

You may configure how many snapshots Horizon retains for its metrics graphs using the `metrics.trim_snapshots` option in your application's `config/horizon.php` configuration file. Because this option limits the number of snapshots rather than their age, the retention period depends on how frequently the `horizon:snapshot` command runs:

```php
'metrics' => [
    'trim_snapshots' => [
        'job' => 24,
        'queue' => 24,
    ],
],
```

If either retention value is omitted, Horizon keeps 24 snapshots for that metric type. The optional `metrics.snapshot_lock` defaults to 300 seconds. After taking a snapshot, Horizon skips further snapshots for this interval minus 30 seconds. If you shorten the schedule, shorten the lock interval too. It must stay above 30 seconds. For example, use 60 seconds for a snapshot every minute.

If you would like to delete all metric data, you can invoke the `horizon:clear-metrics` Artisan command:

```shell
php artisan horizon:clear-metrics
```

<a name="deleting-failed-jobs"></a>
## Deleting Failed Jobs

If you would like to delete a failed job, you may use the `horizon:forget` command. The `horizon:forget` command accepts the ID or UUID of the failed job as its only argument:

```shell
php artisan horizon:forget 5
```

If you would like to delete all failed jobs, you may provide the `--all` option to the `horizon:forget` command:

```shell
php artisan horizon:forget --all
```

<a name="clearing-jobs-from-queues"></a>
## Clearing Jobs From Queues

If you would like to delete all jobs from your application's default queue, you may do so using the `horizon:clear` Artisan command:

```shell
php artisan horizon:clear
```

You may provide the `queue` option to delete jobs from a specific queue:

```shell
php artisan horizon:clear --queue=emails
```

To clear a queue on a specific connection, pass the connection name to the command:

```shell
php artisan horizon:clear redis --queue=emails
```

A blank connection or `--queue` value fails the command before any queue is cleared.

If multiple connections share the same Redis queue, clearing it removes all jobs from that queue. Horizon removes dashboard records for the selected connection; records for the other connections remain until they expire and are trimmed.

<a name="credits"></a>
## Credits

Hypervel Horizon began as a port of [Laravel Horizon](https://github.com/laravel/horizon) and has been adapted for Hypervel's framework architecture and coroutine runtime.
