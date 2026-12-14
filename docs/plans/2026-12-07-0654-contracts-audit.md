# Framework-Wide Contracts Audit

## Goal

Audit Hypervel's contracts and package-local interfaces ahead of the PHPStan level 6–8 sweeps so they form complete, modern PHP 8.4+ framework interfaces.

Hypervel 0.4 is greenfield and geared toward strict static analysis and LLM-driven development. Contracts inherited from Laravel omit documented public methods and level 6+ types, forcing callers that inject contracts to rely on `@phpstan-ignore method.notFound`, concrete `@var` casts, or concrete type-hints. Fixing contracts at the source lets framework code, packages, and applications code cleanly against interfaces while preserving Laravel API compatibility wherever possible.

## Scope and Execution Order

Work executes in three ordered passes, keeping each diff reviewable and avoiding rework across dependent packages:

1. **Pass 0 — Foundation (`Support` + `Collections\Enumerable`):** Audit `src/contracts/src/Support/` and `src/collections/src/Enumerable.php` first. `Arrayable` and `Enumerable` generics flow into pagination, queues, configuration, and most other packages; typing them up front avoids reopening earlier slices.
2. **Pass 1 — `src/contracts` groups (alphabetical, skipping `Support`):** Each slice covers `src/contracts/src/<Group>` together with any package-local interfaces owned by that domain (including interfaces outside `Contracts/`, such as `ConnectionInterface`, `FailedJobProviderInterface`, `TokenRepositoryInterface`, `RouteCollectionInterface`, `ViewFinderInterface`, and `CompilerInterface`). Contract-only groups (`Debug`, `Limiters`, `Security`) run in their alphabetical slot alongside their concrete owners. Split very large groups (such as `Database` or `Foundation`) into coherent sub-slices when a single diff would be too large to review well.
3. **Pass 2 — Standalone package-local interfaces (alphabetical, skipping `collections`):** Audit all remaining `src/` packages that declare interfaces outside `src/contracts`.

Additional workflow boundaries:

- **Caller ownership:** Each slice owns its contracts and cleans up all callers of those contracts across `src/`, `tests/`, and `types/`. Do not touch callers of contracts owned by later slices prematurely.
- **Clean slices and batching:** Skip packages whose interfaces already audit complete and pass PHPStan at `--level=max` with zero errors. Typing-only changes (PHPDoc shapes or generics with no new methods, interfaces, or `implements`) across adjacent small packages may share one review and commit. Any package that adds a method, an interface, or an `implements` gets its own slice, review, and commit.
- **No deferral of discovered defects:** Any verified runtime bug, typing defect, or PHPStan level 8 blocker encountered during peer loops or slice work is fixed immediately on this branch following `AGENTS.md`'s Framework bug fixes workflow (including a regression test, peer review, and a detailed commit body), even when unrelated to contracts directly. Ignores and workarounds that belong to a later slice's contract still wait for that contract's slice; verified bugs do not wait.
- **Checkpoints and completion:** Open checkpoint PRs per completed group or milestone rather than letting one branch grow unbounded. Once all passes are complete and verified, remove the framework-wide contracts audit item from `docs/todo.md`.

## Interface Design Criteria

### Base Contract

Add a method to the base contract when all of the following hold:

- It is documented or intended public API for consumers of the abstraction.
- Every conforming implementation (including custom userland implementations and test fakes) can meaningfully implement it without throwing unsupported exceptions.
- Applications or framework code legitimately call it through the contract type (an existing internal framework caller is not required).

### Separate Capability Interface

Extract or reuse a capability interface when:

- Only a subset of drivers or implementations meaningfully support the behavior (such as `LockProvider`, `CanFlushLocks`, `ClearableQueue`, `SupportsBasicAuth`, or `MailQueue`).
- Callers need to invoke the capability polymorphically across multiple implementations without coupling to a concrete class.

Place shared framework capability interfaces in `Hypervel\Contracts\<Domain>` and standalone package capability interfaces in `src/<package>/src/Contracts/`.

### Composites and Decorators

When a composite or decorator implements a capability interface unconditionally over a runtime-chosen layer, `instanceof` alone cannot tell callers whether the capability works (as with `MemoizedStore`/`StackStore` and `LockProvider`).

