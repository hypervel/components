# Porting from Laravel

- [Introduction](#introduction)
- [Type Declarations](#type-declarations)
- [Coroutine Safety](#coroutine-safety)
- [Testing Ports](#testing-ports)
- [Porting Applications](#porting-applications)
- [Porting Packages](#porting-packages)

<a name="introduction"></a>
## Introduction

Choose the Hypervel version you're targeting. Start with a [fresh application](#porting-applications) or update your [package dependencies](#porting-packages). Move one feature at a time, together with the tests that describe its behavior.

Look up each `Illuminate\` import under `Hypervel\`. If a class is missing, find the Hypervel API for the task. Don't create a substitute in the framework's namespace.

Check each framework call against the documentation and source for that version. A familiar class or method name doesn't guarantee the same behavior. For example, a service you resolve twice may be the same object, even across requests. Verify what the call returns, what it changes, and how long that state lives.

<a name="type-declarations"></a>
## Type Declarations

Check the native declarations on the Hypervel classes and traits you use. Incompatible overrides can fail as soon as PHP loads the class. Trace callers before turning a PHPDoc annotation into a native type.

Declare strict types at the top of each file and use native parameter, property, and return types wherever the type is known. Keep PHPDoc for useful descriptions, generics, complex array shapes, `@throws` annotations, and cases PHP cannot express natively.

<a name="coroutine-safety"></a>
## Coroutine Safety

A Swoole worker can serve several requests or jobs at once. A property that holds the current user can still hold that user when another request reads it. Clearing the property at the end of the request won't protect requests that overlap.

Process-wide PCNTL calls such as `pcntl_signal()`, `pcntl_sigprocmask()`, and `pcntl_alarm()` conflict with Swoole's coroutine runtime. Use [command signal traps](/docs/{{version}}/artisan#signal-handling) in Artisan commands and set timeouts on the operations a job waits for.

<a name="container-lifecycles"></a>
### Container Lifecycles

The [container](/docs/{{version}}/container#resolution-lifecycles) shares ordinary unbound concrete services across the worker by default. Check constructor dependencies and callbacks as well as static properties.

- Share immutable configuration and bounded caches of reusable metadata.
- Pass request data to the method that needs it. For state shared within one request or job, use a scoped service or [coroutine context](/docs/{{version}}/coroutine-context).
- Create a fresh object for mutable state that belongs to one operation.

Register providers and configure services at boot. Use the request and response objects for HTTP data. Changing configuration or using [native PHP request functions](/docs/{{version}}/static-analysis#native-request-apis) can affect other requests in the same worker.

<a name="coroutine-aware-dependencies"></a>
### Coroutine-Aware Dependencies

Check that third-party clients and PHP extensions can yield during I/O under Swoole. A blocking call stalls every coroutine in that worker. Isolate work that must block in a [separate process](/docs/{{version}}/concurrency#choosing-a-driver).

Check for [temporary error handlers](/docs/{{version}}/coroutines#temporary-error-handlers) around I/O. An operation that blocked under PHP-FPM may now yield while the handler is active, changing how another request handles warnings.

Keep borrowed [database](/docs/{{version}}/database#connection-pooling) and [Redis](/docs/{{version}}/redis#holding-a-pooled-connection) connections within the callback or coroutine that owns them. Don't keep a borrowed connection on a shared service.

Use `finally` to release resources and let [cancellation](/docs/{{version}}/coroutines#coroutine-cancellation) propagate through error handlers. Start and finish [asynchronous processes](/docs/{{version}}/processes#asynchronous-processes) in the same coroutine.

<a name="testing-ports"></a>
## Testing Ports

Run the ported tests with Hypervel's [test case](/docs/{{version}}/testing#choosing-a-test-case) or [Testbench](/docs/{{version}}/testbench) for packages. Enable the [PHPUnit extension](/docs/{{version}}/testing#test-state-cleanup) for package tests. Run [static analysis](/docs/{{version}}/static-analysis) against the new code and review any suppressions you carried over.

Test consecutive requests in the same worker as well as requests that overlap. Check that a failure or cancellation leaves the next operation with clean state.

<a name="testing-coroutine-isolation"></a>
### Testing Coroutine Isolation

If you move state into coroutine context, add a test that proves concurrent coroutines do not see each other's values. The `parallel` helper is useful for this:

```php
use function Hypervel\Coroutine\parallel;

[$first, $second] = parallel([
    function () use ($service) {
        $service->setLocale('en');

        usleep(5000);

        return $service->getLocale();
    },
    function () use ($service) {
        $service->setLocale('fr');

        usleep(5000);

        return $service->getLocale();
    },
]);

$this->assertSame('en', $first);
$this->assertSame('fr', $second);
```

The `usleep` call gives the runtime an opportunity to switch between coroutines before the value is read. Without it, both closures may finish sequentially and fail to prove isolation.

<a name="porting-applications"></a>
## Porting Applications

Keep the new skeleton's Composer files, bootstrap, [configuration](/docs/{{version}}/configuration), and test setup. Register application providers in `bootstrap/providers.php`. Reapply environment values and driver settings, checking the required options for each named connection. Run `php artisan schedule:list` before adding [maintenance tasks](/docs/{{version}}/scheduling#running-the-scheduler) so they don't run twice.

Replace config batch reads with one [typed getter](/docs/{{version}}/configuration#typed-configuration-values) per setting. Check [model listeners](/docs/{{version}}/eloquent#events) that rely on dirty attributes after an insert. For instance counters, read old values through `getPrevious()` and clear caches on `counterUpdated` as well as `saved`.

For an existing database, keep its migration history. Compare the installed tables with Hypervel's migrations and write migrations for the changes. Don't run a second create migration for a table you already have. After migrating, [dump the schema](/docs/{{version}}/migrations#squashing-migrations) and verify that a fresh database builds correctly.

On split databases, budget writer capacity for uncached user lookups by the built-in authentication providers, Fortify two-factor challenges and the initial reads in `firstOrCreate`, its relationship forms and `updateOrInsert`. These operations use the writer to avoid acting on stale data. Check [migration routing](/docs/{{version}}/migrations#setting-the-migration-connection) too. An explicit `::write` selects the writer on the configured migration target.

Check stored data as well as table layouts. For example, review [Passport client registrations](/docs/{{version}}/passport#porting-from-laravel) and [JWT revocations](/docs/{{version}}/jwt#blacklist) before switching authentication. Verify queue payloads and cache formats before sharing them between applications.

Declare [anonymous component inputs](/docs/{{version}}/blade#data-properties-attributes) with `@props`. Forward [attributes to child components](/docs/{{version}}/blade#component-attributes) explicitly with `{{ $attributes }}`. Remove `e()` from attribute bindings and `merge()` values. The attribute bag escapes values on output, including `HtmlString` objects.

Follow the [deployment guide](/docs/{{version}}/deployment) to run the Swoole server and restart long-lived workers when deploying changes.

<a name="porting-packages"></a>
## Porting Packages

Replace `laravel/framework` and `illuminate/*` requirements with the `hypervel/*` packages your code uses. For package tests, replace `orchestra/testbench` with `hypervel/testbench`. Check that third-party integrations work with those packages and the Swoole runtime. Register your provider through [package discovery](/docs/{{version}}/packages#package-discovery).

```json
"extra": {
    "hypervel": {
        "providers": [
            "Courier\\CourierServiceProvider"
        ]
    }
}
```

Package providers may publish configuration, migrations, routes, views, language files, public assets, and commands using the APIs documented in the [package development documentation](/docs/{{version}}/packages).
