# Services and worker state

## Container

Hypervel's container keeps Laravel's named API surface — `bind()`, `singleton()`, `scoped()`, `instance()`, aliases, contextual bindings — with resolution adapted for long-lived Swoole workers. Container ArrayAccess and dynamic service properties are intentionally unsupported. `make()` and `get()` resolve identically; `get()` is the PSR-compliant exception wrapper. `Container::getInstance()` auto-creates via `??= new static()`, so it always returns a container.

### Resolution semantics vs Laravel

The critical difference: **unbound concrete classes are auto-singletoned**. In Laravel, `make()` on a class with no binding builds a fresh instance every call. In Hypervel, the first resolution caches the instance (in `$autoSingletons`) for the worker lifetime. Worker-safe services can reuse initialized state, avoiding repeated construction cost and allocation. Explicit bindings override this (bound classes follow their binding type), and `SelfBuilding` and `Transient` classes are excluded.

| Registration | Laravel | Hypervel |
|---|---|---|
| Unbound concrete class | Fresh instance every `make()` | **Auto-singletoned** on first `make()`; cached for the worker lifetime |
| `singleton()` / `#[Singleton]` | Cached in `$instances` | Same — but the worker serves many requests, so the instance is shared across all of them |
| `scoped()` / `#[Scoped]` | A worker-lifetime singleton the runtime flushes between requests (`forgetScopedInstances()`) | Cached per coroutine via `CoroutineContext` — isolated between the concurrent requests in one worker |
| `bind()` | Fresh instance every `make()` | Same |
| `make($abstract, $params)` / `makeWith()` | Contextual build — never cached | Same — parameters bypass the singleton, scoped, and auto-singleton caches |
| `build($concrete)` | Constructs the concrete directly, bypassing bindings and caches for the top-level class | Same; Hypervel adds `buildWith($concrete, $params)`. Nested constructor dependencies still resolve through the container |
| `implements SelfBuilding` | Container calls the class's static `newInstance()` | Same, and it also skips auto-singletoning |
| `implements Transient` | No equivalent marker | Unbound resolutions are always fresh; explicit bindings still determine the lifetime. Eloquent models inherit this marker from `Model` |

Rules that follow from this:

- **Ownership of mutable state decides the lifetime.** Most services, middleware, listeners, factories, and formatters are safe to auto-singleton because they are stateless or hold only worker-owned state. State a service computes and keeps for reuse — caches, registries, resolved configuration, callbacks, or connections — is intended worker-lifetime state, so those classes remain auto-singletons. State owned by a caller, request, or operation must not be stored on a worker-shared object: keep invocation state in `CoroutineContext`, use `scoped()` for one instance per coroutine/request, `bind()` for a fresh bound instance, or `Transient` only when freshness is intrinsic to the whole hierarchy.
- **A class that captures request state in its constructor and is neither scoped nor execution-scoped is a coroutine-safety bug** — reach consensus on the fix through a second-opinion loop with your peer agent before implementing. Contextual attributes such as `RouteParameter` and `CurrentUser` already make their containing class execution-scoped.
- **Do not infer `Transient` from mutable properties, setters, or a no-argument constructor.** Remove incidental mutation instead of marking the class as `Transient`, and verify every subclass before marking a base class. For example, `Collection` holds caller-owned values and is `Transient`, while `Manager::$drivers` is a service-owned cache and remains auto-singletoned.

### Choosing a resolution strategy

- Unbound concrete service whose state is safe to share for the worker lifetime → do not bind it; auto-singletoning is the default.
- Interface or canonical service key shared for the worker lifetime → `singleton()`.
- Existing object intentionally shared for the worker lifetime → `instance()` during boot, or in tests for a swap.
- Unbound class whose constructor uses an `ExecutionScopedAttribute` → do not bind it; the container scopes it automatically to the current execution.
- One instance per coroutine / request → `scoped()`.
- Fresh instance required by a specific binding → `bind()`.
- Freshness intrinsic to the whole class hierarchy → `Transient`.
- One resolution should ignore the implicit auto-singleton and constructor-derived execution scope while retaining aliases, bindings, extenders, and resolving callbacks → `makeTransient()`.
- Class-controlled construction through `newInstance()` → `SelfBuilding`.
- One contextual resolution with explicit constructor parameters → `make()` / `makeWith()` with parameters. Aliases, binding definitions, and resolving callbacks still apply, but cached lifetimes are bypassed.
- Direct construction that intentionally bypasses top-level bindings and caches → `build()` / `buildWith()`. Do not use these when aliases, test swaps, or resolving callbacks must be honored.

