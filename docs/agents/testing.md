# Testing Hypervel

## Running tests

**Run verification commands sequentially** — Never overlap formatting, static analysis or tests. Wait for each command to finish before starting another. A tool’s built-in parallelism, such as ParaTest workers, is fine.

Run from the repository root after `composer install`. Use Docker Compose for isolated services. Paths in the service rows are relative to `tests/Integration/`.

| Tests | Command |
| --- | --- |
| Full suite, including configured services such as Mailpit | `composer test:parallel` |
| Single class | `vendor/bin/phpunit --no-progress path/to/TestClass.php` |
| Testbench changes, always check package mode | `composer test:testbench` |
| `tests/PHPStan` | `composer test:phpstan` or `vendor/bin/phpunit -c phpunit.phpstan.xml.dist path/to/TestClass.php` |
| `Database`, `*/Database` | `bin/run-database-tests.sh all` for portable changes, or `bin/run-database-tests.sh --isolated pgsql` for one driver (`mysql`, `mariadb`, `pgsql`, `sqlite`) |
| `Redis`, `*/Redis`, Cache, Horizon, Queue, standalone `tests/Permission` | `bin/run-redis-tests.sh --isolated redis`, `valkey` or `cluster` |
| Engine, HttpServer, OpenTelemetry/Server, Saloon excluding Redis | `bin/run-server-tests.sh engine` |
| Reverb with Redis | `bin/run-server-tests.sh reverb` |
| Grpc with plaintext and TLS Go peers | `bin/run-server-tests.sh grpc` |
| Scout/Meilisearch, Scout/Typesense | `bin/run-server-tests.sh meilisearch` or `bin/run-server-tests.sh typesense` |
| Broadcasting with Mercure | `bin/run-server-tests.sh mercure` |
| [Ssh](../../tests/Integration/Ssh/Fixtures/README.md) | `bin/run-ssh-tests.sh` |
| [ClickHouse](../../tests/Integration/ClickHouse/Fixtures/README.md) | `bin/run-clickhouse-tests.sh single` or `cluster` for replication, failover and Kafka. Cluster needs the host Docker socket to restart nodes. |

Append ParaTest options to narrow a service run. Database `all` requires a match on every driver. For Redis, specify one suite and use `--option=value`, e.g. `bin/run-redis-tests.sh --isolated redis tests/Integration/Cache --filter=RedisCacheLockTest`. Cluster runs serially and limits `tests/Integration/Redis` to supported files.

For a configured host, omit `--isolated` for one database driver or use `bin/run-redis-tests.sh standalone` or `cluster`. Redis tests flush data. Use disposable databases and size `REDIS_TEST_DB_MIN` through `REDIS_TEST_DB_MAX` for the ParaTest worker count (CPU count by default, override with `-p`). To launch host fixtures manually, use `bin/start-test-servers.sh` with `engine`, `reverb` or `grpc`.

The runner owns `TEST_TOKEN`. Tests that exercise token-dependent behavior must restore every environment source they change or use an isolated subprocess.

## Writing Tests

These rules apply to all tests — new tests for framework work and ported tests alike.

### Avoid overengineered tests