- For capability interfaces implemented conditionally by composites, pair the capability with a runtime probe so `instanceof X && $x->supportsX()` is the single check (following `CanFlushLocks::supportsFlushingLocks()` and `LockProvider::supportsLocks()`).
  - The probe is for callers that branch on the capability or fail fast without delegating (`funnel()`); wrappers that delegate to the capability layer check only `instanceof` and let it throw (`Repository::lock()`, `tags()`), unless they act before delegating (`flushLocks()` dispatches an event first).
- Do not add probes to capability interfaces that no composite implements conditionally.

### Documented API via `__call` and Narrowing Extensions

Documented public API must be declared on the type returned by its documented entry point — either as a real method on the contract, capability interface, or narrowed concrete, or via an accurate `@mixin` / `@method` on a forwarding manager or proxy (matching `FacadesMethodsExtension` and `ManagersMethodsExtension`). The rule targets undeclared `__call` forwarding, and each slice audits `@mixin` tags on forwarding classes for accuracy so managers do not advertise capabilities the default driver may lack.

Keep existing config-aware narrowing extensions in sync (`FilesystemManagerDynamicMethodReturnTypeExtension`, `FilesystemDiskHelper`, `StorageMethodsClassReflectionExtension`, `StorageDynamicStaticMethodReturnTypeExtension`, `AuthManagerExtension`, and `GuardExtension`). Config-aware narrowing is appropriate specifically for narrowing a known configured driver to its concrete or capability type, never as a substitute for complete contracts.

### Third-Party Interfaces

