# Doctor Diagnostics

Write a diagnostic when your application or package has a setup requirement that [Doctor](/docs/{{version}}/doctor) should check. A diagnostic is one class that inspects one thing and returns one result.

## Key rules

- Extend `Hypervel\Doctor\Diagnostic`, return a result from `check()` and register the class during boot on the injected `Hypervel\Doctor\Doctor`.
- The registry is shared for the worker lifetime. PHPStan reports `diagnostic()` and `diagnostics()` called on the shared service outside boot.
- Doctor builds a fresh instance through the container for every run, so take dependencies in the constructor and call `parent::__construct()`. A binding you register for the diagnostic class is honored, including its lifetime: a `singleton()` binding is reused across runs. Keep results on the instance, never in static properties.
- An exception thrown from `check()` becomes an `error` result, and one thrown from `fix()` an error fix result. Coroutine cancellation is rethrown.
- Doctor fixes only a `fail` result marked `fixable()` from a diagnostic that implements `Fixable`. Errors are never fixed.
- Inject `Hypervel\Doctor\Support\Configured` to read configuration. A diagnostic has to report on a misconfigured application, and the typed repository getters throw on a wrong type.
- Doctor builds every registered diagnostic before it applies `--only` and `--except`. Keep constructors free of work, and take a dependency that runs application code or reads settings when built as a resolver that `check()` calls.
- **Performance.** `check()` runs on every Doctor run and again after fixes are applied. Keep it to one bounded probe and never publish a job, send mail or write data to test a service.

## Create a diagnostic

```shell
php artisan make:diagnostic ImportDirectoryExists --fixable
```

The class is created in `app/Doctor/Diagnostics`. Without `--fixable` the command asks whether the diagnostic should offer a fix.

```php
<?php

declare(strict_types=1);

namespace App\Doctor\Diagnostics;

use Hypervel\Doctor\Contracts\Fixable;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\FixResult;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\Configured;
use Hypervel\Filesystem\Filesystem;

final class ImportDirectoryExists extends Diagnostic implements Fixable
{
    public string $group = 'storage';

    public function __construct(
        private readonly Configured $configured,
        private readonly Filesystem $files,
    ) {
        parent::__construct();
    }

    /**
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'exists' => 'The import directory exists.',
            'not-configured' => Message::make(
                summary: 'No import directory is configured.',
                remediation: 'Set `imports.directory` to an absolute path.',
            ),
            'missing' => Message::make(
                summary: 'The import directory [{path}] is missing.',
                remediation: 'Create the directory and make it writable by the PHP process.',
                confirmation: 'Create the import directory?',
            ),
            'created' => 'The import directory was created.',
        ];
    }

    public function check(): DiagnosticResult
    {
        $path = $this->configured->string('imports.directory');

        if ($path === null) {
            return $this->fail('not-configured');
        }

        if ($this->files->isDirectory($path)) {
            return $this->pass('exists');
        }

        return $this->fail('missing', ['path' => $path])
            ->fixable(EnvironmentMode::Local)
            ->withContext('path', $path);
    }

    public function fix(DiagnosticResult $result, ?string $option = null): FixResult
    {
        /** @var string $path */
        $path = $result->context['path'];

        $this->files->ensureDirectoryExists($path);

        return $this->fixed('created');
    }
}
```

- `$name` defaults to the class name as a sentence, here `Import directory exists`. `$group` defaults to the class name in kebab case. Set `$group` to join an existing selector such as `storage`.
- Each result gets a stable code from the class and message names, here `import-directory-exists.missing`.

<a name="register-a-diagnostic"></a>
## Register a diagnostic

Applications and packages register the same way, in a service provider's `boot()` method. A new application installs Doctor for development only, so take it as a nullable parameter. The container passes null when Doctor is not installed.

```php
use App\Doctor\Diagnostics\ImportDirectoryExists;
use Hypervel\Doctor\Doctor;

public function boot(?Doctor $doctor = null): void
{
    $doctor?->diagnostics([
        ImportDirectoryExists::class,
    ]);
}
```