### Binding patterns

**1. Canonical string key — use a closure with `new`:**

```php
// The concrete (AuthManager) is listed as an alias for 'auth', so
// singleton('auth', AuthManager::class) would create a circular resolution cycle:
// 'auth' -> build AuthManager -> getAlias(AuthManager) -> 'auth' -> infinite loop
$this->app->singleton('auth', fn ($app) => new AuthManager($app));
```

**2. Abstract is not in the alias table — use string concrete:**

```php
// Neither FormatterInterface nor DefaultFormatter are aliases for anything,
// so the container can resolve this directly without cycles.
$this->app->singleton(FormatterInterface::class, DefaultFormatter::class);
```

**3. Abstract and concrete are the same class — do not bind merely to share it.** Unbound concrete classes without a different declared lifetime are auto-singletons. Explicit registration can change lifetimes, `bound()`, optional constructor injection and rebinding; retain it when those effects are intended.

### Aliases and canonical keys

Before binding core framework services, check `Application::registerCoreContainerAliases()`.

If the abstract or concrete participates in the alias table, choose the binding key carefully. `bind()` and `singleton()` store bindings under the exact abstract key passed; `resolve()` resolves aliases before lookup. Binding an alias removes its mapping to the canonical key; the two keys can then resolve differently.

When adding a core alias, use the string key as the canonical abstract:

```php
// Wrong: contract is canonical.
\Hypervel\Contracts\Auth\Factory::class => [
    'auth',
    \Hypervel\Auth\AuthManager::class,
],

// Correct: string key is canonical.
'auth' => [
    \Hypervel\Auth\AuthManager::class,
    \Hypervel\Contracts\Auth\Factory::class,
],
```

For canonical string keys such as `'auth'`, `'cache'`, `'db'`, `'request'`, and similar framework services, prefer closure bindings:

```php
$this->app->singleton('auth', fn ($app) => new AuthManager($app));
```

Facades for these services should resolve the canonical container key instead of the concrete manager class.

Do not add new core aliases without need. Only add an alias when Hypervel needs it as part of its public container surface.

## Providers and Listeners

### Provider registration

