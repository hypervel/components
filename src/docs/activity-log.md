# Activity Log

- [Introduction](#introduction)
- [Installation](#installation)
    - [Morph Key Type](#morph-key-type)
- [Configuration](#configuration)
- [Logging Activity](#logging-activity)
    - [Subjects and Causers](#subjects-and-causers)
    - [Properties and Changes](#properties-and-changes)
    - [Events, Dates, and Log Names](#events-dates-and-log-names)
    - [Placeholders](#placeholders)
    - [Conditional Logging](#conditional-logging)
- [Logging Model Events](#logging-model-events)
    - [Selecting Attributes](#selecting-attributes)
    - [Dirty and Empty Changes](#dirty-and-empty-changes)
    - [Casts, Raw Values, and JSON Paths](#casts-raw-values-and-json-paths)
    - [Related Attributes](#related-attributes)
    - [Recorded Events](#recorded-events)
    - [Descriptions and Log Names](#descriptions-and-log-names)
    - [Refreshing Database Values](#refreshing-database-values)
    - [Disabling Model Logging](#disabling-model-logging)
- [Querying Activity](#querying-activity)
- [Scoped Causers and Logging Status](#scoped-causers-and-logging-status)
- [Callbacks and Macros](#callbacks-and-macros)
    - [Request Batch UUIDs](#request-batch-uuids)
- [Buffering](#buffering)
    - [Transactions](#transactions)
    - [Flush Boundaries](#flush-boundaries)
    - [Failures and Delivery Guarantees](#failures-and-delivery-guarantees)
- [Cleaning the Log](#cleaning-the-log)
- [Customizing Storage and Actions](#customizing-storage-and-actions)
- [High-Volume Applications](#high-volume-applications)
- [Migrating From Spatie](#migrating-from-spatie)
- [Security](#security)
- [Testing](#testing)
- [Credits](#credits)

<a name="introduction"></a>
## Introduction

Hypervel Activity Log makes it easy to record application activity and Eloquent model events in a queryable database table. You may use the global `activity()` helper to record an activity with a single fluent call.

Hypervel Activity Log is ported from [Spatie Laravel Activity Log](https://github.com/spatie/laravel-activitylog) and adapted for Hypervel's coroutine runtime, with optional write buffering and `ActivityLog` / `activity-log` casing.

<a name="installation"></a>
## Installation

Install the package through Composer:

```shell
composer require hypervel/activity-log
```

Hypervel automatically discovers the package's service provider. Publish the configuration and migration, then run migrations:

```shell
php artisan vendor:publish --tag=activity-log-config
php artisan vendor:publish --tag=activity-log-migrations
php artisan migrate
```

The migration is publish-only so your application can adjust its table, indexes, or morph keys before running it. When [Tenancy](/docs/{{version}}/tenancy#activity-log) is enabled on a fresh install, the migration automatically creates a tenant-scoped UUID schema on the tenant database and `Activity` scopes reads and writes to the current tenant unless `activity_log` is declared global (see [Buffering](#buffering) for captured ownership across multi-tenant flushes).

If your application already migrated the stock `activity_log` table before enabling Tenancy, re-running migrations will not alter it. Declare `activity_log` in `tenancy.schema.global_tables` before enabling Tenancy to retain the existing layout, or add an explicit upgrade migration to backfill `tenant_id` and align your model's primary-key settings before serving tenant traffic.

If you store activities on a separate database connection, customize the published migration to keep a plain indexed `tenant_id` column without a cross-database foreign key to `tenants`. External activity storage sits outside Tenancy's stock tenant table graph and archive operations.

Do not install this package alongside `spatie/laravel-activitylog`. Both packages define `activity()` and use `activity_log` by default, so Composer load order would decide which helper runs.

<a name="morph-key-type"></a>
### Morph Key Type

The published migration uses `nullableMorphs()` for subjects and causers. It follows Hypervel's application-wide morph key type: integer by default, or UUID/ULID when configured at boot.

```php
use Hypervel\Database\Schema\Builder as SchemaBuilder;

public function boot(): void
{
    SchemaBuilder::morphUsingUuids();
}
```

Use `morphUsingUlids()` for ULIDs. Set the type before running the activity migration, and make sure it matches the keys used by every possible subject and causer. Changing the type after the table exists requires an application migration.

<a name="configuration"></a>
## Configuration

The published `config/activity-log.php` contains these settings:

| Key | Default | Purpose |
| --- | --- | --- |
| `enabled` | `true` | Initial logging status for each request or job scope |
| `clean_after_days` | `365` | Default retention used by `activity-log:clean` |
| `clean_batch_size` | `1000` | Maximum rows selected and deleted per cleanup batch |
| `cleanup.enabled` | `false` | Schedule the cleanup command |
| `cleanup.schedule` | `9 4 * * *` | Cron expression for scheduled cleanup |
| `default_log_name` | `default` | Log name used when `activity()` receives `null` |
| `default_auth_driver` | `null` | Guard used to resolve the authenticated causer; `null` uses the current guard |
| `include_soft_deleted_subjects` | `false` | Include soft-deleted subjects without removing other global scopes |
| `activity_model` | package `Activity` model | Model used for reads and writes |
| `default_except_attributes` | `[]` | Attributes excluded from automatic logging for every model |
| `buffer.enabled` | `false` | Enable coroutine-scoped bulk buffering |
| `buffer.batch_size` | `500` | Maximum activity rows handled by each buffered batch |
| `actions.log_activity` | package action | Logging pipeline action |
| `actions.clean_log` | package action | Retention action |

The package configuration reads the following environment variables.

```dotenv
ACTIVITY_LOG_ENABLED=true
ACTIVITY_LOG_CLEAN_BATCH_SIZE=1000
ACTIVITY_LOG_CLEANUP_ENABLED=false
ACTIVITY_LOG_CLEANUP_SCHEDULE="9 4 * * *"
ACTIVITY_LOG_BUFFER_ENABLED=false
ACTIVITY_LOG_BUFFER_BATCH_SIZE=500
```

Hypervel merges package configuration at the top level. Therefore, if your application defines its own `cleanup`, `buffer`, or `actions` group, it should include every value from that group. A custom `buffer` group must contain both `enabled` and `batch_size`, while a custom `actions` group must contain both action classes.

> [!NOTE]
> Configuration is shared by every request in a worker, and configured model and action classes are cached for the worker lifetime. Restart the server and any other long-running processes that use these settings after changing configuration. For request-specific causers or logging status, use the [scoped runtime APIs](#scoped-causers-and-logging-status) instead of changing configuration during a request.

<a name="logging-activity"></a>
## Logging Activity

The helper creates a fresh logger for each root call:

```php
$activity = activity('billing')
    ->performedOn($invoice)
    ->causedBy($user)
    ->event('paid')
    ->withProperties(['gateway' => 'stripe'])
    ->log('Invoice :subject.number was paid by :causer.name');
```

The `log` method returns the activity model, or `null` when logging is disabled. Without buffering, the model has already been saved when it is returned. Buffered activities are inserted at one of the package's [flush boundaries](#flush-boundaries). During [tenant import setup](/docs/{{version}}/tenancy#import-finalizers), tenant-owned activities are saved immediately, even when buffering is enabled.

Each logger chain records one activity. Once `log()` has been called, the logger resets whether logging succeeds, fails, or is skipped. Reusing that logger starts the next chain with the configured default log name.

The `ActivityLog` facade exposes the same fluent methods. `ActivityLog::logger()` returns a fresh logger when you need to hold more than one chain at once.

<a name="subjects-and-causers"></a>
### Subjects and Causers

Use `performedOn()` or `on()` to associate a subject. Use `causedBy()` or `by()` with an Eloquent model or authenticated identifier:

```php
activity()
    ->on($invoice)
    ->by($user)
    ->log('Invoice updated');
```

When no explicit causer is supplied, the current authenticated Eloquent user is resolved lazily just before `tap()` or `log()`. Passing `null` to `causedBy()` is a no-op and still allows that default. Use `causedByAnonymous()` or `byAnonymous()` to make an explicit anonymous decision:

```php
activity()->causedByAnonymous()->log('Automated cleanup completed');
```

Anonymous logging clears both morph columns and any already loaded causer relation.

<a name="properties-and-changes"></a>
### Properties and Changes

Add arbitrary JSON properties with `withProperties()` or `withProperty()`. `withProperties()` replaces any properties already set on the activity, while `withProperty()` adds or overwrites a single key, so call `withProperties()` first when combining them:

```php
activity()
    ->withProperties([
        'request_id' => $requestId,
        'ip' => $request->ip(),
    ])
    ->withProperty('channel', 'api')
    ->log('Request accepted');
```

`withChanges()` sets the activity's `attribute_changes` payload directly, replacing any changes already set on the activity:

```php
activity()
    ->withChanges([
        'attributes' => ['status' => 'paid'],
        'old' => ['status' => 'pending'],
    ])
    ->log('Invoice status changed');
```

Read nested properties through `getProperty()`:

```php
$requestId = $activity->getProperty('request.id');
$fallback = $activity->getProperty('missing', 'unknown');
```

<a name="events-dates-and-log-names"></a>
### Events, Dates, and Log Names

Set an event with `event()` or `setEvent()`, and override the timestamp with `createdAt()`:

```php
use Hypervel\ActivityLog\Enums\ActivityEvent;

activity()
    ->event(ActivityEvent::Updated)
    ->createdAt($occurredAt)
    ->log('Imported activity');
```

The `createdAt()` method uses the activity model's configured created-at column. It cannot be used when that model does not define one.

Use `activity('security')`, `useLog()`, or `inLog()` to select a log. These methods, `LogOptions::useLogName()`, and the `inLog` query scope also accept backed enums. Their backing values are stored as strings. Passing `null` to `activity()` selects `default_log_name`; empty string and `"0"` are valid, distinct log names. Calling `useLog(null)` or `inLog(null)` explicitly sets the pending activity's log name to `null`.

To read the log name back as an enum, register a custom activity model and add the cast to the model's existing casts:

```php
use App\Enums\LogName;
use Hypervel\ActivityLog\Models\Activity as BaseActivity;

class Activity extends BaseActivity
{
    protected function casts(): array
    {
        return [...parent::casts(), 'log_name' => LogName::class];
    }
}
```

<a name="placeholders"></a>
### Placeholders

Descriptions can reference dotted values under `subject`, `causer`, and `properties`:

```php
activity()
    ->performedOn($invoice)
    ->causedBy($user)
    ->withProperty('gateway', 'stripe')
    ->log(':causer.name paid :subject.number through :properties.gateway');
```

Scalar and stringable values expand in descriptions. Enums expand to their backing value or case name. Explicitly present `null` values in `properties` expand to an empty string. For a missing value, a `null` subject or causer attribute, an array, or an object without a string representation, the placeholder stays in the description.

Use `tap()` when the pending activity needs a change that is not covered by the fluent methods:

```php
activity()
    ->tap(function ($activity): void {
        $activity->setAttribute('event', 'approved');
    })
    ->log('Invoice approved');
```

The default causer is available when the tap runs. If the callback replaces or clears the causer, `log()` preserves that choice.

<a name="conditional-logging"></a>
### Conditional Logging

Activity loggers use Hypervel's `Conditionable` concern:

```php
activity()
    ->when($invoice->wasPaid(), fn ($logger) => $logger->event('paid'))
    ->unless($request->user(), fn ($logger) => $logger->causedByAnonymous())
    ->log('Invoice processed');
```

<a name="logging-model-events"></a>
## Logging Model Events

Add `LogsActivity` to a model and return its options:

```php
use Hypervel\Database\Eloquent\Model;
use Hypervel\ActivityLog\Models\Concerns\LogsActivity;
use Hypervel\ActivityLog\Support\LogOptions;

class Invoice extends Model
{
    use LogsActivity;

    public function getActivityLogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['number', 'status', 'total'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
```

By default, the concern records the `created`, `updated`, and `deleted` events, as well as `restored` when the model uses soft deletes. The activity stores current values under `attribute_changes.attributes`, previous update values under `attribute_changes.old`, and deleted values under `old` only.

The default options record the event without selecting model attributes. Use the methods below to choose the values that should be included in `attribute_changes`.

`CausesActivity` adds `activitiesAsCauser()`. `HasActivity` combines `LogsActivity` and `CausesActivity`, and adds `activities()` as an alias for `activitiesAsSubject()`.

<a name="selecting-attributes"></a>
### Selecting Attributes

`LogOptions` provides these selection methods:

- `logOnly([...])` selects explicit direct, JSON, or dotted-relation attributes. `['*']` selects all attributes currently hydrated on the event model.
- `logAll()` is an alias for `logOnly(['*'])`.
- `logFillable()` includes the model's fillable attributes.
- `dontLogFillable()` turns that inclusion off again.
- `logUnguarded()` includes attributes that are not guarded.
- `logExcept([...])` removes selected attributes.

The selected sets are combined, deduplicated, then reduced by `logExcept()` and `default_except_attributes`.

Wildcard and unguarded selection use the attributes present on the event model. They do not issue a query to discover unloaded columns. Use `refreshBeforeLogging()` when a complete post-write row is required.

<a name="dirty-and-empty-changes"></a>
### Dirty and Empty Changes

`logOnlyDirty()` keeps only values that differ between the current and old update snapshots. `dontLogIfAttributesChangedOnly([...])` suppresses the event when the model changed only ignored attributes. Because `updated_at` is not ignored by default, include it alongside any ignored attributes on models that use timestamps (`$timestamps = true`).

Empty activity records are allowed by default. Use `dontLogEmptyChanges()` to skip them, or `logEmptyChanges()` to turn them back on:

```php
return LogOptions::defaults()
    ->logOnly(['status'])
    ->logOnlyDirty()
    ->dontLogIfAttributesChangedOnly(['updated_at'])
    ->dontLogEmptyChanges();
```

<a name="casts-raw-values-and-json-paths"></a>
### Casts, Raw Values, and JSON Paths

Selected values follow Eloquent accessors and casts, including enums, custom date formats, date attributes, intervals, class casts, and modern `Attribute` accessors. When a class cast defines how it serializes its value, Activity Log uses that representation. For example, a collection of non-backed enum cases is recorded as an array of case names. Reading these values for an activity does not change the subject model's attributes, cast values, dirty state, or loaded relations.

Use `useAttributeRawValues()` for stored bytes instead of cast-visible values:

```php
return LogOptions::defaults()
    ->logOnly(['payload', 'secret'])
    ->useAttributeRawValues(['secret']);
```

For normal create and update operations, raw values come from the model's write state. If your model customizes `getDirtyForUpdate()` to transform database values, or a cached cast has been read but not written, the in-memory value may differ from the stored row. Use [database refresh](#refreshing-database-values) when the stored row must be authoritative.

Without refresh, a `restored` event records the values available from the model's restore operation and event snapshot. If you need the complete current database row after a restore, enable refresh and wrap `restore()` in a transaction.

Select a nested JSON value with Eloquent's arrow syntax:

```php
return LogOptions::defaults()->logOnly([
    'settings->notifications->email',
]);
```

The stored change payload uses a matching nested array shape. Selecting the whole column or a parent path records its full value. To record only a safe subset, select those paths explicitly.

<a name="related-attributes"></a>
### Related Attributes

Use a dotted path to read through singular Eloquent relations:

```php
return LogOptions::defaults()->logOnly([
    'customer.name',
    'customer.account.region',
]);
```

Each segment may use the exact relation name, its snake/camel alias, or a relation registered with `resolveRelationUsing()`. The leaf value is the value returned by the related model's attribute accessor or cast. The activity key remains exactly as configured. For example, `customer_profile.name` stays `customer_profile.name` even when traversal calls `customerProfile()`.

A null relation or an omitted relation key on a partially selected model produces the configured key with a null value. Load the foreign key before the write if your audit record needs the old related value. Undefined relations and to-many results throw a clear exception; dotted logging is limited to singular model relations.

Without refresh, direct subject values come from the model event without a query. Dotted relations are live queries. An update can query both the current and old foreign-key paths. If subject and related values must form one database snapshot, perform the write in a transaction with an isolation level that provides the consistency your application needs.

<a name="recorded-events"></a>
### Recorded Events

Customize model events with typed static properties:

```php
use Hypervel\ActivityLog\Enums\ActivityEvent;

protected static array $recordEvents = [
    ActivityEvent::Created->value,
    ActivityEvent::Updated->value,
    ActivityEvent::Retrieved->value,
];

protected static array $doNotRecordEvents = [
    ActivityEvent::Deleted->value,
];
```

`ActivityEvent` contains `Created`, `Updated`, `Deleted`, `Restored`, and `Retrieved`. Other Eloquent model event names may also be placed in `$recordEvents`.

Restoring a soft-deleted model records one `restored` activity rather than a second `updated` activity. Retrieved activities use the hydrated database result already present on the model.

<a name="descriptions-and-log-names"></a>
### Descriptions and Log Names

Customize automatic descriptions and log names through `LogOptions`:

```php
return LogOptions::defaults()
    ->useLogName('billing')
    ->setDescriptionForEvent(
        fn (string $event): string => "Invoice was {$event}",
    );
```

Description closures remain serializable with the model and its active options. Models may also override `getDescriptionForEvent()` and `getLogNameToUse()`.

If the subject defines a public `beforeActivityLogged($activity, $eventName)`, it runs after change transformation and before global callbacks and persistence.

<a name="refreshing-database-values"></a>
### Refreshing Database Values

By default, automatic logging uses the model values from the event. It does not select the subject again, avoiding a query and preventing a later writer's values from being recorded for the current event.

Use `refreshBeforeLogging()` when database defaults, generated columns, or triggers must be included:

```php
public function getActivityLogOptions(): LogOptions
{
    return LogOptions::defaults()
        ->logAll()
        ->refreshBeforeLogging();
}
```

The option applies only to `created`, `updated`, and `restored`. It requires an active transaction on the subject's connection and performs one additional read using that connection without dispatching a `retrieved` event. The `saveOrFail()` method provides a transaction for saves, or you may wrap the write explicitly:

```php
use Hypervel\Support\Facades\DB;

DB::transaction(function () use ($invoice): void {
    $invoice->status = 'paid';
    $invoice->save();
});
```

`restore()` does not create its own transaction, so a refreshed restore must always be wrapped in `DB::transaction()`.

When refresh is enabled, the package selects wildcard, fillable, unguarded, and explicit attributes from the refreshed model. If you override the protected `resolveModelForLogging()` method, selection is re-run against the model returned by your override.

Refreshing does not add a pre-write query. On a partially selected model, a newly refreshed column has no guaranteed old value and can appear as changed from `null`. Load every old value needed by the audit record before the write.

<a name="disabling-model-logging"></a>
### Disabling Model Logging

Disable or re-enable one subject instance without changing the rest of the request:

```php
$invoice->disableLogging();
$invoice->touch();
$invoice->enableLogging();
```

The public `$enableLoggingModelsEvents` property remains available for advanced model integrations.

<a name="querying-activity"></a>
## Querying Activity

The default model provides attributed scopes for log, causer, subject, and event:

```php
use Hypervel\ActivityLog\Enums\ActivityEvent;
use Hypervel\ActivityLog\Models\Activity;

$activities = Activity::query()
    ->inLog('billing', 'security')
    ->forSubject($invoice)
    ->causedBy($user)
    ->forEvent(ActivityEvent::Updated)
    ->latest('id')
    ->paginate();
```

`inLog()` accepts individual names, an array, or both. `forEvent()` accepts an `ActivityEvent` or string.

Access the polymorphic relations and JSON values normally:

```php
$subject = $activity->subject;
$causer = $activity->causer;
$newStatus = $activity->attribute_changes['attributes']['status'] ?? null;
$requestId = $activity->getProperty('request.id');
```

Enable `include_soft_deleted_subjects` when the `subject` relation should remove `SoftDeletingScope`. Other subject global scopes remain active.

JSON queries use your database driver's normal Eloquent syntax:

```php
Activity::query()
    ->where('properties->request_id', $requestId)
    ->get();
```

Add application-specific JSON indexes only for measured predicates; index syntax and useful operator classes differ across supported databases.

<a name="scoped-causers-and-logging-status"></a>
## Scoped Causers and Logging Status

Default causers and logging status are scoped to the current request, command, or job coroutine. You may set them in middleware or while handling a command or job. Do not set request-specific values from a service provider's `boot()` method.

```php
use Hypervel\ActivityLog\Facades\ActivityLog;

return ActivityLog::defaultCauser(
    $serviceAccount,
    fn () => $next($request),
);
```

Within this scope the selected causer takes precedence over `causedBy()` and custom resolution callbacks. Use `causedByAnonymous()` for an anonymous entry. The callback form restores the previous causer in a `finally` block and nests safely. Without a callback, `defaultCauser()` changes the remainder of the current scope.

For advanced identifier mapping, configure the scoped resolver:

```php
use Hypervel\ActivityLog\Support\CauserResolver;

$resolver = app(CauserResolver::class);
$resolver->resolveUsing(function ($subject) use ($tenant) {
    return $subject === null
        ? $tenant->systemUser
        : $tenant->users()->findOrFail($subject);
});
```

The callback may return an Eloquent model, integer/string auth identifier, or null. Invalid results throw without rendering object contents.

Disable the current scope directly or around one callback:

```php
ActivityLog::disableLogging();

$result = ActivityLog::withoutLogging(function () use ($invoice) {
    return $invoice->recalculate();
});

ActivityLog::enableLogging();
```

`withoutLogging()` restores the prior status even when nested or when the callback throws.

<a name="callbacks-and-macros"></a>
## Callbacks and Macros

Register global callbacks and logger macros during worker boot:

```php
use Hypervel\Database\Eloquent\Model;
use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\ActivityLog\Facades\ActivityLog;

ActivityLog::beforeLogging(
    static function (ActivityContract&Model $activity): void {
        // Resolve request or tenant state here, when the callback runs.
    },
);

ActivityLog::macro('forImport', function (string $importId) {
    return $this->withProperty('import_id', $importId);
});
```

Callbacks run in registration order after description placeholders, action change transformation, and the subject's `beforeActivityLogged()` hook. They run before either immediate persistence or buffer insertion.

Because callbacks remain registered for the worker lifetime, they should not capture a request, model, user, or tenant from `boot()`. Instead, resolve request-specific state inside the callback when it runs.

Macros run on fresh logger instances. `flushMacros()` and `LogActivityAction::flushState()` are boot/test cleanup tools, not request APIs.

Use `ActivityLog::mixin($object)` to register the closures returned by its public and protected methods as macros. `ActivityLog::hasMacro($name)` checks whether a macro is registered.

<a name="request-batch-uuids"></a>
### Request Batch UUIDs

Store a grouping value in coroutine context when several activities from one request or job should share an identifier:

```php
use Hypervel\Context\CoroutineContext;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\ActivityLog\Facades\ActivityLog;

ActivityLog::beforeLogging(function (ActivityContract&Model $activity): void {
    $batchUuid = CoroutineContext::getOrSet(
        '__app.activity-batch-uuid',
        static fn (): string => (string) Str::uuid7(),
    );
    /** @var Collection<string, mixed> $properties */
    $properties = $activity->getAttribute('properties');

    $activity->setAttribute('properties', $properties->put('batch_uuid', $batchUuid));
});
```

The callback is application code, so choose a key in your application's context namespace. Do not use `__activity-log.*`; that namespace is reserved for package-owned state. Creating the UUID directly in `boot()` would group every request served by the worker under one value.

The default schema stores this UUID in `properties`; it does not add a `batch_uuid` column.

<a name="buffering"></a>
## Buffering

When one request or job records many activities, buffering can reduce database load by combining them into bounded bulk inserts:

```dotenv
ACTIVITY_LOG_BUFFER_ENABLED=true
ACTIVITY_LOG_BUFFER_BATCH_SIZE=500
```

Buffered activities are kept in memory for the current coroutine and are never combined with activities from another request or job. The buffer is created only when the first activity needs it.

> [!WARNING]
> A worker crash can lose activities still in memory. If those activities must survive a crash, use a durable queue or transactional outbox.

The buffer writes each bounded batch in one transaction. Consecutive activities with the same columns share an insert. This preserves logging order and lets the database apply defaults to omitted columns. The activity model controls its timestamps. When [Tenancy](/docs/{{version}}/tenancy#activity-log) owns the activity table, the buffer captures each entry's tenant when added, locks the batch's owners through commit so deferred writes cannot bypass a purge fence, and splits consecutive inserts by owner under per-owner restricted sessions when PostgreSQL RLS applies to the activity connection (without RLS, compatible rows across owners still share one bulk insert). If any owner in the batch becomes archived, import-frozen, purge-started, or missing before flush, the entire batch is rejected atomically and is not replayed on later flushes.

Before enabling buffering, keep these differences in mind:

- the returned model keeps any preassigned or Eloquent-generated UUID/ULID key, but it does not receive a database-generated ID from the later bulk insert; query the persisted row after flush when that ID is needed;
- bulk inserts bypass activity model `creating`, `saving`, `created`, and `saved` events;
- placeholders, action transformations, subject hooks, global callbacks, and timestamp preparation run before buffering;
- an activity whose table or connection differs from the buffer's captured target is rejected.

A UUID/ULID key can therefore exist before the row is persisted. Do not treat a non-null key as proof of persistence while buffering.

<a name="transactions"></a>
### Transactions

A buffered activity prepared inside a transaction on the activity model's connection becomes eligible for insertion when the outer transaction commits. Rolling back discards it. Savepoint order is preserved. If the subject uses a different connection, its transaction does not control the activity write, even when the activity was recorded by a model event.

When the activity and domain models share a connection, buffered activities are written in a new transaction after the domain transaction commits. A crash between the two commits can lose the activity. On a separate connection, the activity can be written before the domain transaction finishes.

If the activity must commit atomically with domain data, disable buffering and write it immediately using the same transaction and connection. If delivery to a separate audit database must be guaranteed for each committed domain change, write an outbox record in the domain transaction and have a worker deliver it to the audit database.

Calling `ActivityBuffer::flush()` while the buffer has work and its activity connection has an open application transaction throws. It drains rows in call order and stops at the first activity whose transaction outcome is still pending.

Normal applications should rely on lifecycle flushing. Advanced code may resolve the scoped `ActivityBuffer` and call `flush()` after its activity-connection transaction has completed when it needs an earlier persistence boundary.

<a name="flush-boundaries"></a>
### Flush Boundaries

Activities are flushed when the configured batch size is reached and at the following lifecycle boundaries:

- application termination for HTTP and console scopes;
- completion of every asynchronous job attempt, including failed and retryable attempts;
- coroutine exit as a fallback for activities recorded by an ad-hoc coroutine.

Synchronous jobs share their caller's coroutine and are flushed at the caller's enclosing lifecycle boundary. Failures from normal application and asynchronous job flushes are thrown to the caller. If the coroutine-exit fallback cannot persist an activity, Hypervel reports the failure through its exception handler.

The buffer remains available for the full scope. Therefore, if a later termination callback records another activity after an earlier flush, the coroutine-exit fallback will still persist it.

<a name="failures-and-delivery-guarantees"></a>
### Failures and Delivery Guarantees

Rows that are already being inserted cannot be selected again if a callback records more activity during that insert. Any additional finite work is flushed at the same lifecycle boundary.

The package does not automatically retry an attempted batch. If an insert fails, the failed batch is removed from the in-memory buffer and the original failure is thrown or reported. Rows that have not yet been attempted remain eligible for a later flush.

If the database cannot confirm whether a `COMMIT` succeeded, the package cannot safely retry the batch without risking duplicates. In this case, delivery is necessarily uncertain.

Do not configure a query hook or committed-event listener that records another activity for every activity-log insert or commit. This would cause each activity insert to create another activity indefinitely. Exclude activity-log persistence from such hooks or listeners.

<a name="cleaning-the-log"></a>
## Cleaning the Log

Delete activities older than the configured retention period:

```shell
php artisan activity-log:clean
```

Override the age or restrict cleanup to one log:

```shell
php artisan activity-log:clean --days=90
php artisan activity-log:clean billing --days=30
```

The command asks for confirmation in production unless `--force` is supplied. Days and configured batch sizes must be positive integers. When [Tenancy](/docs/{{version}}/tenancy#activity-log) is enabled, running the command under a tenant cleans only that tenant, while running it centrally cleans expired rows for writable owners including the landlord without touching archived, purge-started, or import-frozen tenants.

Cleanup repeatedly selects and deletes at most `clean_batch_size` rows, ordered by the activity model's configured created-at column and primary key. Both steps retain model global scopes and repeat the age/log predicate, so a row changed between selection and deletion is protected.

Scheduled cleanup is off by default. Set `cleanup.enabled` in `config/activity-log.php` to run `activity-log:clean --force` daily at 04:09. Change `cleanup.schedule` to choose another time. You can keep scheduled cleanup enabled when activity logging is off.

The published migration includes `(created_at, id)` and `(log_name, created_at, id)` indexes for global and per-log cleanup. If your activity model renames its created-at column, update both indexes in the adapted migration to use that column. Large deletes still create normal database maintenance work; monitor table growth, replication lag, and driver-specific vacuum/reclaim needs.

The default cleanup action honors a renamed created-at column. If the activity model does not define a created-at column, provide a custom cleanup action for the schema.

<a name="customizing-storage-and-actions"></a>
## Customizing Storage and Actions

The configured activity model must extend Eloquent `Model`, implement `Contracts\Activity`, be concrete, and have no required constructor arguments. Extending the package model is the simplest way to preserve casts, relations, scopes, and property lookup:

```php
use Hypervel\ActivityLog\Models\Activity as BaseActivity;
use UnitEnum;

class Activity extends BaseActivity
{
    protected UnitEnum|string|null $connection = 'audit';

    protected ?string $table = 'audit_entries';
}
```

Set `activity_model` to the class and adapt the published migration. For a dedicated audit database, set the connection on both sides of each relationship. For example, set `$connection = 'audit'` on the activity model and `$connection = 'mysql'` on the subject and causer models. Eloquent inherits the parent model’s connection when the related model leaves its connection unset. This applies when reading a subject or causer from an activity and when reading activity history from a subject or causer.

Custom actions must extend `LogActivityAction` or `CleanActivityLogAction`. Set them in `actions.log_activity` and `actions.clean_log`. The service container honors explicit bindings and otherwise creates a fresh action for each operation. Useful protected extension points include:

- `LogActivityAction::transformChanges()`, `beforeActivityLogged()`, `shouldBuffer()`, and `save()`;
- `CleanActivityLogAction::getCutOffDate()` and `deleteOldActivities()`.

Keep the logging pipeline order when extending it: placeholders, change transformation, subject hook, global callbacks, then persistence/buffering.

The `LogsActivity::attributesToBeLogged()` and `LogsActivity::extractChanges()` methods are public for model and action integrations. You may also override the protected event selection and change-building methods. When overriding snapshot selection, make sure your implementation provides the query and transaction consistency required by your application.

If your custom action uses [raw queries](/docs/{{version}}/tenancy#raw-queries), constrain them to the intended tenant.

<a name="high-volume-applications"></a>
## High-Volume Applications

Choose each cost deliberately:

- select only audit-useful attributes and exclude large or sensitive payloads;
- use `logOnlyDirty()` and `dontLogEmptyChanges()` when unchanged snapshots provide no value;
- keep the default no-query subject snapshot unless generated database values are required;
- every dotted relation path adds live relation work, and updates may need current and old paths;
- enable buffering when a single scope produces enough rows to benefit from bounded bulk inserts;
- paginate activity queries by an indexed order rather than loading the full history;
- run bounded cleanup often enough that retention does not create a large backlog;
- add composite or JSON indexes from measured application queries, not as generic defaults.

The package does not sample or silently drop routine activity to reduce load. If the application cannot retain every event, define that policy explicitly before calling the logger or move durable high-volume ingestion through an outbox/queue designed for it.

<a name="migrating-from-spatie"></a>
## Migrating From Spatie

Remove `spatie/laravel-activitylog` before installing this package. Update namespaces from `Spatie\Activitylog` to `Hypervel\ActivityLog`, rename published configuration to `activity-log.php`, and update command/config references to `activity-log` casing. The `activity()` helper remains available.

For a Spatie 5.x installation:

1. Confirm the existing `activity_log` columns and morph key types match the Hypervel model policy.
2. Reuse the existing table; do not run the package's create migration against it.
3. Publish/copy the complete Hypervel configuration. A partial hand-maintained `buffer` group must add `batch_size` because the group replaces the package default.
4. In an application migration, add the two cleanup indexes described above, using your activity model's created-at column and inspecting existing names and duplicates.
5. Remove a standalone `log_name` index only after confirming its real name and that no application query needs a different index shape; the composite per-log cleanup index already has `log_name` as its left prefix.
6. On PostgreSQL, consider converting `attribute_changes` and `properties` from `json` to `jsonb` after reviewing locks, table size, and dependent indexes. MySQL and MariaDB already use their compatible JSON representation.

For Spatie 4.x or older data, first complete Spatie's supported schema/data upgrade to 5.x. Older layouts can combine changes with properties and can contain historical batch columns; this package does not guess how to rewrite that application data.

New dotted relation entries keep the configured key. Historical Spatie rows may contain the resolved PHP relation method spelling when configuration used a snake/camel alias. Keep configuration spelling aligned with the relation method when key continuity matters, or make reports understand both historical and new keys.

Review custom models, actions, callbacks, and tests for these public differences:

- names use `ActivityLog` / `activity-log`;
- `activity()` selects the default log name only for `null`, not empty string or `"0"`;
- automatic logging does not call `fresh()` unless `refreshBeforeLogging()` is enabled inside a transaction;
- dotted relation keys retain the configured spelling;
- buffering is coroutine-scoped and bounded; a transaction on a separate subject connection does not defer or discard an activity write;
- `setLogStatus()` is replaced by `enableLogging()`, `disableLogging()`, and `withoutLogging()`;
- Hypervel clears registered callbacks between tests.

<a name="security"></a>
## Security

When selecting all, fillable or unguarded attributes, Activity Log excludes names protected by the [old input rules](/docs/{{version}}/sensitive-data#old-input). Explicitly selected names take precedence. Selection checks attribute names, so review the contents of nested JSON attributes too.

Store only the attribute and property values you intend to retain:

- use `logOnly()` to select safe fields, then `logExcept()` and `default_except_attributes` to exclude passwords, tokens, secrets, encrypted payloads, payment details, and unnecessary personal data;
- redact or replace values in a custom action/global callback before persistence;
- apply authorization and tenant scopes to every activity query;
- escape descriptions and properties when rendering them; audit content can contain user input;
- choose retention periods from legal and operational requirements, then run cleanup consistently;
- protect database backups and replicas to the same standard as the primary audit table.

`useAttributeRawValues()` can expose ciphertext or raw database encodings. It does not make a sensitive value safe to log.

<a name="testing"></a>
## Testing

Use `withoutLogging()` around setup work that should not create audit rows, then assert stored activities through the normal model:

```php
use Hypervel\ActivityLog\Facades\ActivityLog;
use Hypervel\ActivityLog\Models\Activity;

ActivityLog::withoutLogging(fn () => $this->seedReferenceData());

$invoice->markPaid();

$activity = Activity::query()->latest('id')->firstOrFail();

$this->assertSame('updated', $activity->event);
$this->assertSame('paid', $activity->attribute_changes['attributes']['status']);
```

Hypervel's PHPUnit extension clears `beforeLogging()` callbacks and logger macros after each test. Causer, logging status, and buffer state are isolated by each test's coroutine and application lifecycle.

When buffering is enabled in a test, finish the request or job, or call `ActivityBuffer::finalizeCurrent()` after any application transaction commits, before asserting database rows. With `RefreshDatabase` or `DatabaseTransactions`, the buffer writes eligible rows inside the test’s wrapping transaction so its rollback removes them.

<a name="credits"></a>
## Credits

Hypervel Activity Log began as a port of [Spatie’s Laravel Activity Log](https://github.com/spatie/laravel-activitylog) and has been adapted for Hypervel’s coroutine runtime.