Use a required `Doctor $doctor` parameter only when the application or package lists `hypervel/doctor` under `require`. With a required parameter, boot fails on an install without Doctor.

Reports show the Composer package that provides each diagnostic beside its name, and that package name works as a selector.

### Delay a dependency that is costly to build

Doctor builds every registered diagnostic on every run, including runs that `--only` narrows to another check. A constructor parameter for a service that runs application code or reads settings when built, such as the console `Schedule`, makes every run pay for it and fail with it. Take a closure that returns the service, call it in `check()`, and bind the diagnostic in `register()`.

```php
use Closure;
use Hypervel\Console\Scheduling\Schedule;

/**
 * @param Closure(): Schedule $schedule
 */
public function __construct(private readonly Closure $schedule)
{
    parent::__construct();
}

public function check(): DiagnosticResult
{
    return ($this->schedule)()->events() === []
        ? $this->pass('no-tasks')
        : $this->notice('tasks-registered');
}
```

```php
use App\Doctor\Diagnostics\ScheduledTasksAreRegistered;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Foundation\Application;

public function register(): void
{
    $this->app->bind(ScheduledTasksAreRegistered::class, static fn (Application $app): ScheduledTasksAreRegistered => new ScheduledTasksAreRegistered(
        static fn (): Schedule => $app->make(Schedule::class),
    ));
}
```

Managers such as `CacheManager`, `DatabaseManager` and `RedisManager` connect only when used, so inject them directly.

## Choose a status

Return the result where the decision is made. Each helper takes a message name and optional placeholder values.

| From `check()` | Use when |
| --- | --- |
| `pass()` | The requirement holds. |
| `fail()` | The requirement is broken and should be resolved. |
| `warn()` | Something may be wrong but may need no action. |
| `notice()` | There is context worth showing. |
| `skip()` | The check does not apply here, such as a driver that is not selected. |
| `error()` | The check could not reach a conclusion. |

From `fix()`, return `fixed()` or `fixFailed()`.

## Write messages

A string in `messages()` is the summary. `Message::make()` adds remediation text, a confirmation prompt for fixes and links.

```php
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;

'too-old' => Message::make(
    summary: 'The search server runs version {version}, below the required {minimum}.',
    remediation: 'Upgrade the search server.',
)->link(Link::docs('scout', 'installation')),
```

```php
return $this->fail('too-old', ['version' => $version, 'minimum' => '1.6']);
```

- Use `{placeholder}` values for short identifying facts: versions, paths and counts.
- Attach long evidence such as exception messages, process output and lists with `withDetails()`.
- `Link::docs($page, $section)` links to Hypervel documentation and `Link::to($label, $url)` anywhere else.

## Offer a fix

Implement `Hypervel\Doctor\Contracts\Fixable` only when the repair is predictable and safe.

- Mark each repairable result with `fixable()`. Pass `EnvironmentMode::Local` to allow the fix on a developer machine only.
- Pass what the fix needs from the check with `withContext()` and read it from `$result->context`.
- Let an operation that cannot complete throw. Doctor reports the exception as an error from the fix.

When several repairs are valid and a person must choose, declare them after `fixable()`. The chosen key arrives as `$option`.

```php
return $this->fail('unreachable')
    ->fixable(EnvironmentMode::Local)
    ->fixOptions(['file' => 'File', 'database' => 'Database'], decline: 'Keep Redis and repair it manually');
```

- Build the options in `check()` from choices that will work: probe each candidate and drop the ones that would fail. With nothing workable, leave the result unfixable and rely on its remediation text.
- The list always ends with an entry that declines the fix. `decline` replaces its default label.
- `--fix` never chooses. The failure stays in the report, and agent output lists the options.

## Branch on the environment mode

Inject `Hypervel\Doctor\EnvironmentMode` to read Doctor's [mode](/docs/{{version}}/doctor#environment-modes) for the application being checked.

```php
use Hypervel\Doctor\EnvironmentMode;

public function __construct(private readonly EnvironmentMode $mode)
{
    parent::__construct();
}

public function check(): DiagnosticResult
{
    if (! $this->mode->isProduction()) {
        return $this->skip('local');
    }

    // ...
}
```

