# Source Implementation Gaps

## Release preparation

- After December 17, 2026 (08:39:52 UTC), remove the cooldown exceptions for the patched Symfony `8.1.15 || 8.2.2` releases from the root, `skeletons/hypervel`, and `dogfood/{ai,mcp,modules,testbench-package}` `composer.json` manifests. Keep the `~8.1.15 || ^8.2.2` minimums.

- After December 17, 2026 (17:35:20 UTC), remove the cooldown exception for `nette/php-generator` `4.2.5` from the root `composer.json` manifest. Keep the `^4.2.5` minimums in the root and `src/sdk-generator` manifests.

- Replace `psy/psysh` `dev-main` in the root and `src/tinker` manifests with the first stable release containing PsySH #951–#954 and #972. The latest stable release, v0.12.24, predates those changes.

- Remove the `rybakit/msgpack` `>=0.12` conflict from the root and `src/broadcasting` manifests once `ably/ably-php` and `ably/pubsub-server` support `rybakit/msgpack` 0.12 ([ably/ably-php#239](https://github.com/ably/ably-php/issues/239)).

## Authentication

- Create hypervel/react-starter-kit. Include the standard skeleton pieces that currently only exist as follow-ups: a `composer dev` script for running the Hypervel development server and frontend asset watcher together, plus explicit Hypervel Vite refresh paths instead of the Laravel plugin's `refresh: true` shortcut.

## Framework-wide

- After all performance PRs merge, audit coroutine cancellation across the framework on `0.4`. Check for cancellation raised during error reporting or logging, masked by cleanup failures, or lost when a callback wraps the exception. Verify that cancellation stops retries, fallbacks, normal lifecycle events and termination. Required cleanup must still release owned resources and return pooled connections. Reproduce each defect on a supported path and add focused regression coverage.

- Align PHPDoc type ordering with native PHP types: keep the declared order and put `null` last. Apply the formatter change across the framework, regenerate affected facade docblocks, and verify that both the formatter and facade checks pass. [PHP CS Fixer #9895](https://github.com/PHP-CS-Fixer/PHP-CS-Fixer/pull/9895) fixes formatting of static methods with nullable intersection return types. Remove the Tenancy facade’s formatter exception once the installed release includes that fix.

## Swoole

- Once a Swoole release includes [swoole-src #6549](https://github.com/swoole/swoole-src/pull/6549), require that release and turn on `enable_error_handler_isolation` before the coroutine scheduler starts: in `ServerStartCommand` next to `hook_flags`, and in `Hypervel\Coroutine\run()`, which console commands and coroutine tests go through. PHP's error handler is shared by every coroutine in a worker, so today:
  - While one coroutine waits on a Symfony `Process`, the temporary handler in `UnixPipes::readAndWrite()` silently swallows warnings and deprecations raised in every other coroutine. This affects `hypervel/process` and every direct user of Symfony `Process`.
  - While `HandleExceptions` writes a deprecation to the log, PHP has removed the handler, so errors in other coroutines go to PHP's built-in handler instead of becoming `ErrorException`.
  - If another coroutine sets and restores a handler during that write, PHP releases the application's handler and the worker has none until it restarts.

  With the option on, each coroutine has its own handler and starts with the one registered outside coroutines. A handler registered inside a coroutine then applies to that coroutine only, so keep bootstrapping `HandleExceptions` outside coroutines, and check any test helper that registers a handler inside a coroutine test and then creates child coroutines. Add regression coverage for the three cases.

## Testing

- Once PHPStan ships the [abstract property hook reflection fix](https://github.com/Roave/BetterReflection/issues/1599), add migration connection tests for a plain property that satisfies an abstract get hook. Check the literal on the declaring migration and on a migration that inherits it. [PHPStan report](https://github.com/phpstan/phpstan/issues/15792).

- Add native return types to the `test*` methods that lack them: about 5,600 methods in 490 files. `AGENTS.md` requires `: void` on test methods; a test that returns a value for `#[Depends]` takes its actual return type instead. Make the change as one approved sweep and add an automated check for missing test method return types.
- Integrate the resolution of [PHPUnit #7039](https://github.com/sebastianbergmann/phpunit/issues/7039) into `RunTestsInCoroutine` once PHPUnit 13.5 is released ([scheduled for December 4, 2026](https://github.com/sebastianbergmann/phpunit/blob/main/ChangeLog-13.5.md)); it adds `TestCase::suspendOutputBuffering()` and `resumeOutputBuffering()` ([PR #7040](https://github.com/sebastianbergmann/phpunit/pull/7040)). Follow the merged upstream design, including calling `parent::invokeTestMethod()` if capture is handled there. Add regression coverage for output expectations, flushed output and buffer cleanup; update the testing guidance and reassess output-related coroutine opt-outs. Lift the `~13.4.3` PHPUnit constraints in the root, Testbench and dogfood manifests, the testing package's suggestion and the `hypervel/hypervel` skeleton once Testbench's PHPUnit integration is verified on 13.5. Do not add a private-buffer adapter, maintained fork or ongoing Composer/vendor patches. Prefer supported subclass or method overrides; use AOP only as an absolute last resort. Never document a confirmed defect as an accepted limitation.

## HTTP Client

- When a Swoole HTTP transport is available, compare it with cURL under concurrent Inertia SSR requests to a local server through the `inertia-ssr` connection.

## Documentation

- Publish reproducible Hypervel 0.4 benchmarks on a dedicated documentation page before linking them from the introduction. Record the framework, PHP, Swoole, and dependency versions; use the same hardware and load-generation conditions for every runtime; publish the benchmark applications and configuration; and include the raw results, collection date, and limitations. Do not reuse the Hypervel 0.3 results as current data. Once the page is published, add it to `src/docs/documentation.md` and link to it from the introduction.
- When the Hypervel 0.4 documentation is published, replace the versioned GitHub source links in both the `hypervel/components` and `hypervel/hypervel` READMEs with the corresponding hypervel.org documentation URLs. The documentation's `{{version}}` cross-links only resolve on the published site, so readers who follow the current links land on pages whose internal navigation is broken.

## Data

- Reconcile `hypervel/data` with the final `spatie/laravel-data` v5 release before Hypervel 0.4 is released. Compare the released source, tests, and documentation, and adopt worthwhile API, behavior, coverage, and documentation changes without replacing Hypervel's fixed creation engine, coroutine-safe state model, first-party framework integrations, or measured performance improvements with Laravel-specific machinery.

## TypeScript

- Port `spatie/typescript-transformer` as a general first-party Hypervel package, then add an optional Hypervel Data adapter that recognizes data classes and their existing mapping, Optional, lazy, and collection metadata. Keep TypeScript generation outside `hypervel/data`: the transformer must also support ordinary PHP classes and enums without making runtime data construction depend on filesystem discovery or code generation.

## Notifications

- Design a provider-agnostic first-party SMS notification API before adding an SMS provider. Keep Horizon's existing `Horizon::routeSmsNotificationsTo(...)`, but have Horizon target the generic channel and message contract rather than a vendor class; provider packages should adapt that contract to Vonage or other services. Decide routing, provider selection, message construction, per-message client overrides, and failure reporting, then implement the first adapter and update the notification and Horizon documentation, stubs, and Boost references. Keep mutable third-party SDK clients isolated per send—Vonage's client caches resources that mutate request and response state around yielding HTTP calls—while reusing only immutable configuration and the coroutine-safe transport. Add standalone package, provider, direct-construction, routing, failure, Horizon mail/Slack/SMS, and deterministic concurrent-send coverage. Do not add obsolete Nexmo names or compatibility aliases.

## Tenancy

- Investigate what the framework development application would need to register `TenancyServiceProvider` in the root `composer.json` alongside Sanctum, Passport and the other providers. Decide whether sharing that setup across framework tooling would justify the changes, compared with maintaining the Tenancy models and provider registration used only for source analysis.

## Database

- Investigate Eloquent strictness defaults across `Model` and the application skeletons (`Model::shouldBeStrict()`, `preventLazyLoading()`, `preventSilentlyDiscardingAttributes()`, `preventAccessingMissingAttributes()`, and `automaticallyEagerLoadRelationships()`). Decide what Hypervel's defaults should be—for example, enabling strict mode in non-production (or logging violations in production) in the skeletons/starter kits versus changing defaults on `Model`—and whether any of the three checks should be hardcoded rather than configurable, weighing Laravel API parity, ported packages, `$fillable`-as-whitelist usage, optional `withCount()`/`selectRaw()` attributes, conflicts with automatic eager loading, and production failure modes.

## Performance audit

- Run dedicated performance audits and optimization sweeps across the remaining hot-path packages once the database/query-builder and container sweeps are complete, skipping anything already covered organically along the way. Measure each area first with reproducible micro and whole-request benchmarks before changing code:
  - Core always-on hot paths: `routing` (route matching, middleware gathering and sorting, `SubstituteBindings`, response preparation, `UrlGenerator`), `context` and `coroutine` (`CoroutineContext` reads/writes, `Coroutine::defer()`, `parallel()`, context replication on child spawn), `events` (`Dispatcher::dispatch()`, `getListeners()`, `hasListeners()`, wildcard/interface listeners, observers), `collections` and `support` (`Collection`/`LazyCollection` hot methods, `Arr` dot/pluck helpers, `Str` helpers), `config` (`Repository` dot-path reads and typed getters), `validation` (`FormRequest` lifecycle, nested/wildcard rules, message formatting, `validated()`), and `http` / `http-server` / `server` (`Request`, `Response`, `JsonResource`, request dispatch loop).
  - Production-app hot paths: `rate-limiter` (throttle middleware, Redis scripts, policy resolution), `data` (`from()`, `toArray()`, `collect()`, cast/validation pipelines), `tenancy` (tenant resolution, context replication, query/connection scoping), `encryption` and `cookie` (cookie and session encryption/decryption on stateful requests), and `jwt` / `passport` (authenticated API request paths alongside `sanctum`).
