# Porting upstream packages and updates

## Porting Packages

### Policy

Apply [Hypervel's design principles](../../AGENTS.md#background) and [code conventions](code-conventions.md#code-conventions) to every port. Adapt relevant capabilities, fixes and tests.

Before adding a missing upstream API or test, check Hypervel's source, tests and exclusions. Look for an error naming its replacement and check `git log -S` for a deliberate removal. Never restore it for parity.

Check each port for the following adaptations.

- Modernizing PHP types, including native parameter, return, property, and class-constant types, plus other appropriate PHP 8.5+ features, strict types, and strict comparisons
- Applying the class-import convention, including its exceptions
- Apply the one-form-per-setting convention to competing forms. Keep the better form and reject the other with an error naming the replacement.
- Converting direct Mockery test doubles to Double under [Test doubles](testing.md#test-doubles)
- Applying Hypervel's immutable date conventions to Laravel date construction and modifiers
- Converting container array access (`$app['events']`) and dynamic service-property access (`$app->events`) in ported code to named container methods, and applying the [Configuration rules](code-conventions.md#configuration) to ported config and its consumers
- Formatting JavaScript, TypeScript, Vue and frontend CSS sources with the repository's Vite+ formatter configuration
- For ported Laravel packages: making them coroutine-safe, adding Swoole performance enhancements (e.g., static property caching), making them pass PHPStan
- Not porting upstream framework-specific integrations that only make sense in the source framework (for example packages, drivers) unless Hypervel intentionally has an equivalent surface
- Not porting upstream mechanisms that do not make sense in Hypervel's stateful Swoole architecture (for example Laravel's deferred service provider machinery, where the upstream optimization only matters in a per-request bootstrap model)
- Omit deprecated upstream APIs and compatibility shims. Move any needed behavior to the right Hypervel API. A dependency deprecation alone does not make the upstream feature obsolete.
- Do not retain dead branches or redundant guards for upstream parity. Verify they are unnecessary in supported Hypervel use from native types, real callers and framework guarantees. Check sibling occurrences independently; existing implementations and tests of unsupported states do not justify keeping them.
- General performance improvements — reach consensus on the expected benefit, correctness, and complexity tradeoffs through a second-opinion loop with your peer agent before implementing.
- Redesigning internals for Hypervel's persistent runtime where beneficial. Reach peer consensus on structural redesigns. In redesigned components, let ownership, lifetimes, and call flow determine structure and member order.

Trace real consumers before changing a contract. Preserve needed capabilities, including useful extension points. Internal calls between methods do not promise that overriding one will change the other. Never silently bypass a supported override. Explain its replacement and make an invalid override fail.

When an upstream offers another way to do the same job, compare capabilities, agent usability, coroutine safety and measured cost. Resolve doubts with focused tests or prototypes. Reach peer consensus on public contract changes. Follow [When to Stop and Report](../../AGENTS.md#when-to-stop-and-report) for owner decisions.

Most packages track Laravel first-party or third-party upstreams such as Spatie. Much of the low-level Swoole infrastructure originated in Hyperf. Some packages are Hypervel-specific.

### Global upstream exclusions

Owner-approved exclusions that apply across packages.

- Laravel Boost and package-provided Boost resources, including skills and guidelines.
- Pest integration, including generator options and stubs, test-runner selection and Testbench helpers.
- Upstream branches, tests and documentation that apply only when PHP runs on native Windows.

### Source workflow

#### 1. Package skeleton

If the Hypervel version of the package doesn't exist yet, create the skeleton using an existing package as a template:
- **Porting a Laravel first-party package:** Use the `cache` package as reference
- **Porting a Hyperf package:** Use the `websocket-server` package as reference
- **Porting a Laravel-ecosystem third-party package:** Use the `permission` package as a reference

Read the reference package's `composer.json`, `LICENSE.md`, and `README.md` and create equivalents for the new package. Every package must be wired in both places: its own `src/{package}/composer.json` for the subtree split, and the root `composer.json` for monorepo development. Update autoloading, `replace`, and Hypervel provider discovery metadata as needed, and add root dependencies with `composer require` — see [Providers and Listeners](runtime.md#providers-and-listeners) for where providers should be registered. Create `README.md` using the [Package READMEs](../../AGENTS.md#package-readmes) format.

#### 2. Port the source

Use `cp` to copy files you port. Read each copy in full, update namespaces and apply the [porting policy](#policy). For Hyperf ports, follow `docs/agents/porting-hyperf.md`.

#### 3. Update consumers

Search **both `src/` and `tests/`** for any `use` statements or references to the old namespace (e.g., `Illuminate\Database\`) and update them to the new Hypervel namespace. Verify zero remaining references before proceeding.

#### 4. Run phpstan

After porting is complete, run phpstan on the newly ported package and fix errors. Investigate each error properly — don't reach for ignores without thinking it through. See [Static Analysis](code-conventions.md#static-analysis).

#### 5. Complete verification

Follow [Verification](../../AGENTS.md#verification) and [Handling failing tests](../../AGENTS.md#handling-failing-tests).

### Porting rules

- Preserve license notices and attribution.
- Use Hypervel names for framework-owned identifiers. Keep names required by external protocols and integrations.
- **Don't copy Laravel/Hyperf-specific framework details just to stay 1:1** — preserve relevant capabilities while translating upstream-specific packages, providers, bootstrap mechanisms, and architecture to Hypervel equivalents. If no equivalent exists, reach consensus on the appropriate adaptation through a second-opinion loop with your peer agent before implementing.

### Test porting workflow

Follow the same cp-then-edit process as source files. This workflow applies to both Hyperf and Laravel test porting. Laravel-specific conversions are covered in Porting Laravel Tests below; Hyperf-specific conversions (namespaces, license headers, container and error-handler mocking, NonCoroutine tests) are covered in `docs/agents/porting-hyperf.md`.

Follow the [test layout](testing.md#directory-layout) and [coverage rules](../../AGENTS.md#handling-failing-tests).

#### 1. Audit source tests

List all test files in the source package's `tests/` directory. For Laravel packages, also check `tests/Integration/{PackageName}/` — that's where Laravel puts its integration tests for each package. Note what each file covers.

#### 2. Audit existing Hypervel tests (if any)

Read the existing Hypervel tests and identify which behaviors they cover.

#### 3. Create the todo list

One entry per test file. Note the strategy:
- **Copy and update** — no existing Hypervel test for this
- **Merge** — Merge upstream tests into the existing Hypervel test file, preserving distinct Hypervel-specific coverage
- **Integration** — needs external service, goes in `tests/Integration/{PackageName}/`
- **Investigate** — exposes functionality Hypervel may not support, an unsupported feature, or an architectural difference. Reach consensus through a second-opinion loop with your peer agent on what the test covers, whether Hypervel should support it, and the appropriate fix or justified exclusion.

#### 4. Port test files one at a time

**For newly copied files (copy and update):**
1. Copy the file using `cp` to the correct location
2. Read the ENTIRE copied file to understand context
3. Update namespaces, base class, imports, types, docblocks, etc.

**For merged files:**
1. Read BOTH the source file AND the existing Hypervel file
2. Merge source tests into the Hypervel file, preserving distinct Hypervel-specific coverage
3. Update namespaces, types, docblocks, etc.

**For stub/helper files:** Copy `Stub/` directory files the same way.

#### 5. Complete verification

After porting the tests, follow [Verification](../../AGENTS.md#verification) and [Handling failing tests](../../AGENTS.md#handling-failing-tests). If a failure exposes a source bug or missing behavior in a supported API, follow [Framework bug fixes](../../AGENTS.md#framework-bug-fixes). If support is unclear, reach agreement with your peer before proceeding.

## Porting Laravel Tests

Apply the general rules from [Writing Tests](testing.md#writing-tests), especially [Base classes](testing.md#base-classes), [Helper class namespacing](testing.md#helper-class-namespacing), [Test doubles](testing.md#test-doubles), [Stricter typing](testing.md#stricter-typing), [When tests expose source code type errors](testing.md#when-tests-expose-source-code-type-errors), [Docblocks and types](testing.md#docblocks-and-types) and [Handling failing tests](../../AGENTS.md#handling-failing-tests). Laravel's loose typing and shared test namespaces can hide problems that Hypervel exposes. The subsections below cover what is specific to Laravel ports.

### Namespace changes

- Change `Illuminate\Tests\{Package}` to `Hypervel\Tests\{Package}`
- Change all `Illuminate\` source imports to `Hypervel\`

If Laravel's namespace includes the test class name, keep it. Stripping it causes "Cannot redeclare class" errors.

### Missing dependencies

Some test files reference classes defined in other test files. Laravel gets away with this due to test suite load order. Make tests self-contained by defining required classes locally.

### Workbench fixtures from upstream packages

Laravel packages sometimes ship a `workbench/` directory with controllers, models, middleware, and a `routes/web.php`. Hypervel's testbench workbench is shared across every package's tests, so port these into the package-scoped pattern:

- **Controllers, models, middleware** → `tests/{Package}/Fixtures/...`, namespace `Hypervel\Tests\{Package}\Fixtures\...`.
- **Routes** → `tests/{Package}/Fixtures/routes.php`. Load only from tests that need them (test setUp, or a small bootstrap script for CLI subprocesses). Never always-load.

Update upstream test imports to point at the new Fixtures namespace.

### Approved unsupported features

Tests for these features should be **removed** (not commented out) without asking — they will never be supported:

- **Built-in database drivers:** SQL Server, MongoDB, DynamoDB are not provided. Hypervel ships MySQL, MariaDB, PostgreSQL, and SQLite drivers.
- **Cache drivers:** Memcached, APC / APCu, DynamoDB, MongoDB
- **Dynamic connections:** `DB::build()`, `DB::connectUsing()` — incompatible with Swoole connection pooling
- **Container access:** ArrayAccess and dynamic service properties
