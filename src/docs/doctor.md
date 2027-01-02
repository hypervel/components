# Doctor

Run `php artisan doctor` to check an application's environment, configuration and backing services, and to stop a deployment when something is wrong. To check a requirement of your own, write a [Doctor diagnostic](/docs/{{version}}/doctor-diagnostics).

## Key rules

- The command exits nonzero when any diagnostic fails or errors. Use that exit code as the gate.
- Inside an AI coding agent the command prints one line of JSON by default. Pass `--format` to choose another output.
- To run Doctor from code, inject `Hypervel\Doctor\Doctor`. One instance serves the whole worker. Each run builds fresh diagnostic instances.
- Fixes can change deployment files, run migrations and update process-wide configuration. Apply them without concurrent traffic and restart the server afterwards.
- `--fix` never prompts. It applies every available fix.
- An environment Doctor does not recognize is judged as production, the strictest mode.
- Doctor runs after the application starts. Startup guards still reject unsupported runtime settings and an invalid configured timezone before the command can run.
- **Performance.** A full run connects to each active database, cache, Redis, queue, session and filesystem service and runs Composer. Limit a deployment gate to the checks it needs with `--only`.

<a name="installation"></a>
## Install Doctor

New applications list Doctor under `require-dev`, so a production install with `--no-dev` does not include it. To run Doctor in production, or to require it from application code that runs there, move it to `require`.

```shell
composer remove --dev hypervel/doctor
composer require hypervel/doctor
```

An application without Doctor needs only the second command. Publish `config/doctor.php` with `php artisan vendor:publish --tag=doctor-config`.

## Choose command options

| Need | Option |
| --- | --- |
| Run chosen diagnostics only | `--only=redis` |
| Leave diagnostics out | `--except=hypervel/*` |
| Stop at the first fail or error | `--bail` |
| Apply fixes without prompting | `--fix` (CLI and agent formats only) |
| Machine-readable report | `--format=json`, `--format=github` or `--format=agent` |
| Also exit nonzero on warnings | `--fail-on=warn` |
| Report only, exit zero whatever the checks find | `--fail-on=never` (an invalid option or selection still exits 1) |

## Read statuses and exit codes

| Status | Meaning | Exits nonzero |
| --- | --- | --- |
| `pass` | Nothing is wrong. | No |
| `notice` | Context worth reading. | No |
| `warn` | A possible problem. | Only with `--fail-on=warn` |
| `fail` | A problem to resolve. | Yes |
| `skip` | The check does not apply here. | No |
| `error` | The diagnostic threw an exception. | Yes |

## Gate a deployment

