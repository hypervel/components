# Laravel bridge and native Hypervel queue identifiers

Work in `components-bridge` on `feature/laravel-bridge`. Hypervel 0.4 is greenfield. Follow the monorepo and components guides. Treat this as a framework enhancement and a first-party split package. Use the plan review for the worker-state design. Agree on concrete replacement patterns with the assigned peer before bulk edits.

Owner approval before implementation must cover the native queue identifiers, removal of `Worker::RESTART_SIGNAL_CACHE_KEY` and `JobContext::PAYLOAD_KEY`, replacing `QueueServiceProvider::registerLaravelInteropAliases()` and the handler PHP alias with bridge registration below, the protected mail hook rename, the Mercure default and the queue migration generator behavior. Approval of these decisions in this plan suffices.

## Contract and evidence

Let a Laravel PHP application send selected jobs to a Hypervel worker on a dedicated queue. Keep compatible PHP job data and business logic, and let workers overlap I/O in coroutines. This differs from [Rosetta](https://github.com/kirschbaum-development/rosetta), which uses portable JSON and handlers implemented in the target language. No cross-language format, handler generator, or general Laravel runtime emulation is needed. Do not promise a speedup for CPU work.

- Native by default, including when the optional package is installed with its switch off. No Illuminate bindings or PHP aliases in core. Enabling `laravel-bridge.queue` applies the Laravel identifiers, handler container alias and model PHP alias across the Hypervel application, including dispatch, worker, Horizon and CLI operations. One setting per process, no per-connection negotiation, payload translation or second set of reads/writes.
- Support the existing **Laravel producer → Hypervel consumer** use case. PHP serializes a class name and state. The consumer supplies the handler code. A Laravel 13.x object payload ran through Hypervel's handler in a second PHP process with the same job class name, compatible properties and each framework's own `Queueable` trait. The job, dependencies and serialized types must exist and work on the consumer. Aliasing `ModelIdentifier` helps incoming jobs. PHP writes the real class name on serialization. No reverse worker guarantee, additional Illuminate aliases or new integration switches.
- Compare `src/<package>/src` with `/home/binaryfire/workspace/references/laravel/framework-13.x/src/Illuminate`. The shared values come from Laravel's `Queue`, `QueueManager`, `Worker`, `WithoutOverlapping`, `FileFailedJobProvider`, Bus locks, `Log/Context/ContextServiceProvider` and `Foundation/Queue/InteractsWithUniqueJobs`. Hypervel's app-level `Context` already uses coroutine storage. Only its queue payload field uses an Illuminate key.
- Preserve neutral fields, Redis `queues:` keys, crash and exception counters, lock identity and hash inputs, serialization, encryption, events, retry and cancellation semantics. Keep native rate limiting. The Laravel names elsewhere in SDKs, dependency names, product identifiers, and source references serve their actual APIs. No other cross-app runtime shim was found.

## 1. Centralize the protocol in `hypervel/queue`

Separate keys from logical queue names such as `emails`. Add `Hypervel\Queue\QueueProtocol`, a final readonly value object marked `@internal`. Use promoted public string properties with these defaults. The last column belongs only to the bridge and its interoperability tests. Prefixes include the delimiter. Use class references for native names.

| Property | Hypervel default | Laravel value |
|---|---|---|
| `objectJobHandler` | `CallQueuedHandler::class . '@call'` | `Illuminate\Queue\CallQueuedHandler@call` |
| `logContextKey` | `hypervel:log:context` | `illuminate:log:context` |
| `restartSignalKey` | `hypervel:queue:restart` | `illuminate:queue:restart` |
| `queuePausedKeyPrefix` | `hypervel:queue:paused:` | `illuminate:queue:paused:` |
| `allQueuesPausedKey` | `hypervel:queues:paused` | `illuminate:queues:paused` |
| `uniqueLockPrefix` | `hypervel:queue:unique:` | `laravel_unique_job:` |
| `debounceLockPrefix` | `hypervel:queue:debounce:` | `laravel_debounced_job:` |
| `overlapLockPrefix` | `hypervel:queue:overlap:` | `laravel-queue-overlap:` |
| `fileFailedJobsLockKey` | `hypervel:queue:failed-jobs` | `laravel-failed-jobs` |
| `uniqueJobCacheStoreContextKey` | `hypervel:queue:unique:cache-store` | `laravel_unique_job_cache_store` |
| `uniqueJobKeyContextKey` | `hypervel:queue:unique:key` | `laravel_unique_job_key` |
| `uniqueJobLockOwnerContextKey` | `hypervel:queue:unique:owner` | `laravel_unique_job_lock_owner` |

Put the only mutable slot on the abstract `Hypervel\Queue\Queue` beside its existing static settings. Use `self` so all drivers see the same protocol. Include Laravel-style method titles, `@internal` on both methods and explain that changing keys during work can separate acquisition from release.

```php
private static ?QueueProtocol $protocol = null;

#[BootOnly]
public static function useProtocol(?QueueProtocol $protocol): void
{
    self::$protocol = $protocol;
}

public static function protocol(): QueueProtocol
{
    return self::$protocol ??= new QueueProtocol;
}
```

Reset `self::$protocol = null;` in `Queue::flushState()`. `AfterEachTestSubscriber` already calls it. No new reset registry, manager forwarding, facade API or mutable config. The facade generator filters `@internal`. The null setter resets only the identifiers. PHP aliases last for the process.

## 2. Apply the protocol at every existing boundary

Fetch it once locally where several fields are used together. Keep constants for values that don't vary. No repeated container/config lookups, callback dispatch, per-job protocol construction, extra cache operations or serialization passes. Existing Bus, Log, Tenancy, Horizon, Telescope and OpenTelemetry manifests already require Queue.

| Code | Required change and invariant |
|---|---|
| `QueueServiceProvider` and `Queue::createObjectPayload()` | Remove the Illuminate binding, PHP aliases and their registration method. Keep the native `bind(CallQueuedHandler::class)` because the handler holds a running command. Set the object handler before payload hooks. Preserve custom hooks, string jobs and raw payloads. `Jobs\Job` resolves both execution and failure handlers through the container. |
| `Jobs\JobContext`, `Log\Context\ContextServiceProvider`, `Tenancy\Queue\TenantJobContext` | Replace `JobContext::PAYLOAD_KEY` everywhere, including scalar decoding, dehydration, hydration, central filtering and tenant reads before model restoration. Keep scalar decoding with classes disabled. Horizon and OpenTelemetry tenancy integrations read through `JobContext::value()`. |
| `Bus\DispatchLockContext`, `Queue`, `CallQueuedHandler`, `Console\ForgetOutboxCommand` | Use the same three hidden keys in metadata creation, child dispatch isolation, owner lookup, normal and missing-model release, ambient-context fallback and outbox discard. Preserve the store, key and owner, including ownerless rules. Replace `UniqueMetadata`'s literal Laravel array shape with an accurate string-keyed type for dynamic fields. Keep the internal lock record and snapshot shapes. |
| `Bus\UniqueLock`, `Bus\DebounceLock`, `Middleware\WithoutOverlapping` | Change only default prefixes. Preserve connection and tenant scope, `displayName()` hashing, IDs, debounce timestamps, `shared()`, `globally()` and `withPrefix()`. Keep `public string $prefix` initialized from a single typed native default constant on `QueueProtocol` shared with the constructor default. In the middleware constructor apply the active prefix only when the property still equals that default. Preserve distinct subclass defaults and serialized instance values. |
| `QueueManager` | Build `$protocol->queuePausedKeyPrefix . $connection . ':'` once per operation in a shared helper and append the queue name. Apply it to pause, timed pause, resume, individual checks and bulk polling. Preserve the global short circuit, separate global read and single bulk read. For bulk polling build the key list once, then use it by position with the input values to preserve keyed inputs, duplicates and order without rebuilding keys. |
| `Worker`, `Console\RestartCommand`, `Outbox\OutboxWorker`, `Horizon\Console\TerminateCommand`, `Telescope\Watchers\CacheWatcher` | Replace `Worker::RESTART_SIGNAL_CACHE_KEY` at every read, write and ignore check. Preserve disabled polling and current timestamp behavior. Remove both superseded public constants once all callers use the protocol. |
| `Failed\FileFailedJobProvider` | Use the active lock key when a lock resolver is present. Preserve the unlocked path and lock timing. |

Review all call sites including wrappers by Bash `grep` across `src/` and `tests/`. Check the monorepo's active `packages/hypervel`, `packages/hypervel-dev` and `apps` for affected symbols, literals, subclasses and composition. No direct private consumers were found during planning. Remove stale interop comments and imports. In `PHPStan\Rules\Queue\UniqueJobDeclaresUniqueIdRule` explain the empty-ID collision without hardcoding a particular prefix or implying the job name is always a class.

## 3. Add the optional package

Create `src/laravel-bridge/{composer.json,LICENSE.md,README.md,config/laravel-bridge.php,src/LaravelBridgeServiceProvider.php,src/Queue/QueueBridge.php}`. Follow sibling split metadata and licensing. Declare PHP `^8.5` and `hypervel/attributes`, `hypervel/contracts`, `hypervel/queue` and `hypervel/support` at `^0.4`. No Illuminate dependency. Register `Hypervel\LaravelBridge\LaravelBridgeServiceProvider` in split and root `extra.hypervel.providers`. Map `Hypervel\LaravelBridge\` to `src/` in the split and `src/laravel-bridge/src/` in the root. Add `hypervel/laravel-bridge` to root `replace` with `self.version`. Leave `hypervel/framework`, `DefaultProviders` and skeleton config untouched. Keep the README minimal with a link to the canonical page.

Ship only `'queue' => (bool) env('LARAVEL_BRIDGE_QUEUE', false),` with a normal config section explaining its application-wide effect. Publish to `$this->app->configPath('laravel-bridge.php')` under `laravel-bridge-config` in console `boot()`. In `register()` use `Hypervel\Contracts\Foundation\Application` and `Hypervel\Contracts\Config\Repository`.

```php
$this->mergeConfigFrom(__DIR__ . '/../config/laravel-bridge.php', 'laravel-bridge');

$activate = static function (Application $app): void {
    if ($app->make(Repository::class)->boolean('laravel-bridge.queue')) {
        QueueBridge::boot($app);
    }
};

if ($this->app->isBooted()) {
    $activate($this->app);
} else {
    $this->app->booting($activate);
}
```

`Foundation\Application::boot()` fires these callbacks before walking providers. Discovered providers register before application providers. Testbench applies `#[WithConfig]` before registration and `defineEnvironment()` after it. Eager activation misses later overrides, while waiting for this provider's `boot()` can leave earlier boot methods using different keys. For an explicit registration on an already booted app during startup, `booting()` won't fire again. Follow Sanctum's immediate branch. Never switch protocols while serving jobs or requests.

Mark `Hypervel\LaravelBridge\Queue\QueueBridge::boot(Application $app)` public static, `@internal` and `#[BootOnly]`. Explain that it changes worker-wide identifiers and class resolution. Pass the twelve Laravel values by named argument to `Queue::useProtocol(new QueueProtocol(...))`. Define `private const string LARAVEL_HANDLER_CLASS = 'Illuminate\Queue\CallQueuedHandler';` once and append `'@call'` only in the payload. Import Hypervel's `CallQueuedHandler` and `ModelIdentifier`.

```php
$app->alias(CallQueuedHandler::class, self::LARAVEL_HANDLER_CLASS);

if (! class_exists('Illuminate\Contracts\Database\ModelIdentifier', autoload: false)) {
    class_alias(ModelIdentifier::class, 'Illuminate\Contracts\Database\ModelIdentifier');
}
```

The handler is a container lookup string. An alias uses the native fresh binding directly, respects swaps and runs native `beforeResolving` callbacks without another binding closure. Only the model identifier is a serialized class requiring PHP's alias. Its guard permits repeated application boots in a process. No nested provider or new autoloader.

Before merge, verify access to the `hypervel/laravel-bridge` split repository. `bin/split.sh` checks all destinations before publishing from `0.4`. A missing or inaccessible destination blocks the entire split. Coordinate provisioning and Packagist publication with the owner separately from local implementation.

## 4. Finish native naming and generator behavior

These are core changes, independent of the package switch.

- Use `$hypervelRequest` for the framework input in `RoutingServiceProvider::registerPsrRequest()`, keeping the PSR-7 output distinct. Correct `SessionGuard`'s cookie service docblock. Rename the protected mail provider hook and its call to `registerHypervelMailer()`. Keep both canonical bindings and lifetimes intact. No in-tree overrides were found. A subclass porting that Laravel hook must use the new name. Keep the extension point without a forwarding shim.
- Set `MercureBroadcaster::DEFAULT_TOPIC_PREFIX` to `https://hypervel.alt/echo/`. Update the comment, literal topics, authorization grants and URL-encoded presence selectors. Preserve explicit `topic_prefix`. The Echo Mercure connector reads the prefix from the auth response. Applications sharing a hub must agree on topics and permissions. No Echo fork or bridge override.
- Remove `migrationExists()` and unused imports from Queue's `TableCommand`, `BatchesTableCommand` and `FailedTableCommand`. `MigrationGeneratorCommand` already checks the configured table's migration filename in the selected app or module. Laravel bundles three tables in `0001_01_01_000002_create_jobs_table.php`. It matches the jobs glob, but its name cannot establish that migrations exist for the other tables. Hypervel's skeleton ships separate files. Its batch repository needs `driver`, `outstanding_failed_jobs`, completion fields and separate results/deletions tables. Preserve partial generation, custom names, aliases and command output. No schema edits or scanning file contents.
- Correct `Contracts\Database\ModelIdentifier`'s class comment. Retain declaration order because the serialization tests assert exact bytes. Reordered properties decoded correctly by name in PHP 8.5. Remove the claim that Laravel deserialization requires this order.

## 5. Documentation

Write `src/docs/laravel-bridge.md` in the style of `src/docs/processes.md`. Link it from `documentation.md` under queues. Keep the `queues.md#laravel-job-interoperability` anchor with a concise opt-in summary and link. Replace the unconditional sharing claim under `porting-from-laravel.md#queues`. Cover separate migration names and batch schema requirements there. Note Mercure's topic default in broadcasting and the porting guide. Update affected Queue, Mail and Broadcasting README differences for real contract departures, including the renamed mail override. Keep examples and detailed setup on the canonical page.

- Show `composer require hypervel/laravel-bridge` on Hypervel, `LARAVEL_BRIDGE_QUEUE=true`, optional publishing and an end-to-end Laravel dispatch / Hypervel `queue:work redis --queue=… --concurrency=…` example. Use the same fully qualified job name and scalar property in the two apps, each with its own imports. Explain compatible models, services, coroutine-safe state and I/O concurrency. No producer package required.
- Match physical queue, connection and queue names for signals, shared cache and lock stores, prefixes, serializer and lock scopes. For Redis, check the actual databases. Laravel 13.x defaults to cache DB 1 and locks on `default`, Hypervel to `REDIS_DB` (normally 0) and locks on `cache`. Both add Cluster hash tags when needed. Match encryption keys and cipher for encrypted jobs. Use trusted producers only. Explain why native batch accounting, limiter state and arbitrary framework-specific serialized objects aren't interchangeable.

## 6. Verification and completion

Run one end-to-end check with a real Laravel 13.x producer and a Hypervel worker in independent temporary applications on an isolated Redis server. Verify normal dispatch, model restoration, unique lock lifecycle, retries, pause/resume and restart signals. Use bounded waits, check effects and clean up. Keep permanent tests self-contained without a Laravel dependency.

1. Move `tests/Queue/LaravelInteropTest.php` with `mv` to `tests/LaravelBridge/` and adjust the namespace. Move the native handler freshness and running-command isolation checks into `tests/Queue/QueueServiceProviderTest.php`. Remove `QueueSyncQueueTest`'s alias-only setup. Replace the handler `class_exists` requirement with fresh resolution via the Illuminate string and a native `beforeResolving` observer. Keep alias-enabled cases isolated from native tests, since **every enabled boot** installs the model PHP alias. Use PHPUnit process isolation without preserving global state for those tests. Exercise `#[WithConfig]`, `defineEnvironment()` and explicit registration on a booted app through distinct cases, including an earlier provider reading the active protocol. Check the disabled default, publishing and the nullable protocol reset. Don't duplicate container tests for generic swaps or extenders.
2. Under `tests/LaravelBridge/Fixtures` include a small real Laravel 13.x object payload and matching Hypervel job. Generate fixture data once in a separate PHP process using a Laravel `SyncQueue` and a reflection call to its protected `createPayload()` with fixed UUID and time, native `Queueable` and a scalar ID. Boot Laravel's context provider and set a trace ID before creating the payload so its hook includes real serialized context. Record provenance and generation steps beside the test. Keep the reference checkout read-only and CI self-contained. Run the JSON through Hypervel's configured sync connection via `pushRaw()`. Assert a handler effect, the visible context inside the job and caller context restoration. Exercise incoming serialized model identifiers and hidden lock metadata with genuine serialized values. No test-only production APIs.
3. Use native suites for full behavior. Update literal fixtures and expectations for payload hooks, string jobs, ownership and missing-model cleanup, nested dispatch, debounce, pause/resume, restart, file locks, outbox, tenancy, telemetry, Horizon, Telescope, Bus, Events, Log, Broadcasting, scheduling, AI, OIDC and Permission. Preserve exact bytes and applicable upstream coverage. In bridge mode exercise the twelve names through the smallest set of real producers and consumers that exposes hardcoded native keys. Assert independently known Laravel values. Check overlap subclass defaults, `withPrefix()` and serialized middleware retain their prefix when the active default differs. Don't rerun entire native behavior matrices in bridge mode.
4. Replace `QueueBatchesTableCommandTest`'s bundled-file assumption with partial generation under the separate-file contract. Verify a jobs-only migration blocks jobs alone, missing failed and batch migrations are created, existing batch tables are skipped individually, and custom table and module paths still work. Check PSR-7 resolution, mail registration, model serialization, Mercure publish/auth/whisper/presence paths and custom prefixes.
5. Check split/root metadata with `tests/Composer/PackageManifestConsistencyTest.php` and verify optional installation and discovery. Use the local-package skeleton workflow (`.github/scripts/use-local-packages.php` in a temporary app) to check framework alone, installation disabled and enabled, including cached config in separate processes. Verify the effective handler and aliases. Keep the worktree's own dependencies independent. Clean up all temporary apps and fixtures outside the committed tests.
6. From the components worktree root refresh Composer autoloading after metadata changes. Run checks sequentially with execution timeouts and bounded output. Use `./vendor/bin/phpunit --no-progress <file>` for one file or `composer test:parallel -- --processes=4 --filter '<pattern>'` for multiple files. Include all touched tests and affected callers above. Use configured integration traits and services, including Redis and Mercure, with worker isolation. Run `composer analyse` per coherent change and `composer lint:fix` before code review. Ensure skeleton dependencies are installed for those scripts. Repeat affected checks after fixes. No performance benchmark without fresh owner confirmation.
7. Review the complete diff and new files, run `git diff --check` and repeat the source/test/documentation search for every identifier above, removed constants, aliases, stale claims and encoded Mercure URLs. Exclude generated dependencies and immutable historical plans. Verify `QueueManager` only changes for pause logic, the Queue facade stays unchanged and bridge-disabled installs never register Illuminate symbols. Check hot paths for extra lookups, copies and I/O. Investigate and resolve regressions under the components performance rules.
