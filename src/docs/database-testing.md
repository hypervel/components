# Database Testing

- [Introduction](#introduction)
    - [Resetting the Database After Each Test](#resetting-the-database-after-each-test)
    - [Combining Database Reset Traits](#combining-database-reset-traits)
    - [Lazily Refreshing the Database](#lazily-refreshing-the-database)
    - [Refresh Hooks](#refresh-hooks)
- [Model Factories](#model-factories)
- [Running Seeders](#running-seeders)
- [Available Assertions](#available-assertions)

<a name="introduction"></a>
## Introduction

Hypervel provides a variety of helpful tools and assertions to make it easier to test your database driven applications. In addition, Hypervel model factories and seeders make it painless to create test database records using your application's Eloquent models and relationships. We'll discuss all of these powerful features in the following documentation.

<a name="resetting-the-database-after-each-test"></a>
### Resetting the Database After Each Test

Before proceeding much further, let's discuss how to reset your database after each of your tests so that data from a previous test does not interfere with subsequent tests. Hypervel's included `Hypervel\Foundation\Testing\RefreshDatabase` trait will take care of this for you. Simply use the trait on your test class:

```php
<?php

namespace Tests\Feature;

use Hypervel\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A basic functional test example.
     */
    public function test_basic_example(): void
    {
        $response = $this->get('/');

        // ...
    }
}
```

The `Hypervel\Foundation\Testing\RefreshDatabase` trait does not migrate your database if your schema is up to date. Instead, it will only execute the test within a database transaction. Therefore, any records added to the database by test cases that do not use this trait may still exist in the database.

Hypervel application tests run inside a coroutine by default. When a transaction-based trait such as `RefreshDatabase` is used, database transactions are started and rolled back inside the test coroutine so transaction state remains isolated across pooled database connections.

If you want fixture data to roll back with each test, create it in `setUpInCoroutine` or, when using `RefreshDatabase`, in `afterRefreshingDatabase`. PHPUnit's `setUp` runs before the test coroutine starts.

If you would like to totally reset the database, you may use the `Hypervel\Foundation\Testing\DatabaseMigrations` or `Hypervel\Foundation\Testing\DatabaseTruncation` traits instead. However, both of these options are significantly slower than the `RefreshDatabase` trait.

`DatabaseMigrations` runs `migrate:fresh` before each test. During teardown, it drops tables on each database it refreshed, including tables created by the test or by a migration that failed. It also drops views when `$dropViews` is enabled and PostgreSQL types when `$dropTypes` is enabled. Use dedicated test databases for every connection your migrations target.

Keep each connection pointed at the same disposable database until teardown, including when using multiple writers. Teardown uses the same schema settings as `db:wipe`. On PostgreSQL, include every test schema in the connection's `search_path`.

By default, database tests reuse one shared connection per connection name. For tests that issue queries concurrently, use a file-backed or server database and set `database.connections.{name}.pool.testing_enabled` to `true` in your test environment configuration. Each coroutine then borrows its own connection. Use `DatabaseTruncation` or `DatabaseMigrations` for these tests, since writes committed by child coroutines are not rolled back by the test coroutine's transaction.

If you [disable test coroutines](/docs/{{version}}/testing#running-tests-in-coroutines), leave `pool.testing_enabled` disabled on connections wrapped in a test transaction.

An in-memory SQLite pool uses a single session, so its database queries run one at a time even when pooling is enabled. Use a file-backed or server database when your test needs simultaneous database sessions.

Transaction-based traits require a connection with real transaction support. `DatabaseTruncation` uses the connection's schema builder to reset the selected tables, allowing custom database drivers to provide their own reset behavior without replacing the native testing traits. Driver authors should follow the [schema-builder extension contracts](/docs/{{version}}/database#extending-database-connections).

<a name="combining-database-reset-traits"></a>
### Combining Database Reset Traits

Applications that use multiple database connections may combine `DatabaseTruncation` with `RefreshDatabase` or `DatabaseTransactions`. This is useful when some connections support transactions while others must have their tables truncated:

```php
<?php

namespace Tests\Feature;

use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use DatabaseTruncation;
    use RefreshDatabase;

    protected array $connectionsToTransact = ['sqlite'];

    protected array $connectionsToTruncate = ['clickhouse'];
}
```

The connection lists should not overlap, since resetting the same connection with both strategies is unnecessary. `DatabaseTruncation` cannot be combined with `DatabaseMigrations` or `LazilyRefreshDatabase`.

Automatic seeding is not available when a test combines database reset strategies because a single seeder cannot be ordered correctly for both connection lists. Instead, seed each connection from the hook that runs after its own reset. Seed transacting connections from `afterRefreshingDatabase` when using `RefreshDatabase`, or from `setUpInCoroutine` when using `DatabaseTransactions`, so the rows are rolled back with the test. Seed truncated connections from `afterTruncatingDatabase`.

<a name="lazily-refreshing-the-database"></a>
### Lazily Refreshing the Database

If a test class only sometimes touches the database, you may use the `Hypervel\Foundation\Testing\LazilyRefreshDatabase` trait. This trait uses the same refresh behavior as `RefreshDatabase`, but waits to refresh the database until the test starts a transaction or executes its first database query:

```php
<?php

namespace Tests\Feature;

use Hypervel\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * A basic functional test example.
     */
    public function test_basic_example(): void
    {
        // ...
    }
}
```

The trait monitors every connection returned by your test's `connectionsToTransact` method. The first query or transaction on any of these connections refreshes the database once and starts the test transactions.

Since the database may be migrated in the middle of a test, your query listeners could receive the migration's queries. To migrate without dispatching database events on these connections, add the `WithoutMigrationEvents` attribute to the test class or test method. The attribute also works with the `RefreshDatabase` trait:

```php
use Hypervel\Foundation\Testing\Attributes\WithoutMigrationEvents;
use Hypervel\Foundation\Testing\LazilyRefreshDatabase;

#[WithoutMigrationEvents]
class ExampleTest extends TestCase
{
    use LazilyRefreshDatabase;

    // ...
}
```

<a name="refresh-hooks"></a>
### Refresh Hooks

The `RefreshDatabase`, `LazilyRefreshDatabase`, and `DatabaseMigrations` traits allow you to run code immediately before or after the database is refreshed by defining `beforeRefreshingDatabase` or `afterRefreshingDatabase` methods on your test class:

```php
<?php

namespace Tests\Feature;

use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\Schema;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Define schema needed by the test.
     */
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('flights', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
    }
}
```

<a name="model-factories"></a>
## Model Factories

When testing, you may need to insert a few records into your database before executing your test. Instead of manually specifying the value of each column when you create this test data, Hypervel allows you to define a set of default attributes for each of your [Eloquent models](/docs/{{version}}/eloquent) using [model factories](/docs/{{version}}/eloquent-factories).

To learn more about creating and utilizing model factories to create models, please consult the complete [model factory documentation](/docs/{{version}}/eloquent-factories). Once you have defined a model factory, you may utilize the factory within your test to create models:

```php
use App\Models\User;

public function test_models_can_be_instantiated(): void
{
    $user = User::factory()->create();

    // ...
}
```

<a name="running-seeders"></a>
## Running Seeders

If you would like to use [database seeders](/docs/{{version}}/seeding) to populate your database during a feature test, you may invoke the `seed` method. By default, the `seed` method will execute the `DatabaseSeeder`, which should execute all of your other seeders. Alternatively, you may pass a specific seeder class name to the `seed` method:

```php
<?php

namespace Tests\Feature;

use Database\Seeders\OrderStatusSeeder;
use Database\Seeders\TransactionStatusSeeder;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test creating a new order.
     */
    public function test_orders_can_be_created(): void
    {
        // Run the DatabaseSeeder...
        $this->seed();

        // Run a specific seeder...
        $this->seed(OrderStatusSeeder::class);

        // ...

        // Run an array of specific seeders...
        $this->seed([
            OrderStatusSeeder::class,
            TransactionStatusSeeder::class,
            // ...
        ]);
    }
}
```

Alternatively, you may instruct Hypervel to automatically seed the database before each test that uses the `RefreshDatabase` trait. You may accomplish this by adding the `Seed` attribute to your base test class:

```php
<?php

namespace Tests;

use Hypervel\Foundation\Testing\Attributes\Seed;
use Hypervel\Foundation\Testing\TestCase as BaseTestCase;

#[Seed]
abstract class TestCase extends BaseTestCase
{
}
```

When the `Seed` attribute is present, the test will run the `Database\Seeders\DatabaseSeeder` class before each test that uses the `RefreshDatabase` trait. However, you may specify a specific seeder that should be executed by using the `Seeder` attribute on your test class:

```php
<?php

namespace Tests\Feature;

use Database\Seeders\OrderStatusSeeder;
use Hypervel\Foundation\Testing\Attributes\Seeder;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

#[Seeder(OrderStatusSeeder::class)]
class OrderTest extends TestCase
{
    use RefreshDatabase;

    // ...
}
```

<a name="available-assertions"></a>
## Available Assertions

Hypervel provides several database assertions for your [PHPUnit](https://phpunit.de) feature tests. We'll discuss each of these assertions below.

<a name="assert-database-count"></a>
#### assertDatabaseCount

Assert that a table in the database contains the given number of records:

```php
$this->assertDatabaseCount('users', 5);
```

You may also pass an array of tables and their expected record counts to assert the counts of several tables at once. Model class names may be used in place of table names:

```php
$this->assertDatabaseCount([
    'users' => 5,
    Post::class => 10,
]);
```

<a name="assert-database-empty"></a>
#### assertDatabaseEmpty

Assert that a table in the database contains no records:

```php
$this->assertDatabaseEmpty('users');
```

You may also pass an iterable of tables or models to assert that each is empty:

```php
$this->assertDatabaseEmpty(['users', 'orders']);
```

<a name="assert-database-has"></a>
#### assertDatabaseHas

Assert that a table in the database contains records matching the given key / value query constraints:

```php
$this->assertDatabaseHas('users', [
    'email' => 'sally@example.com',
]);
```

To assert that several records exist, pass a list of key / value constraints:

```php
$this->assertDatabaseHas('users', [
    ['email' => 'sally@example.com'],
    ['email' => 'jane@example.com'],
]);
```

<a name="assert-database-missing"></a>
#### assertDatabaseMissing

Assert that a table in the database does not contain records matching the given key / value query constraints:

```php
$this->assertDatabaseMissing('users', [
    'email' => 'sally@example.com',
]);
```

As with `assertDatabaseHas`, you may pass a list of key / value constraints to check several records.

<a name="cast-as-json"></a>
#### castAsJson

When asserting JSON column values, the `castAsJson` method converts a value using the selected database connection's query grammar. Pass the connection name as the second argument when asserting against a non-default connection:

```php
$this->assertDatabaseHas('settings', [
    'value' => $this->castAsJson(['dark_mode' => true], 'analytics'),
], 'analytics');
```

<a name="assert-deleted"></a>
#### assertSoftDeleted

The `assertSoftDeleted` method may be used to assert a given Eloquent model has been "soft deleted":

```php
$this->assertSoftDeleted($user);
```

You may pass an iterable of tables or models, or a list of key / value constraints, to assert that several records have been soft deleted.

<a name="assert-not-deleted"></a>
#### assertNotSoftDeleted

The `assertNotSoftDeleted` method may be used to assert a given Eloquent model hasn't been "soft deleted":

```php
$this->assertNotSoftDeleted($user);
```

This method also accepts an iterable of tables or models, or a list of key / value constraints.

<a name="assert-model-exists"></a>
#### assertModelExists

Assert that a given model or collection of models exist in the database:

```php
use App\Models\User;

$user = User::factory()->create();

$this->assertModelExists($user);
```

<a name="assert-model-missing"></a>
#### assertModelMissing

Assert that a given model or collection of models do not exist in the database:

```php
use App\Models\User;

$user = User::factory()->create();

$user->delete();

$this->assertModelMissing($user);
```

<a name="expects-database-query-count"></a>
#### expectsDatabaseQueryCount

The `expectsDatabaseQueryCount` method may be invoked at the beginning of your test to specify the total number of database queries that you expect to be run during the test. If the actual number of executed queries does not exactly match this expectation, the test will fail:

```php
$this->expectsDatabaseQueryCount(5);

// Test...
```