## Inspect configuration and drivers

Inject the services in `Hypervel\Doctor\Support` through the diagnostic's constructor. They read the application that built the diagnostic and tolerate malformed configuration. `Details` is a set of pure static formatters.

| Service and method | Returns |
| --- | --- |
| `Configured`: `string($key)` | The configured string, or null when it is empty or not a string |
| `Configured`: `array($key)` | The configured array, or null |
| `Configured`: `missing($keys)` | The keys holding null, a blank string or an empty array |
| `ActiveDrivers`: `cacheStores($store)`, `queueConnections($connection)` | The concrete stores or connections behind wrappers such as stacks and failover. A circular definition is reported as an error. |
| `ActiveDrivers`: `logChannels($channel)`, `mailers($mailer)` | The concrete channels or mailers behind `stack`, `failover` and `roundrobin` |
| `RedisConnections`: `names()` | The Redis connections the active drivers select. Throws `InvalidArgumentException` when one cannot be resolved. |
| `Details::bullets($items)`, `Details::failures($failures)` | Text for `withDetails()` from a list, or from messages keyed by name |
| `Details::processOutput($output, $errorOutput, $fallback)` | The error stream when it has content, otherwise the output, otherwise the fallback |

```php
use Hypervel\Doctor\Support\Details;

// $this->configured is an injected Hypervel\Doctor\Support\Configured.
$missing = $this->configured->missing(['services.search.host', 'services.search.key']);

return $missing === []
    ? $this->pass('configured')
    : $this->fail('not-configured')->withDetails(Details::bullets($missing));
```

## Report Redis use from a package

Doctor checks the Redis connections that configured features select: the default cache store, cache stores used for locks, maintenance mode, stale tag pruning, password resets and cached users, the default rate limiter and broadcaster, and the default and routed queue connections. A connection that nothing selects is not checked. Implement `Hypervel\Contracts\Redis\ReportsRedisUsage` on your service provider so the shared Redis checks also cover what your package selects.

```php
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Redis\RedisUsage;
use Hypervel\Contracts\Redis\ReportsRedisUsage;
use Hypervel\Support\ServiceProvider;

final class ExportServiceProvider extends ServiceProvider implements ReportsRedisUsage
{
    public function reportRedisUsage(RedisUsage $usage): void
    {
        if ($this->app->make(Repository::class)->boolean('exports.enabled')) {
            $usage->connectionSetting('exports.redis_connection');
        }
    }
}
```

| Call | Reports |
| --- | --- |
| `connectionSetting($key)` | The connection named by a required string setting. Pass `required: false` when a missing or null value selects the default connection. |
| `connection($name, $label)` | A fixed connection, with a label for errors |
| `cacheStore($store)` | A named cache store used for data |
| `cacheLockStore($store)` | A named cache store used only for locks. If another feature uses it for data, both uses are checked. |
| `queueConnection($connection)` | A named queue connection |

Read configuration only and leave connecting to Doctor. An `InvalidArgumentException` thrown here is reported against the provider and the other targets are still checked.

## Test a diagnostic

Run the diagnostic through the application's `Doctor`, where your provider registered it, and check the result.

```php
use App\Doctor\Diagnostics\ImportDirectoryExists;
use Hypervel\Doctor\Doctor;
use Hypervel\Doctor\Results\Status;

public function testReportsTheMissingImportDirectory(): void
{
    config(['imports.directory' => $this->app->storagePath('app/missing-imports')]);

    $outcome = $this->app->make(Doctor::class)
        ->only(ImportDirectoryExists::class)
        ->run()
        ->diagnostics()[0];

    $this->assertSame(Status::Fail, $outcome->result->status);
    $this->assertSame('import-directory-exists.missing', $outcome->result->code);
}
```

The `testing` environment is judged as production unless `doctor.environments` lists it under `local`, so a fix limited to `EnvironmentMode::Local` is not offered in a test by default.
