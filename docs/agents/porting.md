# Porting upstream packages and updates

## Porting Packages

### Policy

Treat upstream implementations as references. Adopt capabilities, fixes and optimizations that improve Hypervel and align with its [design principles](../../AGENTS.md#background). Choose the best design for Hypervel independently of how upstream implements it.

In the review request, list every upstream change you declined and explain why, even if you declined the entire update. Reviewers must independently check the upstream changes for omissions and challenge the reasoning for each decline against Hypervel’s design principles.

Before adding a missing upstream API or test, check Hypervel's source, tests and exclusions. Look for an error naming its replacement and check `git log -S` for a deliberate removal. Never restore it for parity.

Omit upstream-only integrations, deprecated APIs and compatibility shims. A deprecated dependency alone does not make the capability obsolete.

Prefer open protocols and self-hostable services. Leave drivers for proprietary SaaS-only products to third-party packages unless broad demand and a clear integration benefit justify ongoing maintenance and testing.

Trace real consumers before changing a contract. Preserve needed capabilities, including useful extension points. Internal calls between methods do not promise that overriding one will change the other. Never silently bypass a supported override. Explain its replacement and make an invalid override fail.

Resolve doubts with focused tests or prototypes. Before implementation, reach peer consensus on public contract changes, structural redesigns and performance improvements, including the expected benefit, correctness and complexity. Follow [When to Stop and Report](../../AGENTS.md#when-to-stop-and-report) for owner decisions.

### Global upstream exclusions

Owner-approved exclusions that apply across packages.

- Laravel Boost and package-provided Boost resources, including skills and guidelines.
- Pest integration, including generator options and stubs, test-runner selection and Testbench helpers.
- Upstream branches, tests and documentation that apply only when PHP runs on native Windows.

### Source workflow

#### 1. Package skeleton

For new packages, see `cache` (Laravel), `websocket-server` (Hyperf) or `permission` (third party) for package metadata, licensing and [README layout](../../AGENTS.md#package-readmes).

Check both `src/{package}/composer.json` for the published package and the root `composer.json` for local development. Update autoloading, `replace` and [provider discovery](runtime.md#provider-registration) as needed. Add root dependencies with `composer require`.

#### 2. Implement the behavior

- If an adopted capability has no Hypervel equivalent, agree on the design with your peer first.
- Check upstream registration and boot code for behavior outside the main implementation. For Hyperf, inspect `ConfigProvider` and `BootApplication` listeners.
- Hyperf’s `make()` bypasses its shared instance cache. Hypervel’s `make()` can share the result across requests. Check [who owns the state](runtime.md#choosing-a-resolution-strategy) before choosing a lifetime.
- Preserve license notices and attribution. Omit Hyperf’s standard file banner and keep its copyright and license notices in the package’s `LICENSE.md`.
- Use Hypervel names for framework-owned identifiers. Keep names required by external protocols and integrations. Check `src/` and `tests/` for stale upstream references.
- Format JavaScript, TypeScript, Vue and frontend CSS with the repository’s Vite+ configuration.

### Test porting workflow

1. Compare the upstream package’s tests with Hypervel’s coverage. For Laravel, include `tests/Integration/{PackageName}/`.
2. Exercise each applicable upstream test through Hypervel’s API. Preserve every applicable case and assertion, including distinct Hypervel coverage. Follow the [coverage and exclusion rules](../../AGENTS.md#handling-failing-tests).
3. Check for setup or helpers supplied by other test files. Keep tests independent using [test support files](testing.md#test-support-files). Run non-coroutine cases such as Hyperf’s `NonCoroutine` group in a separate class with `$runTestsInCoroutine = false`.

## Porting Laravel Tests

### Workbench fixtures from upstream packages

Hypervel shares its workbench across packages. Put package-specific controllers, models, middleware and `routes.php` in `tests/{Package}/Fixtures/`. Load routes only in the tests or CLI subprocesses that need them.

### Approved unsupported features

Remove tests specific to these unsupported features without further approval.

- **Built-in database drivers:** SQL Server, MongoDB, DynamoDB are not provided. Hypervel ships MySQL, MariaDB, PostgreSQL, and SQLite drivers.
- **Cache drivers:** Memcached, APC / APCu, DynamoDB, MongoDB, `storage`, `failover`
- **Dynamic connections:** `DB::build()`, `DB::connectUsing()` — incompatible with Swoole connection pooling
- **Container access:** ArrayAccess and dynamic service properties