Test supported public behavior, meaningful branches, verified regressions, and realistic coroutine or worker-lifetime failures. Check existing coverage first. Avoid duplicate tests and assertions that merely restate the implementation. Preserve every applicable upstream test under [Handling failing tests](../../AGENTS.md#handling-failing-tests). Do not add production APIs, branches, or defensive machinery solely to make speculative states testable. Do not require invariants to survive deliberate framework escape hatches unless the public contract promises that behavior.

### Exceptions in tests

In any test, PHPUnit assertion failures, skips, and incomplete markers extend `AssertionFailedError`, which extends `RuntimeException`; a catch must not swallow one and let the test pass. An exception test must fail unless its intended behavior and exception path occurred. Before rewriting an existing or ported exception test, demonstrate a concrete violation; a broad catch alone is not a defect. When writing a new test that controls the exception, prefer prebuilding it and asserting its identity after the catch.

### Directory layout

All tests live in `tests/{PackageName}/` (PascalCase). Tests that require external services go in `tests/Integration/{PackageName}/` — see Integration tests below. When only some integration tests for a package require one service, group them in `tests/Integration/{PackageName}/{ServiceName}/`. When every integration test for the package requires that service, keep them directly in the package directory.

Use these paths for service-specific test directories under `tests/Integration/{PackageName}/`. CI discovers them automatically.

| Path | Runs on |
| --- | --- |
| `Database/*Test.php` | MySQL, MariaDB, PostgreSQL, and SQLite |
| `Database/{MySql\|MariaDb\|Postgres\|Sqlite}/` | The matching database |
| `Redis/` | Redis, Valkey, and Redis Cluster |

Put a concrete test class shared by multiple databases directly in `Database/`. CI runs it against every supported database. Use `#[RequiresDatabase(...)]` on the class or individual methods when only some drivers apply. Handle minor driver differences, such as file-backed SQLite setup or driver-specific assertions, inline or in a shared helper instead of splitting shared tests across per-driver subclasses. Use a driver directory for a class specific to one database.

### Base classes

**Never extend `PHPUnit\Framework\TestCase` directly.** Always use one of these:

| Class | Use When |
|-------|----------|
| `Hypervel\Tests\TestCase` | Unit tests, mocks only, no container needed. Tests that only need an isolated scratch directory stay here — use `ParallelTesting::tempDir()` (see Temp directories below). |
| `Hypervel\Testbench\TestCase` | Integration tests (needs container for facades, config, DB, etc.) **or any test that needs a full app skeleton / writes through `BASE_PATH`** — testbench clones a disposable runtime skeleton per run and exposes its path via `BASE_PATH` (and `TESTBENCH_BASE_PATH` for subprocesses), deleted on shutdown. Committed source is never mutated. |
| `PHPStan\Testing\RuleTestCase` | PHPStan rule tests in `tests/PHPStan`. |
| `PHPStan\Testing\TypeInferenceTestCase` | PHPStan type-inference tests in `tests/PHPStan`. |
| `PHPStan\Testing\PHPStanTestCase` | PHPStan tests in `tests/PHPStan` that need PHPStan's service container. |

Always call `parent::setUp()` in your setUp method.

### Configuration

Put application environment configuration in `defineEnvironment()` or a `#[DefineEnvironment]` method. Do not mutate application config in `setUp()`, because providers or resolved services may already have consumed it.

Within test methods, use `config()` directly to read or mutate configuration values. Do not use no-argument `config()` as a dependency source; resolve the `Repository` contract from the container when constructing a test subject manually.

### Test support files

All **standalone** test support files — PHP classes, non-class PHP files, and non-PHP files (JSON, SQL, images, templates, etc.) — go in a single **`Fixtures/`** directory (capital F). PHP classes in `Fixtures/` are PSR-4 autoloaded like any other test file.

Put independently reusable fixture classes and enums in separate PSR-4 files. Keep single-test helpers inline; never share inline helpers between test files. Keep Integration-only fixtures under Integration, and share fixtures across unit and Integration tests only when it makes the tests clearer. Preserve combined files when their structure is itself part of what is being tested.

### Helper class namespacing

Tests often define helper classes (models, stubs) with generic names like `User`, `Post`, or `Comment`. When multiple test files use the same namespace and define classes with the same name, PHP throws "Cannot redeclare class" errors.

**Use test-specific namespaces only for collision-prone helper classes**.

```php
// WRONG - shared namespace causes conflicts for generic helper names
namespace Hypervel\Tests\Integration\Database;

class EloquentDeleteTest extends DatabaseTestCase { ... }
class Comment extends Model {}  // Conflicts with Comment in other files!

// CORRECT - test-specific namespace isolates generic helper names
namespace Hypervel\Tests\Integration\Database\EloquentDeleteTest;

class EloquentDeleteTest extends DatabaseTestCase { ... }
class Comment extends Model {}  // No conflict - different namespace
```

Use this when helper classes have generic names likely to appear in other test files. Do not add extra namespaces for helper classes whose names already include the tested feature or package context, such as `FailingHorizonInstallCommand` or `MissingProviderTelescopeInstallCommand`.

When a test-specific namespace is needed, the namespace includes the test class name as the final segment. This means:
- Each affected test file has its own namespace
- Generic helper classes can use simple names (`Comment`, `Post`, `User`)
- No `$table` properties needed (Eloquent derives `comments` from `Comment`)
- No explicit foreign keys needed (Eloquent derives `user_id` from `User`)

PHPUnit loads test files directly (not via autoloading), so the namespace doesn't need to match the directory structure.

### Temp directories for file I/O

Tests that write files to disk must never write to the committed `tests/` directory. For tests needing a full app skeleton, `Testbench\TestCase` handles this automatically (see the [testbench entry in the repository layout](../../AGENTS.md#repository-layout-and-commands)). For any test that only needs an isolated scratch directory, use `ParallelTesting::tempDir('TestName')` — store it as a property, delete any leftover copy and create it fresh in `setUp`, then delete it again via `Filesystem::deleteDirectory()` in `tearDown`. Use `sys_get_temp_dir()` directly only when the system temporary path itself is the behavior under test. See `FoundationViteTest` or `OptionTest` for the pattern.

The Testbench skeleton clone is shared for the whole worker, so tests that write under `BASE_PATH` must restore or delete the exact files they touch in `tearDown()`. For `.env` files, prefer `useEnvironmentPath()` with an isolated `ParallelTesting::tempDir()` directory.

### Coroutine support

Tests using Hypervel's base classes run inside coroutines by default. The `RunTestsInCoroutine` trait is on both base test cases (`Hypervel\Tests\TestCase` and `Hypervel\Foundation\Testing\TestCase` / Testbench), so each test method automatically runs in a fresh coroutine. Context is destroyed when the coroutine ends — no manual cleanup needed.

**Never add `use RunTestsInCoroutine;` to individual test classes.** It's inherited from the base class. If you encounter a test extending raw `PHPUnit\Framework\TestCase`, change it to extend `Hypervel\Tests\TestCase` instead.

**Opting out of coroutines:** Set `protected bool $runTestsInCoroutine = false;` on the test class. This is needed when:
- Tests call `run()` directly to create their own coroutines (e.g., pool management tests, parallel HTTP tests)
- Tests explicitly verify non-coroutine → coroutine transitions

**PHPUnit constraint:** `setUp()` and `tearDown()` run outside the test method's coroutine (PHPUnit 13's `runBare()` is `final`). For DB operations in setUp/tearDown, Foundation TestCase provides `runInCoroutine()` which creates temporary coroutines and bridges transaction state via `preserveTransactionContext()`.

**Optional hooks** for code that must run inside the test's coroutine:
- `setUpInCoroutine()` — runs inside the coroutine before the test method
- `tearDownInCoroutine()` — runs inside the coroutine after the test method

These are primarily useful for DB operations or external service setup that needs coroutine context. Most ported Laravel tests won't need them.

### Testing coroutine state isolation

To prove state is per-coroutine (not shared on a worker-lifetime singleton), spawn concurrent coroutines via `parallel()` from `Hypervel\Coroutine` and `usleep()` between mutation and read — the sleep forces the runtime to interleave them; without it tasks may complete sequentially and the leak won't reproduce.

```php
use function Hypervel\Coroutine\parallel;

[$a, $b] = parallel([
    function () use ($service) { $service->set('A'); usleep(5000); return $service->get(); },
    function () use ($service) { $service->set('B'); usleep(5000); return $service->get(); },
]);
```

Examples: `tests/Inertia/CoroutineIsolationTest.php`, `tests/Container/CoroutineSafetyTest.php`. Name new tests `CoroutineIsolationTest` / `CoroutineSafetyTest` for discoverability.

### Request context in tests

`request()` resolves from `RequestContext` — when no request exists in context (tests that don't make HTTP requests), each `request()` call creates a throwaway fallback instance. This means `request()->merge()` has no effect on subsequent `request()` calls. Replace `request()->merge(['key' => 'value'])` with `RequestContext::set(Request::create('/?key=value'))` to seed a stable request in context.

Seed application requests with `RequestContext::set()`; replacing the `'request'` binding with `instance()` bypasses coroutine-local behavior.

### Static state and test cleanup

`AfterEachTestSubscriber` handles framework-global cleanup between tests. It calls `flushState()` on framework classes that hold static state, and resets the container itself — `Container::flushState()` + `setInstance(null)` — plus `CoroutineContext::flush()`, with each test in a fresh coroutine. So container singleton/auto-singleton instance state and coroutine context don't leak between tests; only `static`/process-global state and live external resources need package cleanup, not mutable state on a container-cached instance. Do not duplicate framework-static resets in `tearDown()`; `AfterEachTestSubscriber` is their one authoritative registry. Tests still own resources they create, such as child coroutines, subscribers, processes, sockets, and temporary files, and must close or join them through exception-safe cleanup.

Tests that create a `Swoole\Table` pass it to `trackSwooleTable()` from `InteractsWithSwooleTables`; otherwise its memory stays allocated until the PHPUnit worker exits.

When writing or porting source classes that use static properties for caching (e.g., `$booted`, `$globalScopes`, resolved config values, compiled formats):
1. Add a `public static function flushState(): void` method that resets the static properties to their initial values
2. Check whether the subscriber (`src/testing/src/PHPUnit/AfterEachTestSubscriber.php`) should call it — if the cached state could leak between tests and cause failures, add the call

Framework-owned classes go in `AfterEachTestSubscriber`. Use `callIfLoaded()` when changing the state requires loading the listed class. If a wrapper resets another class that can be used independently, cover that path too. For example, when `Avatar` is loaded and `Telescope` is not, reset `Avatar` directly.

If the state can change while the listed class is unloaded, run the reset even when the test never loaded that class. For example, `DumpWatcher` resets `VarDumper`'s global handler, which other code can set. If the reset method belongs to an optional package, use `callIfExists()` so cleanup runs whenever that package is installed. Keep first-party optional package resets grouped at the bottom of the subscriber.

Third-party packages, private packages, and applications should register cleanup for process-local state that survives application teardown through `extra.hypervel.test-state` and a `TestState` registrar instead of hardcoding their classes into the framework subscriber. These callbacks run after the test application is destroyed, so they must not resolve container services; external resources remain owned by their test traits.

Do not add `Hypervel\Testing\PHPUnit\AfterEachTestCleanup` itself to `AfterEachTestSubscriber`. Its callbacks are suite-level registrations that must persist for the PHPUnit worker lifetime.

Place `flushState()` at the end of the class. The only exception is when the class has trailing magic dispatch/lifecycle methods (`__call`, `__callStatic`, `__get`, `__set`, `__isset`, `__unset`, `__destruct`) at the end; in that case, place `flushState()` immediately before that trailing magic-method block. `__invoke()` is not a placement anchor.

Leave `flushState()` unmarked. PHPStan recognizes this cleanup hook by name.

When the property's initial value and `flushState()`'s reset value share a literal (a number, string, class name, etc.), extract it to a `DEFAULT_*` class constant and reference it from both sides — this prevents drift if the default ever changes. Make the constant `public` only if tests or external callers reference it; otherwise `protected`. Nullable lazy caches and callback slots are exempt: `null` there is the structural "not yet computed" sentinel required by the `??=` pattern, not a configurable default — initialize and reset with a literal `null`, no constant.

```php
public const DEFAULT_TRUNCATE_AT = 120;

public static false|int $truncateAt = self::DEFAULT_TRUNCATE_AT;

public static function flushState(): void
{
    static::$truncateAt = self::DEFAULT_TRUNCATE_AT;
}
```

### Per-package base test cases

When most test classes in a package share setup such as `getPackageProviders()`, `defineEnvironment()`, container mocks or fixtures, put it in an abstract `TestCase` in the package's test namespace. Extract nontrivial shared helpers when doing so makes the tests easier to understand and maintain. Keep test-specific setup and behavior visible in the tests that need it.

Use descriptive names for specialized bases or bases shared across packages where the name clarifies their purpose, such as `DatabaseTestCase` or `RedisCacheTestCase`.

Do not create a package-specific base solely for coroutine support. The framework base classes already provide it.

### Test doubles

**Test through supported boundaries.** Use real objects by default. Fake or double the dependency that controls the effect or failure. Do not open production code, add mirror interfaces or bypass `final` for tests. Double runs the real implementation of a `final` method even when it accepts a stub.

Use Double for test doubles in new tests. When porting, convert direct Mockery mocks and spies to Double regardless of the upstream library; keep upstream PHPUnit doubles. Retain Mockery where required to use or test framework APIs backed by it, such as `$this->mock()`, facade expectations and `Sanctum::actingAs()`. Add `JMac\Testing\Integrations\PHPUnit\VerifiesDoubles` to each test class using Double; it owns verification and cleanup.

Double is lenient by default. Use `expects('method')->never()` to forbid a call, or `unused()` after exercising the code to assert no calls occurred. `allows()->with(...)` neither requires a matching call nor rejects other arguments. `expects()->with(...)` requires the call and rejects unmatched arguments for that method. Use `strict()` unless the test deliberately ignores unrelated calls; this applies equally to tests ported from upstream. For an intentionally lenient double, use `@phpstan-ignore hypervel.implicitDoubleMode (reason)` for the factory call.

If a target defines a Double control method, such as the container’s `instance()`, use `$double = Double::for($target, override: true)->strict()` and pass `$double->instance()` to the caller.

`with()` compares objects, including doubles, using `==`. Use `Argument::same($object)` when the exact instance matters or to preserve Mockery’s default identity check.

Keep matcher predicates free of side effects, including assertions. Use `Argument::capture()` to save an argument or `resolves()` to record a matched call.

Do not overlap `allows()` stubs with `expects()` constraints when enforcing maximum call counts or `never()`; a matching stub can absorb those calls regardless of registration order.

#### Mockery

Where Mockery is required by a framework integration, import it as `m`.

Framework base test cases own Mockery verification in `tearDown()` so unmet
expectations are attributed to the test that created them. The global
`AfterEachTestSubscriber` remains a fallback for tests using another base case
and always resets framework state even when Mockery verification fails. Tests
must not add their own `Mockery::close()` calls.

### Replacing native functions

Prefer an injected collaborator. When a test must replace a native function by declaring it in the source namespace, such as in a child-process fixture, run `composer sync:native-functions` to exclude the name from imports, then remove each `use function` import or leading backslash for that name in the replacement's namespace. The sync reports each one as a bypassed replacement, because `composer lint:fix` never removes them; until they are gone, the replacement never runs. The exclusion applies to every call of that function in the repository, so never add one for a function the compiler optimizes, such as `count()`, `strlen()` or `function_exists()`. See `bin/native-functions/README.md`.

### Stricter typing

Hypervel uses stricter types than Laravel. Laravel-trained habits produce incomplete test mocks that loose typing silently accepts — Hypervel's types reject them. This applies to new tests and ported tests alike.

**Model properties require type declarations:**
```php
// Laravel
protected $table = 'users';
protected $perPage = 25;
public $timestamps = false;

// Hypervel
protected ?string $table = 'users';
protected int $perPage = 25;
public bool $timestamps = false;
```

**Mock return types must match:**
```php
// Use the native type required by the consumer.
$connection = Double::for(PDO::class)->strict();
$query = Double::for(QueryBuilder::class)->strict();
```

**Fluent return values:**

Double's type-based defaults return the double itself for non-nullable `self`, `static`, or declaring-class return types, and `null` for nullable types. These defaults apply to configured calls without an explicit return and unconfigured calls in lenient mode; unconfigured passthru calls run the real method.

**Mocking methods with `static` return type:**

Methods like `newInstance()` have `static` return type, meaning they must return the same class (or subclass) as the object they're called on. Doubles are generated subclasses, so returning the parent class fails:

```php
// Returning the parent class violates the generated subclass's static return type.
$this->related = Double::for(MyModel::class)->strict();
$this->related->expects('newInstance')->returns(new MyModel);

// Initialize real model behavior and intentionally return the double itself.
$this->related = Double::for(new MyModel)->passthru();
$this->related->expects('newInstance');

// Test attributes on the double itself (passthru keeps real Model behavior)
$result = $relation->getResults();
$this->assertSame('john', $result->username);
```

**When distinct instances are required:**

If a test needs to verify distinct instances (e.g., `makeMany()` returns different objects), use a concrete test stub instead of mocks:

```php
class EloquentHasManyRelatedStub extends Model
{
    public static bool $saveCalled = false;

    public function save(bool $touch = true): void
    {
        static::$saveCalled = true;
    }
}

// Test verifies real behavior, not mock expectations
$this->assertNotSame($instances[0], $instances[1]);
$this->assertFalse(EloquentHasManyRelatedStub::$saveCalled);
```

### When tests expose source code type errors

If a test fails with a type error, the source code type may be wrong — not the test. Types should be **correct**, not just strict. A narrow type that doesn't cover all valid cases is incorrect.

**How to identify:**
- Test returns/passes a type that the source code should accept but doesn't
- The type is a parent class of what's currently declared (e.g., `Support\Collection` vs `Eloquent\Collection`)

**How to fix:**
1. Identify all valid types the method can accept/return
2. Use the common base type that covers all cases without being unnecessarily loose
3. Fix the source code, not the test

**Example:** A method returns `Eloquent\Collection` normally, but an `afterQuery` callback can return `Support\Collection`. Since `Eloquent\Collection` extends `Support\Collection`, the correct return type is `Support\Collection` — it covers both cases precisely.

**Wrong approach:** Removing types, using `mixed`, or modifying tests to avoid the type check. These hide the real issue.

### Docblocks and types

- Add `declare(strict_types=1);` at the top of every file
- Add `: void` return types to test methods. This keeps tests consistent with the repo's full-typing rule.
- **Use PHPUnit attributes instead of docblock annotations** — prefer `#[DataProvider('...')]`, `#[Depends('...')]`, etc. over their `@dataProvider`/`@depends` docblock equivalents. Do **not** add `@internal`/`@coversNothing` docblocks or `#[CoversNothing]`/`#[CoversClass(…)]` attributes.

### Integration tests

Tests requiring separately configured services or public APIs go in `tests/Integration/{PackageName}/`. Self-contained loopback server fixtures may stay in `tests/{PackageName}/` if they need no external setup and use automatically assigned ports, bounded waits, unconditional cleanup, and parallel isolation.

**Optimize integration tests for parallel testing** — ParaTest runs tests concurrently. Use `RefreshDatabase` by default and `DatabaseTruncation` when transaction depth zero is required; reserve `DatabaseMigrations` for migration behavior or a genuinely fresh migrated schema/baseline. Set up only the tables and services each test needs. Keep database cases in one data-provider test when splitting them would make schema setup compete. Load the full schema only when testing migrations or schema parity; do not hide avoidable slowness with longer timeouts.

For service suites outside the directory conventions above, register new directories in the matching workflow, runner or named PHPUnit suite. The service trait handles isolation and skips.

#### External service test traits

Integration tests that use an external service, directly or through the code under test, must use the trait listed for it under [External Service Tests](../../src/docs/testing.md#external-service-tests).

These traits are required for external-service tests to work under ParaTest. Parallel workers share external services unless the trait isolates them. Tests that bypass the trait will leak state across workers and fail depending on timing.

The traits handle service-specific setup and cleanup. For example, `InteractsWithRedis` assigns each ParaTest worker its own Redis database and flushes it before and after each test. Redis Cluster only supports database zero, so Cluster suites run serially and flush that database between tests. Both approaches isolate the test keyspace without changing the Redis behavior being tested.

If a service is not configured, the trait skips the test before connecting. If the service is configured but unreachable or misconfigured, the test fails.

If the service has no trait yet, create one following this pattern and add it to [External Service Tests](../../src/docs/testing.md#external-service-tests).

#### phpunit.xml.dist

`tests/Integration/` is **not** excluded from `phpunit.xml.dist`. The skip traits handle graceful skipping when service env vars are not configured. When services are explicitly enabled (CI or local with `.env`), the tests run normally.

#### GH workflows

Check `.github/workflows/` to determine which workflow runs the affected integration tests.

When adding integration tests that need a new service, either add them to an existing workflow or create a new one. The workflow must start the service and set the appropriate env vars.

#### Environment files

Add env vars for new integration tests to **both**:
- **`.env.example`** — commented out, as reference for what's available
- **`.env`** — with sensible local defaults so developers can uncomment and run locally

See the existing entries for database, Redis, Meilisearch, and Typesense as examples.
