# Porting from Laravel

- [Introduction](#introduction)
- [Why Laravel Code Needs Porting](#why-laravel-code-needs-porting)
- [Porting Workflow](#porting-workflow)
- [Namespaces and Dependencies](#namespaces-and-dependencies)
    - [Composer Dependencies](#composer-dependencies)
    - [Common Namespace Replacements](#common-namespace-replacements)
    - [Contracts](#contracts)
    - [Missing Equivalents](#missing-equivalents)
- [Type Declarations](#type-declarations)
    - [Inherited Properties](#inherited-properties)
    - [Inherited Methods](#inherited-methods)
- [Service Providers](#service-providers)
    - [Registering Bindings](#registering-bindings)
    - [Bootstrapping Services](#bootstrapping-services)
    - [Deferred Providers](#deferred-providers)
- [Coroutine Safety](#coroutine-safety)
    - [Request-Specific State](#request-specific-state)
    - [Worker-Lifetime State](#worker-lifetime-state)
    - [Container Lifecycles](#container-lifecycles)
    - [Coroutine-Aware Dependencies](#coroutine-aware-dependencies)
- [Configuration](#configuration)
- [Other API Differences](#other-api-differences)
    - [Modules](#modules)
    - [Development Processes](#development-processes)
    - [Doctor](#doctor)
    - [Static Analysis](#static-analysis)
    - [Scheduling](#scheduling)
    - [Maintenance Mode](#maintenance-mode)
    - [HTTP Client and Concurrency](#http-client-and-concurrency)
    - [Native Request Functions](#native-request-functions)
    - [AI SDK](#ai-sdk)
    - [MCP](#mcp)
    - [Saloon](#saloon)
    - [Broadcasting](#broadcasting)
    - [Notifications](#notifications)
    - [Eloquent Resources](#eloquent-resources)
    - [JSON:API Resources](#jsonapi-resources)
    - [CSRF Protection](#csrf-protection)
    - [Fortify](#fortify)
    - [Head](#head)
    - [Passport](#passport)
    - [Pennant](#pennant)
    - [Permission](#permission)
    - [JWT Authentication](#jwt-authentication)
    - [Scout](#scout)
    - [Sentry](#sentry)
    - [Socialite](#socialite)
    - [Tenancy](#tenancy)
    - [JSON Schema](#json-schema)
    - [Validation](#validation)
    - [Request and Input Data](#request-and-input-data)
    - [Data Objects](#data-objects)
    - [Rate Limiting](#rate-limiting)
    - [Pagination](#pagination)
    - [Dates](#dates)
    - [UUIDs](#uuids)
    - [Filesystem](#filesystem)
    - [Tinker](#tinker)
- [Database, Cache, Sessions, and Queues](#database-cache-sessions-and-queues)
    - [Database](#database)
    - [Redis](#redis)
    - [Cache](#cache)
    - [Sessions](#sessions)
    - [Queues](#queues)
- [Testing Ports](#testing-ports)
    - [Application Tests](#application-tests)
    - [Package Tests](#package-tests)
    - [Testing Coroutine Isolation](#testing-coroutine-isolation)
- [Porting Applications](#porting-applications)
- [Porting Packages](#porting-packages)
- [Porting Checklist](#porting-checklist)

<a name="introduction"></a>
## Introduction

Hypervel is an independent, opinionated Swoole framework. It aims for Laravel API compatibility whenever those APIs fit its coroutine-first architecture, but it is not a Laravel port or a drop-in replacement. Hypervel deliberately differs in its runtime, service lifecycles, supported drivers, package structure, and some public APIs.

Laravel code is often straightforward to port, but it should not be copied into a Hypervel application or package without review. This guide explains how to port Laravel application code and Laravel packages to Hypervel. It focuses on the parts that usually matter during a port: dependencies, namespaces, service providers, configuration, tests, and coroutine safety.

Do not use a complete class-by-class diff between Laravel and Hypervel as a migration plan. Begin with the code you are actually porting, identify the framework features and integrations it uses, and verify each of those against the documentation and source for your target Hypervel version.

Hypervel actively monitors upstream Laravel changes and ports compatible additions when they make sense for Hypervel's architecture. If an application or package depends on a recent Laravel API that is not available, verify the current source and raise the concrete use case with the maintainers rather than assuming that every difference is permanent or accidental.

If you are building a new Hypervel package from scratch, you should also read the [package development documentation](/docs/{{version}}/packages). If you are testing a package, read the [Testbench documentation](/docs/{{version}}/testbench).

<a name="why-laravel-code-needs-porting"></a>
## Why Laravel Code Needs Porting

Traditional Laravel applications commonly run under a request-isolated PHP lifecycle, where each request starts with a fresh application runtime and ends by discarding its in-memory state. Hypervel is designed around long-lived Swoole workers. An HTTP or queue worker keeps the application and its shared services in memory while serving many requests or jobs over its lifetime.

This difference means request-specific state must not be stored on shared objects. For example, consider the shape of Laravel's `SessionGuard`: the guard caches the authenticated user on an instance property so repeated `user()` calls during a single request are fast. In a PHP-FPM request lifecycle, that instance disappears at the end of the request. In Hypervel, a singleton guard may live for the worker lifetime, so the cached user must be isolated per coroutine instead of stored directly on the shared object.

The same issue appears in translators, managers, middleware, repositories, event dispatchers, and any service that stores mutable request-specific data. When porting Laravel code, always ask whether a property is:

- Immutable configuration that can safely live for the worker lifetime.
- Per-request or per-job state that must live in [context](/docs/{{version}}/context) or [coroutine context](/docs/{{version}}/coroutine-context).
- Per-call builder state that should be held by a fresh object.

<a name="porting-workflow"></a>
## Porting Workflow

When porting Laravel code to Hypervel, work through the code in this order:

1. Choose the Hypervel version you are targeting and use the documentation and source for that version.
2. Inventory the Laravel code using the [porting checklist](#porting-checklist). Record its framework APIs, Composer dependencies, service providers, drivers, configuration, long-lived state, external I/O, and tests before changing the code.
3. For an application, create a fresh Hypervel application and move application code into it. For a package, begin by updating its Composer dependencies and package discovery metadata.
4. Replace `Illuminate` imports with verified `Hypervel` equivalents. Confirm that each replacement exists and provides the behavior the code expects.
5. Replace unsupported integrations and APIs with documented Hypervel features, then port service providers and configuration.
6. Review inherited property and method declarations against their Hypervel parents and traits.
7. Review singleton, static, manager, and pooled-resource usage for coroutine safety.
8. Port the relevant tests and add coroutine-isolation tests where needed. Confirm that no `Illuminate` imports remain, then run the test suite and static analysis.

The goal is not to make code look different for its own sake. Keep Laravel behavior and method names where Hypervel supports them. Change the implementation where Hypervel's runtime, supported drivers, public APIs, or package structure requires it.

<a name="namespaces-and-dependencies"></a>
## Namespaces and Dependencies

Most Laravel framework classes map directly from `Illuminate\...` to `Hypervel\...`. For example, `Illuminate\Support\Str` becomes `Hypervel\Support\Str`, and `Illuminate\Support\ServiceProvider` becomes `Hypervel\Support\ServiceProvider`.

When porting imports, update the import list first, then read the class again and verify that each replacement exists and has the behavior the code expects. Some Laravel packages depend on optional Laravel-only packages or drivers that Hypervel does not support.

<a name="composer-dependencies"></a>
### Composer Dependencies

For applications, use the `composer.json` file from a fresh Hypervel application as your starting point. Do not copy a Laravel application's framework dependencies, Composer scripts, or bootstrap files over the Hypervel skeleton.

For packages, replace `laravel/framework` and individual `illuminate/*` requirements with the Hypervel components the package actually uses. Replace `orchestra/testbench` with `hypervel/testbench` for package tests that boot an application, or require `hypervel/testing` for package unit tests that do not. Testbench provides Workbench itself. Require `hypervel/workbench` in place of `orchestra/workbench` only for its authentication pages, preview login helpers and `workbench:*` command aliases. The `workbench:build`, `workbench:devtool` and `workbench:install` commands are not available; use Testbench's `package:install` command to set up Workbench. If a third-party dependency requires Laravel or Illuminate components, use a Hypervel-compatible version or port that integration; do not retain Illuminate packages merely to fill missing framework classes.

Laravel package discovery metadata under `extra.laravel` does not register providers in Hypervel. Move Hypervel provider discovery to `extra.hypervel.providers` as described in the [package development documentation](/docs/{{version}}/packages#package-discovery).

<a name="common-namespace-replacements"></a>
### Common Namespace Replacements

The following replacements cover the most common Laravel framework dependencies:

| Laravel | Hypervel |
|---|---|
| `Illuminate\Auth\...` | `Hypervel\Auth\...` |
| `Illuminate\Broadcasting\...` | `Hypervel\Broadcasting\...` |
| `Illuminate\Bus\...` | `Hypervel\Bus\...` |
| `Illuminate\Cache\RateLimiter` | `Hypervel\RateLimiter\RateLimiter` |
| `Illuminate\Cache\RateLimiting\Limit` | `Hypervel\RateLimiter\Limit` |
| `Illuminate\Cache\...` | `Hypervel\Cache\...` |
| `Illuminate\Console\...` | `Hypervel\Console\...` |
| `Illuminate\Container\...` | `Hypervel\Container\...` |
| `Illuminate\Contracts\...` | `Hypervel\Contracts\...` |
| `Illuminate\Cookie\...` | `Hypervel\Cookie\...` |
| `Illuminate\Database\...` | `Hypervel\Database\...` |
| `Illuminate\Encryption\...` | `Hypervel\Encryption\...` |
| `Illuminate\Events\...` | `Hypervel\Events\...` |
| `Illuminate\Filesystem\...` | `Hypervel\Filesystem\...` |
| `Illuminate\Foundation\...` | `Hypervel\Foundation\...` |
| `Illuminate\Http\...` | `Hypervel\Http\...` |
| `Illuminate\Mail\...` | `Hypervel\Mail\...` |
| `Illuminate\Notifications\...` | `Hypervel\Notifications\...` |
| `Illuminate\Pagination\...` | `Hypervel\Pagination\...` |
| `Illuminate\Queue\...` | `Hypervel\Queue\...` |
| `Illuminate\Redis\...` | `Hypervel\Redis\...` |
| `Illuminate\Routing\...` | `Hypervel\Routing\...` |
| `Illuminate\Session\...` | `Hypervel\Session\...` |
| `Illuminate\Support\...` | `Hypervel\Support\...` |
| `Illuminate\Translation\...` | `Hypervel\Translation\...` |
| `Illuminate\Validation\...` | `Hypervel\Validation\...` |
| `Illuminate\View\...` | `Hypervel\View\...` |

The rate limiter is an important exception to the general cache namespace replacement. Its namespace and API are discussed in the [rate limiting](#rate-limiting) section of this guide.

<a name="contracts"></a>
### Contracts

Laravel contracts usually map to `Hypervel\Contracts\...`:

```php
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Contracts\Support\Arrayable;
```

Some packages also define package-local contracts, such as `Hypervel\Permission\Contracts\Role` or `Hypervel\Scout\Contracts\SearchableInterface`. When porting a package, prefer the contract namespace used by the Hypervel package you are integrating with.

Hypervel contracts require some methods and parent interfaces that Laravel's contracts omit, so code type-hinted against a contract can use its full public API without casting to concrete classes. Custom implementations must provide them; extending the framework's standard implementation supplies them. See [hypervel/contracts](https://github.com/hypervel/contracts/blob/{{version}}/DIFFERENCES.md) and the owning package's `DIFFERENCES.md` for contract-specific additions.

<a name="missing-equivalents"></a>
### Missing Equivalents

Not every Laravel class has a one-for-one replacement. If a class or method is absent, first check the relevant Hypervel documentation and current source for the supported approach. If there is no equivalent, remove the integration or raise the concrete use case with the maintainers.

Do not recreate missing Laravel framework internals or add local classes under `Hypervel` namespaces merely to make a mechanical namespace replacement pass. An intentional adapter around a public contract may be appropriate for an application-owned or third-party integration, but it should adapt that integration to Hypervel's documented API instead of imitating missing framework internals.

Import facade and support classes by their namespace in PHP, or use `@use('Hypervel\Support\Facades\DB')` in Blade. Hypervel does not register global class shortcuts from `app.aliases` or Composer package discovery. A package can expose its namespaced facade directly.

Replace Laravel's real-time facades (`Facades\...`) with [explicit facade classes](/docs/{{version}}/facades#how-facades-work) or dependency injection.

<a name="type-declarations"></a>
## Type Declarations

Hypervel uses native PHP types more aggressively than Laravel. When porting Laravel code, do not blindly copy PHPDoc types into method signatures. Laravel's docblocks are sometimes broader or narrower than the values the code actually accepts and returns.

For example, a Laravel method may document a parameter as `string` while internal callers can pass `null`. In Hypervel, declaring that parameter as `string` would turn a working code path into a type error. Read the method body, trace its callers, and use the ported tests to confirm the correct type.

Declare strict types at the top of each file and use native parameter, property, and return types wherever the type is known. Keep PHPDoc for useful descriptions, generics, complex array shapes, `@throws` annotations, and cases PHP cannot express natively.

<a name="inherited-properties"></a>
### Inherited Properties

Hypervel parent classes and traits use native property types where Laravel may use PHPDoc. PHP requires a child class or composed trait property to be compatible with the inherited declaration, so copying an untyped Laravel property may cause a fatal error before the application boots.

For example, a Laravel model may declare its table and fillable attributes without native types:

```php
class Post extends Model
{
    protected $table = 'posts';

    protected $fillable = ['title', 'body'];
}
```

The corresponding Hypervel model properties must retain the native types declared by `Hypervel\Database\Eloquent\Model` and its traits:

```php
<?php

declare(strict_types=1);

use Hypervel\Database\Eloquent\Model;

class Post extends Model
{
    protected UnitEnum|string|null $connection = 'mysql';

    protected ?string $table = 'posts';

    protected array $fillable = ['title', 'body'];
}
```

Check the [model settings](#database) on each class in the hierarchy. A child property replaces its parent's entire value. When porting lists such as `$hidden` or `$fillable`, include the inherited entries you need.

If a route-bound model uses a string primary key, declare its [key type](/docs/{{version}}/eloquent#primary-keys). Hypervel checks integer route keys even when auto-incrementing is disabled.

On Hypervel [commands](/docs/{{version}}/artisan#writing-commands), replace `#[Signature]`, `#[Description]`, `#[Aliases]`, `#[Help]` and `#[Hidden]` with `$signature`, `$description`, `$aliases`, `$help` and `$hidden`. Remove Symfony's `#[AsCommand]` too. Lazy discovery reads the `$signature` or `$name` and `$aliases` defaults.

```php
<?php

declare(strict_types=1);

use Hypervel\Console\Command;

class SendReportsCommand extends Command
{
    protected ?string $signature = 'reports:send';

    protected array $aliases = ['send-reports'];

    protected string $description = 'Send the pending reports';
}
```

Move custom `configureFromAttributes()` logic to `configure()`. Add usage examples with repeatable `#[Usage]` attributes. If the command defines options through `getOptions()`, declare `$name` in place of a signature so the method runs.

When a ported command accesses the application instance directly, replace Laravel's `$this->laravel`, `getLaravel()`, and `setLaravel()` members with `$this->hypervel`, `getHypervel()`, and `setHypervel()`.

Models and commands are common examples, but they are not an exhaustive list. Audit properties declared by mailables, form requests, queueable jobs, and any other class that extends a Hypervel class or composes a Hypervel trait. Inspect the current parent class and every composed trait before adding or retaining a property declaration.

Some typed properties have no default value. For example, a Hypervel mailable's `$markdown`, `$view`, and `$textView` properties must not be read directly before they have been initialized. Use `isset()` or `??` when testing an optional value, or assign a valid string before reading it. The same applies to a command's `$input`, `$output`, `$components`, and `$hypervel` properties before the command runs, an Eloquent builder's `$model`, the `$provider` of a guard that uses `GuardHelpers`, and a test case's `$app` before `setUp()` and after `tearDown()`. Laravel leaves these `null` until they are set, so replace comparisons against `null` and `?->` with `isset()`.

<a name="inherited-methods"></a>
### Inherited Methods

When overriding a framework method, use a signature compatible with its Hypervel declaration, including the return type. For example, a model's `boot()` override must declare `protected static function boot(): void`. Copying Laravel's untyped override causes a fatal error when PHP loads the class.

<a name="service-providers"></a>
## Service Providers

Hypervel service providers use the same public shape as Laravel service providers. A ported service provider should extend `Hypervel\Support\ServiceProvider` and use the same `register` and `boot` separation you would use in Laravel.

```php
<?php

declare(strict_types=1);

namespace Courier;

use Hypervel\Support\ServiceProvider;

class CourierServiceProvider extends ServiceProvider
{
    /**
     * Register any package services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/courier.php',
            'courier'
        );

        $this->app->singleton(Courier::class, fn ($app) => new Courier(
            $app->make('config')->array('courier')
        ));
    }

    /**
     * Bootstrap any package services.
     */
    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/courier.php' => config_path('courier.php'),
        ], 'courier-config');
    }
}
```

<a name="registering-bindings"></a>
### Registering Bindings

Use the `register` method for container bindings and configuration merging. Hypervel supports the same public binding methods you expect from Laravel, including `bind`, `singleton`, `scoped`, and the `bindings` / `singletons` provider properties.

However, because Hypervel runs in long-lived workers, make sure you choose the binding lifecycle deliberately:

- Use `singleton` for stateless services or services that hold immutable worker-lifetime configuration. These are cached for the worker's lifetime.
- Use `scoped` for services that should be reused within one request or job coroutine and discarded afterward.
- Use `bind` for builders or mutable objects that should be fresh on each resolution.

<a name="bootstrapping-services"></a>
### Bootstrapping Services

Use the `boot` method for routes, event listeners, commands, publishing, view composers, migrations, and other work that should happen after all providers have been registered.

```php
/**
 * Bootstrap any package services.
 */
public function boot(): void
{
    $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
    $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

    if ($this->app->runningInConsole()) {
        $this->commands([
            Console\SyncCourierCommand::class,
        ]);
    }
}
```

Do not store request-specific state on service provider properties. When serving HTTP requests, the application registers and boots its providers once before the server workers are forked, not once per request.

<a name="deferred-providers"></a>
### Deferred Providers

Laravel's `DeferrableProvider` interface is not useful in Hypervel's long-running worker model. Providers are registered once during application bootstrap and then remain available to the long-lived runtime. When porting a Laravel provider that implements `DeferrableProvider`, remove the interface and the `provides` method.

<a name="coroutine-safety"></a>
## Coroutine Safety

Coroutine safety is the most important part of a Laravel-to-Hypervel port. In Hypervel, multiple requests or jobs may run concurrently inside the same worker process. Any mutable state on a singleton, static property, manager, or service provider can be observed by another coroutine if it is not isolated correctly.

Process-wide PCNTL calls such as `pcntl_signal()`, `pcntl_sigprocmask()`, and `pcntl_alarm()` conflict with Swoole's coroutine runtime. Use [command signal traps](/docs/{{version}}/artisan#signal-handling) in Artisan commands and set timeouts on the operations a job waits for.

<a name="request-specific-state"></a>
### Request-Specific State

Both [context](/docs/{{version}}/context) and [coroutine context](/docs/{{version}}/coroutine-context) are coroutine-isolated. The `Context` facade is the application-facing API and stores its repository inside `CoroutineContext` under the current coroutine. Use `Context` for metadata that should be available to logs, queued jobs, and other cross-boundary framework features. Use `CoroutineContext` directly for low-level package or framework state that only needs coroutine-local storage.

For example, a Laravel service might store the current locale on an instance property:

```php
class Translator
{
    protected string $locale = 'en';

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function setLocale(string $locale): void
    {
        $this->locale = $locale;
    }
}
```

If that service is shared for the worker lifetime, the locale can leak between concurrent requests. Store the mutable value in coroutine context instead:

```php
use Hypervel\Context\CoroutineContext;

class Translator
{
    protected string $locale = 'en';

    public function getLocale(): string
    {
        return (string) CoroutineContext::get('__translator.locale', $this->locale);
    }

    public function setLocale(string $locale): void
    {
        CoroutineContext::set('__translator.locale', $locale);
    }
}
```

When the coroutine ends, its context is destroyed with it.

<a name="worker-lifetime-state"></a>
### Worker-Lifetime State

Static properties and singleton object properties persist (are cached) for the worker lifetime. This is a useful performance win for immutable metadata, compiled patterns, reflection results, parsed configuration, and other expensive values that are safe to share. It is unsafe for the current request, current user, current tenant, current locale, current request object, or any other mutable per-request data.

If a public method mutates static or singleton-held state, make sure that state is intended to affect the worker lifetime. If the mutation should only affect one request or job, move the state to context or bind the service as scoped.

Some framework methods that Laravel code often calls during a request also change state for the whole worker. `View::share` always does, so pass request data through the view's data or a view composer instead; see [sharing data with all views](/docs/{{version}}/views#sharing-data-with-all-views).

Check [buffered Monolog handlers](/docs/{{version}}/logging#customizing-monolog-for-channels) that rely on PHP shutdown to flush each request. Hypervel workers can serve many requests before shutdown.

<a name="container-lifecycles"></a>
### Container Lifecycles

Hypervel follows Laravel's named container APIs, but intentionally does not support container ArrayAccess or dynamic service properties. Convert those calls while porting:

| Laravel | Hypervel |
|---|---|
| `$app['events']` or `$app->events` | `$app->make('events')` |
| `isset($app['events'])` | `$app->bound('events')` |
| `$app['service'] = fn ($app) => ...` or `$app->service = fn ($app) => ...` | `$app->bind('service', fn ($app) => ...)` |
| `$app['service'] = $service` or `$app->service = $service` | `$app->instance('service', $service)` |
| Remove a temporary instance override | `$app->forgetInstance('service')` |

Use `get()` and `has()` instead when working through the PSR-11 container interface. Hypervel does not expose arbitrary binding removal; `forgetInstance()` clears a temporary instance so the original binding can resolve again.

Custom containers must implement Hypervel's full `Container` contract or extend `Hypervel\Container\Container`; Laravel's container contract alone does not provide the lifetime operations Hypervel uses.

Container lifecycles are adapted for Swoole:

| Need | Method |
|---|---|
| Fresh instance every call | `bind()` |
| One instance per request or job coroutine | `scoped()` |
| One instance per worker | `singleton()` |
| Fresh instance at the call site | `build()` or `buildWith()` |
| One normal resolution without implicit auto-singletoning or constructor-derived execution scope | `makeTransient()` |
| Fresh instance for every unbound resolution of a class hierarchy | Implement `Hypervel\Contracts\Container\Transient` on its base class |
| Resolve using bindings and lifecycle rules | `make()` |

> [!WARNING]
> Unbound concrete classes are automatically cached for the worker lifetime after their first resolution. If an unbound class captures the current user, tenant, request, or other mutable per-request data in its constructor, ordinary tests may pass while concurrent requests receive another request's state. Register the class with `bind()` for a fresh instance, use `scoped()` for one instance per request or job coroutine, call `makeTransient()` for one normal resolution without implicit auto-singletoning or constructor-derived execution scope, construct a guaranteed fresh instance with `build()`, or implement `Transient` when every subclass must always be fresh. Hypervel's intrinsically fresh model, value, builder, pending-request, pipeline, and response families already implement `Transient`; see [Transient Classes](/docs/{{version}}/container#transient-classes) for the current list and binding behavior.

A singleton or unbound class that injects a scoped service through its constructor throws a `BindingResolutionException` when it is built. Make the consumer scoped, or resolve the scoped service when it is used.

Hypervel treats a contextual attribute's resolved value as authoritative, including `null`. Laravel constructor injection may fall through from `null` to class or primitive resolution, a contextual binding, or a declared default. Move that fallback into the attribute resolver when porting code that relies on this behavior.

For inherited methods invoked through `call()`, register contextual bindings against the concrete called class, rather than the parent that declares the method. See [Contextual Binding](/docs/{{version}}/container#contextual-binding).

`#[BindWhen]` conditions must depend only on boot-stable state. A matching condition becomes a normal worker-lifetime binding in Hypervel, while an unmatched condition may be evaluated again on a later resolution. Do not read the current request, user, or tenant from the condition.

<a name="coroutine-aware-dependencies"></a>
### Coroutine-Aware Dependencies

Hypervel's framework clients are designed to cooperate with Swoole coroutines, but a third-party library or PHP extension may perform blocking I/O. Swoole can hook many stream-based operations, while an extension that cannot yield will block the entire worker process until its work finishes.

Before porting an integration that performs network, filesystem, subprocess, or other external I/O, verify that its client is safe to use with Swoole's coroutine hooks. Prefer a coroutine-aware client. For unusual work that requires an unhookable extension or full process isolation, use the `process` concurrency driver described in the [concurrency documentation](/docs/{{version}}/concurrency#choosing-a-driver).

Check for [temporary error handlers](/docs/{{version}}/coroutines#temporary-error-handlers) around I/O. An operation that blocked under PHP-FPM may now yield while the handler is active, changing how another request handles warnings.

Hypervel's [asynchronous Process API](/docs/{{version}}/processes#asynchronous-processes) stops a process when its starting coroutine exits. Start it in the coroutine that will wait for it. When using Symfony Process directly, wait for or stop it before that coroutine exits, using `finally` when intervening work can throw.

Pooled database and Redis resources belong to the coroutine or callback that borrowed them. Do not retain a checked-out low-level connection on a singleton or static property, and do not use it after its owning callback or coroutine ends. Use the manager or facade for each operation and the documented callback APIs, such as `Redis::withConnection()`, when several operations must share one borrowed connection. See [database connection pooling](/docs/{{version}}/database#connection-pooling) and [holding a pooled Redis connection](/docs/{{version}}/redis#holding-a-pooled-connection).

<a name="configuration"></a>
## Configuration

Hypervel configuration is loaded when the application boots. In a running Swoole server, configuration is process-global and shared by every coroutine in the worker. Do not mutate configuration at runtime to represent request-specific values.

Commands such as `key:generate` replace the entire `.env` file so a failed write leaves the original intact. If you mount `.env` as a single file in a container, run these commands on the host before mounting it, or mount the containing directory instead.

Hypervel's PHPStan extension reports keyed `config()` calls and untyped repository or facade reads by default. When converting a read, preserve any documented fallback. For example, a published migration that can run after its package configuration is removed can use `config()->nullableString('passport.connection', null)` to select the default database connection. See [Typed Configuration Getters](/docs/{{version}}/static-analysis#typed-configuration-getters).

Custom configuration repositories must implement Hypervel's [typed getters](/docs/{{version}}/configuration#typed-configuration-values). Extending `Hypervel\Config\Repository` supplies them.

For packages, merge default configuration from your service provider:

```php
/**
 * Register any package services.
 */
public function register(): void
{
    $this->mergeConfigFrom(
        __DIR__.'/../config/courier.php',
        'courier'
    );
}
```

If a configuration key contains a collection of named options, such as `connections`, `stores`, or `guards`, you may override `mergeableOptions` so applications can add entries without replacing the whole collection:

```php
/**
 * Get the configuration options that should be merged.
 *
 * @return array<int, string>
 */
protected function mergeableOptions(string $name): array
{
    return $name === 'courier' ? ['connections'] : [];
}
```

Start from Hypervel's shipped configuration files and reapply your application overrides. Fixed nested arrays are complete values. Collections such as `connections`, `stores`, and `guards` merge by entry name, but an application entry replaces the complete framework entry with the same name. Carry over required members; documented optional members may be omitted.

When porting Laravel configuration, pay particular attention to these current differences:

- Hypervel password broker records explicitly declare their `database` or `cache` driver.
- Replace Laravel 6-style `mail.driver` and top-level mail transport settings with `mail.default` and named `mail.mailers` entries. See the [mail configuration guide](/docs/{{version}}/mail#configuration).
- Hypervel's shipped background, deferred, Beanstalkd, SQS, Redis, and failover queues dispatch after commit by default; sync and database do not. A copied Laravel queue config restores Laravel's before-commit behavior and needs Hypervel's `batching.pruning` settings. Beanstalkd records also require `port`. See the [queue guide](/docs/{{version}}/queues).
- Laravel silently sends SQS FIFO jobs immediately when they request a positive per-message delay. Hypervel rejects that dispatch. Remove the delay or use a queue transport that supports delayed jobs.
- The scheduling cache store is configured through `cache.schedule_store` and `SCHEDULE_CACHE_STORE`. Laravel's older `SCHEDULE_CACHE_DRIVER` name is not supported.
- Hypervel Socialite's X OAuth 2 driver reads `services.x`. Rename Laravel's legacy `services.x-oauth-2` configuration key when porting an application.
- The Postmark and Cloudflare mail transports read their credential from `key`. Rename a Laravel `token` entry in `config/services.php` or the mailer configuration to `key`. See the [mail driver guide](/docs/{{version}}/mail#driver-prerequisites).

Application code should keep request-specific values in the request, session, context, or coroutine context instead of changing config values while the server is running.

<a name="other-api-differences"></a>
## Other API Differences

Many Laravel APIs have direct Hypervel equivalents under the `Hypervel` namespace. The following differences commonly require more than a namespace replacement.

<a name="modules"></a>
### Modules

Replace `nwidart/laravel-modules` or `internachi/modular` with Hypervel's built-in module support rather than porting those packages. Move local modules into `modules/<name>` with `"type": "hypervel-module"` in each `composer.json` (removing `module.json`, `modules_statuses.json`, `wikimedia/composer-merge-plugin`, and boilerplate route/view/migration wiring), switch disabled modules to `MODULES_DISABLED`, and run `php artisan module:sync`. See [Modules](/docs/{{version}}/modules).

<a name="development-processes"></a>
### Development Processes

For `artisan dev`, install `@laravel/multiplex` locally when using pnpm or Yarn. The default server process uses `hypervel/watcher`; Pail is not included. See [The Dev Command](/docs/{{version}}/artisan#the-dev-command).

<a name="doctor"></a>
### Doctor

Replace `laravel/doctor` with `hypervel/doctor` and the `Laravel\Doctor` namespace with `Hypervel\Doctor`. Rename calls to `EnvironmentMode::fromLaravelEnvironment()` to `fromHypervelEnvironment()`. Register custom diagnostics during provider boot, and run programmatic repairs without concurrent application traffic. See [Doctor](/docs/{{version}}/doctor).

<a name="static-analysis"></a>
### Static Analysis

Use `hypervel/phpstan` and start with the configuration in the [Static Analysis guide](/docs/{{version}}/static-analysis).

Review inline `@phpstan-ignore` comments in ported code. Remove ignores for Octane and deferred providers. Replace the `larastan.` prefix with `hypervel.` on remaining ignores, and replace `rules.modelAppends` with `hypervel.modelAppends`. Hypervel also reports ignores without reasons and uses of deprecated APIs.

<a name="scheduling"></a>
### Scheduling

Hypervel schedules [database and file session garbage collection](/docs/{{version}}/session#garbage-collection) by default. If you do not run the scheduler, or cannot run it on each server that stores local session files, disable `session.garbage_collection.enabled` to keep the request lottery.

Check `php artisan schedule:list` before porting maintenance entries from `routes/console.php`. Look for `cache:prune-stale-tags`, `auth:clear-resets`, `queue:prune-batches`, `passport:purge`, `sanctum:prune-expired`, `telescope:prune`, `horizon:snapshot` and `session:garbage-collect`. Hypervel also schedules its own `cache:prune-db-expired` and `rate-limiter:prune` commands. Move custom timing and retention into the package config and remove the duplicate entry. Otherwise both schedules run, and the shorter retention deletes data first.

Add `--once` to cron entries that invoke `schedule:run`, or run `schedule:run` as a supervised process. For local development, use `schedule:run` in place of Laravel's `schedule:work`. See the [scheduling documentation](/docs/{{version}}/scheduling#running-the-scheduler).

Replace scheduled task `user()` calls by running the scheduler as the required OS user, or by using `exec()` with an explicit command to run that task as another user. See [Scheduling Shell Commands](/docs/{{version}}/scheduling#scheduling-shell-commands).

Scheduled Artisan commands share the scheduler process instead of starting a fresh process for each invocation. Use `exec('php artisan ...')` for commands that rely on process isolation. See [Scheduling Artisan Commands](/docs/{{version}}/scheduling#scheduling-artisan-commands).

<a name="maintenance-mode"></a>
### Maintenance Mode

Maintenance views prepared with `down --render` are served by running Hypervel workers. To serve a static page while Hypervel is unavailable during deployment, configure your reverse proxy or load balancer. See [Pre-Rendering the Maintenance Mode View](/docs/{{version}}/configuration#pre-rendering-the-maintenance-mode-view).

<a name="http-client-and-concurrency"></a>
### HTTP Client and Concurrency

For concurrent HTTP requests, replace Laravel's `Http::pool` and `Http::batch` patterns with Hypervel's coroutine helpers, typically `parallel` from `Hypervel\Coroutine`. See the [HTTP client documentation](/docs/{{version}}/http-client#concurrent-requests) for examples.

Hypervel installs `hypervel/guzzle`, a Guzzle 8 fork that replaces `guzzlehttp/guzzle`, and `hypervel/guzzle-promises`, which replaces `guzzlehttp/promises`. Widen or remove direct `guzzlehttp/guzzle ^7`, `guzzlehttp/promises ^2` and `guzzlehttp/psr7 ^2` requirements; SDKs must support Guzzle 8, promises 3 and PSR-7 3. Create and finish pending Guzzle operations within one coroutine, then share completed results. See [Guzzle promises](/docs/{{version}}/http-client#guzzle-promises).

`withNtlmAuth()` and Saloon's NTLM authenticator are not provided. Integrations requiring NTLM must supply their own authentication implementation.

Hypervel's `Concurrency` facade provides `coroutine`, `process`, and `sync` drivers. Laravel's `fork` driver is not available because coroutines are Hypervel's native lightweight execution model. Use the default `coroutine` driver for normal concurrent application work and reserve `process` for work that requires operating system process isolation. See the [concurrency documentation](/docs/{{version}}/concurrency#choosing-a-driver).

<a name="native-request-functions"></a>
### Native Request Functions

PHP's native request functions act on the worker process, not the request being handled. Replace `header()`, `setcookie()` and `http_response_code()` with the response's `header()`, `cookie()` and `setStatusCode()` methods. Read input and headers from the request instead of `$_GET`, `$_POST`, `$_COOKIE`, `$_FILES`, `$_REQUEST`, `getallheaders()` and the `filter_input()` functions. Use the session store instead of PHP's `session_*` functions and `$_SESSION`, which is shared by every request in the worker. The `session_create_id()` function only generates an ID and remains usable. [Static analysis](/docs/{{version}}/static-analysis#native-request-apis) reports the request-state APIs.

`connection_aborted()` does not report Swoole client disconnects. Replace loops that rely on it with a generator callback passed to `response()->stream()`, or an `IterableStreamedResponse`. See [Canceling Disconnected Streams](/docs/{{version}}/responses#canceling-disconnected-streams) to also cancel production during a wait.

<a name="ai-sdk"></a>
### AI SDK

Agent and stream-event `broadcast` calls send immediately by default; pass `now: false` where you relied on queued delivery. See [broadcasting](/docs/{{version}}/ai-sdk#broadcasting).

Agent broadcasts also batch adjacent text, reasoning, and tool input deltas by default. Each batch retains the first delta's ID and timestamp; the response's original events remain unchanged. Clients that depend on individual provider chunks, match broadcasts one-for-one against response events, or order their own broadcasts against those deltas should set `ai.broadcasting.batching.enabled` to `false` or adapt to [batched delivery](/docs/{{version}}/ai-sdk#broadcast-batching).

Agent overrides of `Promptable::getProvidersAndModels()` must return an ordered list of provider/model pairs, such as `[['openai', 'gpt-4o']]`, instead of `['openai' => 'gpt-4o']`. The provider may also be a `Provider` object, preserving its credentials. Failover lists retain repeated entries as separate attempts. See [failover](/docs/{{version}}/ai-sdk#failover).

Remote attachments share the HTTP client's destination checks instead of `UntrustedUrl`'s protected `validate`, `resolve`, and `isBlocked` helpers and hostname-blocklist constants. Adapt subclasses that override them. URLs with embedded credentials are rejected; fetch authenticated files explicitly before attaching them. The default `ai.remote_files.max_size` is 32 MiB (`32 * 1024` kilobytes) instead of Laravel's 100 MB; raise it if your downloads are larger. See [remote attachments](/docs/{{version}}/ai-sdk#remote-attachments).

Tools that throw to tell the model why they failed only pass that message along when `app.debug` is enabled; in production the model receives a generic failure such as `The tool call failed.` Return the explanation as the tool's result instead. See [handling tool failures](/docs/{{version}}/ai-sdk#handling-tool-failures).

Skill definitions in `resources/skills` are cached across requests. If your application changes them at runtime, use a closure or an uncached directory, or set `ai.skills.cached_paths` to `[]`. `Skill::fromDirectory()` parses `SKILL.md` frontmatter with `hypervel/yaml` (YAML 1.2 core schema) instead of `symfony/yaml`, so update catch blocks expecting `Symfony\Component\Yaml\Exception\ParseException` to handle `Hypervel\Yaml\Exceptions\ParseException`, `ConversionException`, and `DepthLimitException`. See [skills](/docs/{{version}}/ai-sdk#skills).

AG-UI approval interrupts use the protocol's `tool_call` reason instead of `approval_required`. Update clients that check the reason, or check `metadata.kind`, which is `approval` in both. See [stream protocols](/docs/{{version}}/ai-sdk#stream-protocols).

Existing conversation data needs a schema migration. Compare column types and indexes with Hypervel's migration, add the approval claim and replay columns, and resolve messages whose conversations no longer exist before adding the foreign key. See [migrating conversation data](/docs/{{version}}/ai-sdk#migrating-conversation-data).

Custom conversation stores must implement `ClaimsPendingApprovals` to resume stored approvals. Move overrides of the removed `ResumesToolApprovals::storeApprovalResultRecorderFor()` into your store's `ClaimsPendingApprovals::recordApprovalResult()` method. In `RememberConversation` subclasses, replace `openTurn()` overrides with `rememberTurn(): StoredTurn`. See [custom conversation stores](/docs/{{version}}/ai-sdk#custom-conversation-stores).

<a name="mcp"></a>
### MCP

Replace `#[Name]`, `#[Version]` and `#[Instructions]` on [MCP servers](/docs/{{version}}/mcp#creating-servers) with `protected string` properties named `$name`, `$version` and `$instructions`. On tools, prompts and resources, replace `#[Name]`, `#[Title]` and `#[Description]` with `$name`, `$title` and `$description` of the same type. Resources also use `$uri` and `$mimeType` in place of `#[Uri]` and `#[MimeType]`. Keep `uriTemplate()` for templates and `#[Uri]` for skills.

Laravel allows loopback browser origins such as `http://localhost:5173` automatically, while Hypervel requires them in `mcp.allowed_origins`; see [allowed origins](/docs/{{version}}/mcp#allowed-origins).

Local OAuth discovery is served by Passport's `passport.metadata` route, using its explicitly configured HTTPS issuer. Replace references to `mcp.oauth.register` with `passport.clients.register`; MCP no longer defines authorization-server metadata routes. Choose one registration endpoint, using `Mcp::oauthRoutes(registration: false)` with native Passport registration or an external server. Register MCP resource identifiers in Passport and enforce both audience and `mcp:use` on the MCP routes. See [OAuth setup](/docs/{{version}}/mcp#oauth).

Republish `mcp-views` or update your published `mcp/authorize.blade.php` to display the callback destination and requested resources and remove window-closing timers that can interrupt callback delivery. See [authorization view setup](/docs/{{version}}/mcp#oauth).

MCP's anonymous client registrations receive explicit scope allowances from `passport.registration.scopes` plus `mcp:use`. Use Hypervel's full Passport schema when importing client data; see [Passport](#passport). The wildcard redirect allowance accepts HTTPS and HTTP loopback callbacks; remote HTTP callbacks require explicit administrator configuration. See [registration policy](/docs/{{version}}/mcp#oauth).

OAuth clients check resolved destinations before sending, including when HTTP responses are faked. Explicitly allow private DNS destinations and substitute DNS for invented test hostnames; see [OAuth destinations](/docs/{{version}}/mcp#oauth-destinations) and [OAuth tests](/docs/{{version}}/mcp#testing-oauth). The Inspector also keeps HTTPS verification enabled; configure `NODE_EXTRA_CA_CERTS` for locally issued certificates.

If an OAuth client relies on Laravel's implicit `mcp:use` fallback when no scope is challenged, configured, or advertised, configure `withOAuth(scope: 'mcp:use')` explicitly. Hypervel otherwise omits the `scope` parameter; see [OAuth scopes](/docs/{{version}}/mcp#client-oauth-scopes).

Use `redirect()->signedRoute()` when forwarding `resource_metadata` or `scope` to an MCP client's connect route. Unsigned hints are rejected to prevent credential disclosure through substituted discovery metadata; see [authorization challenges](/docs/{{version}}/mcp#client-oauth-scopes).

Modern HTTP streams cancel on client disconnect. Review handlers that perform side effects while streaming and ensure their cleanup runs on cancellation; legacy streams still finish. See [streaming responses](/docs/{{version}}/mcp#streaming-responses).

MCP servers do not negotiate protocol revision `2025-03-26`. Clients limited to that revision cannot connect; use clients that support `2025-06-18` or newer. See [protocol versions](/docs/{{version}}/mcp#protocol-versions).

Reformat `LastModified` attribute values as complete date-times with seconds and a timezone, such as `2025-01-12T15:00:58Z`. Other ISO 8601 representations accepted by Laravel are rejected to keep responses compatible with TypeScript-SDK clients. See [resource annotations](/docs/{{version}}/mcp#resource-annotations).

If subclasses redeclare protected properties, use `mixed` for `JsonRpcException::$data` and `?Hypervel\Mcp\Client\Transport\StdioInput` for the client `StdioTransport::$input`. Error data preserves all JSON values, and stdio uses a live input queue so notifications can be sent without waiting for the next request.

`SKILL.md` frontmatter is parsed and emitted with `hypervel/yaml` (YAML 1.2 core schema) instead of `symfony/yaml`, so unquoted dates and timestamps remain verbatim strings instead of being normalized through `DateTime`, and `InlineSkill` omits unnecessary quotes on plain descriptions, which changes rendered `SKILL.md` SHA-256 digests compared to Laravel MCP. See [skills](/docs/{{version}}/mcp#skills).

<a name="saloon"></a>
### Saloon

Integrations built with `saloonphp/saloon`, its Laravel plugin, and its cache, pagination, and rate limit plugins use the single `hypervel/saloon` package. Replace the `Saloon\` and `Saloon\Laravel\` namespaces with `Hypervel\Saloon\`, and the plugins' `Saloon\CachePlugin\`, `Saloon\PaginationPlugin\`, and `Saloon\RateLimitPlugin\` namespaces with `Hypervel\Saloon\Cache\`, `Hypervel\Saloon\Pagination\`, and `Hypervel\Saloon\RateLimit\`.

Connectors may be shared by concurrent requests, so they are read-only. Move code that changes a connector's headers, query parameters, options, authenticator, delay, middleware, or mock client at runtime to the request, the `send` call, or the connector's `boot` method. Requests use fluent methods such as `withHeaders` and `withQueryParameters` instead of `headers()->add()` and `query()->add()`. Replace `sendAsync` and promises with pools, retry properties with `retry` or `defaultRetryPolicy`, custom senders with HTTP connections, and the rate limit plugin's limits and stores with rate limiter policies. Request exceptions extend the HTTP client's `RequestException`, so `catch (SaloonException $e)` no longer catches failed responses. See [Differences From Saloon](/docs/{{version}}/saloon#differences-from-saloon).

Custom OAuth authenticators must implement `getScopes(): ?array`. Overrides of either grant's `createOAuthAuthenticator()` factory append `?array $scopes = null` and pass it to the authenticator. Return `null` for unreported scopes and `[]` for an explicitly empty set. See [customizing OAuth requests](/docs/{{version}}/saloon#customizing-oauth-requests).

<a name="broadcasting"></a>
### Broadcasting

For Pusher and Reverb, replace Guzzle's `max_host_connections` and `max_total_connections` client options with bounded coroutine concurrency or rate limiting. The default client rejects these options because their shared transport cannot be driven safely by concurrent coroutines. See [Pusher broadcasting](/docs/{{version}}/broadcasting#pusher-manual-installation).

Mercure applications must configure a standalone HTTP hub. Hypervel runs on Swoole and does not use FrankenPHP's in-process `mercure_publish()` integration. Hypervel's topic prefix defaults to `https://hypervel.alt/echo/`. Set `topic_prefix` explicitly if other publishers or hub permissions depend on a particular prefix. See [Mercure broadcasting](/docs/{{version}}/broadcasting#mercure).

<a name="notifications"></a>
### Notifications

`Notification::locale()` called during initial application boot sets a worker default that persists across sends. Laravel consumes that locale on the first send. For a one-send override, call it when sending the notification, after application boot. See [notification locales](/docs/{{version}}/notifications#localizing-notifications).

<a name="eloquent-resources"></a>
### Eloquent Resources

Replace `#[Collects]` with `public ?string $collects` and `#[PreserveKeys]` with `protected bool $preserveKeys = true;`. The [collection method](/docs/{{version}}/eloquent-resources#preserving-collection-keys) reads the inherited property default. Move constructor-based choices to `UserResource::collection($users)->preserveKeys($condition)`. Inside a resource, read a wrapped field of the same name through `$this->resource->preserveKeys`.

<a name="jsonapi-resources"></a>
### JSON:API Resources

[Requested relationships](/docs/{{version}}/eloquent-resources#including-jsonapi-relationships) load before attribute callbacks, so a `whenLoaded()` attribute can appear when the client requests that relationship. [Default attributes](/docs/{{version}}/eloquent-resources#defining-jsonapi-attributes) omit `id`, `type`, and declared relationship names; explicit attribute definitions remain under your control.

Included resources and relationship identifiers are unique by type and ID. Move pivot-dependent included attributes to `toIdentifierMeta()`; expose independently meaningful repeated associations as resources with their own IDs. See [identifier metadata](/docs/{{version}}/eloquent-resources#jsonapi-identifier-meta). Do not write `loadedRelationshipsMap` directly or override `includedResourceHash()`: the map is protected internal state and the hash hook is not provided.

<a name="csrf-protection"></a>
### CSRF Protection

Replace references to Laravel's deprecated `VerifyCsrfToken` and `ValidateCsrfToken` middleware with `Hypervel\Foundation\Http\Middleware\PreventRequestForgery`. If your application extends either class, extend `PreventRequestForgery` instead and declare any overridden exclusions as `protected array $except`. Replace `validateCsrfTokens()` configuration calls with `preventRequestForgery()`. See the [CSRF protection documentation](/docs/{{version}}/csrf).

<a name="fortify"></a>
### Fortify

Replace `fortify.home` and `passkeys.redirect` with `Auth::redirectUsersTo()` for the shared signed-in destination. See [authentication redirects](/docs/{{version}}/authentication#redirecting-authenticated-users).

User models that use Fortify's `TwoFactorAuthenticatable` trait must also implement `Hypervel\Fortify\Contracts\TwoFactorAuthenticationUser`, or two-factor challenges will fail. See [two-factor authentication](/docs/{{version}}/fortify#two-factor-authentication).

Fortify ignores Laravel's `fortify.passwords` setting. Declare the password reset broker with the guard's `passwords` key in `config/auth.php` instead. See [password resets](/docs/{{version}}/fortify#password-resets). Laravel's deprecated `Laravel\Fortify\Rules\Password` rule is not available; use `Hypervel\Validation\Rules\Password`.

<a name="head"></a>
### Head

Head defaults, error definitions, and Inertia globals are shared for the worker lifetime. Register them during provider boot. Move request-dependent defaults and error definitions to `resolveDefaultsUsing()` and `resolveErrorsUsing()` so they read the current request when metadata is rendered. See [runtime defaults](/docs/{{version}}/head#runtime-defaults).

<a name="passport"></a>
### Passport

Replace `laravel/passport` with `hypervel/passport` and the `Laravel\Passport` namespace with `Hypervel\Passport`. Hypervel ships a `passport` guard; `actingAs()` and `actingAsClient()` default to it, and personal access clients without a provider use its provider. Use `auth:passport` with this guard. Other guard names remain supported.

The implicit and password grants are not available. Use authorization code with PKCE, the device grant, or Sanctum for first-party authentication. PKCE clients must use `S256`. Replace deprecated JSON API routes and repository helpers with application-owned routes using model relations and `ClientRepository::create*Client()`. Replace `clients()` with `oauthApps()` and revoke clients with `Client::revoke()`.

For a stateless client or an unsaved client supplied by a resolver, keep the revoked client row to block the registration. Deleting it allows a still-valid identifier to register again under a new client key. See [Passport client registration](/docs/{{version}}/passport#managing-clients).

Use Hypervel's migrations: clients use UUIDs, JSON columns use each database's supported JSON type, tokens record their user provider, and refresh tokens belong to a refresh-token family. Only guards using a token's provider accept it, and a client's configured provider restricts who may authorize it. Regenerate confidential client secrets, which now use SHA-256. Reissue Laravel access tokens, including personal access tokens: Hypervel requires a separate `client_id` claim and reserves `aud` for the token's audience. Custom token issuers and consumers must preserve that distinction. Laravel-issued authorization codes and refresh tokens cannot be decrypted, so users must authorize again. The API cookie is named `hypervel_token`. See [resource indicators](/docs/{{version}}/passport#resource-indicators).

Remembered approvals use the `oauth_consents` table instead of being inferred from active tokens. Use `$user->oauthConsents()` to manage them: `forget()` requires consent next time without revoking credentials, while `revoke()` revokes the authorization and deletes its approval. If several authentication providers use the same user model, override `getProviderName()` explicitly; ambiguous provider inference now throws.

Consent forms still use the named `passport.authorizations.approve` and `passport.authorizations.deny` routes, but their URL is `/oauth/authorize/consent`. Update hardcoded URLs and submit `auth_token` with a CSRF token; protocol parameters are retained in the session. POST `/oauth/authorize` now accepts protocol authorization requests. Use server-side sessions with a shared session blocking store for one-time decisions and independent browser tabs.

`prompt=login` requests fresh confirmation without logging the user out. Provide a `password.confirm` route, such as Fortify's confirmation flow, or bind `Hypervel\Passport\Contracts\ReauthenticationResponse` for your application's confirmation UI. Custom flows record successful confirmation with `$request->session()->passwordConfirmed($guard)`. Account switching is a separate explicit interaction. See [authorization interactions](/docs/{{version}}/passport#requesting-tokens-redirecting-for-authorization).

Exchange each authorization code once: authenticated reuse revokes its issued access token and refresh family. If the exchange outcome is unknown, start a new authorization rather than retrying the code. Clients must also serialize refresh requests: reusing a refresh token revokes its grant. Rotation can only be disabled for confidential clients or public clients using [DPoP-bound refresh tokens](/docs/{{version}}/passport#proof-bound-tokens). Keep the token endpoint outside application transactions, including transaction-per-request middleware. Credential, consent, pushed-authorization-request and database signing-key models must share a connection; clients and users may use separate connections.

Confidential device clients must authenticate when requesting a device code, as well as when polling the token endpoint. Include their client secret or use their registered authentication method. See [the device authorization grant](/docs/{{version}}/passport#device-authorization-grant).

Missing authentication for a confidential client returns `invalid_client` with HTTP 401, rather than `invalid_request` with HTTP 400. Update client error handling that distinguishes these responses.

Import Laravel data into Hypervel's schema using its migrations, rather than adding only selected columns to the Laravel tables. Client authentication, registration and credential storage require Hypervel's full schema. Set `third_party` to `true` for externally registered clients so `firstParty()` does not classify them as trusted merely because they have no owner. See [installation](/docs/{{version}}/passport#installation) and [consent](/docs/{{version}}/passport#approving-the-request).

Restart the server and other long-running processes after changing file or environment signing keys. See [signing-key rotation](/docs/{{version}}/passport#rotating-signing-keys).

Custom guards, controllers, middleware and cookie-factory subclasses must match Hypervel's constructor and protected method signatures. In particular, guards read `RequestContext` instead of accepting `setRequest()`, `CreateFreshApiToken` passes its guard explicitly, and server-building methods live on `ServerFactory`. Consult the package's [API differences](https://github.com/hypervel/passport/blob/{{version}}/DIFFERENCES.md) and [Passport documentation](/docs/{{version}}/passport) when porting extensions.

<a name="pennant"></a>
### Pennant

Replace `laravel/pennant` with `hypervel/pennant` and the `Laravel\Pennant` namespace with `Hypervel\Pennant`. Use Hypervel's Pennant migration, or convert an existing table's `name` and `scope` columns to match it: on MySQL and MariaDB, it uses binary columns so names and scopes that differ only by case, accents, or trailing spaces are stored separately. Checking a feature for an Eloquent model without a key throws an exception, so pass a saved model or an explicit scope. Changing `pennant.stores` configuration at runtime has no effect on stores that have already been resolved; see [configuration](/docs/{{version}}/pennant#configuration). Subclasses of Pennant's drivers, decorator, or manager must match Hypervel's constructors and protected methods; see the package's [API differences](https://github.com/hypervel/pennant/blob/{{version}}/DIFFERENCES.md).

Replace a feature class's public `$name` with [`#[Name]`](/docs/{{version}}/pennant#customizing-the-stored-feature-name) on each class that needs a custom stored name. A feature instance can no longer compute its own name. You can rebind the class to an implementation with its own `#[Name]` and define the feature again. For a computed name, `Feature::define($name, $closure)` registers a closure without class-based lookup or a `before()` hook.

<a name="permission"></a>
### Permission

Replace the cache configuration's `expiration_time` with `expiration_seconds`, and use a cache store that keeps values and atomic locks on the same backend. See [cache configuration](/docs/{{version}}/permission#cache). Roles and permissions returned by lookups are shared within the current request or job, so code that changes one must save it before looking up roles or permissions again. See [caching](/docs/{{version}}/permission#caching).

<a name="jwt-authentication"></a>
### JWT Authentication

Applications using `tymon/jwt-auth` or `php-open-source-saver/jwt-auth` can switch to `hypervel/jwt`. Publish its `config/jwt.php` file and copy your values into it instead of reusing the old file, since some options have been renamed or removed. Replace the `JWTAuth` and `JWTFactory` facades with guard methods such as `fromUser` and `payload`, which returns the claims as an array. Set options such as subject locking and the blacklist in configuration instead of calling setters at runtime. Hypervel already ships a `jwt` guard, so you do not need the usual `api` guard entry. Replace the `jwt.auth` middleware with `auth:jwt`, remove `jwt.check` from routes that allow guests, and replace `jwt.refresh` and `jwt.renew` with a [refresh endpoint](/docs/{{version}}/jwt#refreshing-tokens).

Only the `Authorization` header is read by default. If clients send tokens in the query string, request body, or a cookie, add the matching parser to the `parser` option. See [token sources](/docs/{{version}}/jwt#token-sources).

Rotate `JWT_SECRET` or your key pair when you switch, so clients sign in again. Hypervel stores revocations under different cache keys, so tokens revoked by the old application would be accepted again if they still verified.

<a name="scout"></a>
### Scout

Hypervel compiles integer and float values passed to Scout's Algolia `where`, `whereIn`, and `whereNotIn` methods as numeric comparisons. Numeric-looking strings remain facet values. When porting an Algolia index, ensure the indexed attribute type matches the PHP value type used by these filters.

Hypervel uses `typesense/typesense-php` `^6.1.1` in place of Laravel Scout's suggested `^4.9`. If you use the SDK directly, review the [changes to synonyms, curations and analytics](https://github.com/typesense/typesense-php/pull/107). On Typesense 30, replace `enable_overrides` and `override_tags` with `enable_curations` and `curation_tags`. The server ignores the old options and enables curations by default.

<a name="sentry"></a>
### Sentry

Applications using `sentry/sentry-laravel` can switch to `hypervel/sentry` and replace the `Sentry\Laravel\` namespace with `Hypervel\Sentry\`. Hypervel's Sentry configuration reads the DSN from `SENTRY_HYPERVEL_DSN`, falling back to `SENTRY_DSN`, so rename `SENTRY_LARAVEL_DSN` in your environment files; otherwise, Sentry stays disabled. Likewise, replace `SENTRY_LOGS_LEVEL` with `SENTRY_LOG_LEVEL`. See the [Sentry documentation](/docs/{{version}}/sentry).

Remove registrations of `Integration::missingAttributeViolationReporter()`. Sentry reports `MissingAttributeException` through the exception handler.

<a name="socialite"></a>
### Socialite

Custom Socialite providers should read request-specific state through getters such as `getRequest()`, `getParameters()`, `getScopes()`, and `getClientId()`. Properties such as `$parameters`, `$scopes`, and `$clientId` only hold the defaults shared by every request, so reading them directly ignores `with()`, `scopes()`, and `setConfig()` calls. Build custom OAuth 2.0 drivers with `buildOAuth2Provider()` instead of `buildProvider()`. See [custom providers](/docs/{{version}}/socialite#custom-providers).

Google users' raw data does not include Laravel's deprecated `id`, `verified_email`, and `link` keys. Read `sub`, `email_verified`, and `profile` instead.

<a name="tenancy"></a>
### Tenancy

When adopting `hypervel/tenancy` in a ported Laravel application, map your existing tenant identifier to a UUID because `tenants.id` and `tenant_id` foreign keys always use UUIDs. Keep your existing user and application record primary keys as they are: stock integer keys need no ID setup, and UUID or ULID layouts use `Schema::morphUsingUuids()` or `Schema::morphUsingUlids()` before migrating. Auto-incrementing keys work for ordinary queries, purges, and PostgreSQL RLS, while tenant export and import require non-incrementing portable row identities on exported tables. See the [Tenancy documentation](/docs/{{version}}/tenancy#installation).

With `hypervel/tenancy` enabled, standard database `unique` and `exists` validation rules scope automatically to the current tenant on tables with a `tenant_id` column on the tenant database connection and throw `TenantContextMissingException` when no tenant context is active. Manual `where('tenant_id', ...)` constraints on those rules are no longer needed, and deliberate cross-tenant checks must run inside `Tenancy::withoutTenantScope()`. See [Tenancy validation](/docs/{{version}}/tenancy#validation).

<a name="json-schema"></a>
### JSON Schema

When porting schemas that place sibling assertions beside a local `$ref` or use nullable composition, make overlapping assertions identical. Hypervel rejects conflicts instead of silently replacing referenced constraints. See the [JSON Schema documentation](/docs/{{version}}/json-schema#reconstructing-schemas).

`JsonSchema::rules()` throws for validation keywords it cannot convert, such as `$ref`, `oneOf`, and `const`, instead of ignoring them, and rejects whitespace-only strings for optional properties. Check schemas passed to it, such as tool input schemas. A `uri` format validates RFC 3986 URIs instead of using the `url` rule, so it rejects raw non-ASCII characters, and custom messages for it use the `uri` key instead of `url`. See [deriving rules from JSON schemas](/docs/{{version}}/validation#deriving-rules-from-json-schemas).

<a name="validation"></a>
### Validation

Adapt custom presence verifiers and `Exists`/`Unique` subclasses to [typed database conditions and presence queries](/docs/{{version}}/validation#customizing-database-rules); verifier `prepareValue()` overrides also take the column first. Use `queryParameters()` instead of overriding the final `__toString()`, and `using()` callbacks for conditions that must change during a validation run. Code inspecting `getRules()` receives database-rule builders as objects.

Handwritten validation parameters use standard CSV quoting. Replace backslash-escaped quotes inside quoted parameters with doubled quotes; backslashes are literal. Fluent rule builders handle quoting for you. See [rule parameters](/docs/{{version}}/validation#rule-parameters).

For membership-rule subclasses, override `toArray()` instead of the final `__toString()`. The validator retains these builders in `getRules()`; see [extending fluent rules](/docs/{{version}}/validation#extending-fluent-rules).

Membership checks preserve float precision and equate booleans with `0`/`1` and their string forms, while null and empty strings remain distinct. Check mixed-type allowlists and denylists against the [comparison rules](/docs/{{version}}/validation#membership-comparisons).

On [form requests](/docs/{{version}}/validation#form-request-validation), replace `#[StopOnFirstFailure]`, `#[ErrorBag]`, `#[RedirectTo]` and `#[RedirectToRoute]` with `$stopOnFirstFailure`, `$errorBag`, `$redirect` and `$redirectRoute`. Clear an inherited `$redirect` before switching to a named route.

`FailOnUnknownFields` accepts the contents of `array` fields without child rules. Add child rules or allowed keys (`array:name,email`) when those contents must be restricted. See [unknown fields](/docs/{{version}}/validation#request-failing-on-unknown-fields).

Laravel's deprecated `InvokableRule` contract is not available. Change rules that implement it to implement `Hypervel\Contracts\Validation\ValidationRule` and rename their `__invoke` method to `validate`; code that calls such a rule object directly must call `validate` or keep its own `__invoke` method. See [rule objects](/docs/{{version}}/validation#using-rule-objects).

<a name="request-and-input-data"></a>
### Request and Input Data

Hypervel resolves [PSR-7 requests and responses](/docs/{{version}}/requests#psr7-requests) using Guzzle instead of discovering a factory from installed packages. If your application relies on another implementation, bind `Psr\Http\Message\ServerRequestInterface` and `Psr\Http\Message\ResponseInterface` in a service provider.

`all([])` on requests, validated input, `Fluent`, URI query strings, and command input returns an empty array. Check dynamically constructed key lists; use `all()` to retrieve every field. See [retrieving input](/docs/{{version}}/requests#retrieving-all-input-data).

<a name="data-objects"></a>
### Data Objects

When porting `spatie/laravel-data`, replace its namespace with `Hypervel\Data` and review the [Data Objects documentation](/docs/{{version}}/data-objects). The familiar `Data`, `Dto`, `Resource`, `Optional`, mapping, casting, validation, lazy-value, collection, resource, and Eloquent APIs are all available.

Replace Spatie's `From*` attributes with Hypervel contextual constructor attributes. Livewire and TypeScript integrations are not included.

In `config/data.php`, the `casts`, `transformers`, `normalizers`, and `rule_inferrers` options only hold your own extensions; remove Spatie's built-in entries, since Hypervel's built-in handling is fixed. If you enabled Spatie's optional `FormRequestNormalizer`, keep it as `Hypervel\Data\Normalizers\FormRequestNormalizer`. Typed iterable items are always cast and transformed, and an array given to a collection property becomes that collection.

Review these behavior differences in ported code:

- `Resource` authorizes and validates request input, like `Data` and `Dto`.
- Import `ErrorBag`, `RedirectTo`, `RedirectToRoute` and `StopOnFirstFailure` from `Hypervel\Data\Attributes`. A nonempty redirect URL takes precedence over the route.
- If you implement `ValidateableData` or override `validate()`, keep the `Arrayable|array` parameter and declare `array` as the return type.
- In rule arrays, write `['required', 'string']` for two rules. The validator reads `['required|string']` as one rule named `required|string`. Wrap a bare regex containing `|` in an array. See [validation attributes](/docs/{{version}}/data-objects#validation-attributes).
- Omitted properties with default values still apply declared presence rules, including active `#[RulesWhenScenario]` presence rules, whereas Spatie skips omitted defaulted properties. See [validation scenarios](/docs/{{version}}/data-objects#validation-scenarios).
- A named factory that receives a request and returns the finished object must validate the request itself.
- When `from()` receives several payloads, the combined input is validated once, and a later explicit `null` replaces an earlier value.
- Responses use the `200` status code for `POST` requests. Set `201` with `withResponseStatus()` or in `withResponse()` instead of overriding `calculateResponseStatus()`.
- Data classes whose properties share an input path or output key are rejected when first used.
- Custom `pipeline()` overrides and `DataPipe` classes are not supported. Rebuild them with named factories, `prepareForPipeline()`, or factory hooks.
- A value that a union property already accepts is kept, such as a string for `string|SongData` or an array for `array|Collection`, and validation applies the rules of the declared type that holds it. Declare `Collection` alone when the property should always hold a collection. See [type conversion](/docs/{{version}}/data-objects#type-conversion).
- A model attribute holding `null` is passed as `null` instead of falling back to the property's default or `Optional`. Columns that were not selected still count as missing.
- `UnserializeCast` restores no objects unless their classes are listed in `allowedClasses`. List the classes your stored values contain, including nested ones. See [unserializing values](/docs/{{version}}/data-objects#unserializing-values).
- A custom cast's `$properties` contains only declared property values keyed by PHP property name, without undeclared input or raw input names.
- `CreationContext::$dataClass` is the class the creation started with, even while nested objects are created, and the context has no `from()`, `collect()`, or `currentPath`. Replace `$context->from()` with `TargetData::factory($context)->from()`, which copies the context's options but not its hooks. A cast can read `$property->className` for the class that declares the property.
- An array or collection cannot be collected into a paginator target or given to a paginator property. Pass a Hypervel paginator so its pagination details are kept.
- A required property declared outside the constructor that receives no input, and no value from its default or the constructor, fails with `CannotCreateData` instead of staying uninitialized.
- Casts and transformers that read Spatie's metadata need small changes. `DataProperty` has `hasDefaultValue` but no `defaultValue`. Hypervel reads defaults from reflection when it needs them, so a default such as `new Money(0)` is never one object shared by every request in the worker; read it from the constructor parameter's or property's reflection. `DataClass` exposes `constructor` and `constructorParameters` instead of `constructorMethod`, and `TransformationContext::$transformers` is an array of factory transformers keyed by type instead of a `GlobalTransformersCollection`. Likewise, `withCastCollection()` and `CreationContext::$casts` use an array of casts keyed by type instead of a `GlobalCastsCollection`. Create factories with `Data::factory()` instead of `CreationContextFactory::createFromConfig()`, and read their options through `get()`.
- Replace `getDataContext()` with `getPartialsDefinition()` and `getWrap()`, and `make:data --namespace` with `--target-namespace` and a complete namespace.

<a name="rate-limiting"></a>
### Rate Limiting

Laravel's `Illuminate\Cache\RateLimiter` maps to `Hypervel\RateLimiter\RateLimiter`, not `Hypervel\Cache\RateLimiter`. Likewise, `Illuminate\Cache\RateLimiting\Limit` becomes `Hypervel\RateLimiter\Limit`. Two-argument calls to `RateLimiter::for($name, $callback)` port unchanged, including named route and queue limiters.

The lower-level API is intentionally different. Hypervel uses admission policies such as `Limit`, `SlidingWindow`, and `LeakyBucket` with operations including `consume`, `inspect`, `attempt`, and `clear`. Laravel's counter methods, including `tooManyAttempts`, `hit`, `remaining`, `availableIn`, `resetAttempts`, and `retriesLeft`, are not available. Although `attempt` and `clear` exist in both frameworks, their signatures and behavior differ; do not port those calls by name alone.

When porting custom throttling code, rebuild it using Hypervel's policy API described in the [rate limiting documentation](/docs/{{version}}/rate-limiting). Replace Laravel's `RateLimitedWithRedis` and `ThrottlesExceptionsWithRedis` queue middleware with `Hypervel\Queue\Middleware\RateLimited` or `ThrottlesExceptions` and select the Redis limiter store using `store('redis')`. For HTTP routes, remove `throttleWithRedis()` and the `redis` argument to `throttleApi()` from `bootstrap/app.php`, then [select Redis](/docs/{{version}}/routing#attaching-rate-limiters-to-routes) on the named limiter or as the default limiter store.

<a name="pagination"></a>
### Pagination

Hypervel ships Tailwind pagination views. The `Paginator::useBootstrap()`, `useBootstrapFour()`, and `useBootstrapFive()` methods are not available, so remove those calls from ported service providers. If the application does not use Tailwind, publish or create pagination views and select them using `Paginator::defaultView()` and `defaultSimpleView()`. See the [pagination documentation](/docs/{{version}}/pagination#customizing-the-pagination-view).

<a name="dates"></a>
### Dates

Hypervel's date factory, `now()` and `today()` helpers, ordinary Eloquent date casts, and request date casts return `Hypervel\Support\CarbonImmutable` by default. Assign the result of date modifiers when the changed value must be retained:

```php
$expiresAt = $expiresAt->addMinutes(5);
```

Review concrete `Hypervel\Support\Carbon` type declarations that receive factory-created values. Use `Carbon\CarbonInterface` at boundaries that may receive mutable or immutable dates, or `CarbonImmutable` when immutability is required. Use `toMutable()` for an integration that needs a mutable date. Remove boot-time calls such as `Date::use(\Carbon\Carbon::class)` that select a mutable class. You can also remove a Laravel starter kit's `Date::use(\Carbon\CarbonImmutable::class)` override to use Hypervel's default class and its additional methods. Keep per-request formatting local with `$date->locale($locale)`, since Carbon's global locale is shared across requests. See the [date and time documentation](/docs/{{version}}/helpers#dates).

The framework binds `date` to `DateFactory`, so a `Date` facade subclass that overrides `DEFAULT_FACADE` no longer supplies the factory in a booted application. Bind `date` to your factory in a service provider instead.

<a name="uuids"></a>
### UUIDs

Hypervel's `Str` UUID methods, factories, sequences, freeze callbacks, and `uuid()` input helpers use `Symfony\Component\Uid\Uuid` values. Laravel uses `Ramsey\Uuid\UuidInterface`. Review concrete UUID type declarations and calls to package-specific methods instead of changing only the framework namespace.

UUID input helpers and validation require hyphenated text, in either letter case. Normalize compact, braced, or `urn:uuid:` input before use. See [UUID input](/docs/{{version}}/requests#retrieving-uuid-input-values).

Hypervel's `Str::orderedUuid()` returns a UUIDv7, while Laravel returns a timestamp-first COMB UUIDv4. Review code that validates UUID versions or depends on the exact ordering produced by this method.

`Carbon::createFromId()` accepts ULIDs and v1, v6, and v7 UUIDs. Symfony UID does not provide timestamps for UUIDv2, so code that reads dates from UUIDv2 values needs another source.

<a name="filesystem"></a>
### Filesystem

Hypervel's `Filesystem::hash()` method uses `xxh128` by default. Pass `md5` explicitly when a port requires Laravel-compatible digests.

Custom filesystem contract implementations must also provide `fileExists()` and `directoryExists()`. The existing `exists()` method continues to accept either a file or a directory. See [retrieving files](/docs/{{version}}/filesystem#retrieving-files).

FTP disks use Swoole's FTP support instead of PHP's separate `ftp` extension. Enable it when building Swoole and declare the supplied capability in your application's Composer configuration; see [FTP configuration](/docs/{{version}}/filesystem#ftp-driver-configuration).

S3, Google Cloud Storage, FTP, SFTP, and poolable custom disks are pooled, so they do not hand out objects that outlive an operation. Replace `getAdapter()` and `getDriver()` with `withAdapter()` and `withDriver()`, and an S3 or Google Cloud Storage disk's `getClient()` with `withClient()`; each callback receives the borrowed object. Methods a pooled disk does not support throw instead of forwarding to the driver. See [driver pools](/docs/{{version}}/filesystem#driver-pools).

If you override `FilesystemManager::formatS3Config()`, named credential providers remain configuration data there. Customize their resolution through `createS3Client()` instead.

Unlike Laravel, Hypervel honors `read-only` on scoped disk records. Remove that option from any scoped disk that must accept writes.

Rename any configured disk called `ondemand`; Hypervel reserves that name for [on-demand disk fakes](/docs/{{version}}/filesystem#on-demand-disks).

<a name="tinker"></a>
### Tinker

Hypervel uses PsySH's prompt project-trust mode by default, while Laravel Tinker trusts `.psysh.php` configuration automatically. Interactive sessions ask before loading an unfamiliar project, and non-interactive sessions skip its configuration. Applications that rely on loading this file without confirmation should set `trust_project` or `TINKER_TRUST_PROJECT` to `always` when Tinker runs from a trusted working directory. See the [Tinker documentation](/docs/{{version}}/artisan#trusting-project-configuration) for more information.

<a name="database-cache-sessions-and-queues"></a>
## Database, Cache, Sessions, and Queues

Hypervel's drivers are designed around its Swoole runtime and do not mirror every Laravel driver. Begin with the configuration files from a fresh Hypervel application and move the required connection values into them; do not copy Laravel configuration files wholesale.

<a name="database"></a>
### Database

Hypervel supports MySQL, MariaDB, PostgreSQL, and SQLite database connections. SQL Server, MongoDB, and DynamoDB database integrations are not supported.

Move `#[Table]` arguments to [typed properties](#inherited-properties) on the model. Use `$table`, `$primaryKey` (`null` for `key: false`), `$keyType`, `$incrementing`, `$timestamps` and `$dateFormat`. Set the corresponding boolean to `false` for `WithoutIncrementing` or `WithoutTimestamps`. Replace `Connection`, `DateFormat`, `Fillable`, `Guarded`, `Hidden`, `Visible`, `Appends`, `Touches` and `Refreshes` with their matching properties. Use `$guarded = []` for `Unguarded`. Remove parent calls to `initializeGuardsAttributes()`, `initializeHidesAttributes()`, `initializeHasTimestamps()` and `initializeHasRelationships()`.

A model's `getKeyName()` method returns a string and throws for a model [without a primary key](/docs/{{version}}/eloquent#primary-keys). Replace comparisons of `getKeyName()` against `null` with `hasPrimaryKey()`, and declare `: string` on overrides.

Replace static `$builder`, `$collectionClass` and `$factory` with `#[UseEloquentBuilder]`, `#[CollectedBy]` and `#[UseFactory]`. For dynamic choices, override `newEloquentBuilder()`, `newCollection()` or `newFactory()`. Use `newFactory()` for an inherited factory or to keep its target model. `#[UseFactory]` binds only the declaring model. On the [factory](/docs/{{version}}/eloquent-factories), replace `#[UseModel]` with `protected ?string $model`. The constructor and `useModel()` can override this default. Override `modelName()` for a fixed target.

Eloquent always throws when you read a [missing attribute](/docs/{{version}}/eloquent#missing-attributes) on a retrieved model. Remove calls to `preventAccessingMissingAttributes`, `preventsAccessingMissingAttributes`, and `handleMissingAttributeViolationUsing`. Review partial selects, including relationship keys. Load counters and JSON columns before incrementing a model or updating a JSON path, even after `create` when the database supplies a default. Mark [custom casts](/docs/{{version}}/eloquent-mutators#custom-casts) that require their column with `RequiresRetrievedAttribute`. Check [user models](/docs/{{version}}/authentication#introduction-database-considerations) without a password or remember token column. In tests, supply the attributes your guard reads or reload the user before calling `actingAs`.

Eloquent reuses each [custom cast](/docs/{{version}}/eloquent-mutators#custom-casts) object for the lifetime of the worker, where Laravel creates one per model. Remove any state a cast keeps in its properties between calls.

If you reuse a [model factory](/docs/{{version}}/eloquent-factories#persisting-models) after `createMany`, `createManyQuietly`, or `makeMany`, its count stays set. Use `createOne` or `makeOne` for a single model.

Hypervel requires a newer MariaDB version than Laravel. Check the [supported database versions](/docs/{{version}}/database#introduction) and upgrade older servers before porting.

PDO float bindings preserve precision instead of using PHP's rounded string conversion. Review decimal equality comparisons that relied on that implicit rounding; see [floating-point bindings](/docs/{{version}}/database#binding-floating-point-values).

Remove any warning or silent `PDO::ATTR_ERRMODE` setting; PDO connections require exception mode. Custom connectors and supplied PDO handles must also use it. See [PDO error mode](/docs/{{version}}/database#pdo-error-mode).

Custom non-PDO drivers that relied on generic exception messages for recovery must provide an explicit detector policy. Register a `LostConnectionDetector::detectUsing()` callback for lost connections, or extend the default detectors and bind them to the existing contracts to preserve recovery for built-in drivers; see [detecting database failures](/docs/{{version}}/database#detecting-database-failures).

MySQL and MariaDB connection configs must specify `strict` or `modes`; they cannot inherit the server's SQL mode implicitly. See [SQL mode configuration](/docs/{{version}}/database#mysql-and-mariadb-sql-modes).

MySQL and MariaDB connections emulate prepared statements unless `emulate_prepares` is `false` and reject several statements in one call. Review code that depends on server-side prepares, `DB::unprepared` calls that send several statements, and unvalidated date strings in MySQL 8 queries; see [emulated prepares](/docs/{{version}}/database#emulated-prepares) and [unprepared statements](/docs/{{version}}/database#running-an-unprepared-statement).

For schema dumps and loads over TLS, use MySQL command-line tools version 5.7.11 or later. When using MariaDB tools, enable certificate verification and configure a trusted CA; TLS with verification disabled is rejected. See [schema dump TLS connections](/docs/{{version}}/migrations#schema-dump-tls).

SQLite JSON-path updates replace assigned objects and retain JSON null. Review any reliance on Laravel's object merging or null-key deletion when [updating JSON columns](/docs/{{version}}/queries#updating-json-columns).

PostgreSQL multi-column full text indexes and `whereFullText` queries coalesce each column, so a null column no longer hides a row. Indexes created by Laravel's grammar no longer match these queries; recreate existing multi-column full text indexes so searches can use them. See [full text where clauses](/docs/{{version}}/queries#full-text-where-clauses).

MariaDB `virtualAsJson` and `storedAsJson` columns compile to `coalesce(json_value(...), json_query(...))` to match query-builder JSON selectors. Recreate existing MariaDB `json_value(...)` generated columns if you rely on MariaDB 11.8+ index matching, and use explicit `json_value(...)` with `virtualAs` or `storedAs` where strict-mode numeric columns relied on objects or arrays becoming `NULL`. See [column modifiers](/docs/{{version}}/migrations#column-modifiers).

Review pagination on update and delete queries. SQLite and PostgreSQL honor offsets, including without a limit. MySQL and MariaDB reject write offsets and limits on joined updates, and PostgreSQL rejects limits or offsets on `updateFrom`, instead of silently ignoring them. For these unsupported forms, select the intended primary keys first and write those rows explicitly.

For cursor or ID-based pagination across unions, select plain columns in corresponding positions, or use `fromSub` to paginate the combined output. Hypervel rejects projections whose correspondence cannot be established, including computed paging columns. For query-builder `chunk`, `lazy`, and `cursorPaginate` calls, add `orderBy` after the union; an order on the first query alone throws. Union members use positional mapping instead of the protected `getOriginalColumnNameForCursorPagination` override; root queries retain that override. See [paginating unions](/docs/{{version}}/queries#paginating-unions).

`chunkById`, `lazyById`, and their descending variants prioritize the paging column over other orders. Review calls that stop early, including `lazyById()->take(...)`, because they take the first IDs rather than the first rows under another sort. Limited or offset calls whose leading order conflicts with ID iteration throw, including when a global scope uses `reorder`; use `fromSub` to select a ranked subset before iterating it. See [chunking results](/docs/{{version}}/queries#chunking-results).

For ID-based paging with joins or raw sources, qualify an unselected paging column if another output uses its name. Hypervel rejects that ambiguous form instead of sorting by the wrong column. Alternatively, select the source under a separate name and pass that name as the `alias` argument to `chunkById` or `lazyById`; see [chunking results](/docs/{{version}}/queries#chunking-results).

Database connections are persistent, pooled worker resources. Define every connection in `config/database.php` before the application boots. Dynamic connection creation through `DB::build()` and `DB::connectUsing()` is not supported. Review pool sizing and any database session state against the [database documentation](/docs/{{version}}/database#connection-pooling).

To use a custom query grammar on every connection, register a connection subclass with `Connection::resolverFor()` that overrides `getDefaultQueryGrammar()`. On connections that support early release, `setQueryGrammar()` changes only the current coroutine's connection, and `ConnectionEstablished` runs only when a new database session opens, so neither applies a grammar to every caller. See [extending database connections](/docs/{{version}}/database#extending-database-connections).

`Event::defer()` dispatches `ConnectionEstablished` immediately instead of after its closure, so listeners that configure the connection run before the deferred code uses it, even if the closure throws. Review listeners that relied on running after the closure. See [deferring events](/docs/{{version}}/events#deferring-events).

Framework operations release idle database sessions at the boundaries listed in [releasing and pinning connections](/docs/{{version}}/database#releasing-and-pinning-connections). Wrap code that depends on the same session across those boundaries, such as temporary tables, session locks or retained raw PDOs, in `DB::withPinnedSession()`. Active transactions remain pinned automatically.

Do not manually commit or roll back the transaction owned by a `DB::transaction()` closure; Hypervel throws when that closure returns. Let `transaction()` manage completion, or use the [manual transaction API](/docs/{{version}}/database#manually-using-transactions) separately. Balanced nested transactions remain supported.

If your extension inspects transaction records or registers callbacks directly with `DatabaseTransactionsManager`, use the resolved connection's `getNameWithReadWriteType()` instead of `getName()`. Base, `::read`, and `::write` connections can have independent transactions. Always resolve the connection before reading its name; aliases for a shared in-memory SQLite connection resolve to the same session. Ordinary `afterCommit()` and `afterRollBack()` calls already use the correct connection.

`DB::whenQueryingForLongerThan()` and `DB::whenTransactionRunsLongerThan()` register worker-wide monitors and may only be called while the application boots. Move request-time calls to the connection, such as `DB::connection()->whenTransactionRunsLongerThan(...)`. See [monitoring long-running transactions](/docs/{{version}}/database#monitoring-long-running-transactions).

Custom `ConnectionResolverInterface` implementations must return a `Connection` from `connection()`, not any `ConnectionInterface`. In tests, mock `Connection` for the connections a mocked resolver, database manager or `DB::shouldReceive('connection')` returns.

When a package constructs `DatabaseStore`, `DatabaseSessionHandler`, `DatabaseQueue`, or `DatabaseBatchRepository` directly, pass the database connection resolver and configured connection name instead of retaining a resolved connection. Framework-configured drivers already use this form.

Laravel's `ConnectionResolver` can be built from an array of connection instances, but Hypervel's `ConnectionResolver` is the pooled resolver created by the container. Where package tests build Laravel's resolver directly, mock `ConnectionResolverInterface` to inject existing connections, or use the Capsule manager for real configured connections.

Laravel's base `Connection` class exposes PDO methods. Hypervel's base `Connection` is driver-neutral, while its built-in SQL connections extend `PdoConnection`. Ported code that calls `getPdo`, `getReadPdo`, or another PDO-specific method should accept or narrow to `PdoConnection`. See [extending database connections](/docs/{{version}}/database#extending-database-connections) when porting a custom driver.

Custom base query builders overriding `newQuery`, `forNestedWhere`, or `cloneForPaginationCount` must declare `static` returns and preserve the concrete builder class. Keep `forSubQuery` separate: join subqueries return the parent query builder. See the [database extension guide](/docs/{{version}}/database#extending-database-connections) for these return contracts.

Custom metadata extensions must port `compileIndexes` with `processIndexes`, and `compileForeignKeys` with `processForeignKeys`, as matching pairs. MySQL/MariaDB and PostgreSQL use ordered rows instead of comma-joined names; SQLite foreign-key lists are hexadecimal. SQLite's column query also supplies native automatic-key metadata to its processor. Follow the [metadata row formats](/docs/{{version}}/database#extending-database-connections) rather than copying Laravel's aggregation or splitting logic.

An index's `columns` list is empty when any key is an expression. Use `key_columns` for positional checks such as identifying a leading column; expression positions contain null. See [inspecting your databases](/docs/{{version}}/database#inspecting-your-databases).

Use named connections instead of Laravel's nested `direct` endpoint, `::direct` suffix and direct-PDO methods such as `getDirectPdo()`. Select the migration connection with `migrations_connection`.

Model casts are not applied to direct query builder operations or Eloquent key helpers. When ported code passes already-encoded binary strings to query builder `where`, bulk `update`, or `upsert` calls, or to Eloquent `find`, `whereKey`, or `whereKeyNot`, wrap them in `Hypervel\Database\BinaryParameter`. See [binding binary values](/docs/{{version}}/database#binding-binary-values) and [binary casting](/docs/{{version}}/eloquent-mutators#binary-casting).

Eloquent `updateOrInsert` and `updateFrom` honor global scopes, including soft deletes. Review calls that rely on matching rows excluded by those scopes. Both methods return their write result, so do not chain another query onto them. Eloquent `updateFrom` also maintains `updated_at`, like `update`; supply that column explicitly if it must stay unchanged. See [mass updates](/docs/{{version}}/eloquent#mass-updates).

Hypervel's `migrate:fresh` command discovers the connection declared by each migration and resets every resolved target before rebuilding the schema; with `--schema-only` it resets only the selected connection. Keep each migration's connection stable, and split manual cross-connection schema work into separate migrations with explicit connection declarations. See [drop all tables and migrate](/docs/{{version}}/migrations#drop-all-tables-migrate) for details.

<a name="redis"></a>
### Redis

Hypervel's Redis integration uses the PhpRedis extension exclusively. Its default `config/database.php` file does not contain a `client` option or `REDIS_CLIENT` environment variable. Remove those Laravel settings when porting configuration. A copied `client` option with any value other than `phpredis` is rejected; Predis is not supported. Omit `persistent` and `persistent_id`; the connection pool owns connection reuse. If you use JSON serialization with compression, check the [PhpRedis version requirement](/docs/{{version}}/redis#phpredis-serialization).

Laravel's top-level `database.redis.clusters` configuration is also rejected. Each Hypervel Redis connection selects its standalone, Sentinel, or Cluster topology within the named connection, so begin with the matching Hypervel example instead of adapting Laravel's connection shape. Optional advanced members use their documented defaults when omitted. Hypervel does not support Laravel's `retry_interval` or `command_retries` settings and does not replay failed commands; configure PhpRedis connection retries with `max_retries`, `backoff_algorithm`, `backoff_base`, and `backoff_cap`. Configure Redis Cluster by adding a `cluster` array to a named Redis connection. See the [Redis configuration](/docs/{{version}}/redis#configuration) and [cluster documentation](/docs/{{version}}/redis#clusters).

If you restrict Redis commands, allow `EVAL` as well as `EVALSHA` for [Lua scripts](/docs/{{version}}/redis#lua-scripts) run with `Redis::evalsha()`.

If your code calls `Redis::transaction($callback)` inside a pipeline, queue the transaction on the pipeline client with `multi()` and `exec()`. Run operations that need an immediate Redis result, such as limiter acquisition and queue reservation, outside any pipeline or transaction on the same connection. See [Redis transactions](/docs/{{version}}/redis#transactions).

Redis connections use the application's event dispatcher; replace `setEventDispatcher()` and `unsetEventDispatcher()` calls with [command-event configuration](/docs/{{version}}/redis#redis-command-events). Call `Redis::enableEvents()` and `Redis::disableEvents()` only during boot, since they affect every request in the worker.

<a name="cache"></a>
### Cache

Hypervel provides Redis, database, file, filesystem storage, Swoole table, session, stack, failover, array, worker-array, and null cache stores. Memcached, APC / APCu, DynamoDB, and MongoDB cache stores are not supported.

For local in-memory caching, use the [Swoole table cache](/docs/{{version}}/cache#swoole-table-cache). A Swoole table is shared by the workers on one application node. For applications running across several nodes, the [stack cache](/docs/{{version}}/cache#building-cache-stacks) may combine a short-lived Swoole L1 cache with a shared Redis L2 cache. `Cache::memo()` may also wrap a store with per-coroutine memoization at runtime.

If your application uses Redis cache tags, review [Redis Tag Modes](/docs/{{version}}/cache#redis-tag-modes) before porting. Hypervel's tagged-cache storage is not interchangeable with Laravel's. When sharing non-tagged Redis cache keys with Laravel, configure `Redis::SERIALIZER_NONE` if either application caches `false` values; see the [cache introduction](/docs/{{version}}/cache#introduction).

Hypervel's named Redis connections share `REDIS_DB` by default, and its Redis cache store uses the `cache` connection for locks. Before using Redis `Cache::flushLocks()` or `cache:clear --locks`, configure a lock connection to a database used only for locks. See [Flushing Locks](/docs/{{version}}/cache#flushing-locks).

Custom cache tag sets must declare `TagSet::reset(): bool` and `TagSet::flush(): bool`. Hypervel uses these results to report a rejected tagged flush instead of returning unconditional success. Custom `VersionedTagSet` subclasses should override `writeTagId()` for bulk reset persistence; `resetTag()` keeps returning the generated identifier.

<a name="sessions"></a>
### Sessions

Custom guards used with `auth.session` must provide `hashPasswordForCookie()`; Hypervel does not fall back to raw password hashes when the method is missing. Guards extending `SessionGuard` already support it. See [session authentication](/docs/{{version}}/authentication#invalidating-sessions-on-other-devices).

Password confirmation is guard-scoped. Replace direct writes to Laravel's `auth.password_confirmed_at` session key with `$request->session()->passwordConfirmed($guard)`, which records the correct key and dispatches the confirmation event. Middleware tests may seed `Hypervel\Auth\PasswordConfirmation::sessionKey($guard)`; tests that exercise confirmation listeners should call `passwordConfirmed`.

Hypervel's persistent application session drivers are `file`, `cookie`, `database`, and `redis`. The non-persistent `array` and `null` drivers are available for testing. Redis sessions are stored directly in Redis and may select a named Redis connection using `SESSION_CONNECTION`.

Laravel's Memcached, APC / APCu, DynamoDB, and generic cache-backed session configurations do not port. Hypervel does not provide Laravel's cache session handler or `SESSION_STORE` setting. Select one of Hypervel's session drivers and review its requirements in the [session documentation](/docs/{{version}}/session).

<a name="queues"></a>
### Queues

Queue connections include `database`, `redis`, `sqs`, `beanstalkd`, `failover`, `sync`, `background`, `deferred`, and `null`. The `background` and `deferred` drivers run work inside the current worker process and are not durable external queues.

Remove assignments to `Worker::$flushStickyConnections`: daemon jobs already have independent [sticky routing state](/docs/{{version}}/database#the-sticky-option). If a job must read from the writer regardless of its own writes, use an explicit `::write` connection. The worker constructor also omits Laravel's `$resetScope` callback; move custom per-job setup or cleanup into [job events](/docs/{{version}}/queues#job-events), or [job middleware](/docs/{{version}}/queues#job-middleware) for specific jobs, instead of a worker-wide reset. If you track memory usage per job, account for `JobAttempted::$memoryUsage` measuring PHP's peak allocated memory across jobs in the same worker.

Hypervel stores job batches in a relational database. Laravel's DynamoDB batch repository and DynamoDB failed-job provider are not available. Supported failed-job drivers are `database`, `database-uuids`, `file`, and `null`. See the [queue documentation](/docs/{{version}}/queues) for connection and worker configuration.

To process compatible jobs dispatched by Laravel, enable the [Laravel bridge](/docs/{{version}}/laravel-bridge). Keep each batch and its jobs in one framework.

Use Hypervel's batching migrations and copy the shipped `queue.batching` settings into custom queue configurations. Laravel's `job_batches` table lacks the driver and accounting columns Hypervel needs. Code that reads the `failed_job_ids` column directly must use `$batch->failedJobIds` instead. Adapt custom repositories to the [Bus contract differences](https://github.com/hypervel/bus/blob/{{version}}/DIFFERENCES.md).

Hypervel's queue migration generators look for a separate `create_{table}_table` migration for each configured table. If you port a bundled Laravel jobs migration, check which tables it creates before generating additional migrations.

When dispatching batched jobs to a queue such as Redis or SQS inside a transaction on the batch's database connection, omit `beforeCommit()`. Delivery waits for that transaction to commit, and the commit itself can report a delivery error. See [dispatching batches and database transactions](/docs/{{version}}/queues#dispatching-batches-and-database-transactions).

Custom queue drivers whose job classes implement `Hypervel\Contracts\Queue\Job` directly must also implement `Hypervel\Contracts\Queue\JobLifecycleCallbacks` to run jobs that use `CountCrashesAsExceptions`; extending `Hypervel\Queue\Jobs\Job` provides it. See [counting worker crashes](/docs/{{version}}/queues#counting-worker-crashes) for the callback requirements.

Timeouts unwind interrupted job code with `Swoole\Coroutine\CanceledException`, starting its `catch` and `finally` blocks. Use `finally` for cleanup and rethrow cancellation from broad `catch (Exception)` or `catch (Throwable)` handlers. The worker gives canceled code a bounded wait; if the job is still unwinding when that wait ends, it terminates without waiting for cleanup or running the job's failure handling. `Worker::$killOnTimeout = false` instead waits for the job to unwind while other jobs continue. Failure callbacks receive `TimeoutExceededException`. Job code can also read it from the cancellation exception's `getReason()` when the monitor cancels that job. See [worker timeouts](/docs/{{version}}/queues#worker-timeouts) for recovery behavior and limits.

If you extend Horizon's `RedisQueue`, do not rely on `push()` calling your `pushRaw()` override. Override the protected `preparePayloadForPush()` method to prepare normal pushes, or `handlePayloadPushed()` to run code after Redis accepts the job. Direct calls to `pushRaw()` remain supported.

When a Laravel package offers optional support for an unsupported driver, remove that integration from the Hypervel port unless the package can safely provide it through a separate optional dependency.

<a name="testing-ports"></a>
## Testing Ports

Tests are part of the port. When porting Laravel package functionality, port the relevant Laravel tests and adjust them to Hypervel's namespaces, stricter types, and coroutine-aware test lifecycle.

Convert Pest tests to PHPUnit classes using the application or package test case described below. Use `make:test` in place of `make:test --pest`. If you customized the Pest stubs, update your PHPUnit stubs to generate the equivalent test methods.

Laravel tests often rely on loose PHPDoc types or mocks that return values too broad for Hypervel's native type declarations. Fix the source type or test mock so it matches the real runtime behavior. Do not weaken the test just to make it pass.

Unlike Laravel, `Sleep::fake()` evaluates `while()` predicates; ensure they can terminate, using `syncWithCarbon: true` when they depend on Carbon time.

During teardown, Laravel's `DatabaseMigrations` trait runs `migrate:rollback`. Hypervel's [`DatabaseMigrations` trait](/docs/{{version}}/database-testing) drops all tables on each database it refreshed. If your tests rely on a migration's `down` method to clean up resources outside the database, move that cleanup into the test.

Replace test properties `$seed` and `$seeder` with `#[Seed]` and `#[Seeder(YourSeeder::class)]`. For per-test choices or to disable inherited [seeding](/docs/{{version}}/database-testing#running-seeders), override `shouldSeed()` or `seeder()` respectively.

<a name="application-tests"></a>
### Application Tests

Application tests that touch Hypervel services should extend your application's `Tests\TestCase` class. Hypervel's base test case runs test methods inside a coroutine so database pools, Redis pools, and coroutine context behave like they do in a real request or job.

Keep pure application unit tests on that same base and mark methods that do not need the application with `#[UnitTest]`. This skips application boot while retaining Hypervel's coroutine and cleanup lifecycle.

For more information, see the [testing documentation](/docs/{{version}}/testing#choosing-a-test-case).

<a name="package-tests"></a>
### Package Tests

Package unit tests that do not boot an application should use `Hypervel\Testing\UnitTestCase`. Package feature tests should use `Hypervel\Testbench\TestCase`. Testbench boots a disposable Hypervel application around your package, registers your service providers, and provides an isolated runtime skeleton for tests that publish files, cache routes, run migrations, or generate application files.

When you use `RefreshDatabase`, `LazilyRefreshDatabase`, or `DatabaseTruncation`, Testbench [reuses migrated schemas within a class](/docs/{{version}}/testbench#loading-migrations), even with SQLite in memory. Move fixture table creation from `setUp` to `defineDatabaseMigrationsAfterDatabaseRefreshed`. If data sets require different schemas, use separate test classes or force a fresh migration for each test.

```php
<?php

declare(strict_types=1);

namespace Courier\Tests;

use Courier\CourierServiceProvider;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function getPackageProviders(Application $app): array
    {
        return [
            CourierServiceProvider::class,
        ];
    }
}
```

Add Hypervel's PHPUnit extension to the package's `phpunit.xml` file. Orchestra Testbench resets framework state from its test case, while Hypervel resets it from this extension. See [Test State Cleanup](/docs/{{version}}/testing#test-state-cleanup).

Remove the unused `--custom-argument` flag from package test scripts. Hypervel's `package:test` command uses `-c` as a shortcut for `--configuration`, matching PHPUnit. See [Running Package Tests](/docs/{{version}}/testbench#running-package-tests).

For package testing details, see the [Testbench documentation](/docs/{{version}}/testbench).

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

When porting an application, start from a fresh Hypervel application skeleton and move code over intentionally. Hypervel has a familiar application structure, but it is not a drop-in replacement for a Laravel `public/index.php` application.

Do not replace the Hypervel skeleton's `composer.json`, `bootstrap/app.php`, `config` directory, `.env.example`, or `phpunit.xml` with their Laravel counterparts. Move application providers into `bootstrap/providers.php`, move routes into Hypervel's `routes` files, and configure middleware through the Hypervel `bootstrap/app.php` file. Transfer environment values into the corresponding Hypervel configuration keys instead of copying the Laravel environment file unchanged.

Use Hypervel's migrations for framework tables such as jobs, job batches, sessions, and cache. Bring over migrations for your application's own tables and reapply any customizations to framework tables on top of Hypervel's schema. If you're keeping an existing database, preserve its migration history and keep the skeleton's migrations only for framework tables the database doesn't have yet, since the others would try to create tables that already exist. Then write new migrations for the changes needed to bring its existing framework tables in line with Hypervel's schema. Once those migrations have run, [dump the database schema](/docs/{{version}}/migrations#squashing-migrations) with its migration records. Fresh databases then start from the dump, since no remaining migration creates the framework tables the database already had.

Hypervel runs its Swoole HTTP server using `php artisan serve` and does not use `public/index.php` as its HTTP entry point. If your deployment uses `octane:reload`, switch to a graceful server restart to load the new release. Review the [server](/docs/{{version}}/server) and [deployment](/docs/{{version}}/deployment) documentation before adapting web server or process-monitor configuration.

Build production releases with `composer install --no-dev --classmap-authoritative` instead of `--optimize-autoloader`; Doctor fails production checks without an authoritative class map. See [Autoloader Optimization](/docs/{{version}}/deployment#autoloader-optimization).

Hypervel uses Vite for frontend assets and does not provide Laravel Mix or the `mix()` helper. Keep or migrate assets to the Vite integration described in the [Vite documentation](/docs/{{version}}/vite).

Hypervel does not include support for Laravel Cloud, which is built for Laravel applications. For a managed platform built for Hypervel applications and their long-running services, use [SonicStack](https://sonicstack.io), the Hypervel team's deployment platform. See [Deploying With SonicStack](/docs/{{version}}/deployment#deploying-with-sonicstack).

Treat configuration as boot-time state. If Laravel code changes config values during a request to model the current tenant, locale, guard, or request, move that state to context or a scoped service.

<a name="porting-packages"></a>
## Porting Packages

When porting a Laravel package, keep its public API as close to Laravel as possible unless Hypervel's runtime or supported drivers require a difference. This makes the package familiar to Laravel developers and easier to compare against upstream Laravel changes.

A Hypervel package should provide a service provider through Composer package discovery:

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

If the Laravel package ships tests, port the relevant tests with the package. If the Laravel package supports drivers or integrations that Hypervel intentionally does not support, remove those integrations from the port and document the supported alternatives.

<a name="porting-checklist"></a>
## Porting Checklist

When reviewing a Laravel port, confirm the following:

- The target Hypervel version is explicit, and APIs have been checked against that version's documentation and source.
- Applications begin with a fresh Hypervel skeleton; Laravel bootstrap, configuration, Composer scripts, and environment files have not replaced the Hypervel files.
- `laravel/framework`, `illuminate/*`, Orchestra Testbench, and Laravel-only third-party dependencies have been removed or replaced with the required Hypervel packages.
- Package providers use `extra.hypervel.providers`, while application providers are registered in `bootstrap/providers.php`.
- Every `Illuminate` import has been replaced with an existing `Hypervel` import that provides the expected behavior; missing framework APIs have not been recreated as compatibility shims.
- Inherited methods and properties match the native declarations on the current Hypervel parent classes and composed traits.
- Code that receives framework-created dates handles immutable Carbon instances correctly.
- Service providers extend `Hypervel\Support\ServiceProvider`, keep bindings in `register`, and do not use `DeferrableProvider`.
- Request-specific state is not stored on static properties, singleton services, service providers, managers, or unbound concrete services.
- Contextual attribute null fallbacks and `BindWhen` conditions have been adapted to Hypervel's worker-lifetime container behavior.
- Per-request values use context, coroutine context, scoped bindings, or fresh objects, while static caches contain only worker-safe immutable data.
- Runtime configuration mutation has been removed or replaced with request-scoped state.
- Third-party I/O and PHP extensions are coroutine-aware or deliberately isolated in a separate process.
- Checked-out pooled resources, such as low-level database or Redis connections, do not escape their documented callback or coroutine lifetime.
- Database, cache, session, queue, mail, and filesystem integrations use drivers supported by Hypervel.
- Redis configuration uses PhpRedis and named-connection cluster settings instead of Laravel's client selector or top-level clusters array.
- Custom rate limiting uses Hypervel's policy API; HTTP pools and batches use coroutine concurrency; unsupported pagination selectors have been removed.
- Application frontend assets use Vite, and deployment configuration targets a Hypervel-compatible server or platform.
- Tests use the correct Hypervel or Testbench base class and cover the behavior being ported.
- Shared services that store per-request state have tests proving isolation between concurrent coroutines.