Hypervel does not own third-party interfaces (PSR, Symfony, Monolog, Flysystem). When framework code calls implementation-specific methods on a third-party interface (such as Monolog's `getHandlers()` or `getProcessors()` on PSR `LoggerInterface`), fix the gap at the Hypervel boundary that returns or consumes it via a narrower return type or `instanceof`, rather than suppressing `method.notFound`.

### Framework Wiring Methods

- **Unconditional wiring through an extension point:** Decide per slice whether the method belongs on the contract, belongs on the extension point's return type, or whether the unconditional call itself is a bug that should be conditional.
- **Optional wiring:** Keep existing duck-typed `method_exists()` hooks when they fit Laravel's optional hook model and already narrow cleanly at `--level=max` without ignores or casts. Introduce a narrow capability interface plus `instanceof` when code needs an ignore, `@var`, or concrete type-hint to call optional wiring and multiple implementations or a documented extension point need it. Use `instanceof Concrete` only when that class is the only possible receiver by construction. Do not invent single-use `*Aware` interfaces.
- **Concrete-only wiring:** Wiring called on a concrete class the framework constructs directly stays on that concrete class.

### Trait-Backed Methods and `@method` Tags

- **Traits:** Treat traits as default implementations and apply the base-contract or capability-interface criteria normally. Where a trait requires its host class to implement a companion contract, declare `@phpstan-require-implements` on the trait (following `PasskeyAuthenticatable` → `PasskeyUser`).
- **Upstream `@method` tags:** Compare `src/contracts` against Laravel's branch in `src/contracts/README.md`'s `Ported from:` link (`laravel/framework`), and compare package-local interfaces of ported packages against their tracked upstream default branch (from the package README's `Ported from:` link). Convert future-contract `@method` tags (such as `Paginator::through()` and `CursorPaginator::through()`) into real interface methods whenever a single compatible signature exists. Retain `@method` only where PHP signature compatibility prevents a real interface method (such as `SelfBuilding::newInstance()`, where implementors declare incompatible parameter lists).

### Excluded From General Contracts

Keep off general contracts:

- Driver-specific methods, options, and low-level accessors.
- Internal helpers and wiring outside the rules above.
- `Macroable` and magic method plumbing (`macro`, `mixin`, `hasMacro`, `flushMacros`, `__call`, etc.).
- Testing-only assertions that live on concrete adapters or fakes.
- Optional duck-typed trait hooks intentionally designed without contracts — verify with evidence in each slice that any remaining ignores for such hooks are accurate and cannot be cleanly removed rather than excluding them in advance.
- `ArrayAccess`, `Countable`, or `JsonSerializable` unless genuinely guaranteed by every implementation.

## Typing, Inheritance, and Compatibility Rules

### PHP 8.4+ and PHPStan Level Max

- Declare `strict_types=1`, use imported short class names, and add native parameter and return types wherever PHP and compatibility permit (excluding `resource`, which PHP cannot express natively).
- Every contract and interface file in a slice must reach zero errors under `vendor/bin/phpstan analyse --level=max --no-progress <files>` (including concrete classes inside `src/contracts`, such as `ModelIdentifier` and `EntityNotFoundException`).
- Replace every bare `array` and `iterable` with evidence-based key/value types, list types, or array shapes traced from real implementations and callers. Add `@template` / `@template-covariant` generics where the abstraction is genuinely generic and add `types/` fixtures to verify them. When a method on a generic interface returns `: static`, check whether it transforms `TKey` or `TValue` (requiring an explicit or conditional `@return`, as with `Enumerable::select()`), since bare `: static` silently preserves the original type parameters.
- Preserve lazy contract dependencies per `AGENTS.md`: contract signatures may natively reference types from optional split packages without adding cyclic dependencies to `src/contracts/composer.json`.

### PHPDoc Inheritance on Implementations

Put `@param`/`@return` shapes and generics on the contract only; do not duplicate them onto implementations unless an implementation narrows the type. Remove redundant bare `@param array` / `@return array` tags from implementations so they do not override inherited contract types. When an implementation's `@param`/`@return` tag carries a useful behavioral description, preserve the description and update its type to match the contract.

### Contract vs. Concrete Consumer Boundaries

- Prefer contracts for injected dependencies.
- Switch internal consumers from concrete type-hints back to contracts (or capability interfaces plus `instanceof`) when the concrete hint only existed to work around an incomplete contract.
- Preserve Laravel-ported public and protected method signatures unless Laravel's typing is demonstrably wrong or causes a real defect.

### Approval Gates

Hypervel 0.4 is greenfield with no backwards-compatibility obligation to prior Hypervel versions, while contracts remain documented extension points for ported Laravel drivers and integrations. For this audit, the owner has authorized implementer-facing contract modernization to achieve complete PHP 8.4+ / PHPStan level 8 interfaces while keeping Laravel-style application callers compatible:

- **Proceeds through peer review:** Adding missing public methods (including capability probes where chosen), adding optional parameters that shipped implementations already accept and honor (parameters only a subset of drivers honor belong on a capability interface, as `IndexAwareQueue::pop()` does with `$index`), modernizing native PHP 8.4+ parameter and return types to match real implementations, adding `implements` to abstract base classes, adding capability interfaces, and tightening PHPDoc to describe existing runtime behavior. Record every Laravel contract difference in `src/contracts/README.md` or the owning package's `README.md` so ported Laravel implementations know what to provide. Request a peer second opinion before editing whenever an interface design decision is non-trivial.
- **Requires peer consensus + explicit owner approval before editing:** Deliberate Laravel caller or API departures — removing or renaming a Laravel method, renaming named parameters, changing runtime behavior, dropping a documented capability, or requiring Laravel-style application code to adopt a new mandatory interface (such as requiring `implements Node` on `nested-set` models).

## Per-Slice Checklist

1. **Discover and compare:** Inspect every interface in the slice (`src/contracts/src/<Group>` plus package-local `Contracts/` and standalone `*Interface` files) and compare against Laravel's branch in `src/contracts/README.md`'s `Ported from:` link (or the package's tracked upstream default branch for Pass 2 / ported packages).
2. **Audit abstract bases:** Check abstract base classes for missing `implements` and audit any abstract classes placed inside `Contracts/` for `implements` and types (ported packages preserve upstream placement, such as Reverb's `Contracts\Connection` and `Contracts\ServerProvider`).
3. **Trace implementations:** Inspect all shipped implementations, decorators, proxies, and wrappers across `src/`.
4. **Design alignment:** Run a peer second-opinion loop for any non-trivial interface design tradeoffs before editing.
5. **Implement:** Update contracts, abstract bases, shipped implementations, decorators, testing fakes (`src/support/src/Testing/Fakes/` and package fakes), and test stubs/doubles.
6. **Sync analyzer metadata:** Inspect and update `src/phpstan/stubs/common/`, `src/phpstan/extension.neon`, `src/phpstan/src/` rules/extensions, and `types/` fixtures.
7. **Sync facades:** Run `./vendor/bin/phpunit --no-progress tests/FacadeDocumenter/FacadeDocblocksTest.php`; regenerate any stale facades with `composer facade -- <Facade>`, rerun `FacadeDocblocksTest`, and run tests that assert on facade docblocks for the regenerated facades (grep `tests/` for the facade class).
8. **Clean up callers:** Grep `src/`, `tests/`, and `types/` for callers of the slice's contracts — including `method.notFound` ignores, concrete `@var` casts, `method_exists(` checks, and `instanceof <Concrete>` checks. Remove obsolete ignores and casts, and apply the optional-wiring rule to each `method_exists(` / `instanceof` site.
9. **Update documentation:**
   - Record every added method on `Hypervel\Contracts\*` (and the framework base class that supplies it) under `Differences From Laravel` in `src/contracts/README.md`, following its existing format. Record package-local contract additions in the owning package's `README.md`.
   - When adding a public interface under `Hypervel\Contracts`, update the Contract Reference table in `src/docs/contracts.md`.
   - Update feature docs in `src/docs/` where public usage changes; custom-implementation examples (such as `CustomStore implements Store` in `src/docs/cache.md`) must declare every method the current contract requires, with compatible signatures (Laravel-style empty stub bodies are fine).
10. **Verify sequentially:**
    - Run each edited or new test file immediately (`./vendor/bin/phpunit --no-progress <file>`, or `-c phpunit.phpstan.xml.dist` for `tests/PHPStan`).
    - Run `./vendor/bin/phpstan analyse --level=max --no-progress <slice contract/interface files>` and confirm zero errors.
    - Run `composer analyse` (and `composer test:phpstan` whenever stubs, rules, or extensions change).
    - Run targeted `composer test:parallel -- --processes=4` covering unit and Integration tests of every touched package and of every package whose tests double or call the changed contracts (grep `tests/` for the contract class), plus any package-specific required suites per `AGENTS.md` (such as `composer test:testbench` for Testbench changes).
    - Run `composer lint:fix` before peer review.
11. **Review and commit:** Complete a peer code review loop until signoff, then stage and commit whole files with a detailed commit message.

## Status

- Completed: Prerequisite (`facade-documenter` return-type prototype inheritance), Pass 0 (`Support` contracts and `collections`' `Enumerable`), Pass 1 (`Auth`, `Broadcasting`, `Bus`, `Cache`, `Concurrency`, `Config`, `ConnectionPool` [audited clean, skipped], `Console`, `Container`, `Cookie`, `Database`, `Debug`, `Encryption`, `Engine`, `Events`, `Filesystem`, `Foundation`, `Hashing`, `Http`, `Image` [audited clean, skipped], `JsonSchema` [audited clean, skipped], `Limiters` [audited clean, skipped], `Log`, `Mail`, `Notifications`, `ObjectPool`, `Pagination`, `Pipeline`, `Process`, `Queue`, `Redis`, `Routing`, `Security` [audited clean, skipped], `Server`, `ServerProcess`, `Session`, `Signal` [audited clean, skipped], `Telescope`, `Translation`, `Validation`, `View`), Pass 2 (`activity-log`, `ai`, `context` [audited clean, skipped], `data`, `di` [audited clean, skipped], `doctor` [audited clean, skipped], `fortify`, `grpc` [audited clean, skipped], `horizon`, `inertia`, `jwt`, `mcp`, `oidc`, `opentelemetry`, `passkeys`, `passport`, `pennant`, `permission`, `phpstan` [audited clean, skipped], `prompts` [audited clean, skipped], `rate-limiter`, `reverb`, `saloon`, `sanctum`, `schema-parser` [audited clean, skipped], `scout`, `sentry` [audited clean, skipped], `slack-notification-channel`, `socialite`, `ssh`, `support` [package-local interfaces audited clean, skipped], `tenancy`, `testbench`, `watcher`).
- Next: None — all passes complete and verified; framework-wide contracts audit item removed from `docs/todo.md`.