When adding a package provider, register the provider through the package Composer metadata and the root Composer metadata, as described in the [package skeleton workflow](porting.md#1-package-skeleton). Add a provider to `DefaultProviders` only if every Hypervel application needs it at framework startup, such as auth, cache, database, session, validation, view, or low-level Swoole infrastructure. Optional packages such as Reverb, Scout, Telescope, Sentry, and Watcher should rely on package discovery instead.

Before changing `registerBaseServiceProviders()`, reach consensus with your peer agent through a second-opinion loop that the service is needed during bootstrap, before normal providers are registered. Reserve this method for framework infrastructure needed by the boot process itself.

It is safe to have the same provider listed in both `registerBaseServiceProviders()` and `extra.hypervel.providers` when early loading is genuinely needed. `Application::register()` deduplicates providers by class name, and the discovery entry ensures standalone installs still load the provider.

### Boot-time callbacks and resolvers

For callbacks and resolvers registered during provider boot, inject worker-safe dependencies into `boot()` and capture them in the closure. Do not repeatedly resolve them from the container when the callback runs. Event listeners are the exception described below: resolve listeners at event time so application and test rebindings are honored.

### Listener registration

Register listeners in the service provider's `boot()` method using closures that resolve the listener from the container:

```php
public function boot(): void
{
    $events = $this->app->make('events');

    $events->listen(AfterWorkerStart::class, function (AfterWorkerStart $event) {
        $this->app->make(AfterWorkerStartListener::class)->handle($event);
    });
}
```

Resolve from the container (`$this->app->make(...)`) rather than injecting or instantiating directly — this ensures constructor dependencies are resolved and the listener benefits from auto-singleton caching.

## Coroutine and Worker-Lifetime State

Give state the shortest lifetime that lets its consumers share it. Separate boot definitions, worker or class metadata, physical connection state, request or job values, batch or nested operation state and per-instance data. Check what changes on reconnect, reset, tenant switch or release.

Common storage choices include the following.

| State | Storage |
|---|---|
| Immutable metadata shared by all requests | Static property cache or worker-lifetime singleton |
| Stateless service shared by all requests | `singleton()` or auto-singleton (see Container) |
| Mutable state for one request, operation, or coroutine | `CoroutineContext` or a `scoped()` binding |
| Fresh mutable object per resolution | `bind()`, contextual parameters, or `Transient` for an intrinsically fresh class hierarchy |

- **Use `Hypervel\Context\CoroutineContext` for invocation-scoped state** — anything that must not be visible to other concurrent coroutines in the same worker. Static properties and singleton fields leak across coroutines: whatever one coroutine sets becomes visible to all others in the worker. Use the established key-naming convention: `__<package>.<key>` value prefix, `_CONTEXT_KEY` / `_CONTEXT_KEY_PREFIX` constant suffixes, public only when other classes or tests reference the constant. Do not use `Hypervel\Support\Facades\Context` as the low-level coroutine store; it provides Laravel-style application context instead.
- **Group related coroutine state in `…State` classes when useful.** Store the object in `CoroutineContext` so callers can retrieve it once and read or update several properties without repeated context lookups or array copying. Use named properties for known fields and arrays for keyed collections. Copied contexts share objects by default. Use `ReplicableContext` for independent state and `NonCopyableContext` to exclude it. See `InertiaState` and `ContainerResolutionState`.
- **Trace ownership.** Check what closures retain, including implicit `$this`. Account for nested calls, long-running commands and cleanup outside coroutines.
- **Configure process-global values only during worker boot** — config is a process-global singleton, so `Config::set()` during request handling changes behavior for every concurrent request in the worker. Never mutate config for request-specific behavior; use `CoroutineContext` or middleware instead. Provider boot-time configuration is fine — it runs once per worker.
- **Create Swoole tables from a `BeforeServerStart` listener, never in `register()`** — `register()` runs in every process, including ones that never use the table. Managers that create tables by name also `seal()` there. Swoole frees table memory only on `destroy()`, which only the creating process may call — never from a destructor, since forked workers run those too.
- **Keep live handles out of forked state.** Create sockets, PDO, Redis and cURL handles and coroutine channels in the owning process or release them before forking (`BeforeServerFork`). Check closures capturing them.
- **Name static cache properties for what they store** — not with a `Cache` suffix; static properties in Swoole workers are caches by nature. Exception: matching an existing Laravel-ported pattern in the same class (e.g. `$classCastCache`, `$attributeCastCache` on `HasAttributes`).
- **Bound worker-lifetime lookup caches** — any internal lookup cache retained across requests in a worker—for example, in static properties or singleton instances—must have a naturally limited set of keys or discard entries that are safe to recompute. Count key combinations, cached misses and what values retain. Registered routes can bound keys. Raw URLs and tenant IDs cannot. Do not add a size limit merely to hide growth from request- or user-derived keys. This governs framework-derived caches, not application-owned cache stores such as the `worker-array` driver.
- **Invalidate at the writer.** Reuse the existing owner’s invalidation mechanism where possible. Cover registration, replacement (including the container), purge and reset, including cached misses. Prefer clearing cheap derived data on rare writes over checking settings on every read. Verify warm reads after changes, including mid-operation changes reachable through supported callbacks.
- **Check first use.** If a shared build can yield or re-enter, publish only complete state and establish what waiters see on failure. Coordinate only where overlap is realistic and harmful.
- **Review worker-lifetime state explicitly** — before introducing or modifying static properties/caches, singletons or other long-lived state, assess the Swoole persistence impact (memory leaks, cross-request behavior) and reach consensus on the design through a second-opinion loop with your peer agent. Routine boot- or test-only static config or callback slots marked with `#[BootOnly]`, `#[TestsOnly]`, or `#[BootOrTestsOnly]` and reset in `flushState()` do not need a second opinion.
- **Mark restricted worker-state mutators** — when adding or changing a public mutator intended only for startup or tests, use an attribute from `Hypervel\Support\Attributes`:
  - `#[BootOnly]` — startup configuration
  - `#[TestsOnly]` — test fakes, swaps, and overrides
  - `#[BootOrTestsOnly]` — configuration or cleanup allowed in either context

  PHPStan checks marked calls in recognized runtime contexts. Use `whenNotDefault: 'parameter'` only when the restriction applies to values differing from that parameter's declared default, `whenProvided: 'parameter'` when it applies whenever the argument is passed, and `whenShared: true` when it applies only to a worker-shared receiver. Keep a concise docblock explaining the runtime harm. For unsafe runtime mutators, compare a coroutine-safe implementation with boot-only configuration and scoped overrides. Reach peer consensus on the fix. Obtain owner approval before restricting supported runtime use.
- **Assess static caching opportunities** — if a path repeatedly computes expensive stable metadata and worker-lifetime static caching would be a clear win, reach consensus with your peer agent through a second-opinion loop on what to cache, the expected benefit, bounded memory use, and correctness across requests before implementing.

Classes that use static caching need a `flushState()` method for test cleanup — see [Static state and test cleanup](testing.md#static-state-and-test-cleanup).

- **Release idle pooled connections before unrelated long waits** — Holding connections while waiting for external services or child coroutines can exhaust pools and limit concurrency. Release them at the appropriate shared boundary, preserving active operations and session ownership; consider reacquisition costs rather than adding release calls indiscriminately. For database sessions, reuse `ConnectionResolver::releaseIdleConnections()`, which preserves transactions and explicit pins. See `Mailer::sendSymfonyMessage()` and `ConcurrentImportRunner::wait()` for examples.
- **Check nested borrows.** A callback or wakeup hook may need the same pool. Release unneeded leases before invoking it. For contention risks, verify with a pool of one and check the next borrower.
- Before returning a cURL handle to a pool, **clear request callbacks installed by your code or its SDK**. Set their options to `null` in one `curl_setopt_array()` call before `curl_reset()`, which can retain the objects those callbacks capture.

### Coroutine cancellation

See [Coroutine Cancellation](../../src/docs/coroutines.md#coroutine-cancellation) for handling patterns and examples.

- **Treat coroutine cancellation separately from errors** — Where cancellation needs different handling and the operation runs callbacks or listeners—including `releaseIdleConnections()`—use `Coroutine::causedByCancellation($exception)`. Cleanup errors can carry cancellation in their exception chain. Preserve the original exception, perform owned cleanup, and propagate cancellation instead of retrying or continuing normal work. Report genuine cleanup errors without swallowing cancellation. Error reporting itself can trigger cancellation. Finish required cleanup, but skip remaining normal work, including lifecycle events and termination. Add this only where cancellation can actually happen and mishandling it causes a real bug. Keep plain checks for native-only operations.
- **Preserve cancellation ownership** — If shared work can safely be retried, allow another waiter to retry after its owner is canceled. Otherwise, share the failure behind `ForeignCancellationException`, or `ChildCancellationException` for an independently canceled child, preserving the original cause. Store the shared result or failure before waking waiters, including failures that later callers read; canceled work must never look like a successful empty result. The canceled owner propagates its own exception unchanged; waiters must not mistake it for their own cancellation.
- **Contain cancellation in direct engine coroutines** — Callbacks passed directly to `Engine\Coroutine` must catch cancellation after cleanup so it cannot terminate the worker. The higher-level `Coroutine` class already provides this protection.
- **Test cancellation through cleanup** — When adding or changing cancellation-sensitive retry, child-management or shared-result handling, extend relevant regression tests with throwing cleanup during cancellation. Verify the resulting behavior, not just the exception type.