Run the checks the release depends on in its production environment and stop when the command fails. A production install needs Doctor under `require`, as [Install Doctor](#installation) describes.

```shell
php artisan doctor --only=OpcacheIsEnabledForCli,ComposerAutoloadIsAuthoritative --no-interaction
```

`--format=github` writes GitHub Actions annotations and `--format=json` writes the full report. Both reject `--fix`, so a run in either format never changes the application.

## Select diagnostics

A selector is a diagnostic class name, its short class name, a group, a Composer package or a package wildcard such as `vendor/*`. Repeat the option or separate selectors with commas.

```shell
php artisan doctor --only=storage,security
php artisan doctor --except=EnvironmentFileIsGitIgnored
php artisan doctor --only=hypervel/doctor --except=redis
```

Set `only` and `except` in `config/doctor.php` for a selection that applies to every run. A configured `only` list is an allowlist. `--only` narrows it further. Configured and command-line `except` selectors are combined.

A mistake in a selection stops the command with exit code 1 before any check or fix runs, whatever `--fail-on` allows:

- A blank selector or an empty entry, such as `--only="$CHECKS"` with an unset variable or `--only=storage,,security`. The same applies to the configured lists and to `only()` and `except()` in code, which throw `InvalidArgumentException`.
- An `--only` option or configured `only` list that selects no diagnostics, such as a misspelled name. With no `only` in effect, an `except` selection that leaves nothing to run is not a mistake.

## Apply fixes

In an interactive terminal Doctor asks before applying each fix. Declining leaves the failure in the report with its remediation text.

```shell
php artisan doctor
```

`--fix` applies every available fix without asking. A piped or non-interactive run cannot ask, so it repairs nothing without the flag.

```shell
php artisan doctor --fix
```

- Bundled fixes are deterministic local repairs: creating a missing `.env`, generating `APP_KEY`, turning off debug mode in production, ignoring `.env` in Git, creating missing public storage links, repairing storage directory permissions, syncing modules and running pending migrations in local mode.
- Three fixes run Composer or create a database file. In local mode a missing or stale `composer.lock` is repaired with `composer install`, `composer update --lock` or `composer update` for the mismatched packages, which can install or change packages. In any mode an invalid autoloader is rebuilt with `composer dump-autoload`, and a missing SQLite database file is created empty.
- Doctor never switches cache stores. It probes the default store and the [coordination store](/docs/{{version}}/cache#coordination-store), including acquiring and releasing a lock where the store supports locks. When a probe fails, check the named store and its backing services.
- Doctor never untracks files from Git or replaces a conflicting storage link.
- After any fix is applied, Doctor runs the diagnostics again so the report describes the repaired application.

<a name="environment-modes"></a>
## Environment modes

Some checks depend on where the application runs. Doctor maps the application environment to one of two modes.

| Mode | Default environments | Expectations |
| --- | --- | --- |
| `local` | `local` | Debug mode, `sync` queues and uncached bootstrap files are normal. Production-only checks are skipped. |
| `production` | `production`, `staging` and every unlisted name | Debug mode is a failure, queues should be asynchronous and bootstrap files should be cached. |

Map other environment names in `config/doctor.php`.

```php
'environments' => [
    'local' => ['local', 'dev'],
    'production' => ['production', 'staging', 'qa'],
],
```

An unknown mode name, a list that is not an array or an environment placed in both modes throws when Doctor is first resolved. For an application that registers diagnostics, that is during boot.

Bootstrap caches cover configuration, routes and events. Missing caches warn in production and pass locally. A partial production cache gives a notice listing what is cached. Complete caches pass in production and give a notice locally, where a stale cache commonly hides recent changes.

## What the bundled diagnostics check

| Group of checks | Covers |
| --- | --- |
| Environment | The selected environment file, `APP_KEY`, the PHP version, required and recommended extensions, the application timezone, and [CLI OPcache and assertions in production](/docs/{{version}}/deployment#php-configuration) |
| Composer | Installed dependencies, a valid and, in production, [authoritative class map](/docs/{{version}}/deployment#autoloader-optimization), and a lock file that matches `composer.json` |
| Configuration | Application and enabled module config files load and can be cached, values the active drivers need are set, and bootstrap caches match the mode |
| Modules | Local [modules](/docs/{{version}}/modules) are in sync with Composer and `modules.disabled` names only known modules |
| Database | Every selectable read and write record of the default connection, the SQLite file, and pending migrations |
| Cache, queue, session, scheduler | The selected drivers and their active Redis connections are reachable, `sync` queues outside local mode, degraded failover capacity, and a reminder to keep `schedule:run` running when tasks are scheduled |
| Storage | The default disk is reachable, required directories are writable and configured public links point to the public disk. Repair creates only missing public links |
| Security | Debug mode, `.env` ignored by Git, [trusted hosts](/docs/{{version}}/requests#configuring-trusted-hosts) in production when the application uses password resets, email verification or signed routes, and Composer's audit policy for vulnerable, abandoned and filtered packages |

- **Environment file.** Checks use the file the application selected. A missing file is skipped in production, where variables may come from the deployment.
- **Platform.** Requirements come from the root Composer manifest and installed package metadata, including extension constraints of dependencies. Providers and replacements can satisfy an extension. Root development requirements count only for a development install. Checks inspect the PHP process running Doctor, not Composer's emulated platform.
- **Database.** Each network host in a built-in driver's host list is checked separately, so a healthy server cannot hide a failed one. A default of `name::read` or `name::write` limits the check to that role.
- **Queues.** Doctor follows failover queues and connections registered with `Queue::route()` and `Queue::forward()` at boot. It cannot see a destination chosen in code for one job. Background and deferred queues need no worker. Null queues discard jobs by design. SQS and Beanstalkd checks read queue sizes without publishing, and SQS needs the `sqs:GetQueueAttributes` permission. An active SQS queue can use Redis for overflow storage or shared credentials. Static keys and custom credential values bypass credential sharing.
- **Custom drivers.** Bundled diagnostics assume the standard behavior of built-in driver names. If the application replaces that behavior, write diagnostics for those services.

### Redis checks

`php artisan doctor --only=redis` runs both Redis diagnostics.

- Doctor starts from the default drivers and follows the stores and connections that enabled features select. For a store used only for locks it checks the lock connection of the bottom layer, so a separate data server can be offline.
- Doctor checks each active connection against the strictest [Redis requirement](/docs/{{version}}/redis#requirements) for its uses. It checks every current Cluster primary because slots can move. It reads `INFO server` and includes `memory` for [indexed stores](/docs/{{version}}/cache#redis-tag-index) to check eviction safety. Enabling indexing selects that store even outside the default stack. Separate lock connections and [replica readers](/docs/{{version}}/cache#replica-reads) need only the ordinary minimum unless another feature needs more.
- Registered providers report their own dependencies. Passport's remote keys and replay protection stay active when token caching is off. Saloon still needs its renewal lock store when account caching is off. Pennant includes caches affected by writes through the default feature store.
- With Tenancy registered, the checks include tenant resolution, data-operation locks and queues, every store backing a tenant cache, the cache of every partitioned Pennant database store and [Redis purge targets](/docs/{{version}}/tenancy#cache-redis-and-rate-limiting). Selecting only `hypervel/tenancy` skips the shared Redis checks.
- Doctor reads configuration only. It does not call dynamic SSH policies or query custom Reverb app providers.

## Use agent output

Doctor detects AI coding agents with [Laravel Agent Detector](https://github.com/laravel/agent-detector) and then prints one JSON line: totals first, then only the outcomes that need action.

```json
{"tool":"doctor","result":"failed","diagnostics":27,"failed":1,"warnings":0,"notices":0,"passed":20,"skipped":6,"issues":[{"name":"Storage is writable","status":"fail","summary":"The application cannot write to every required storage directory.","details":"- /var/www/app/storage/logs: directory is not writable","fix":"Ensure the listed storage and bootstrap cache directories exist and are writable by the PHP process.","fixable":true}]}
```

- An issue with `"fixable": true` is repaired by running `php artisan doctor --fix`. The rerun report lists what was applied under `fixes`.
- `--format=cli` restores the terminal output inside an agent. `AI_AGENT=test php artisan doctor` previews agent output outside one.

## Run Doctor from code

```php
use Hypervel\Doctor\Doctor;

final readonly class ReadinessCheck
{
    public function __construct(private Doctor $doctor)
    {
    }

    public function passes(): bool
    {
        $report = $this->doctor->only('database', 'redis')->bail()->run();

        return $report->diagnostics() !== [] && ! $report->hasFailures();
    }
}
```

`run()` returns an empty report when the selection matches nothing, for example when the configured `only` list excludes both groups. With an `only` selection in effect the command treats that as a mistake and fails. In code an empty report has no failures, so check `diagnostics()` before reading it as a pass.

| Call | Effect |
| --- | --- |
| `run()` | Runs the diagnostics and returns a `DiagnosticReport`. The configured `only` and `except` lists apply. |
| `only(...)`, `except(...)` | Take the same selectors as the command. Repeated `only()` calls narrow the run further. |
| `bail()` | Stops after the first fail or error. |
| `fixUsing($callback)` | Applies fixes the callback approves, then runs the diagnostics again. |

`hasFailures()` is true when a diagnostic or an applied fix failed or errored, `hasWarnings()` when one warned. `diagnostics()` lists every outcome and `fixes()` the fixes applied.

The `fixUsing()` callback receives each fixable `DiagnosticOutcome`. Return `true` to apply the fix or `false` to skip it.

```php
use Hypervel\Doctor\Results\DiagnosticOutcome;

$report = $this->doctor
    ->fixUsing(static fn (DiagnosticOutcome $outcome): bool => $outcome->diagnostic->group === 'storage')
    ->run();
```

Coroutine cancellation passes through checks and fixes instead of becoming a diagnostic error.

## Credits

Doctor is ported from [Laravel Doctor](https://github.com/laravel/doctor). Agent output follows the [Laravel PAO](https://github.com/laravel/pao) convention.
