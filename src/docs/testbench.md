# Testbench

- [Introduction](#introduction)
- [Installation](#installation)
- [Getting Started](#getting-started)
    - [Unit Tests Without an Application](#unit-tests-without-an-application)
    - [PHPUnit Test Suites](#phpunit-test-suites)
    - [Test Fixture Files](#test-fixture-files)
- [How Testbench Works](#how-testbench-works)
    - [Runtime Skeleton Copies](#runtime-skeleton-copies)
    - [Configuration Lifecycle](#configuration-lifecycle)
    - [Coroutines](#coroutines)
- [Configuration](#configuration)
    - [The testbench.yaml File](#the-testbenchyaml-file)
    - [Environment Variables](#environment-variables)
    - [Package Providers](#package-providers)
    - [Package Discovery](#package-discovery)
    - [Custom Application Skeletons](#custom-application-skeletons)
- [Defining the Environment](#defining-the-environment)
    - [Using Attributes](#using-attributes)
    - [Application Timezone](#application-timezone)
    - [Framework Configuration](#framework-configuration)
- [Defining Databases](#defining-databases)
    - [Loading Migrations](#loading-migrations)
    - [Loading Hypervel Migrations](#loading-hypervel-migrations)
    - [Database Attributes](#database-attributes)
    - [Parallel Testing Databases](#parallel-testing-databases)
- [Defining Routes](#defining-routes)
    - [Cached Routes](#cached-routes)
- [Workbench](#workbench)
    - [Installing Workbench](#installing-workbench)
    - [Workbench Configuration](#workbench-configuration)
    - [Discovering Workbench Files](#discovering-workbench-files)
    - [Serving the Workbench Application](#serving-the-workbench-application)
    - [Workbench Authentication](#workbench-authentication)
    - [Syncing Workbench Directories](#syncing-workbench-directories)
- [Command Line](#command-line)
    - [Running Package Tests](#running-package-tests)
    - [SQLite Databases](#sqlite-databases)
    - [Purging the Skeleton](#purging-the-skeleton)
- [Testing Published Files](#testing-published-files)
- [Helpers](#helpers)
- [Credits](#credits)

<a name="introduction"></a>
## Introduction

Testbench provides a convenient way to write feature and integration tests for Hypervel packages. It creates a small Hypervel application around your package so your tests may register service providers, publish files, define routes, run migrations, dispatch jobs, and make HTTP requests as if the package were installed in a real application.

Hypervel Testbench and Workbench are ported from [Orchestra Testbench](https://github.com/orchestral/testbench-core) and [Orchestra Workbench](https://github.com/orchestral/workbench) by Mior Muhammad Zaki and adapted for Hypervel's coroutine runtime.

It also includes several package-development helpers that are commonly useful when testing generated files, command-line behavior, and Workbench applications.

If you are building a package for Hypervel applications, you should generally use Testbench for your package's feature tests. For general package development concepts, see the [package development documentation](/docs/{{version}}/packages).

<a name="installation"></a>
## Installation

You may install Testbench into your package using Composer:

```shell
composer require hypervel/testbench --dev
```

Your package's `phpunit.xml` file should bootstrap Composer's autoloader, point PHPUnit at your package tests, and register Hypervel's PHPUnit extension, which [resets framework state](/docs/{{version}}/testing#test-state-cleanup) after each test:

```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit bootstrap="vendor/autoload.php" colors="true">
    <testsuites>
        <testsuite name="Package">
            <directory>tests</directory>
        </testsuite>
    </testsuites>
    <extensions>
        <bootstrap class="Hypervel\Testing\PHPUnit\AfterEachTestExtension" />
    </extensions>
</phpunit>
```

<a name="getting-started"></a>
## Getting Started

To get started, create a base test case for your package that extends `Hypervel\Testbench\TestCase`:

```php
<?php

namespace Courier\Tests;

use Hypervel\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    //
}
```

Extend `Courier\Tests\TestCase` in your package tests and run them with PHPUnit.

```shell
./vendor/bin/phpunit
```

You may also run package tests through the Testbench CLI:

```shell
vendor/bin/testbench package:test
```

<a name="unit-tests-without-an-application"></a>
### Unit Tests Without an Application

Use Testbench when your package tests need an application. For unit tests that exercise ordinary PHP objects, see [Choosing a Test Case](/docs/{{version}}/testing#choosing-a-test-case).

<a name="phpunit-test-suites"></a>
### PHPUnit Test Suites

You may split your package tests into multiple PHPUnit test suites so you can run a focused subset of tests when needed:

```xml
<testsuites>
    <testsuite name="Feature">
        <directory suffix="Test.php">./tests/Feature</directory>
    </testsuite>
    <testsuite name="Unit">
        <directory suffix="Test.php">./tests/Unit</directory>
    </testsuite>
</testsuites>
```

Run a single suite with PHPUnit's `--testsuite` option:

```shell
./vendor/bin/phpunit --testsuite=Feature
```

<a name="test-fixture-files"></a>
### Test Fixture Files

Sometimes a single test needs its own helper classes, such as a custom model. Instead of declaring these classes in the test file, you may add the `Hypervel\Testbench\Concerns\WithFixtures` trait to your test and place them in a fixtures file next to it. The fixtures file uses the test's file name with a `.fixtures.php` suffix and is loaded before the test case runs:

```php
<?php

namespace Courier\Tests\Feature;

use Courier\Tests\TestCase;
use Hypervel\Testbench\Concerns\WithFixtures;

class AuthenticateUserTest extends TestCase
{
    use WithFixtures;

    public function test_user_can_authenticate(): void
    {
        $user = new AuthenticateUserTest\User;

        // ...
    }
}
```

The `tests/Feature/AuthenticateUserTest.fixtures.php` file may then declare the `User` class. Using a namespace named after the test keeps its fixtures from colliding with classes of the same name declared for other tests:

```php
<?php

namespace Courier\Tests\Feature\AuthenticateUserTest;

use Hypervel\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    //
}
```

<a name="how-testbench-works"></a>
## How Testbench Works

Hypervel Testbench boots a disposable Hypervel application for your package tests. Understanding how that application is created will help you decide where to place configuration, routes, migrations, and package setup.

<a name="runtime-skeleton-copies"></a>
### Runtime Skeleton Copies

Testbench ships with a default Hypervel application skeleton. When Testbench boots, it copies that skeleton to a temporary runtime directory and points the application base path at the copy. The runtime directory name includes the current ParaTest token and process ID, so parallel workers receive separate filesystem copies.

This keeps the committed skeleton clean when tests generate files, publish assets, create migrations, mutate `bootstrap/providers.php`, or cache routes. The runtime copy is removed when the process exits, and stale copies from crashed runs are cleaned up on the next bootstrap.

You may inspect the active runtime skeleton path using the `default_skeleton_path` helper:

```php
use function Hypervel\Testbench\default_skeleton_path;

$path = default_skeleton_path();
```

<a name="configuration-lifecycle"></a>
### Configuration Lifecycle

Testbench builds the application in phases so package tests may customize the application at the right point in the boot process:

1. Environment attributes such as `#[WithEnv]`, `#[RequiresEnv]`, and `#[RequiresHypervel]` are processed before configuration is loaded.
2. Early application attributes such as `#[ResolvesHypervel]` and `#[UsesFrameworkConfiguration]` are processed just before configuration is loaded.
3. Hypervel's default configuration is loaded and package / Workbench configuration files are merged over the defaults.
4. Package providers, along with their overrides, are written into the application configuration.
5. `#[WithConfig]` attributes are applied after configuration is loaded and before service providers are registered.
6. Service providers are registered.
7. `defineEnvironment` and `#[DefineEnvironment]` callbacks run between provider registration and provider booting.
8. Service providers are booted.
9. Routes, database migrations, and database testing attributes are prepared.

Because Hypervel merges its framework configuration under your package configuration, your Testbench configuration files usually only need to define the values that differ from Hypervel's defaults.

> [!NOTE]
> Configuration set during Testbench lifecycle hooks is isolated to the test application being built. This is safe even though Hypervel applications should not mutate configuration during live requests.

<a name="coroutines"></a>
### Coroutines

`Hypervel\Testbench\TestCase` extends Hypervel's coroutine-aware foundation test case. Each test method runs inside a Swoole coroutine, so framework services such as database pools, Redis pools, and coroutine context behave the same way they do in a Hypervel application.

The standard PHPUnit `setUp` and `tearDown` methods run outside the test method's coroutine. If your setup or teardown work needs to share the test method's coroutine context, use the `setUpInCoroutine` and `tearDownInCoroutine` hooks documented in the [testing documentation](/docs/{{version}}/testing#running-tests-in-coroutines).

<a name="configuration"></a>
## Configuration

<a name="the-testbenchyaml-file"></a>
### The testbench.yaml File

Testbench may be configured using a `testbench.yaml` file in your package root:

```yaml
providers:
  - Courier\CourierServiceProvider

env:
  APP_NAME: "Courier Testbench"

migrations:
  - workbench/database/migrations

workbench:
  health: true
  discovers:
    config: true
    factories: true
    web: true
    api: true
    commands: true
    views: true

purge:
  files:
    - .env
  directories:
    - public/vendor/*
```

The supported top-level keys are:

| Key | Description |
| --- | --- |
| `hypervel` | The path to a custom Hypervel application skeleton. |
| `providers` | Service providers that should be registered for the package test application. |
| `dont-discover` | Package names that should be ignored during package discovery. Use `*` to disable package discovery entirely. |
| `bootstrappers` | Additional bootstrappers to run after Hypervel's providers have booted. |
| `env` | Environment variables for the Testbench CLI application. |
| `migrations` | Migration paths that should be registered for the Testbench application. |
| `seeders` | Seeder classes that should run after the database is refreshed. Use `true` to run the default `Database\Seeders\DatabaseSeeder` class. |
| `purge` | Files and directories that should be removed by `package:purge-skeleton`. |
| `workbench` | Workbench-specific configuration. |

If your package does not need a Workbench application, you may configure providers, routes, and migrations directly on your package test case instead of creating a `testbench.yaml` file.

<a name="environment-variables"></a>
### Environment Variables

The top-level `env` values in `testbench.yaml` are applied to applications created by the `vendor/bin/testbench` CLI, such as `vendor/bin/testbench serve` and other commands run through the Testbench CLI.

> [!WARNING]
> The top-level `env` values in `testbench.yaml` are not applied to PHPUnit test methods. For PHPUnit tests, use the `#[WithEnv]` attribute, your `phpunit.xml` file, or your normal test environment configuration.

Boolean and null values in `testbench.yaml` are encoded using dotenv-compatible values:

```yaml
env:
  APP_DEBUG: false
  APP_NAME: "Courier Testbench"
```

If you need an environment variable for one test or test class, use the `#[WithEnv]` attribute:

```php
use Hypervel\Testbench\Attributes\WithEnv;

#[WithEnv('COURIER_ENDPOINT', 'https://example.test')]
class CourierClientTest extends TestCase
{
    //
}
```

By default, Testbench loads environment variables from the runtime skeleton's environment file before applying `#[WithEnv]` attributes. If a test case should not load that file, define the `$loadEnvironmentVariables` property:

```php
protected bool $loadEnvironmentVariables = false;
```

<a name="package-providers"></a>
### Package Providers

You may register your package service providers from `testbench.yaml`:

```yaml
providers:
  - Courier\CourierServiceProvider
```

Alternatively, you may override the `getPackageProviders` method on your package test case:

```php
use Courier\CourierServiceProvider;
use Hypervel\Contracts\Foundation\Application;

/**
 * Get package providers.
 *
 * @return array<int, class-string>
 */
protected function getPackageProviders(Application $app): array
{
    return [
        CourierServiceProvider::class,
    ];
}
```

If you need to remove or replace one of Hypervel's application providers during a package test, override `overrideApplicationProviders`:

```php
use Hypervel\Contracts\Foundation\Application;
use Hypervel\View\ViewServiceProvider;

/**
 * Override application providers.
 *
 * @return array<class-string, class-string|false>
 */
protected function overrideApplicationProviders(Application $app): array
{
    return [
        ViewServiceProvider::class => false,
    ];
}
```

You may also override application container bindings before the application is bootstrapped:

```php
use Courier\Contracts\CourierContract;
use Courier\Testing\FakeCourier;
use Hypervel\Contracts\Foundation\Application;

/**
 * Override application bindings.
 *
 * @return array<class-string|string, class-string|string>
 */
protected function overrideApplicationBindings(Application $app): array
{
    return [
        CourierContract::class => FakeCourier::class,
    ];
}
```

Override `getPackageBootstrappers()` to run setup after the application's `booted()` callbacks finish. A callback may already have opened the console by then. Register command directories and console route files earlier with [`withCommands()`](/docs/{{version}}/artisan#registering-commands) in the application builder. In a test provider, call the console kernel's `addCommandPaths()` or `addCommandRoutePaths()` in `register()`. For command classes, use the provider's `commands()` method.

```php
use Courier\Bootstrap\PrepareCourier;
use Hypervel\Contracts\Foundation\Application;

/**
 * Get package bootstrappers.
 *
 * @return array<int, class-string>
 */
protected function getPackageBootstrappers(Application $app): array
{
    return [
        PrepareCourier::class,
    ];
}
```

<a name="package-discovery"></a>
### Package Discovery

By default, Testbench disables package discovery while running tests. You may opt into package discovery by defining the `$enablesPackageDiscoveries` property on your test case:

```php
protected bool $enablesPackageDiscoveries = true;
```

If you need more control, override `ignorePackageDiscoveriesFrom`:

```php
/**
 * Ignore package discovery from.
 *
 * @return array<int, string>
 */
public function ignorePackageDiscoveriesFrom(): array
{
    return [
        'vendor/package-to-ignore',
    ];
}
```

When using Workbench, the `dont-discover` key in `testbench.yaml` provides the same behavior:

```yaml
dont-discover:
  - vendor/package-to-ignore
```

<a name="custom-application-skeletons"></a>
### Custom Application Skeletons

Most packages can use Testbench's default skeleton. If your package needs a custom skeleton application, you may set the `hypervel` key in `testbench.yaml`:

```yaml
hypervel: ./skeleton
```

You may also override `applicationBasePath`:

```php
use function Hypervel\Testbench\package_path;

public static function applicationBasePath(): string
{
    return package_path('skeleton');
}
```

Relative paths in `testbench.yaml` are resolved from the package root.

Tests run on a disposable copy of the skeleton set by the `hypervel` key, just like the default one, while commands you run with `vendor/bin/testbench`, such as `serve` and `package:sync-skeleton`, use it directly. An `applicationBasePath` override or the `APP_BASE_PATH` environment variable is always used directly.

<a name="defining-the-environment"></a>
## Defining the Environment

The `defineEnvironment` method is called after providers have been registered and before they are booted. This makes it the right place to set configuration that must exist before provider boot logic runs:

```php
use Hypervel\Contracts\Foundation\Application;

/**
 * Define environment setup.
 */
protected function defineEnvironment(Application $app): void
{
    $app->make('config')->set('database.default', 'testing');
    $app->make('config')->set('database.connections.testing', [
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]);
}
```

Configuration set with `#[WithConfig]` is always applied before service providers register. This keeps process-global configuration fixed during startup for Hypervel's long-lived Swoole workers. When a package provider uses shallow configuration merging, a nested key such as `courier.session.driver` replaces the package's default `session` options instead of merging with them. If a test needs a post-boot value, or a nested value alongside the package defaults, set it explicitly in the test body using `config()->set()`.

In parallel tests, Testbench gives each process its own subdirectory under `view.compiled`. If you set a custom directory in `defineEnvironment()`, wait until the hook returns before resolving Blade. Use `#[WithConfig]` if a provider or the hook needs Blade earlier. For cleanup, read `config()->string('view.compiled')` after setup and remove only that process's directory.

<a name="using-attributes"></a>
### Using Attributes

You may call environment setup methods using the `#[DefineEnvironment]` attribute:

```php
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Testbench\Attributes\DefineEnvironment;

class CourierTest extends TestCase
{
    #[DefineEnvironment('useArrayCache')]
    public function test_courier_uses_cache(): void
    {
        // ...
    }

    protected function useArrayCache(Application $app): void
    {
        $app->make('config')->set('cache.default', 'array');
    }
}
```

The `#[Define]` attribute provides a shorthand for environment, database, and route setup:

```php
use Hypervel\Testbench\Attributes\Define;

#[Define('env', 'configureCourier')]
class CourierTest extends TestCase
{
    //
}
```

You may also pass a static closure or first-class callable instead of a method name to `#[DefineEnvironment]`, `#[DefineDatabase]`, `#[DefineRoute]`, `#[Define]`, and `#[ResolvesHypervel]`:

```php
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Testbench\Attributes\DefineEnvironment;

#[DefineEnvironment(static function (Application $app): void {
    $app->make('config')->set('cache.default', 'array');
})]
class CourierTest extends TestCase
{
    //
}
```

Most Testbench attributes may be placed on a test class or on an individual test method. Method-only attributes such as `#[DefineDatabase]` and `#[DefineRoute]` should be placed on the test method they configure, while `#[ResetRefreshDatabaseState]` is class-only.

For simple per-test config overrides, you may use `#[WithConfig]`:

```php
use Hypervel\Testbench\Attributes\WithConfig;

#[WithConfig('cache.default', 'array')]
class CourierCacheTest extends TestCase
{
    //
}
```

You may skip tests when an environment variable or Hypervel version requirement is not satisfied:

```php
use Hypervel\Testbench\Attributes\RequiresEnv;
use Hypervel\Testbench\Attributes\RequiresHypervel;

#[RequiresEnv('COURIER_TOKEN')]
#[RequiresHypervel('>=0.4.0')]
class CourierLiveApiTest extends TestCase
{
    //
}
```

`#[RequiresHypervel]` accepts Composer version constraints. For example, `^0.4` accepts Hypervel 0.4 releases and excludes 0.5. A bare version such as `0.4` sets a minimum, just like `>=0.4`.

If a test runs a command in a subprocess and that command needs the package's Composer dependencies inside the runtime skeleton, use the `#[UsesVendor]` attribute:

```php
use Hypervel\Testbench\Attributes\UsesVendor;

class CourierCommandTest extends TestCase
{
    #[UsesVendor]
    public function test_courier_command_can_run_in_a_subprocess(): void
    {
        // ...
    }
}
```

To test your package against compiled views, as an application would after running `view:cache`, use the `#[WithCachedViews]` attribute. Testbench compiles the application's views before the test and clears them afterwards:

```php
use Hypervel\Testbench\Attributes\WithCachedViews;

class CourierViewTest extends TestCase
{
    #[WithCachedViews]
    public function test_courier_views_render_when_cached(): void
    {
        // ...
    }
}
```

<a name="application-timezone"></a>
### Application Timezone

You may override the application timezone for a package test by overriding the `getApplicationTimezone` method:

```php
use Hypervel\Contracts\Foundation\Application;

protected function getApplicationTimezone(Application $app): ?string
{
    return 'UTC';
}
```

<a name="framework-configuration"></a>
### Framework Configuration

The `#[UsesFrameworkConfiguration]` attribute tells Testbench to load Hypervel's framework configuration files directly instead of the test skeleton configuration. This is primarily useful when testing framework packages themselves:

```php
use Hypervel\Testbench\Attributes\UsesFrameworkConfiguration;

#[UsesFrameworkConfiguration]
class FrameworkConfigurationTest extends TestCase
{
    //
}
```

If you need to modify the application before configuration is loaded, use `#[ResolvesHypervel]`:

```php
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Testbench\Attributes\ResolvesHypervel;

#[ResolvesHypervel('useFixtureConfig')]
class CustomConfigTest extends TestCase
{
    protected function useFixtureConfig(Application $app): void
    {
        $app->useConfigPath(__DIR__.'/Fixtures/config');
    }
}
```

<a name="defining-databases"></a>
## Defining Databases

Hypervel's normal [database testing traits](/docs/{{version}}/database-testing#resetting-the-database-after-each-test) may be used in Testbench tests:

```php
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Foundation\Testing\DatabaseTransactions;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Foundation\Testing\LazilyRefreshDatabase;
use Hypervel\Foundation\Testing\RefreshDatabase;
```

Testbench also provides helpers and attributes for loading package migrations into the runtime application.

<a name="loading-migrations"></a>
### Loading Migrations

You may load migrations from a package path using the `loadMigrationsFrom` method. The method accepts a single path or an array of paths:

```php
use function Hypervel\Testbench\workbench_path;

/**
 * Define database migrations.
 */
protected function defineDatabaseMigrations(): void
{
    $this->loadMigrationsFrom(workbench_path('database/migrations'));
}
```

When you use `DatabaseMigrations`, `RefreshDatabase`, `LazilyRefreshDatabase`, or `DatabaseTruncation`, Testbench registers these paths before the trait prepares your database. Calling `loadMigrationsFrom` after setup, passing command options such as `['--path' => $paths, '--database' => 'secondary']`, or loading migrations without one of these traits runs the migrations immediately and rolls them back during teardown.

The refresh and truncation traits reuse the migrated schema within a test class, including when using SQLite in memory. Each test still gets its own transaction or truncation. To create extra fixture tables whenever the database is rebuilt, define a `defineDatabaseMigrationsAfterDatabaseRefreshed` method on your test class.

Methods with `#[WithMigration]`, `#[DefineDatabase]`, or the `#[Define('db', ...)]` shorthand get their own schema. Testbench reuses the class schema for `#[WithConfig]`, `#[WithEnv]`, and `#[DefineEnvironment]` overrides. If you change an in-memory SQLite connection's settings, Testbench rebuilds the database so settings such as foreign key enforcement take effect.

If a setting changes the tables your migrations create, apply it with `#[DefineDatabase]` and `defer: false` as shown below. If a test needs a different default database connection, put it in a separate class.

You may also define database migrations with the `#[DefineDatabase]` attribute:

```php
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Testbench\Attributes\DefineDatabase;

class CourierDatabaseTest extends TestCase
{
    #[DefineDatabase('loadCourierMigrations')]
    public function test_courier_tables_exist(): void
    {
        // ...
    }

    protected function loadCourierMigrations(Application $app): void
    {
        $this->loadMigrationsFrom(workbench_path('database/migrations'));
    }
}
```

By default, `#[DefineDatabase]` defers the callback until the database traits are ready. With `LazilyRefreshDatabase`, register migration paths before the callback's first query or transaction so the refresh includes them. Testbench runs migrations loaded afterward immediately. On MySQL and MariaDB, schema changes such as creating a table can [implicitly commit](/docs/{{version}}/database#implicit-commits-in-transactions) the test transaction.

In this example, Testbench enables teams before running the migrations.

```php
#[DefineDatabase('enableTeams', defer: false)]
public function test_messages_belong_to_teams(): void
{
    // ...
}

protected function enableTeams(Application $app): void
{
    $app->make('config')->set('courier.teams', true);
}
```

Service providers have already booted when the callback runs. If a provider needs the setting during boot, put the test in a separate class and set it in `defineEnvironment`. If your data sets require different schemas, group them into separate test classes or set `protected bool $migrateRefresh = true;` on your `RefreshDatabase` or `LazilyRefreshDatabase` test class.

If your package needs to seed the database after migrations have run, override `defineDatabaseSeeders`. With `RefreshDatabase`, the seeder runs inside each test's transaction after `afterRefreshingDatabase`. With `LazilyRefreshDatabase`, it waits until the test first uses the database.

```php
use Workbench\Database\Seeders\CourierSeeder;

/**
 * Define database seeders.
 */
protected function defineDatabaseSeeders(): void
{
    $this->seed(CourierSeeder::class);
}
```

<a name="loading-hypervel-migrations"></a>
### Loading Hypervel Migrations

If your package test needs Hypervel's default testing migrations, use `loadHypervelMigrations`:

```php
/**
 * Define database migrations.
 */
protected function defineDatabaseMigrations(): void
{
    $this->loadHypervelMigrations();
}
```

The `runHypervelMigrations` method runs all configured Hypervel migrations for the selected connection:

```php
$this->runHypervelMigrations(['--database' => 'testing']);
```

The `#[WithMigration]` attribute may be used on a test class or method:

```php
use Hypervel\Testbench\Attributes\WithMigration;

#[WithMigration]
class CourierDatabaseTest extends TestCase
{
    //
}
```

When no arguments are provided, `#[WithMigration]` loads Hypervel's default testing migrations. The `cache`, `queue`, and `session` aliases are accepted and currently resolve to the default Hypervel testing migrations:

```php
#[WithMigration('queue')]
class CourierQueueTest extends TestCase
{
    //
}
```

Additional named migration sets may be provided when a matching Testbench migration path exists:

```php
#[WithMigration('notifications')]
class CourierNotificationTest extends TestCase
{
    //
}
```

`WithMigration` only resolves named migration sets bundled with Testbench. For package or arbitrary migration directories, use `loadMigrationsFrom()` from `defineDatabaseMigrations()` as described above.

<a name="database-attributes"></a>
### Database Attributes

You may skip tests when a required database driver or version is not available using `#[RequiresDatabase]`:

```php
use Hypervel\Testbench\Attributes\RequiresDatabase;

#[RequiresDatabase('pgsql')]
class PostgresCourierTest extends TestCase
{
    //
}
```

A version requirement may be supplied as the second argument:

```php
#[RequiresDatabase('pgsql', '>=18')]
public function test_vector_indexes(): void
{
    // ...
}
```

You may provide multiple acceptable drivers:

```php
#[RequiresDatabase(['mysql', 'mariadb', 'pgsql'])]
class SqlCourierTest extends TestCase
{
    //
}

#[RequiresDatabase(['mysql', 'pgsql' => '>=18', 'sqlite'])]
class VirtualColumnTest extends TestCase
{
    //
}
```

When passing an array, omit the second argument and list each driver once. Use the driver name as the key for any version requirement. For example, `VirtualColumnTest` runs on PostgreSQL 18 or later and on any supported version of MySQL or SQLite.

Each database version requirement accepts a single comparison such as `>=18` or `<18`. A bare version sets a minimum. To check a named connection, pass `connection: 'reporting'`.

Testbench resets the refresh state before and after each class that uses a refresh or truncation trait. To reset this state for another test class, use `#[ResetRefreshDatabaseState]`:

```php
use Hypervel\Testbench\Attributes\ResetRefreshDatabaseState;

#[ResetRefreshDatabaseState]
class CourierDatabaseTest extends TestCase
{
    //
}
```

<a name="parallel-testing-databases"></a>
### Parallel Testing Databases

Hypervel isolates the default database connection automatically during parallel test runs, and Testbench isolates the selected connection migrated through `loadMigrationsFrom`, `loadHypervelMigrations`, and `runHypervelMigrations`. If a test replaces the default connection in `defineEnvironment` or builds a schema directly on another connection, call `usesParallelTestingDatabase` from `defineEnvironment`. If a migration declares its own `$connection`, call `usesParallelTestingDatabase` in `defineEnvironment` for the connection that runs the migration (`migrations_connection` when configured):

```php
use Hypervel\Contracts\Foundation\Application;

protected function defineEnvironment(Application $app): void
{
    $app->make('config')->set('database.connections.reporting', [
        'driver' => 'sqlite',
        'database' => '/path/to/reporting.sqlite',
    ]);

    $this->usesParallelTestingDatabase($app, 'reporting');
}
```

Independent Testbench databases are dropped and recreated the first time each parallel worker process uses them, then reused for the rest of that worker's tests. In-memory SQLite databases are skipped, and the framework-managed default worker database is preserved intact.

<a name="defining-routes"></a>
## Defining Routes

You may define routes for your package tests by overriding the `defineRoutes` method:

```php
use Hypervel\Routing\Router;

/**
 * Define routes setup.
 */
protected function defineRoutes(Router $router): void
{
    $router->get('/courier/ping', fn () => 'pong');
}
```

Routes defined in `defineWebRoutes` are automatically grouped with the `web` middleware group:

```php
use Hypervel\Routing\Router;

/**
 * Define web routes setup.
 */
protected function defineWebRoutes(Router $router): void
{
    $router->get('/courier/dashboard', DashboardController::class);
}
```

You may also call a route definition method using `#[DefineRoute]`:

```php
use Hypervel\Routing\Router;
use Hypervel\Testbench\Attributes\DefineRoute;

class CourierRouteTest extends TestCase
{
    #[DefineRoute('courierRoutes')]
    public function test_courier_route(): void
    {
        $this->get('/courier/ping')->assertOk();
    }

    protected function courierRoutes(Router $router): void
    {
        $router->get('/courier/ping', fn () => 'pong');
    }
}
```

Testbench defines an `api` rate limiter that allows 60 requests per minute for each user or IP address, so routes using the `throttle:api` middleware work without additional setup. If your test defines its own `api` limiter in `defineEnvironment`, Testbench keeps it. Your package's service providers may also replace the limiter in their `boot` method, or you may override the `resolveApplicationRateLimiting` method on your test case.

<a name="cached-routes"></a>
### Cached Routes

If your package needs to test behavior with cached routes, use `defineCacheRoutes`:

```php
$this->defineCacheRoutes(<<<'PHP'
<?php

use Hypervel\Support\Facades\Route;

Route::get('/courier/ping', fn () => 'pong');
PHP);
```

The `defineCacheRoutes` method writes a temporary route file into the runtime skeleton, runs `route:cache`, reloads the application, and removes the generated files during teardown.

If you use a transaction-based database testing trait, reloading the application rolls back the current test transaction. Create any records you need after the reload or use `defineDatabaseSeeders` with `RefreshDatabase` to seed each application.

Reloading creates a new application without running your test's `setUp` method again. If the reloaded application also needs setup from that method, register it with `afterApplicationRefreshed` before calling `parent::setUp()`. These callbacks run before the test case's traits are set up, and again each time the application is reloaded:

```php
use Hypervel\Support\Facades\Http;

protected function setUp(): void
{
    $this->afterApplicationRefreshed(fn () => Http::preventStrayRequests());

    parent::setUp();
}
```

If you need to define routes through the same temporary route-file mechanism without route caching, use `defineStashRoutes`:

```php
$this->defineStashRoutes(function () {
    Route::get('/courier/ping', fn () => 'pong');
});
```

<a name="workbench"></a>
## Workbench

Workbench allows a package to keep a small package-local application inside a `workbench` directory. This is useful when your tests need package routes, controllers, views, translations, factories, seeders, commands, or migrations that are easier to express as application files.

To enable Workbench behavior for a test class, use the `WithWorkbench` concern:

```php
use Hypervel\Testbench\Concerns\WithWorkbench;

class CourierWorkbenchTest extends TestCase
{
    use WithWorkbench;
}
```

Workbench configuration is read from `testbench.yaml`.

<a name="installing-workbench"></a>
### Installing Workbench

You may scaffold a Workbench application for your package using the `package:install` command:

```shell
vendor/bin/testbench package:install
```

The command creates a `workbench` directory, writes a `testbench.yaml` file, adds Workbench PSR-4 autoloading to `composer.json`, creates a SQLite database file for the runtime skeleton, and refreshes Composer's autoloader. The default scaffold is auth-ready and includes a `User` model, factory, seeder, route files, and Workbench discovery.

When run interactively, the command also offers to generate `workbench/bootstrap/app.php` and `workbench/bootstrap/providers.php` files. With the default skeleton, Testbench uses these files, when present, to configure the application for `WithWorkbench` tests and Testbench CLI commands such as `serve`. The generated `app.php` doesn't register routes; Workbench discovery loads the route files according to the `discovers` settings in `testbench.yaml`.

Existing files are not overwritten unless you pass the `--force` option. To generate only the core Workbench model, factory, seeder, provider, and `testbench.yaml` file, pass the `--basic` option:

```shell
vendor/bin/testbench package:install --basic
```

To see what the command would do without changing any files, pass the `--pretend` option:

```shell
vendor/bin/testbench package:install --pretend
```

> [!NOTE]
> Hypervel Testbench does not include Orchestra Workbench's devtool, build, Canvas, or asset-scaffolding commands. Use normal Hypervel frontend tooling alongside the Testbench CLI.

<a name="workbench-configuration"></a>
### Workbench Configuration

The supported `workbench` keys are:

| Key | Description |
| --- | --- |
| `start` | The path that `/` redirects to while serving. Defaults to `/`. |
| `user` | The ID or email address of a user to log in automatically when a guest opens `/` while serving. |
| `guard` | The authentication guard used to log in the `user`. Defaults to the application's default guard. |
| `install` | Whether Hypervel's default testing migrations should be included when Workbench migrations are loaded. |
| `auth` | Whether Workbench should register the [authentication pages](#workbench-authentication) from the `hypervel/workbench` package. |
| `welcome` | Whether the welcome page should be shown when nothing handles `/` while serving. By default, it is shown when `install` is enabled. |
| `health` | Whether Workbench should register the `/up` health route. |
| `sync` | Directory symlinks that should be created while `serve` runs. |
| `discovers` | Workbench files that should be discovered automatically. |

For example:

```yaml
workbench:
  start: /dashboard
  user: john@example.com
  install: true
  auth: true
  health: true
  sync:
    - from: storage
      to: workbench/storage
      reverse: true
  discovers:
    config: true
    factories: true
    web: true
    api: true
    commands: true
    views: true
```

<a name="discovering-workbench-files"></a>
### Discovering Workbench Files

The `discovers` options control which Workbench files are registered:

| Key | Description |
| --- | --- |
| `config` | Loads configuration files from `workbench/config`. These files are merged over Hypervel's default configuration. |
| `factories` | Registers Workbench factory and model name guessers. |
| `web` | Loads `workbench/routes/web.php` using the `web` middleware group. |
| `api` | Loads `workbench/routes/api.php` using the `api` middleware group. |
| `commands` | Loads `workbench/routes/console.php` and discovers command classes under `workbench/app/Console/Commands`. |
| `components` | Controls Workbench Blade component namespace discovery. By default, Workbench registers the `workbench::` component namespace when component classes exist. |
| `views` | Adds `workbench/resources/views` to the view paths. |

If `workbench/resources/views` exists, Workbench also registers the `workbench::` view namespace. Translation files are loaded from `workbench/lang` or `workbench/resources/lang` using the `workbench::` namespace.

Workbench can also detect custom console kernels, HTTP kernels, exception handlers, and user models from conventional Workbench paths:

```text
workbench/app/Console/Kernel.php
workbench/app/Http/Kernel.php
workbench/app/Exceptions/ExceptionHandler.php
workbench/app/Models/User.php
```

<a name="serving-the-workbench-application"></a>
### Serving the Workbench Application

The `serve` command starts the real Hypervel Swoole server for the Workbench application:

```shell
vendor/bin/testbench serve
```

If your package defines a Composer script, you may run it through Composer:

```json
{
    "scripts": {
        "serve": [
            "@php vendor/bin/testbench package:purge-skeleton --ansi",
            "@php vendor/bin/testbench serve --ansi"
        ]
    }
}
```

```shell
composer run serve
```

The `serve` command uses Hypervel's normal server configuration and starts the same Swoole server used by a Hypervel application. Like Laravel's `serve` command, it listens on `127.0.0.1` unless you set the `SERVER_HOST` environment variable.

You may pass `--host` and `--port` to temporarily override the configured HTTP server address for the current process:

```shell
vendor/bin/testbench serve --host=127.0.0.1 --port=8001
```

When the `hypervel/workbench` package is installed, `serve` also provides a few preview conveniences. If the `user` option is set, opening `/` as a guest logs that user in and redirects to the `start` path. If nothing handles `/`, it redirects to the `start` path, or shows the application's `welcome` view when `start` is `/` and the `welcome` option allows it. You may also switch users while serving:

| Route | Description |
| --- | --- |
| `/_workbench` | Log in the configured `user`, or log out when no user is configured, then redirect to `start`. |
| `/_workbench/login/{user}/{guard?}` | Log in the user with the given ID or email address, then redirect to `start`. |
| `/_workbench/logout/{guard?}` | Log out the current user, then redirect to `start`. |
| `/_workbench/user/{guard?}` | Return the authenticated user's ID and class name as JSON. |

<a name="workbench-authentication"></a>
### Workbench Authentication

The `hypervel/workbench` package provides login, registration, password reset, email verification, password confirmation, profile, and dashboard pages for packages that need an authenticated user while previewing. Install it as a development dependency:

```shell
composer require hypervel/workbench --dev
```

Then enable the `auth` option in your `testbench.yaml` file:

```yaml
workbench:
  auth: true
```

The pages are available when serving and in test cases that use the `WithWorkbench` concern. After logging in or registering, users are sent to the dashboard, or to the `start` path when it is not `/`. New users are created with your Workbench user model.

The pages use prebuilt styles and scripts. When `serve` runs the default skeleton, Workbench copies them to `public/vendor/workbench/build` automatically. When serving a [custom skeleton](#custom-application-skeletons), publish them yourself:

```shell
vendor/bin/testbench vendor:publish --provider="Hypervel\Workbench\AuthServiceProvider" --tag=hypervel-assets
```

<a name="syncing-workbench-directories"></a>
### Syncing Workbench Directories

The `sync` configuration creates symlinks between package directories and the runtime skeleton. This is useful when the Workbench application needs access to package storage or public directories:

```yaml
workbench:
  sync:
    - from: storage
      to: workbench/storage
      reverse: true
```

The `serve` command creates these symlinks when it starts and removes them when it stops. If you use a [custom skeleton](#custom-application-skeletons) that persists between commands, you may also run `package:sync-skeleton` to copy the Testbench configuration into the skeleton and create the configured symlinks:

```shell
vendor/bin/testbench package:sync-skeleton
```

The default skeleton is recreated for every command and deleted when the command exits, so `package:sync-skeleton` does not sync it.

The `reverse` option changes the direction of the symlink. When `reverse` is `false` or omitted, `from` is resolved from the package root and `to` is resolved from the runtime skeleton. When `reverse` is `true`, `from` is resolved from the runtime skeleton and `to` is resolved from the package root.

An existing symlink at a `to` path is always replaced. An existing file or directory that isn't a symlink is only replaced inside the disposable runtime copy. Anywhere else, such as in your package or a custom skeleton, the command stops with an error naming the path, so you can move or remove it first.

<a name="command-line"></a>
## Command Line

The `vendor/bin/testbench` binary boots the Testbench CLI application and may be used to run Artisan commands inside the package's runtime skeleton:

```shell
vendor/bin/testbench about

vendor/bin/testbench migrate
```

Testbench also provides commands specifically for package development. When the `hypervel/workbench` package is installed, the `workbench:create-sqlite-db`, `workbench:drop-sqlite-db`, `workbench:purge-skeleton`, and `workbench:sync-skeleton` commands are also available as aliases of the matching `package:*` commands.

<a name="running-package-tests"></a>
### Running Package Tests

The `package:test` command runs your package tests through PHPUnit or ParaTest:

```shell
vendor/bin/testbench package:test
```

To run tests in parallel, pass the `--parallel` option:

```shell
vendor/bin/testbench package:test --parallel
```

Package tests use the same parallel database, cache, and Redis isolation behavior as application tests.

The command supports the following options:

| Option | Description |
| --- | --- |
| `--without-tty` | Disable TTY output. |
| `-c`, `--configuration=` | Read PHPUnit configuration from the given XML file or directory. |
| `--coverage` | Collect code coverage. |
| `--min=` | Fail when coverage is below the given percentage. |
| `--parallel` | Run tests in parallel through ParaTest. |
| `--profile` | List the slowest tests. |
| `--recreate-databases` | Re-create test databases before parallel testing. |
| `--drop-databases` | Drop test databases after parallel testing. |
| `--without-databases` | Disable parallel database setup. |
| `--without-cache` | Disable parallel cache prefix setup. |

Additional PHPUnit and ParaTest arguments may be passed after the command options:

```shell
vendor/bin/testbench package:test --parallel --filter=Courier
```

<a name="sqlite-databases"></a>
### SQLite Databases

You may create or drop SQLite database files from the Testbench CLI:

```shell
vendor/bin/testbench package:create-sqlite-db

vendor/bin/testbench package:drop-sqlite-db
```

Both commands accept a `--database` option:

```shell
vendor/bin/testbench package:create-sqlite-db --database=courier.sqlite
```

The `package:create-sqlite-db` command also accepts `--force`, and the `package:drop-sqlite-db` command accepts `--all`. Both commands accept `--pretend` to show the changes without making them.

<a name="purging-the-skeleton"></a>
### Purging the Skeleton

The `package:purge-skeleton` command clears generated files from the runtime skeleton:

```shell
vendor/bin/testbench package:purge-skeleton
```

It clears cached configuration, events, routes, views, configured purge files and directories, runtime SQLite databases, and Workbench symlinks. Pass the `--pretend` option to preview the purge without changing anything.

<a name="testing-published-files"></a>
## Testing Published Files

The `InteractsWithPublishedFiles` concern provides assertion helpers for testing files generated by commands such as `vendor:publish`, `make:*`, or custom package commands:

```php
use Hypervel\Testbench\Concerns\InteractsWithPublishedFiles;

class CourierPublishCommandTest extends TestCase
{
    use InteractsWithPublishedFiles;

    public function test_config_can_be_published(): void
    {
        $this->artisan('vendor:publish', [
            '--tag' => 'courier-config',
        ])->assertSuccessful();

        $this->assertFilenameExists('config/courier.php');
        $this->assertFileContains([
            "'driver' => 'array'",
        ], 'config/courier.php');
    }
}
```

Use existence assertions to check paths alone. Content assertions require the file to exist and a nonempty list of substrings. Use nonempty strings to check what a file contains.

| Check | File relative to the application root | Migration filename suffix |
| --- | --- | --- |
| Exists | `assertFilenameExists` | `assertMigrationFileExists` |
| Missing | `assertFilenameNotExists` | `assertMigrationFileNotExists` |
| Contains every substring | `assertFileContains` | `assertMigrationFileContains` |
| Contains none of the substrings | `assertFileNotContains` | `assertMigrationFileNotContains` |

Each migration assertion accepts an optional directory argument when the migration was published outside the default `database/migrations` directory:

```php
$this->assertMigrationFileExists('create_courier_tables.php', 'migrations');
```

Generated files listed on the test case's `$files` property and generated migration files are removed during teardown.

<a name="helpers"></a>
## Helpers

Testbench provides several helpers for package tests and command-line tooling:

| Helper | Description |
| --- | --- |
| `package_path()` | Resolve a path relative to the package root. |
| `testbench_path()` | Resolve a path relative to the installed Testbench package. |
| `workbench_path()` | Resolve a path relative to the package's Workbench directory. |
| `default_skeleton_path()` | Resolve a path inside the active runtime skeleton. |
| `default_migration_path()` | Resolve one of Testbench's default migration paths. |
| `remote()` | Run a Testbench CLI command in a subprocess. |
| `workbench()` | Retrieve the resolved Workbench configuration array. |

For example, you may use `remote` when testing commands that need process isolation:

```php
use function Hypervel\Testbench\remote;

$process = remote('queue:work --stop-when-empty', [
    'APP_ENV' => 'testing',
]);

$process->mustRun();
```

The `remote` helper reuses the parent test's runtime skeleton. If a subprocess may be force-killed, such as a queue worker running a job that times out, pass `'TESTBENCH_BASE_PATH' => false` in its environment so it gets its own disposable runtime. Pass the database connection and database path the worker needs. An explicit `APP_BASE_PATH` or a configured custom skeleton still takes precedence.

If a test needs a live HTTP server in a separate process, use `RemoteWebServer`:

```php
use Hypervel\Testbench\Foundation\Process\RemoteWebServer;

$server = new RemoteWebServer(host: '127.0.0.1', port: 8001);
$server->start();

try {
    // Send HTTP requests to http://127.0.0.1:8001...
} finally {
    $server->stop();
}
```

`RemoteWebServer` starts the Testbench `serve` command in a background process, waits until the configured host and port accept connections, registers a shutdown handler to stop the server if the process exits unexpectedly, and waits for the port to be released when `stop()` is called.

<a name="credits"></a>
## Credits

Hypervel Testbench and Workbench began as ports of [Orchestra Testbench Core](https://github.com/orchestral/testbench-core) and [Orchestra Workbench](https://github.com/orchestral/workbench), and have been adapted for Hypervel's framework architecture and coroutine runtime.
