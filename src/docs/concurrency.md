# Concurrency

- [Introduction](#introduction)
    - [How it Works](#how-it-works)
- [Running Concurrent Tasks](#running-concurrent-tasks)
    - [Named Results](#named-results)
    - [Task Timeouts](#task-timeouts)
- [Choosing a Driver](#choosing-a-driver)
- [Deferring Concurrent Tasks](#deferring-concurrent-tasks)
- [Credits](#credits)

<a name="introduction"></a>
## Introduction

Sometimes you may need to execute several slow tasks which do not depend on one another. In many cases, significant performance improvements can be realized by executing the tasks concurrently. Hypervel's `Concurrency` facade provides a simple, convenient API for executing a list of closures concurrently and collecting their results.

Hypervel is coroutine-first. Incoming HTTP requests and console commands run inside coroutine containers, and Hypervel's I/O-heavy services are designed to run safely inside Swoole coroutines. The `Concurrency` facade builds on that foundation, giving you an expressive way to fan out independent work without manually managing lower-level coroutine primitives such as `go`, `parallel`, `Concurrent`, `WaitGroup`, or channels.

If you need lower-level coroutine primitives for streaming work, dynamic concurrency limits, inter-task communication, or fire-and-forget tasks, use Hypervel's coroutine APIs directly.

<a name="how-it-works"></a>
### How it Works

By default, Hypervel executes concurrent tasks using the `coroutine` driver. Each task is executed in its own coroutine within the current worker process, all tasks are allowed to finish, and the returned results are ordered using the keys from the original task array.

If a task throws an exception, Hypervel waits for the other tasks to finish and then rethrows the first exception according to the input order of the task array.

If the coroutine running `Concurrency::run` is canceled, Hypervel cancels its active tasks and preserves that cancellation. A task canceled independently is surfaced as `Hypervel\Coroutine\Exceptions\ChildCancellationException` instead of being confused with cancellation of its parent.

The built-in `Concurrency` driver names are case-sensitive: `coroutine` (the default), `process`, and `sync`.

The `process` driver is available for unusual situations where you need full operating system process isolation. It serializes each closure, dispatches it to a hidden Artisan command in a separate PHP process, and serializes the result back to the parent process. Hypervel itself uses this for dispatching Composer hook events, which run outside the normal application lifecycle. You may also use it for work that must avoid long-lived worker state, needs a clean memory image, or calls PHP extensions that Swoole cannot hook and that would otherwise block the entire worker process.

The `sync` driver is primarily useful during testing when you want to disable all concurrency and simply execute the given closures in sequence within the current process.

<a name="running-concurrent-tasks"></a>
## Running Concurrent Tasks

To run concurrent tasks, you may invoke the `Concurrency` facade's `run` method. The `run` method accepts an array of closures which should be executed concurrently:

```php
use Hypervel\Support\Facades\Concurrency;
use Hypervel\Support\Facades\DB;

[$userCount, $orderCount] = Concurrency::run([
    fn () => DB::table('users')->count(),
    fn () => DB::table('orders')->count(),
]);
```

When using the `coroutine` driver, each task receives a copy of the parent coroutine context. Adding or replacing values in that context does not affect sibling tasks or the parent coroutine. Objects stored directly as context values are shared by default. Values that implement `Hypervel\Context\ReplicableContext` are copied independently, while values that implement `Hypervel\Context\NonCopyableContext` are omitted. Hypervel does not inspect objects nested within arrays or other objects.

For example, a task receives the parent's default database connection name, but it borrows its own database or Redis connection when needed. See the [coroutine context](/docs/{{version}}/coroutine-context) documentation for more information.

To use a specific driver, you may use the `driver` method:

```php
$results = Concurrency::driver('process')->run(...);
```

Or, to change the default concurrency driver, you should publish the `concurrency` configuration file via the `config:publish` Artisan command and update the `default` option within the file:

```shell
php artisan config:publish concurrency
```

In practice, you almost never need to change this default. Coroutine concurrency is fundamental to Hypervel's Swoole architecture, so prefer using `Concurrency::driver(...)` at the call site when a task needs a different driver.

<a name="named-results"></a>
### Named Results

If you would like to access concurrent task results by name rather than by position, you may provide an associative array of closures. Each result will be returned using the same key as its corresponding closure:

```php
use Hypervel\Support\Facades\Concurrency;
use Hypervel\Support\Facades\DB;

$results = Concurrency::run([
    'users' => fn () => DB::table('users')->count(),
    'orders' => fn () => DB::table('orders')->count(),
]);

$userCount = $results['users'];
$orderCount = $results['orders'];
```

<a name="task-timeouts"></a>
### Task Timeouts

When using the `process` driver, you may specify the maximum number of seconds each concurrent task is allowed to run before it is terminated by providing a timeout to the `run` method:

```php
use Hypervel\Support\Facades\Concurrency;
use Hypervel\Support\Facades\DB;

[$userCount, $orderCount] = Concurrency::driver('process')->run([
    fn () => DB::table('users')->count(),
    fn () => DB::table('orders')->count(),
], timeout: 30);
```

You may also provide a `CarbonInterval` instance if you prefer a more expressive timeout definition:

```php
use Hypervel\Support\Facades\Concurrency;

use function Hypervel\Support\seconds;

Concurrency::driver('process')->run([...], timeout: seconds(30));
```

Timeouts apply only to the `process` driver. The `coroutine` and `sync` drivers accept the argument for driver compatibility but do not terminate tasks based on it.

<a name="choosing-a-driver"></a>
## Choosing a Driver

The `coroutine` driver is the correct choice for almost all application code. It is lightweight, runs in the current worker process, uses Hypervel's coroutine-safe framework services, and propagates coroutine context into each task.

The `process` driver should be reserved for tasks that need OS-level process isolation. This includes work that must run outside the current framework lifecycle, work that should not share long-lived worker memory, or work that calls extensions Swoole cannot hook. Since process tasks are serialized before being sent to the child process, the closure and any captured values must be serializable.

When using the `process` driver, each task receives the visible and hidden [context](/docs/{{version}}/context) captured when the process is started. This applies to both `run` and `defer`.

The `sync` driver executes tasks one after another. This is useful in tests and simple scripts where you want deterministic execution without concurrency.

<a name="deferring-concurrent-tasks"></a>
## Deferring Concurrent Tasks

If you would like to execute an array of closures concurrently, but are not interested in the results returned by those closures, you should consider using the `defer` method. When the `defer` method is invoked, the given closures are not executed immediately. Instead, Hypervel will execute the closures using its lifecycle-aware deferred callback system.

During an HTTP request, deferred concurrency tasks run after the response has been sent to the user. During a console command, they run after the command completes successfully. During an asynchronous queue job, they run after the job completes successfully.

```php
use App\Services\Metrics;
use Hypervel\Support\Facades\Concurrency;

Concurrency::defer([
    fn () => Metrics::report('users'),
    fn () => Metrics::report('orders'),
]);
```

When using the default `coroutine` driver, each deferred task runs in its own coroutine with the parent context propagated. The `defer` method returns a deferred callback instance, allowing you to mark the callback as one that should always run:

```php
Concurrency::defer([
    fn () => Metrics::report('users'),
    fn () => Metrics::report('orders'),
])->always();
```

For cleanup that should run when a single coroutine exits, use `Hypervel\Coroutine\Coroutine::defer()` instead.

<a name="credits"></a>
## Credits

Hypervel Concurrency began as a port of [Laravel Concurrency](https://github.com/illuminate/concurrency) and has been adapted for Hypervel's framework architecture and coroutine runtime.
