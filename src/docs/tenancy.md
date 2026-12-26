# Tenancy

- [Introduction](#introduction)
    - [Automatic Tenant Behavior](#automatic-tenant-behavior)
- [Installation](#installation)
- [Tenant Models](#tenant-models)
    - [Custom Tenant Models](#custom-tenant-models)
    - [The Landlord Tenant](#the-landlord-tenant)
- [Current Tenant Context](#current-tenant-context)
    - [Running Code for a Tenant](#running-code-for-a-tenant)
    - [Dependency Injection](#dependency-injection)
    - [Explicit Bypass](#explicit-bypass)
- [Tenant-Owned Models](#tenant-owned-models)
    - [Migrations](#migrations)
    - [Tenant Ownership](#tenant-ownership)
    - [Relationships](#relationships)
    - [Raw Queries](#raw-queries)
    - [Validation](#validation)
- [Tenant Resolution](#tenant-resolution)
    - [Roles and Surfaces](#roles-and-surfaces)
    - [Domain Resolution](#domain-resolution)
    - [Path Resolution](#path-resolution)
    - [Header Resolution](#header-resolution)
    - [Token Resolution](#token-resolution)
    - [Middleware](#middleware)
- [Domains and URLs](#domains-and-urls)
    - [Platform Domains](#platform-domains)
    - [Custom Domains](#custom-domains)
    - [Generating Tenant URLs](#generating-tenant-urls)
    - [Cross-Origin Requests](#cross-origin-requests)
- [Authentication and Access](#authentication-and-access)
    - [Tenant-Owned Authenticatables](#tenant-owned-authenticatables)
    - [Tenant Access Grants](#tenant-access-grants)
    - [Sessions](#sessions)
    - [Session Handoff](#session-handoff)
    - [Impersonation](#impersonation)
- [Database Notifications](#database-notifications)
- [Queues and Coroutines](#queues-and-coroutines)
- [Broadcasting](#broadcasting)
- [Cache, Redis, and Rate Limiting](#cache-redis-and-rate-limiting)
- [Tenant Filesystems](#tenant-filesystems)
- [Lifecycle and Maintenance](#lifecycle-and-maintenance)
- [Events](#events)
- [Data Operations](#data-operations)
    - [Schema Classification](#schema-classification)
    - [Archive Transformers](#archive-transformers)
    - [Schema Checks](#schema-checks)
    - [Purge](#purge)
    - [Export and Import](#export-and-import)
        - [Independent Datasets](#independent-datasets)
        - [Import Finalizers](#import-finalizers)
    - [PostgreSQL Row-Level Security](#postgresql-row-level-security)
- [Optional Integrations](#optional-integrations)
    - [Saloon](#saloon)
    - [Sanctum](#sanctum)
    - [JWT](#jwt)
    - [Fortify](#fortify)
    - [Passkeys](#passkeys)
    - [Passport](#passport)
    - [OpenID Connect](#openid-connect)
    - [Permission](#permission)
    - [Pennant](#pennant)
    - [AI SDK](#ai-sdk)
    - [Activity Log](#activity-log)
    - [Nested Set](#nested-set)
    - [Head](#head)
    - [Telescope](#telescope)
    - [Sentry](#sentry)
    - [Horizon](#horizon)
    - [OpenTelemetry](#opentelemetry)
    - [gRPC](#grpc)
    - [MCP](#mcp)
    - [Scout](#scout)
- [Adding Tenancy Support to a Package](#package-development)
- [Console Commands](#console-commands)
    - [Tenant-Aware Application Commands](#tenant-aware-application-commands)
- [Testing](#testing)
- [Bypassing Tenant Protection](#bypassing-tenant-protection)

<a name="introduction"></a>
## Introduction

The Hypervel tenancy package provides single-database, shared-schema tenancy.
Every tenant-owned row has a non-null `tenant_id`, which the package uses to
isolate Eloquent models, queues, sessions, authentication, cache entries,
filesystems, broadcasts, and supported framework integrations.

Hypervel stores the current tenant in coroutine context. It does not switch
database connections, schemas, table prefixes, or global configuration during
a request. Therefore, requests for different tenants may safely share the same
long-running worker and connection pools.

Use a tenant as the highest level of isolation in your application. Teams,
projects, and workspaces should belong to a tenant rather than replace one.
Tenancy is always enabled once the package is installed, so a single-tenant
installation should contain one tenant.

<a name="automatic-tenant-behavior"></a>
### Automatic Tenant Behavior

The package automatically applies the current tenant to the following areas:

| Area | Automatic behavior |
|---|---|
| Eloquent | `TenantScoped` limits reads and writes to the current tenant and rejects missing or mismatched ownership. |
| Requests and URLs | Tenant middleware selects the tenant, guard, session policy, and URL defaults for the current role. |
| Sessions and auth | Strict sessions bind each active guard to one tenant. Cached tenant-owned users and password-reset tokens use tenant-partitioned keys. |
| Queues | Jobs restore their captured tenant before hydrating log context or unserializing queued models, and unique, debounce, and overlap locks scope by tenant. |
| Child coroutines | A child receives its own copy of the parent's tenant context. Scope bypass is not inherited. |
| Broadcasting | Tenant channels use the `t1.{tenant-uuid}.{channel}` prefix. |
| Named rate limiters | Limits are partitioned by tenant unless their policy is marked `globally()`. |
| Integrations | Database notifications, Activity Log, Sanctum, JWT, Fortify, Passkeys, and Passport credentials, Saloon connected accounts and cached responses, Permission rows, Pennant feature flags, AI SDK conversations and cached embeddings, Scout searches, and tenant-aware gRPC calls are limited to the current tenant when installed and configured. |

Named resources require an explicit tenant-aware choice. Select a tenant cache
store or disk, use `tenant_scoped_key()` for raw Redis structures, and use the
tenant-aware Scout and gRPC APIs. Direct drivers, SDKs, raw SQL, and transport
clients do not receive tenant protection unless they use an integration described below.

<a name="installation"></a>
## Installation

Install the package with Composer:

```shell
composer require hypervel/tenancy
```

The service provider is discovered automatically and loads the migrations for
tenants, domains, access grants, handoffs, impersonations, and purges. Run the
install command to publish the configuration and configure your environment:

```shell
php artisan tenancy:install
```

The installer prompts for your app-surface tenant resolver (`domain` or `path`),
an optional platform base domain for subdomains, and your user ownership model
(`shared` or `tenant-owned`). You can also pass `--resolver`, `--domain`, and
`--users` directly, or run with `--no-interaction` to accept the defaults
(`domain` and `shared`). It writes `TENANCY_APP_RESOLVER`,
`TENANCY_URL_ORIGIN_ROLE`, and (when provided) `TENANCY_PLATFORM_BASE_DOMAIN` to
`.env` without overwriting existing entries, and prints targeted next steps.

Tenancy generates UUIDs for its own records, while your users and application
records keep their native keys. Integer user keys need no ID setup; UUID and
ULID applications should call `Schema::morphUsingUuids()` or
`Schema::morphUsingUlids()` during application boot before migrating. If you
configure a custom access-grants model with a different table name, Tenancy
skips its stock `tenant_access_grants` migration so your application migration
owns that table.

Before migrating and running `tenancy:schema:check`, configure user ownership:

- **Shared users (default):** Keep the stock traits on `App\Models\User`,
  implement `HasTenantAccess`, add `HasTenantAccessGrants`, and list `'users'`
  in `tenancy.schema.global_tables` in `config/tenancy.php` (see
  [Tenant Access Grants](#tenant-access-grants)).
- **Tenant-owned users:** See
  [Tenant-Owned Authenticatables](#tenant-owned-authenticatables). Implement
  `HasTenantAccess` with `TenantScoped` on `App\Models\User` and configure
  `auth.passwords.users` with `'driver' => 'cache'` and `'store' => 'tenant'`.
  On a fresh schema, keep `$table->string('email')` in your `users` migration
  without chaining `->unique()`, then add `$table->tenantUuid(indexed: false)`
  and `$table->tenantUnique('email')` (the compound unique index already starts
  with `tenant_id`). On an already-migrated application, write a new migration
  that adds nullable `tenant_id`, backfills existing rows to their known owners,
  makes `tenant_id` non-null with a foreign key to `tenants`, and replaces the
  global `email` unique index with `$table->tenantUnique('email')`.

For fresh installations, stock migrations for Sanctum, Passport, OpenID Connect,
Permission, Pennant, AI SDK, and Activity Log automatically create tenant-aware
schemas when Tenancy is enabled—publish and run them normally without replacement
migrations. If your
application already migrated any of those tables before enabling Tenancy, write
an explicit conversion migration rather than rerunning create migrations (for an
existing global Pennant `features` table, either keep that store global with
`'partitioned' => false` or stop unpartitioned readers and writers and convert
the table before switching layouts; see
[Pennant partitioning](/docs/{{version}}/pennant#partitioning)). For Passport, configure
`passport.tenancy.clients` and `passport.tenancy.servers` before migrating (see
[Passport](#passport)). For fresh Saloon connected accounts, generate the account
migration with `php artisan make:oauth-accounts-table` (see [Saloon](#saloon)).
For fresh database notifications, generate the migration with
`php artisan make:notifications-table` and keep Hypervel's standard `Notifiable`
concern (see [Database Notifications](#database-notifications)).
After publishing the migrations your application needs, migrate and check the schema:

```shell
php artisan migrate
php artisan tenancy:schema:check
```

For shared users, after migrating and creating tenants, grant access with
`$user->grantTenantAccess($tenant)` (or backfill `tenant_access_grants` for
existing users on an already-migrated application).

Tenancy ships ready-to-use defaults for the `tenancy-data` queue connection,
the `tenant` filesystem disk (backed by `tenant-local`), and the `tenant` cache
store (when a Redis cache store is configured). Tenant data operations require
Hypervel's scheduler and a worker listening to the `tenancy-data` queue
(`php artisan queue:work tenancy-data --queue=tenancy-data`). Configure an
export disk before running tenant exports or imports.

The package supports one application database connection. The configured
tenant model may explicitly name `database.default`, but it may not select a
different connection. Tenant rows, tenant-owned rows, foreign keys, data
operations, and optional row-level security all use that same database.

<a name="tenant-models"></a>
## Tenant Models

The package's `Tenant` model uses UUIDv7 keys and supports the following
lifecycle states:

- `provisioning`
- `active`
- `suspended`
- `maintenance`
- `archived`

Create and transition tenants through the package actions or console commands
instead of assigning lifecycle columns directly:

```shell
php artisan tenants:create "Acme" acme
php artisan tenants:activate acme
php artisan tenants:suspend acme
php artisan tenants:maintenance acme
php artisan tenants:maintenance acme --disable
php artisan tenants:archive acme
php artisan tenants:restore acme
```

The package prevents deleting a tenant through normal Eloquent methods. To
permanently delete a tenant, use the purge command so the package can check its
state, recovery window, related data, external resources, and active
operations first.

Because tenant slugs may change, durable references should use the tenant UUID.
The `shortKey()` method returns a base36 representation of the same UUID for
compact route parameters; it is not a separate stored identifier.

<a name="custom-tenant-models"></a>
### Custom Tenant Models

You may extend the package model to add application relationships, casts, or
attributes:

```php
<?php

namespace App\Models;

use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Tenancy\Models\Tenant as BaseTenant;

class Tenant extends BaseTenant
{
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }
}
```

Set the model in `config/tenancy.php`:

```php
'tenant_model' => App\Models\Tenant::class,
```

The model must continue using the package's tenant contract and table. If it
declares a database connection, the connection name must match
`database.default`.

Tenant settings are stored in the tenant model's JSON column. Use the
`TenantSettings` service instead of changing this column directly. The service
locks the tenant row during each change, prevents changes in read-only states,
refreshes affected tenant disks, and updates the current tenant model:

```php
$settings->set($tenant, 'storage.bucket', 'acme-uploads');
$settings->forget($tenant, 'storage.legacy_key');
$settings->replace($tenant, ['plan' => 'enterprise']);
```

<a name="the-landlord-tenant"></a>
### The Landlord Tenant

The landlord is stored as a tenant with the nil UUID
`00000000-0000-0000-0000-000000000000`. It follows the same foreign-key and
ownership rules as every other tenant, but does not appear in customer tenant
lists and cannot be resolved publicly or purged.

The root migration inserts the landlord automatically. If you ever need to
recreate it idempotently, run the supplied seeder:

```php
$this->call(\Hypervel\Tenancy\Database\Seeders\LandlordSeeder::class);
```

Only a configured landlord surface may select the landlord tenant. Its
registrable domain must differ from tenant and central surfaces, preventing
browser cookies from crossing between them. Each server worker checks existing
tenant domains at startup. When changing the landlord domain during a rolling
deployment, pause tenant domain writes until all servers and queue workers
are using the new configuration.

<a name="current-tenant-context"></a>
## Current Tenant Context

Use the helpers, facade, or `TenancyManager` to inspect the current tenant:

```php
use Hypervel\Tenancy\Facades\Tenancy;

$tenant = tenant();
$tenant = Tenancy::tenant();
$tenant = tenancy()->tenant();
$key = Tenancy::tenantKey();

if (Tenancy::hasTenant()) {
    // ...
}
```

`tenant()` returns `null` when no tenant has been established.
`tenantOrFail()` throws when a tenant is required.

<a name="running-code-for-a-tenant"></a>
### Running Code for a Tenant

To run code for a specific tenant, use the `forTenant` method:

```php
$result = Tenancy::forTenant($tenant, function () {
    return Project::query()->count();
});
```

When the callback finishes, Hypervel restores the previous tenant, role,
resolution information, and bypass state, even if the callback throws. You may
pass a tenant model or UUID. Use `forLandlord` to run a callback under the
landlord tenant with the same restoration guarantees:

```php
Tenancy::forLandlord(function () use ($user, $notice) {
    $user->notify($notice);
});
```

To run the same operation for several tenants, use the `runForEach` method:

```php
$result = Tenancy::runForEach(
    null,
    fn ($tenant) => $auditor->inspect($tenant),
);
```

The returned `TenantBatchResult` contains the attempted and successful counts,
along with any failures keyed by tenant UUID. Cancelling the current coroutine
stops the batch immediately. A `null` selection processes every customer
tenant in every lifecycle state. Pass `includeLandlord: true` to include the
landlord. Builders are processed in ascending primary-key order by default.
A descending primary-key order is honored, as is an explicit order with a
limit. Pass an iterable to control traversal order yourself. The `tenants:run`
command provides the same behavior for Artisan commands.

<a name="dependency-injection"></a>
### Dependency Injection

The current tenant may be injected through the `Tenant` contract:

```php
use Hypervel\Tenancy\Contracts\Tenant;

class DashboardController
{
    public function __invoke(Tenant $tenant): array
    {
        return ['tenant' => $tenant->getTenantKey()];
    }
}
```

You may also use the `CurrentTenant` parameter attribute when a concrete model
type is needed:

```php
use App\Models\Tenant;
use Hypervel\Tenancy\Attributes\CurrentTenant;

public function show(#[CurrentTenant] Tenant $tenant): array
{
    return $tenant->toArray();
}
```

Both forms fail when no tenant is current.

Using `#[CurrentTenant]` in the constructor of an unbound service scopes the
service to the current execution. Its tenant is the one captured when the
service was resolved. Use method injection or read the tenant from
`TenancyManager` in services that switch tenants or live across requests.
Injecting the plain `Tenant` contract does not scope a service.

<a name="explicit-bypass"></a>
### Explicit Bypass

Some trusted maintenance work must read across tenants. Bypass the tenant
scope for that operation only:

```php
$tenants = Tenancy::withoutTenantScope(
    fn () => Project::query()->orderBy('tenant_id')->get(),
);
```

The previous bypass state is restored after the callback, even when it throws.
Bypass does not carry over to queued jobs or child coroutines, and model
ownership checks remain active outside the callback. The `tenancy.bypass`
middleware provides the same behavior for trusted routes.

Use bypass only for trusted, cross-tenant operations. Direct SDK access, raw
SQL, quiet Eloquent methods, and disabled middleware also bypass some tenant
protection and remain the responsibility of your application.

<a name="tenant-owned-models"></a>
## Tenant-Owned Models

Add the `TenantScoped` concern to every directly tenant-owned Eloquent model:

```php
<?php

namespace App\Models;

use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Concerns\TenantScoped;

class Project extends Model
{
    use HasUuids;
    use TenantScoped;
}
```

The trait adds the tenant relationship and automatically scopes Eloquent reads
and writes. A query without tenant context throws an exception instead of
returning an empty or unscoped result. When `tenant_id` is selected, loading a
model owned by another tenant also throws, even if the global scope has been
removed. Partial reads such as `value('name')` and `first(['id'])` retain the
query's tenant filter without requiring the owner column. Models loaded without
that column cannot be eventfully saved or deleted. Deliberately removing the
global scope removes query filtering; a partial result without `tenant_id`
cannot receive the additional hydration ownership check.

When creating a model, the trait fills its tenant key automatically. You may
provide the same key explicitly, but a different key is rejected before the
query runs. Builder updates and deletes are limited to the current tenant and
cannot change ownership or lifecycle columns.

<a name="migrations"></a>
### Migrations

Use the tenancy Blueprint macros to create direct ownership and composite
foreign keys:

The `tenantUuid` method creates the required tenant UUID, restricted foreign
key, and a standalone index by default. Pass `indexed: false` only when another
index in the same blueprint already begins with `tenant_id`, as the `projects`
example below does.

```php
Schema::create('projects', function (Blueprint $table) {
    $table->uuid('id')->primary();
    $table->tenantUuid(indexed: false);
    $table->string('slug');
    $table->string('name');
    $table->timestamps();

    $table->tenantUnique('slug');
    $table->tenantUnique('id');
});

Schema::create('tasks', function (Blueprint $table) {
    $table->uuid('id')->primary();
    $table->uuid('tenant_id');
    $table->foreignUuid('project_id');
    $table->sameTenantForeign(
        'projects',
        'project_id',
    );
    $table->index(['tenant_id', 'project_id']);
});
```

The `tenantUnique` method makes a value unique within each tenant.
The parent table must use `tenantUnique('id')` before another table references
its `id` through `sameTenantForeign`.

Declare the local key column explicitly with `foreignId`, `foreignUuid`,
`foreignUlid`, or `foreignIdFor` before calling `sameTenantForeign`. The macro
attaches only the composite `(tenant_id, local_key)` foreign key constraint on
both table creations and alterations. These composite keys prevent a row from
referencing data owned by another tenant. Add an index beginning with
`tenant_id` and the related key, in that order, unless a wider tenant-prefixed
unique or query index already covers them. For scalar user-reference columns
that follow your application's morph key type, use `Blueprint::morphKey`.

> [!WARNING]
> If a table has a composite foreign key that references the same table, use
> MySQL 8.4 LTS until [MySQL bug #121444](https://bugs.mysql.com/bug.php?id=121444) is fixed.
> With the default settings, MySQL 9.7.4 can accept an insert that references
> a missing row or a row belonging to another tenant.

<a name="tenant-ownership"></a>
### Tenant Ownership

Every tenant-owned table needs its own non-null `tenant_id` and an index that
begins with `tenant_id` and covers every row, not a partial index, because
purges, exports, and tenant-scoped queries find a tenant's rows by that column
alone. An existing composite or unique index that begins with `tenant_id` is
enough. The schema check also verifies that each table is tied to its tenant in
one of three ways:

- A foreign key from `tenant_id` to the tenants table, created by `tenantUuid`.
- A non-null `sameTenantForeign` key to a table that is itself tied to its
  tenant, as `tasks` is tied through `projects` above. This chain of keys
  already prevents a child row from existing without its tenant, so a direct
  tenant key on the child would only add a second lookup for every inserted
  row. Use a plain `uuid('tenant_id')` column for these tables. The key's
  delete and update actions must keep it pointing at its parent: `restrict`,
  `no action`, and `cascade` qualify, while `set null` and `set default` do
  not.
- A table policy with `tenantForeignKeyExempt` enabled. This is for
  append-heavy tables whose writes are protected from tenant archive and purge
  another way, such as a lock on the tenant row taken once per transaction.
  The tenant foreign key becomes optional:

```php
$this->app->make(TenantTablePolicyRegistrar::class)->register(
    self::class,
    new TenantTablePolicy(
        table: 'audit_events',
        tenantForeignKeyExempt: true,
    ),
);
```

A purge deletes the rows of every tenant-owned table, however it is tied to
its tenant.

<a name="relationships"></a>
### Relationships

The concern provides a normal `tenant()` relationship and includes
`HasTenantPivotRelations` for tenant-owned pivot tables. Use
`tenantBelongsToMany()`, `tenantMorphToMany()`, and `tenantMorphedByMany()` so
pivots carry and enforce the current tenant through Eloquent's native
pivot-value support:

```php
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\MorphToMany;

public function tags(): BelongsToMany
{
    return $this->tenantBelongsToMany(Tag::class)
        ->withTimestamps();
}

public function labels(): MorphToMany
{
    return $this->tenantMorphToMany(Label::class, 'labelable');
}
```

Global models, such as a shared `User` joining a tenant-owned pivot table, may
use `HasTenantPivotRelations` directly without adding `TenantScoped`. Ordinary
`belongsToMany()` and `morphToMany()` keep their standard Laravel semantics for
global pivots and mixed-tenant eager loads inside `withoutTenantScope()`.

Pivot writes use the tenant captured by the relationship. If you switch tenants,
obtain a new relationship before writing. The normal tenant lifecycle checks
also apply when attaching, updating, or detaching pivot rows.

The related and pivot tables should still use composite tenant foreign keys.
Each tenant-owned row requires its own `tenant_id`; ownership is not inferred
through a relationship.

Set `tenancy.models.hydrate_tenant_relation` to `true` when tenant-owned models
frequently read their tenant relationship after hydration. The package then
uses the current context model without an extra query.

<a name="raw-queries"></a>
### Raw Queries

Use a tenant-scoped Eloquent model for ordinary reads and writes. When using
the raw query builder, your application must constrain the whole query to the
intended tenant:

```php
$rows = DB::table('projects')
    ->where('tenant_id', Tenancy::tenantOrFail()->getTenantKey())
    ->where('status', 'active')
    ->get();
```

<a name="validation"></a>
### Validation

When Tenancy is enabled, standard database `unique` and `exists` rules—whether
written as strings, fluent `Rule` builders, or model class names—scope
automatically to the current tenant for any table with a `tenant_id` column on
the tenant database connection, including RLS-exempt owned tables such as
`tenant_domains`:

```php
use Hypervel\Validation\Rule;

$rules = [
    'slug' => [
        'required',
        Rule::unique('projects', 'slug')->ignore($project),
    ],
    'project_id' => [
        'required',
        'exists:projects,id',
    ],
];
```

Global tables, the `tenants` root table, and tables on unrelated connections or
other schemas keep their normal unscoped behavior. Validating a tenant-owned
table without an active tenant throws `TenantContextMissingException`, including
for `unique` checks, so a missing tenant never allows a duplicate value through.

To validate for a customer from a landlord request or command, run validation
inside that tenant's context:

```php
Tenancy::forTenant($tenant, fn () => Validator::make($data, $rules)->validate());
```

When an administrative action intentionally needs a global check across tenants,
such as validating a new domain against `tenant_domains.domain`, wrap only that
check in `Tenancy::withoutTenantScope()` and let the database unique index
resolve concurrent races:

```php
Tenancy::withoutTenantScope(fn () => Validator::make(
    ['domain' => $domain],
    ['domain' => ['required', 'unique:tenant_domains,domain']],
)->validate());
```

`Tenancy::withoutTenant()` only clears the current tenant and still throws on
tenant-owned tables. Tenancy remembers which tables have a `tenant_id` column
for the life of each worker, so reload your workers after adding or removing
that column.

Automatic SQL scoping applies to `DatabasePresenceVerifier` and its subclasses.
Independent implementations of `PresenceVerifierInterface` own their own
scoping; if a custom verifier backs onto SQL, inject
`Hypervel\Tenancy\Validation\TenantPresenceConditions` and merge any non-null
conditions returned by `resolve($query)`.

<a name="tenant-resolution"></a>
## Tenant Resolution

Each tenant route group uses a role. The role determines how the tenant is
resolved, which authentication guard and session policy are used, whether a
tenant is required, and how unresolved requests are handled.

<a name="roles-and-surfaces"></a>
### Roles and Surfaces

Configure roles in `tenancy.roles`:

```php
'roles' => [
    'app' => [
        'guard' => 'web',
        'requires_tenant' => true,
        'session' => 'platform',
        'resolver' => 'domain',
        'port' => null,
        'on_unresolved' => 'abort',
        'canonical_default' => 'redirect',
    ],
    'api-token' => [
        'guard' => 'sanctum',
        'requires_tenant' => true,
        'session' => null,
        'resolver' => 'token',
        'port' => null,
        'on_unresolved' => 'abort',
        'canonical_default' => 'serve',
    ],
],
```

The `session` option may be `platform`, `isolated`, or `null`, while `resolver`
may be `domain`, `path`, `header`, or `token`. Setting `requires_tenant` to
`false` allows the role to serve a central route or a route where tenancy is
optional. Malformed or untrusted tenant input is still rejected.

Define fixed hostnames in `tenancy.surfaces`. A central surface selects a role
without selecting a tenant, while a landlord surface selects the landlord.
Other tenant domains are loaded from the database.

Hypervel normalizes configured hostnames when the application boots, including
IDNA and IPv6 hostnames. Configuration validation rejects duplicate hostnames
and domain or cookie settings that would overlap.

<a name="domain-resolution"></a>
### Domain Resolution

Domain-resolved routes use the request host after Hypervel's trusted-proxy
handling. The package does not read `Host` or `X-Forwarded-Host` directly.

```php
Route::middleware('tenant.app')->group(function () {
    Route::get('/login', TenantLoginController::class);
    Route::get('/dashboard', DashboardController::class)
        ->middleware('auth')
        ->name('dashboard');
});
```

Only a domain belonging to an eligible tenant may resolve. Before a custom
domain can serve traffic, it must be verified, pass its routing check, be
activated, be enabled, and belong to an active tenant. Platform domains are
built from their configured base domain and tenant label, so they do not
require an individual DNS check.

When a tenant has several serving domains for one role, its primary domain is
the canonical destination. The role's `canonical_default` setting controls
whether another serving domain is served or redirected by default. Making a
domain primary preserves its redirect policy for when it ceases to be primary.

<a name="path-resolution"></a>
### Path Resolution

Path tenancy reads one named route parameter. The default parameter is
`tenant`, and the default binding field is `slug`:

```php
Route::prefix('/{tenant}')
    ->middleware('tenant.app')
    ->group(function () {
        Route::get('/projects', ProjectController::class)->middleware('auth');
    });
```

The supported binding fields are `id`, `slug`, and `short_key` by default. A
route value must use the exact form returned by the tenant model. This prevents
database collation or numeric conversion from accepting another spelling of
the same public identifier.

If the application uses one shared path-tenancy origin, set
`tenancy.urls.origin_role` to `null`. URL generation then supplies the current
tenant route default instead of changing the origin.

<a name="header-resolution"></a>
### Header Resolution

Header tenancy accepts a tenant UUID only after the configured
`TenantHeaderTrust` implementation approves the request. The default
implementation denies every request:

```php
'resolvers' => [
    'header' => [
        'name' => 'X-Tenant',
        'trust' => App\Tenancy\ServiceIdentityTenantHeaderTrust::class,
    ],
],
```

Use this resolver only when your application can verify the caller, such as
through mTLS or an internal service credential. Selecting an authentication
guard does not make the header trusted. Denied attempts are recorded as
security events.

<a name="token-resolution"></a>
### Token Resolution

A token role authenticates the request before obtaining its tenant key from a
`TokenTenantSource`. Package integrations tag their sources with
`TokenTenantSource::TAG`, and each source inspects only its own active guard
(such as Sanctum's guard or Passport's token guard). An explicit
`TokenTenantSource` container binding takes precedence over tagged sources.

Use token resolution for a global user or machine client whose credential
belongs to one tenant. Browser cookies cannot select a tenant this way.
Do not use it for a tenant-owned user, since the tenant must already be known
before that user can be loaded. Passport servers with separate tenant signing
keys also require the tenant to be resolved before authentication.

<a name="middleware"></a>
### Middleware

Tenancy registers one middleware group per configured role, named `tenant.{role}`
(for example, `tenant.app`, `tenant.central`, and `tenant.landlord`):

- Every group starts with `tenancy.resolve:{role}` and ends with `tenancy.maintenance`.
- Path-resolved roles include `tenancy.cors` right after tenant resolution.
- Token-resolved roles include `tenancy.resolve-token` after authentication.
- Roles whose session policy binds sessions to one tenant include `tenancy.session`; stateless and shared-session roles omit it.
- Roles with `requires_tenant: true` include `tenancy.require` and `tenancy.access`. Optional roles omit `tenancy.require` and use `tenancy.access:optional`, allowing requests with no tenant to continue while still checking membership whenever a tenant resolves.

For an ordinary route that should remain reachable during tenant maintenance,
exclude it with `->withoutMiddleware('tenancy.maintenance')`.

The individual middleware aliases remain available when you need custom stacks:

| Alias | Purpose |
|---|---|
| `tenancy.resolve:{role}` | Resolve domain, path, or header tenancy for a role |
| `tenancy.resolve-domain` | Resolve the tenant from the request host alone (pass `:optional` to let central hosts through) |
| `tenancy.resolve-token` | Resolve tenancy from the authenticated credential after `tenancy.resolve` selected a token role |
| `tenancy.credential-tenant` | Allow shared Passport protocol endpoints to validate a credential's tenant before tenant resolution |
| `tenancy.require` | Require an established tenant |
| `tenancy.session` | Enforce the selected role's tenant session policy (pass `:{guard}` when a route authenticates a different guard) |
| `tenancy.access` | Require the authenticated user to belong to the tenant (pass `:optional` to allow tenantless requests) |
| `tenancy.maintenance` | Deny ordinary requests while the tenant is in maintenance |
| `tenancy.cors` | Apply tenant-aware CORS policy |
| `tenancy.roles:{roles}` | Restrict a route to named domain roles |
| `tenancy.bypass` | Run a trusted route without the tenant scope |

Hypervel runs these middleware in the following order when they are present on
a route, regardless of the order in which they were added:

1. Resolve domain, path, or header tenancy.
2. Apply tenant CORS policy.
3. Start the session.
4. Authenticate the selected guard.
5. Resolve token tenancy when the role uses a token resolver.
6. Verify the tenant session.
7. Require an established tenant.
8. Verify tenant access.
9. Check tenant maintenance.

When present, `tenancy.credential-tenant` runs before authentication so shared
Passport endpoints can validate the credential's owner without selecting a
tenant for the whole request.

The `tenancy.roles` and `tenancy.bypass` middleware are not reordered. Place a
role restriction after tenant resolution, and place bypass before the
middleware that should run without tenant scope.

Access denial returns 404 by default so callers cannot confirm that a tenant
exists. Set `tenancy.access_denial_status` to 403 only when that disclosure is
acceptable.

<a name="domains-and-urls"></a>
## Domains and URLs

Each tenant domain has a stable UUID, role, hostname, primary setting, and
serving state. Change domains through `TenantDomainManager` or the matching
console commands so the package can validate the change, update its cache, and
record the related events.

To move a domain, remove it from the current tenant with
`tenants:domains:remove`, then add it to the new tenant. For a custom
domain, verify its ownership again before activating it.

<a name="platform-domains"></a>
### Platform Domains

Platform domains are configured base domains owned by the application:

```php
'domains' => [
    'platform_domains' => [
        'app' => [
            'base_domain' => 'example.test',
            'role' => 'app',
            'primary' => true,
        ],
    ],
],
```

Add a tenant label with the `--platform-domain` option:

```shell
php artisan tenants:domains:add acme acme --platform-domain=app
```

When a platform base changes, use the rebase command to move stored hostnames
to the new configured base:

```shell
php artisan tenants:domains:rebase app --dry-run
php artisan tenants:domains:rebase app
```

The command processes domains in UUID order. Use the `--after` option to resume
a large update from a specific domain. Prepare the new DNS zone, routing, and
TLS configuration before changing the base domain. Platform domains are not
checked individually because the application owns and monitors their shared
DNS zone.

<a name="custom-domains"></a>
### Custom Domains

If your application accepts custom domains, bind a `DnsResolver` that verifies
their ownership and routing. The default `UnconfiguredDnsResolver` throws a
configuration exception rather than accepting a domain without proof.

Use the following commands to prepare a custom domain for traffic:

```shell
php artisan tenants:domains:add acme customer.example --type=app
php artisan tenants:domains:verify {domain-uuid}
php artisan tenants:domains:validate {domain-uuid}
php artisan tenants:domains:activate {domain-uuid}
php artisan tenants:domains:make-primary {domain-uuid}
```

The scheduler runs `tenants:domains:check` hourly at :32. Change
`tenancy.domains.checks.schedule` to choose another time. If you disable
`tenancy.domains.checks.enabled`, run the command yourself to verify new
domains and recheck existing ones. Repeated missing or malformed DNS records
may disable a domain after `tenancy.domains.disable_after_failures` failures.
Temporary failures such as timeouts do not count toward this limit.

<a name="generating-tenant-urls"></a>
### Generating Tenant URLs

Generate a URL or named route on a tenant role with the package helpers:

```php
$url = tenant_url($tenant, 'app', '/settings');

$url = tenant_route(
    $tenant,
    'app',
    'projects.show',
    ['project' => $project],
);
```

Outside an HTTP request, Hypervel's `url()` and `route()` helpers use the
current tenant's configured origin or route parameter. During a request, they
keep using the request's current origin. Tenancy never replaces a domain
declared directly on a route.

If no serving domain exists for a domain-resolved role, URL generation fails
with a message explaining the missing role and safe configuration remedy. For a
path-resolved role, `tenant_route()` builds the URL from the configured
`app.url` host (plus any role or `app.url` port), fills the route's tenant path parameter,
and rejects routes missing that placeholder or passing a conflicting tenant
parameter.

<a name="cross-origin-requests"></a>
### Cross-Origin Requests

Tenant CORS denies cross-origin requests by default. Add an allowed role pair
when one tenant surface needs to call another surface belonging to the same
tenant:

```php
'cors' => [
    'allowed_role_pairs' => [
        ['origin' => 'app', 'target' => 'api'],
    ],
    'landlord_origins' => [
        'https://admin.example.net',
    ],
],
```

The request origin must be an exact HTTP origin and resolve to the same tenant
as the target. Landlord origins use a separate exact allowlist and never
inherit the application's general CORS origins.

For path-resolved tenant routes, the `tenant.{role}` group already includes
`tenancy.cors`. Call `Tenancy::corsRoutes()` inside the same route group when
cross-origin preflight requests are needed. On a shared host, keep tenant URLs
outside the application-wide `cors.paths`. Otherwise the global CORS middleware
can answer a preflight before the tenant is resolved and add its own headers to
a tenant response. The default global paths include `api/*`, so tenant URLs
under `api/` overlap. In this example the application puts tenants under `t/*`.
Limit the global paths to the central API or register
`HandleCors::skipWhen(fn (Request $request) => $request->is('t/*'))` at
application boot.

```php
use Hypervel\Tenancy\Facades\Tenancy;

Route::prefix('/t/{tenant}')
    ->middleware('tenant.app')
    ->group(function () {
        Tenancy::corsRoutes();

        // Application routes...
    });
```

<a name="authentication-and-access"></a>
## Authentication and Access

Implement `HasTenantAccess` on models that may authenticate within tenant
routes. A model owned directly by one tenant may implement it through
`TenantScoped`, while a global model may use access grants.

The `tenancy.access` middleware denies requests that have no current tenant. A
route that allows guests may continue without an authenticated user, but only
after a tenant has been resolved.

Choose one access model for each user type. A user belonging to one tenant
should be tenant-owned. A global user that may access several tenants should
use access grants. Do not apply both approaches to the same model.

<a name="tenant-owned-authenticatables"></a>
### Tenant-Owned Authenticatables

A tenant-owned authenticatable implements `HasTenantAccess` and uses
`TenantScoped`:

```php
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class User extends Authenticatable implements HasTenantAccess
{
    use TenantScoped;
}
```

Tenant-owned users require strict sessions and a tenant resolved from the
domain or path before authentication. They cannot be used with token resolution
or a role that shares sessions between platform domains.

Hypervel's Eloquent user cache is optional. When enabled for a tenant-owned
provider, the package adds the current tenant UUID to every cache key. Saving
or deleting a user clears the correct tenant's cached entries, including during
a trusted bypass operation.

```php
'providers' => [
    'users' => [
        'driver' => 'eloquent',
        'model' => App\Models\User::class,
        'cache' => [
            'enabled' => true,
            'store' => null,
            'ttl' => 300,
        ],
    ],
],
```

A password broker for the same model must use Hypervel's cache driver on a
store configured with the `tenant` driver. Database password-reset keys contain
only the email address and would collide when two tenants use the same address.

```php
'passwords' => [
    'users' => [
        'provider' => 'users',
        'driver' => 'cache',
        'store' => 'tenant',
        'expire' => 60,
        'throttle' => 60,
    ],
],
```

Tenancy registers the `tenant` cache store automatically when
`cache.stores.redis` uses the `redis` driver. If the broker omits `store`, the
default cache store must use the `tenant` driver. Cached user lookups also
require tenant context.

<a name="tenant-access-grants"></a>
### Tenant Access Grants

Add `HasTenantAccessGrants` to a global authenticatable that may access several
tenants:

```php
use Hypervel\Tenancy\Concerns\HasTenantAccessGrants;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class User extends Authenticatable implements HasTenantAccess
{
    use HasTenantAccessGrants;
}
```

Each grant records a tenant, authenticatable model, and grant type. The stock
`tenant_access_grants` table uses your application's configured morph key type
(integer by default, or UUID / ULID via `Schema::morphUsingUuids()` /
`Schema::morphUsingUlids()`). A subject's primary key must be a nonnegative
integer, lowercase UUID, or lowercase ULID; models with other key formats should
implement `HasTenantAccess` directly. Reads are cached, and the package clears the
affected entries when grants are created, revoked, restored by an import, or
when the model is deleted. The package grants access only through direct
ownership or an active access grant.

Use the trait helpers or `TenantAccessGrantManager` to change grants and build
an account switcher instead of querying or inserting grant rows directly:

```php
$user->grantTenantAccess($tenant, 'member');
$user->revokeTenantAccess($tenant);

$tenants = $user->accessibleTenants(perPage: 20);
```

`accessibleTenants()` returns a cursor-paginated list of active customer tenants
for the subject, ordered by name and ID. Generate destination links with
`tenant_url()` or issue a session handoff. Do not maintain a second tenant
membership store.

<a name="sessions"></a>
### Sessions

Strict mode binds each authentication guard's session to one tenant. If the
tenant changes, the package logs the user out, records a security event, and
denies the request. Each guard has a separate tenant binding, matching
Hypervel's separate authentication state for each guard. Pass a guard parameter
(`tenancy.session:{guard}`) when a route authenticates a different guard than
the resolved role's default, including custom broadcasting auth routes whose
channels specify another guard through `guards`.

```php
'session' => [
    'mode' => 'strict',
    'platform_cookie_domain' => null,
],
```

Shared mode allows navigation between platform tenant hosts by using an
explicit cookie domain:

```php
'session' => [
    'mode' => 'shared',
    'platform_cookie_domain' => '.example.test',
],
```

Only roles with `session: platform` use that shared cookie. A role with
`session: isolated` always receives a host-only cookie and remains bound to one
tenant, even in shared mode. The `XSRF-TOKEN` cookie follows the same resolved
cookie attributes as the session cookie while remaining readable by JavaScript.
Configuration validation rejects cookie domains that cross the landlord trust
boundary.

<a name="session-handoff"></a>
### Session Handoff

Session handoff moves an authenticated user to another tenant surface without
sharing session cookies between the two hosts. Create a short-lived handoff
link through `TenantSessionHandoff`. Choose a destination that serves requests
on its own hostname. Redirect-only aliases cannot receive handoffs or
impersonation links, and an impersonated session cannot issue or receive a handoff.

```php
$url = $handoffs->issue(
    targetHost: 'app.acme.test',
    returnPath: '/dashboard',
);
```

Tenancy registers the handoff and impersonation routes automatically. To change
their prefix or middleware, call `Tenancy::ignoreRoutes()` in the `register`
method of your `AppServiceProvider` and register them yourself:

```php
use Hypervel\Tenancy\Facades\Tenancy;

// AppServiceProvider::register()
Tenancy::ignoreRoutes();

// routes/web.php
Tenancy::routes([
    'prefix' => 'auth',
    'middleware' => ['web', 'tenancy.resolve-domain', 'tenancy.session'],
]);
```

Handoff tokens are random, stored only as hashes, short-lived, single-use, and
restricted to their intended host, tenant, guard, and user. The package binds
the destination session before redirecting the user. Invalid, expired, reused,
mismatched, and unauthorized tokens all return the same 404 response and
record a security event.

<a name="impersonation"></a>
### Impersonation

Impersonation links use the same short-lived, single-use protection as session
handoffs. The package also records the actor, target user, tenant, source and
destination hosts, return location, and when the impersonation began.

```php
$url = $impersonation->issue(
    targetHost: 'app.acme.test',
    user: $user,
    returnPath: '/admin/tenants/acme',
);
```

The consume endpoint is registered automatically alongside session handoff
through `Tenancy::routes()`.

Use `TenantImpersonation::current()` to inspect the active impersonation. To
end the target session and return to the landlord surface, return the response
from `end()`:

```php
return $impersonation->end();
```

Issuance is application code. The default authorization hook allows an eligible
landlord actor to impersonate an eligible customer user. To restrict issuance,
register a callback in the `boot` method of your application's service provider:

```php
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Support\Facades\Gate;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\TenantImpersonation;

TenantImpersonation::authorizeUsing(
    static fn (Authenticatable $actor, Authenticatable&HasTenantAccess $target, Tenant $tenant): bool
        => Gate::forUser($actor)->allows('impersonate', [$target, $tenant]),
);
```

The callback runs after Tenancy's built-in host, guard, session, and membership
checks; returning `false` denies issuance. Applications that need custom service
behavior may still subclass `TenantImpersonation` and override `authorize()`.

A handoff or impersonation token is consumed on first presentation, including
a rejected attempt. Consume the token outside an application database transaction
so a later rollback cannot make a login link usable again.

Consumed records are retained for the number of days configured by
`tenancy.impersonation.retention_days`. An activity log may use the current
impersonation and the `ImpersonationStarted` and `ImpersonationEnded` events to
distinguish the actor's actions from actions performed directly by the target
user.

The scheduler runs `tenancy:prune-credentials` daily at 02:09 to clean up
handoff and impersonation tokens across all tenants. Change
`tenancy.credential_pruning.schedule` to choose another time. If you disable
`tenancy.credential_pruning.enabled`, run the command from central context to
keep old credentials from accumulating. Use `--pretend` to count eligible
records without deleting them.

<a name="database-notifications"></a>
## Database Notifications

Keep Hypervel's standard `Notifiable` concern on models that receive database
notifications:

```php
use Hypervel\Notifications\Notifiable;

class User extends Authenticatable
{
    use Notifiable;
}
```

Generate and run the notifications migration normally:

```shell
php artisan make:notifications-table
php artisan migrate
```

When Tenancy is enabled and `notifications` is not declared global, the
generated migration adds `tenant_id` referencing `tenants`, honors the
configured morph key type (`int`, `uuid`, or `ulid`), and creates a single
composite `(tenant_id, notifiable_type, notifiable_id, created_at)` index. If
your application already migrated a global `notifications` table before enabling
Tenancy, write an explicit migration to backfill `tenant_id` on existing rows
before making the column required and adding the foreign key.

At boot, Tenancy routes `DatabaseNotification::model()` to `TenantNotification`
for the application container. Standard `$user->notify()`, `$user->notifications()`,
`$user->unreadNotifications()`, `$user->readNotifications()`, queued database
notifications, and `DatabaseNotification::query()` automatically stamp and
filter by the current tenant, while non-database channels continue to work
centrally. Missing tenant context fails closed, and archived tenants or import
shells reject writes while still allowing reads. If you switch tenants in memory
on an already-loaded shared user, call `$user->unsetRelations()` or query
`$user->notifications()` directly so cached relation collections from the
previous tenant are not reused.

To send or read platform-owned database notifications outside tenant routes, run
under the landlord tenant:

```php
$tenancy->forLandlord(function () use ($user, $notice) {
    $user->notify($notice);
});

$platformNotifications = $tenancy->forLandlord(
    fn () => $user->notifications()->get(),
);
```

To customize database notification storage:

- **Custom tenant notification model:** Call `DatabaseNotification::useModel(AppNotification::class)`
  during application boot. Models targeting a non-global table must use
  `TenantScoped` (or extend `TenantNotification`).
- **Independent global inbox:** Override `routeNotificationForDatabase()` on the
  notifiable model to deliver to a separate global notification model and table,
  and read from the matching custom relation (`routeNotificationForDatabase()`
  changes delivery routing only).
- **Global opt-out:** Add `'notifications'` to `tenancy.schema.global_tables`
  before migrating to keep the stock schema and unscoped `DatabaseNotification`
  model.
- **Archive export and import:** When shared global UUID notifiables must
  survive tenant export and import, declare the `notifiable` morph on
  `notifications` in `tenancy.schema.global_morphs` (see
  [Schema Classification](#schema-classification)).

<a name="queues-and-coroutines"></a>
## Queues and Coroutines

Queued jobs capture the current tenant UUID. Before hydrating public log context
or unserializing queued models, the worker restores that tenant, keeping it
active through failure callbacks, retries, and timeout handling. After each
attempt, the worker restores the previous context. Tenant-owned models,
authentication caches, filesystems, and other tenant-aware services therefore
use the correct tenant while the job is running.

The captured UUID is stored with the job and added to log context as
`tenancy.tenant_key` while it runs. The `NotTenantAware` contract removes only
the tenant value, leaving other context and queue metadata unchanged.
`TenantContextRestored` is dispatched before the job's log context is hydrated;
to add tenant details to a queued job's log context, use `Context::hydrated()`.

A job dispatched without tenant context remains tenantless. Implement
`TenantRequired` when the job must always have a tenant:

```php
use Hypervel\Tenancy\Contracts\TenantRequired;

class BuildTenantReport implements ShouldQueue, TenantRequired
{
    // ...
}
```

Implement `NotTenantAware` for a deliberately global job, even when it is
dispatched inside tenant context:

```php
use Hypervel\Tenancy\Contracts\NotTenantAware;

class RefreshGlobalCatalog implements ShouldQueue, NotTenantAware
{
    // ...
}
```

The two contracts cannot be used together. A job fails without running if
its captured tenant is missing, suspended, or archived, or if its tenant key
is invalid. Temporary database and cache failures continue to use the queue's
normal retry behavior.

To make an entire queue connection tenantless, set its `central` option to
`true` in `config/queue.php`:

```php
'connections' => [
    'reporting' => [
        'driver' => 'redis',
        'central' => true,
        // ...
    ],
],
```

Jobs sent through that connection do not capture or restore a tenant. A
`TenantRequired` job sent through a central connection fails because no tenant
was captured. A `failover` connection and every connection it lists must use
the same `central` setting.

Unique (`ShouldBeUnique`), debounced (`#[DebounceFor]`), and
`WithoutOverlapping` locks automatically scope to the job's effective tenant,
including `WithoutOverlapping::shared()`, which shares the lock across job
classes within the same tenant. Jobs implementing `NotTenantAware` or routed to
a central connection use global locks instead.

When a tenant-scoped job needs to serialize access to a shared platform
resource across all tenants, call `globally()` on `WithoutOverlapping` (using
a shared cache store rather than a `tenant`-driver store):

```php
use Hypervel\Queue\Middleware\WithoutOverlapping;

public function middleware(): array
{
    return [
        (new WithoutOverlapping('billing-provider-sync'))->globally(),
    ];
}
```

`globally()` affects only the overlap lock; the job still runs in its captured
tenant context.

A child coroutine receives its own copy of the parent's tenant context when it
is created. It does not share the same mutable tenant model, and scope bypass
is not inherited. A child created inside `forTenant()` receives that tenant
without any manual context handling.

Background work created with `Coroutine::createOwned(..., detached: true)`
doesn't inherit the caller's tenant. Any tenant context explicitly supplied to
the child is preserved. Once the child selects a tenant, its own ordinary child
coroutines inherit that tenant as usual.

<a name="broadcasting"></a>
## Broadcasting

Broadcast channel names are prefixed automatically while a tenant is current,
and ordinary `Broadcast::channel()` registrations are tenant-scoped by default:

```php
use Hypervel\Support\Facades\Broadcast;

Broadcast::channel('orders.{order}', function (User $user, Order $order) {
    return $user->can('view', $order);
});
```

Pass `['global' => true]` alongside `GlobalChannel` for deliberately global
channels. Tenant and global registrations remain disjoint even when they share
the same pattern:

```php
use Hypervel\Support\Facades\Broadcast;
use Hypervel\Tenancy\Broadcasting\GlobalChannel;

Broadcast::channel('status', fn (User $user) => $user->isAdministrator(), ['global' => true]);

public function broadcastOn(): array
{
    return [new GlobalChannel('status')];
}
```

The default `/broadcasting/auth` and `/broadcasting/user-auth` routes resolve
the tenant from the request's domain, verify tenant sessions, and check tenant
access, while allowing central hosts to authorize global channels. Path-tenancy
apps call `Broadcast::routes()` inside their tenant route group. If you pass
your own route attributes to `Broadcast::routes()` or `Broadcast::userRoutes()`,
include `tenancy.resolve-domain:optional`, `tenancy.session`, and
`tenancy.access:optional` in the middleware list.

Before authenticating a channel, the package validates and removes its tenant
prefix. A channel belonging to another tenant is rejected before its name
reaches your authorization callback. The resulting channel name is
`t1.{tenant-uuid}.{channel}`. Private, presence, and encrypted prefixes remain
first, such as `private-t1.{tenant-uuid}.orders.123`.

To expose the current tenant ID to an Inertia frontend, share a lazy prop in
`HandleInertiaRequests::share()`:

```php
public function share(Request $request): array
{
    return [
        ...parent::share($request),
        'tenant' => fn (): ?array => ($id = tenant()?->getTenantKey()) !== null
            ? ['id' => $id]
            : null,
    ];
}
```

Inertia's `shareOnce()` skips once props listed in
`X-Inertia-Except-Once-Props` across visits. Prefer ordinary `share()` for
current-tenant and authorization UI, or key genuinely reusable once props per
tenant with `->as("countries:{$tenantId}")` instead of changing the
application's asset `version()`.

Frontend subscriptions add the same tenant segment only when `page.props.tenant`
is present:

```js
if (page.props.tenant) {
    const tenantChannel = (channel) =>
        `t1.${page.props.tenant.id}.${channel}`;

    Echo.private(tenantChannel(`orders.${order.id}`));
}
```

Your backend continues to broadcast and authorize the normal
`orders.{order}` name. The package and frontend use the `t1` prefix only for
the transmitted channel name.

<a name="cache-redis-and-rate-limiting"></a>
## Cache, Redis, and Rate Limiting

Tenant, domain, and access-grant lookups use `tenancy.cache.store`. The default
stack checks each server's Swoole table before Redis. If you configure your own
stack, give each local layer a short `ttl` and use Redis or another store that
supports renewable locks as the shared bottom layer. You can also use Redis alone.

For coordinated fills, each upper layer needs a positive TTL cap and must
honor expiration. A request-memoized store cannot serve as an upper layer,
including inside a nested stack.

The shared store caches records for `tenancy.cache.ttl` seconds and missing
records for `tenancy.cache.negative_ttl` seconds. If the cache is unavailable,
lookups read the database. If clearing an entry fails after a change commits,
the caller receives the error.

> [!WARNING]
> After a tenant is suspended or a grant is revoked, another server may use its
> local copy until it expires. The default stack limits this to three seconds.
> A request that already resolved its tenant or checked a grant keeps that
> decision for the rest of the request. See [Building Cache Stacks](/docs/{{version}}/cache#building-cache-stacks).

For application data, Tenancy automatically registers a `tenant` cache store
backed by `redis` whenever `cache.stores.redis` uses the `redis` driver and your
application has not defined `cache.stores.tenant` itself. To use a different
backing store, define `cache.stores.tenant` yourself over a `redis` or `array`
store. If your application does not run Redis, configure non-Redis
`tenancy.cache.store`, `tenancy.data_operations.lock_store`, and durable
`tenancy.data_operations.connection` settings and set
`tenancy.redis.purge_connections` to `[]`; also set `cache.stores.tenant` to
`null` if you do not use the `tenant` store. Otherwise purging a tenant tries
to flush the unused Redis store or connections. A worker-local store cannot be
cleared across workers when a tenant is purged.

```php
'stores' => [
    'tenant' => [
        'driver' => 'tenant',
        'store' => 'redis',
    ],
],
```

Select that store explicitly at the call site:

```php
Cache::store('tenant')->put('dashboard', $data, 300);
```

Keys and locks are prefixed with the current tenant UUID. The store fails when
no tenant is current, and `flush()` removes only the current tenant's
namespace. The default application cache remains global.

When working directly with Redis, add the tenant prefix explicitly:

```php
$key = tenant_scoped_key('deploys:queue');

Redis::zadd($key, $score, $deploymentId);
```

The resulting key is `{prefix}:{tenant-uuid}:deploys:queue`, using
`tenancy.redis.prefix`. Add every Redis connection containing tenant keys to
`tenancy.redis.purge_connections` so the purge command can remove them.

Named rate limiters automatically include the current tenant. This is combined
with any scopes registered by your application or other packages. Continue to
use `by()` for values such as a user or IP address. When there is no current
tenant, the package does not add a tenant scope.

Rate limiting always uses the configured `rate-limiter` store rather than the
tenant cache store. Policies marked `globally()` skip all registered scopes.
Named backoff operations include the tenant, while unnamed backoff operations
keep their normal shared identity. Tenancy also leaves the application-defined
keys used by unnamed `throttle` middleware unchanged.

<a name="tenant-filesystems"></a>
## Tenant Filesystems

Tenancy ships a default `tenant` disk backed by `tenant-local`, which stores
files under `storage/app/tenants`—separate from the framework's `local` and
`public` disks so non-tenant disks cannot list or delete tenant files:

```php
Storage::disk('tenant')->put('avatar.jpg', $contents);
```

You can override `filesystems.disks.tenant` in `config/filesystems.php` (for
example, to back it with `s3`) or configure additional tenant disks:

```php
'disks' => [
    'tenant-uploads' => [
        'driver' => 'tenant',
        'disk' => 's3',
    ],
],
```

Always reserve each backing disk's root exclusively for tenant files rather than
pointing a tenant disk at the same root directory or bucket prefix as a shared
application disk.

The disk places every path under the current tenant UUID. Configure any shared
application prefix on the backing disk itself:

```php
Storage::disk('tenant-uploads')->put('avatar.jpg', $contents);
```

A scoped disk may wrap a tenant disk to add a path beneath each tenant's root:

```php
'tenant-avatars' => [
    'driver' => 'scoped',
    'disk' => 'tenant-uploads',
    'prefix' => 'avatars',
],
```

Options such as `visibility`, `read-only`, `throw`, `report`, and `pool` belong
on the backing disk, or on a scoped disk beneath the tenant disk. Setting them
on a tenant disk, or on a scoped disk above one, throws an exception rather
than being ignored. Automatic tenant purge deletes the tenant's root through
the backing disk, so it requires a backing disk that permits deletion.

The disk throws when no tenant is current. If `TenantSettings` changes the
disk configuration, the package rebuilds the affected cached disk after the
change is committed. During a purge, it also clears that cached disk after
deleting the tenant's files.

If a disk needs tenant-specific configuration, bind a
`TenantDiskConfigResolver` and reference it from the disk configuration. The
resolver may select credentials or a bucket, while the package continues to
add the tenant's root path. Store any non-secret settings used by the resolver
through `TenantSettings` so cached disks are refreshed correctly. Keep
credentials in their encrypted store rather than tenant settings.

Set the storage location at creation or during provisioning, before the
tenant stores any files. Changing the setting does not move existing files.
To move them, pause writes and let pending writes finish. Copy the files to
the new location, update the setting and wait for other servers'
[cached tenant records](#cache-redis-and-rate-limiting) to expire. Requests
and jobs that started before then may still use the old location, so let them
finish before resuming writes or deleting the originals.

For [imports with files](#archiving-files), resolve the same disk from the
supplied tenant's identity, storage settings and base configuration throughout
the import. The tenant's lifecycle status and progress will change. During
setup, `TenantSettings` rejects changes that would alter the resolved disk.

<a name="lifecycle-and-maintenance"></a>
## Lifecycle and Maintenance

The lifecycle separates provisioning, serving, recovery, and permanent
deletion:

1. `provisioning` is the construction or import state and cannot serve traffic.
2. `active` may resolve and serve requests.
3. `suspended` remains stored but cannot serve ordinary tenant traffic.
4. `maintenance` is active ownership with application requests blocked by
   `tenancy.maintenance`.
5. `archived` begins the recovery window and is read-only to ordinary tenant
   code.

The `activated_at` timestamp records when a tenant most recently became
active. The package sets it during active tenant creation, activation, and
import completion. Applications should not change it directly.

An imported tenant remains read-only to ordinary callers while provisioning.
Only the importer can activate it. If [destination setup](#import-finalizers)
fails, resume the import or purge the failed tenant.

Before archiving for export, run `php artisan tenants:maintenance <tenant>`
and let existing tenant requests and jobs finish. They keep the tenant state
they resolved at the start of their work.

Archiving records the recovery deadline from `tenancy.purge.grace_days`.
Restore is allowed while that window remains open. Closing the recovery window
early is a separate irreversible action:

```shell
php artisan tenants:purge:authorize-early acme
```

Applications should call the package actions from their own controllers or
workflows rather than changing status, archive, purge, or maintenance columns
directly. The same actions back the console commands and dispatch the stable
tenant lifecycle events.

<a name="events"></a>
## Events

You may listen for the following package events. The package does not require
application listeners to maintain tenant isolation.

| Area | Events |
|---|---|
| Tenant lifecycle | `TenantCreated`, `TenantActivated`, `TenantSuspended`, `TenantEnteredMaintenance`, `TenantExitedMaintenance`, `TenantArchived`, `TenantRestored` |
| Resolution and queues | `TenantResolved`, `TenantResolutionFailed`, `TenantContextRestored` |
| Domains | `DomainAdded`, `DomainRenamed`, `DomainTypeChanged`, `DomainVerified`, `DomainValidated`, `DomainActivated`, `DomainEnabled`, `DomainDisabled`, `DomainVerificationExpired`, `PrimaryDomainChanged` |
| Sessions and impersonation | `SessionHandoffIssued`, `SessionHandoffConsumed`, `ImpersonationStarted`, `ImpersonationEnded` |
| Data operations | `TenantPurging`, `TenantPurged`, `TenantExporting`, `TenantExported`, `TenantImporting`, `TenantImported` |
| Security | `CrossTenantSessionAttempt`, `CrossTenantTokenAttempt`, `UntrustedTenantHeaderAttempt`, `SessionHandoffRejected`, `ImpersonationRejected`, `TenantEarlyPurgeAuthorized` |

Tenancy registers Hypervel's `LogSecurityEvent` listener for its six security
events. They extend `Hypervel\Foundation\Events\SecurityEvent` and write to
the application's default log channel unless `LOG_SECURITY_CHANNEL` selects
another channel. Filter on the `security_event` context field to find their
records or select a particular event class.

The `TenantPurging`, `TenantExporting`, and `TenantImporting` events are
dispatched after validation and immediately before the operation begins. If a
listener throws, the queue may retry the operation. Completion events are
dispatched only after the result has been saved; an exception from a completion
listener is reported without changing that result. These listeners should be
idempotent because a queued operation may be delivered more than once.

Use an [import finalizer](#import-finalizers) for work that must succeed
before activation. `TenantImported` runs after activation and is not sent
again if a worker retries the completed import.

<a name="data-operations"></a>
## Data Operations

Purge, export, and import inspect your database's foreign keys to determine the
order in which tables should be processed. These operations run in chunks on
the configured durable queue and may resume after a failure. The queue must not
use the `sync` driver.

Configure the operation budget and queue in `tenancy.data_operations`:

```php
'data_operations' => [
    'chunk_size' => 1000,
    'chunk_bytes' => 8_388_608,
    'file_concurrency' => 8,
    'chunks_per_delivery' => 100,
    'connection' => 'tenancy-data',
    'queue' => 'tenancy-data',
    'tries' => 15,
    'backoff' => [60, 300],
    'lock_store' => 'redis',
    'timeout' => 3600,
    'overlap_expire_after' => 7200,
],
```

By default, Tenancy registers a `tenancy-data` Redis queue connection (using the
same Redis connection as `queue.connections.redis`, or `default` if unset) with
`retry_after => 3900` so the visibility timeout exceeds the default one-hour
operation budget. Run a dedicated worker for data operations:

```shell
php artisan queue:work tenancy-data --queue=tenancy-data
```

You can override `queue.connections.tenancy-data` in `config/queue.php` or point
`tenancy.data_operations.connection` at another durable asynchronous connection
such as `database`, `beanstalkd`, or `sqs`. Set the connection's `retry_after`
to more than `tenancy.data_operations.timeout` plus 60 seconds. The usual
90 seconds is too short for the default one-hour job. For SQS, apply the
same rule to the queue's visibility timeout and set `sqs_visibility_timeout`
to match it. Keep `overlap_expire_after` longer than the visibility timeout.

<a name="schema-classification"></a>
### Schema Classification

Any table with a direct `tenant_id` is tenant-owned. Stock framework
infrastructure tables (migrations, jobs, failed jobs, job batches, outbox,
cache, locks, sessions, rate limits, and password reset tokens) are treated as
global by default, including renamed tables whose SQL driver uses the default
database connection, unless they contain a `tenant_id` column, in which case
`tenant_id` takes precedence. A renamed framework table configured through
another connection name must be listed in `tenancy.schema.global_tables`, even
when that connection points at the same database. Application tables without
`tenant_id`, including `users` in shared-user applications, must also be listed
in `tenancy.schema.global_tables` or registered as global by the package that
owns them.

A package registers its global tables during boot, so applications never need
to list them or update their configuration when the package changes:

```php
$this->app->make(TenantTablePolicyRegistrar::class)->registerGlobal(
    self::class,
    'billing_registry',
);
```

Each global table may be registered by only one owner. Listing a registered
table in `global_tables` as well is allowed. Packages and migrations can call
`declaresGlobal($table)` on `TenantTablePolicyRegistrar` to check whether a
table is explicitly declared global through either configuration or package
registration.

PostgreSQL table partitions are handled through their parent table. They do
not need their own table policies or global declarations; declare foreign keys
on the parent table rather than locally on individual partitions.

When the database connection defines a table prefix, schema classification
covers only tables in the current schema whose physical names carry that
prefix. Tables outside the current schema or connection prefix remain outside
the graph, except that foreign keys into or out of tenant-owned tables (or
their PostgreSQL partitions) are still rejected during strict schema checks.

Some tenant-owned tables may reference global lookup tables or polymorphic
models. Declare these relationships through `global_references` and
`global_morphs` (or register them from a package with
`registerGlobalReference()` and `registerGlobalMorph()`), including any columns
used to match records during an import. `global_morphs` requires UUID morph ID
columns (such as `Schema::morphUsingUuids()` or `uuidMorphs()`) targeting a
non-null unique UUID key; integer and ULID global identities need application
archive mapping for portability. These options describe relationships for data
operations; they do not change which tables are tenant-owned.

Register a `TenantTablePolicy` during provider boot when a table needs custom
purge handling, should be excluded from exports, uses portable identifiers,
needs to transform archived data, or is exempt from the tenant foreign key (see
[Tenant Ownership](#tenant-ownership)). The table's `tenant_id` still
determines its ownership. Any model used by a policy must use the
application's default connection so it participates in the same transaction
and PostgreSQL RLS session.

Ordinary queries, purges, and PostgreSQL row-level security accept tenant-owned
tables with auto-incrementing primary keys. Archive exports are stricter: by
default, exports identify rows by their UUID `id`. A table without an `id`
column uses its primary key, including composite keys on assignment tables.
Every column in that key must be stable and non-null, and you may specify a
different unique key in the table policy. Exported tables may not have an
auto-incrementing column in a primary or unique index, even when a policy
declares an alternate `portableKey`, because import writes the stored values
and they could collide at the destination. PostgreSQL `GENERATED ALWAYS AS IDENTITY`
columns are rejected as well, since PostgreSQL refuses explicit values for
them. Replace the column with a non-incrementing portable identity (updating
referencing keys) or exclude the table from export with its dependencies
addressed.

An auto-incrementing column outside every primary and unique index, such as a
routing counter on a UUID-keyed table, is exported and imported like any other
value. On PostgreSQL, import does not advance the column's sequence, so if you
order by such a column across moves, adjust it in a table transformer.

Framework infrastructure tables default to global only when they do not have a
`tenant_id` column, so adding a direct `tenant_id` to one of them classifies it
as tenant-owned automatically without changing `global_tables`. An explicit
entry in `global_tables` or `registerGlobal()` still conflicts with a
`tenant_id` column.

<a name="archive-transformers"></a>
### Archive Transformers

When a table needs a portable archive projection, set its policy's
`transformer` to a class that implements `TenantTableTransformer`. The
`export` method prepares a normalized database row for the archive, while
`import` rebuilds it for the destination. Use `destinationOwnedFields` to list
rebuilt fields that are excluded from archive equality, and
`ensureDestinationStateIsValid` to verify those fields on the candidate row
before insertion and on the existing row during a replayed delivery. Preserve
the tenant ID and every column of the portable key in both directions.
Use scalars, arrays and `null` for exported values so Tenancy can estimate
the size of each row.

If a nullable foreign key breaks a cycle, return its value from `import`,
even when the value is `null` or the destination owns the column. Tenancy
calls `import` again to restore these references after inserting the rows.

Transformers receive binary columns in archive form. Inject
`Hypervel\Tenancy\Database\Archive\TenantArchiveRowCodec` into your transformer
and use `decodeBinary($value)` to read the bytes or `encodeBinary($contents)`
to set a binary column.

Archives identify the projection by the transformer class name and its
`version`. If the class moves, set the table policy's `archiveName` to its
previous fully qualified class name so existing archives can still be imported
and unfinished exports can resume. Increment the version
whenever the export or import shape, destination-owned fields, or accepted
destination state changes.

A table that keeps rows only for a while, such as history with its own
retention, can leave expired rows out of both sides of a move. Implement
`ConstrainsTenantExport` on the transformer to limit which rows are exported:

```php
use Hypervel\Database\Query\Builder;
use Hypervel\Support\CarbonImmutable;

public function exportable(Builder $query, CarbonImmutable $asOf): Builder
{
    return $query->where('created_at', '>=', $asOf->subDays(30));
}
```

The constraint applies to the tenant rows and to their global dependencies.
Rows excluded by the filter do not add dependencies to the archive.

The exporter captures `$asOf` when the operation starts and records it in the
manifest as `exported_at` in UTC. Use that instant for time-based filters so
every delivery selects the same rows. Keep other filter inputs stable across
deliveries, and include any tenant-owned parent of an exported row.

To skip rows the destination does not keep, return `null` from `import`.
Skipped rows are counted separately from inserted ones, and a resumed import
treats them as done. The counts, by table, are available on the
`TenantImported` event's `skippedRows` property. Never skip a row that other
imported rows reference through a foreign key.

<a name="archiving-files"></a>
#### Archiving Files

To include files referenced by one of your application's tables, implement
`ArchivesTenantFiles` on its [transformer](#archive-transformers). For a
tenant logo, use a table that belongs to the tenant. For a domain logo, add
`tenantUnique('id')` to `tenant_domains` in your [migration](#migrations)
before referencing it with `sameTenantForeign`.

For example, register an upload transformer in your service provider's
`boot` method:

```php
use App\Tenancy\UploadTransformer;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;

$this->app->make(TenantTablePolicyRegistrar::class)->register(
    self::class,
    new TenantTablePolicy(table: 'uploads', transformer: UploadTransformer::class),
);
```

The `files` method receives each exported row with its tenant in scope.
Give each file a stable name unique within that row. Tenancy measures the
file and calculates its checksum unless you supply them for verification.

```php
use Hypervel\Database\ConnectionInterface;
use Hypervel\Support\Facades\Storage;
use Hypervel\Tenancy\Contracts\ArchivesTenantFiles;
use Hypervel\Tenancy\Database\Archive\TenantArchiveFile;
use RuntimeException;

/** @implements ArchivesTenantFiles<string> */
class UploadTransformer implements ArchivesTenantFiles
{
    // Other table transformer methods...

    public function files(array $row): array
    {
        return [new TenantArchiveFile('original', 'tenant', $row['path'])];
    }

    public function restoreFile(array $row, TenantArchiveFile $file, mixed $contents): string
    {
        $disk = Storage::disk('tenant');
        $path = 'uploads/'.$row['id'];

        if (! $disk->writeStream($path, $contents, ['visibility' => 'private'])
            || $disk->size($path) !== $file->size) {
            throw new RuntimeException("Could not restore upload [{$row['id']}].");
        }

        return $path;
    }

    public function destinationOwnedFields(array $row): array
    {
        return ['path'];
    }

    public function attachFile(array $row, TenantArchiveFile $file, mixed $target, ConnectionInterface $connection): array
    {
        $row['path'] = $target;

        return $row;
    }
}
```

Increment the transformer version when file declarations or reconstruction
change. Store relative paths only. Keep credentials and temporary URLs out of
the archive.

Tenancy skips file transfers for skipped and previously inserted rows.
For missing rows, `restoreFile` receives the result of `import` and a
verified, rewound stream. Consume it before returning. Transfers run
concurrently in tenant scope. Tenancy then passes each result to `attachFile`
in declaration order, carrying the updated row from one call to the next.
Only change destination-owned fields. Leave keys and deferred references
unchanged. Use the supplied connection to attach reservations in the
insert transaction and keep remote calls outside it.

For inline files, use the [binary helpers](#archive-transformers) in
`attachFile` and `ensureDestinationStateIsValid`.

Storage writes can survive a rollback. Use repeatable paths or reserve
objects before writing them. Outside tenant disks, check ownership before
writing and register a [cleaner](#purge) that implements `CleansDiscardedImports`
for abandoned reservations.

<a name="schema-checks"></a>
### Schema Checks

Run the schema check after every migration or tenancy configuration change:

```shell
php artisan tenancy:schema:check
```

The command checks table ownership, composite tenant foreign keys, dependency
cycles, configured models and connections, Permission and Scout settings, and
the operation queue and lock store. When `tenancy.export.disk` is configured, it
also checks portable row identities, transformers, global references,
auto-increment restrictions, dataset participants and import finalizers.
Tenancy checks basic configuration when the application boots. Before the
server starts, it also checks that no tenant domain overlaps the configured
landlord domain.

After an upward migration batch runs on the tenant database, Tenancy also warns
about any unclassified tables without failing the migration exit code.
When `hypervel/doctor` is installed, Tenancy registers diagnostics under the
`tenancy` group (`php artisan doctor --only=tenancy`) covering schema
validity, the data-operation queue, cleaners and archive configuration.

<a name="purge"></a>
### Purge

Inspect a tenant's purge plan before starting irreversible work:

```shell
php artisan tenants:purge acme --plan
php artisan tenants:purge acme
```

A tenant may normally be purged only after it is archived and its recovery
window has closed. A provisioning tenant may also be purged, allowing a failed
import to be removed safely. For an ordinary purge, registered external-state
cleaners run before files or rows are deleted. The command then removes files
and tenant-owned rows in dependency order, followed by cache entries and raw
Redis keys. It stops if the schema or purge plan has changed.

Each purge has a `TenantPurgeRecord` keyed by its operation UUID. Its
`table_stats` records the number of rows deleted from each table, and its
`cleaner_progress` records each external-state cleaner's saved cursor or
confirmed completion for that operation. Each deletion chunk commits its counts
with the rows it deletes. The record's `completed_at` stays null until the
tenant row is deleted. An interrupted operation keeps its progress, including an
empty count if the first job could not be dispatched.

Once a purge starts, the tenant cannot be exported, even if the purge is
interrupted. A replacement import that stops while removing an unfinished
import can be restarted with the same import command.

The landlord can never be purged. The tenant row is deleted only after all of
its other resources have been removed successfully.

Applications may implement `TenantExternalStateCleaner` for resources that
must be removed before tenant credentials or rows disappear. Cleaners that need
to resume paginated cleanup across deliveries may implement
`ResumableTenantExternalStateCleaner` instead; `clean()` receives the cleaner's
last JSON-serializable cursor as its second argument (initially `[]`), returns
`TenantExternalStateCleanupResult::incomplete($cursor)` to checkpoint progress,
preserves the saved cursor when returning `blocked()`, and may be registered at
most once per class. Register the cleaner with the contract's tag during
provider registration or boot:

```php
$this->app->tag(
    BillingTenantCleaner::class,
    TenantExternalStateCleaner::TAG,
);
```

Both `validate()` and `clean()` must be bounded and idempotent. The tenant is
the current scope while `clean()` runs, so ordinary tenant-scoped queries stay
isolated and the cleaner may update that archived tenant's rows.

Each delivery runs every unfinished cleaner once. Completion is tracked per
cleaner class, so once a class completes it is not run again for that purge,
while multiple ordinary registrations of the same class can replay until all of
them complete in one pass. A blocked cleaner does not hold up the others. File
and row deletion start only after every cleaner completes. When any cleaner
remains unfinished, the next delivery waits for the first configured
data-operation backoff. Return `incomplete()` when cleanup made progress but
requires another bounded pass. Return `blocked()` when the pass could not make
progress. Tenancy continues retrying. Prolonged blocked cleanup produces its
first warning after at least the configured data-operation timeout. The warning
names the first blocking cleaner, then repeats at exponentially wider intervals
rather than every pass. Throw an exception only when automatic cleanup should
stop, such as for invalid configuration.

When replacing an unfinished import, Tenancy first asks its [dataset
participants](#independent-datasets) to discard their work. If the import
claimed storage or began setup, Tenancy then runs only cleaners that implement
`Hypervel\Tenancy\Contracts\CleansDiscardedImports`. Register these with the
same cleaner tag. Remove only resources created by the unfinished import.
A restored row may still refer to a resource owned by the source.

Restarting the command resumes cleanup from the saved progress. Tenancy
then removes the disk roots claimed by the import. An explicit purge runs
all cleaners and removes all current tenant roots, even for a failed import.
If your cleaner manages resources the tenant owns only after activation,
check `$tenant->getTenantActivatedAt()` before removing them. A tenant that
never activated returns `null` even though purge has marked it as archived.

<a name="export-and-import"></a>
### Export and Import

Configure `tenancy.export.disk` with a Flysystem-backed disk, such as a `local`
or `s3` disk, then export an archived tenant to a relative archive prefix:

```shell
php artisan tenants:export acme archives/acme-2026-08-04
```

The archive is append-only and includes checksums, a manifest, and a schema
fingerprint. It contains tenant-owned database rows and the identifiers needed
for import. You can also include [files attached to rows](#archiving-files)
or [independent datasets](#independent-datasets). Sessions, single-use
credentials, cache entries and search documents are excluded.

Exports read from the primary database by default. To offload the table scans,
set `TENANCY_EXPORT_USE_READ_REPLICA=true` when every configured read host
replicates all tenant tables and their global dependencies. Use physical
PostgreSQL standbys of the same cluster or MySQL or MariaDB replicas with
binary logging and replication positions available. MySQL requires GTID mode.

The export records the primary's commit position at the start. Before reading
a chunk, it checks whether its replica has reached that position. If the
replica is behind, the primary serves that chunk. If the checked connection
drops, the queue retries the delivery. Import checks use the primary.

Each archive object holds up to `chunk_size` rows. Tenancy also targets
`chunk_bytes` of decoded values per object, 8 MiB by default. A larger row
gets its own object. Lower either setting before exporting to reduce memory
use. Lowering `chunk_bytes` on import can split database statements, but the
worker still reads and verifies each original object as a whole. Attached
files have a separate `chunk_bytes` target. A row and its files stay together.

A delivery finishes after `chunks_per_delivery` objects or when their total
size reaches `chunks_per_delivery × chunk_bytes`. Publishing counts the bytes
copied to storage. Export and insertion count decoded values and file bytes,
including rows skipped or already present on import. Allow time to finish the last
object and verify it, even if it exceeds the target. A timed-out job repeats
the delivery and may never advance. If you shorten the job timeout, reduce
`chunks_per_delivery` to keep each delivery within that time.

If a single row exceeds the destination's MySQL or MariaDB packet limit,
increase `max_allowed_packet`, reconnect your workers and retry the import
with the same archive.

Treat archives as trusted administrator files. Their checksums detect
corruption, but the files are not signed for untrusted input.

Import the finalized archive with:

```shell
php artisan tenants:import archives/acme-2026-08-04
```

Tenancy checks the archive against the destination schema and global
references, then creates a `provisioning` tenant and restores rows in
dependency order. If you listen for tenant model events, leave the archived
attributes unchanged when Tenancy creates the tenant.

Tenancy restores independent datasets after all row references are in place.
The tenant can serve traffic only after restoration and destination setup
succeed. Retry the same command to resume a failed import. Once the tenant
has been activated, a new import cannot replace it.

For archives with files or dataset chunks, the tenant's UUID path must be
absent on every destination tenant disk, including fallback storage.
Even an empty directory belongs to the existing installation. Use
Flysystem-backed disks and stop other file writers. Keep all disk names and
backing locations stable across workers until activation or cleanup finishes.

Allow temporary space for concurrent transfers. Set `file_concurrency` to
fit the smallest shared storage pool, allowing for other jobs and requests.
Configure your storage provider to expire incomplete multipart uploads.
When retiring an archive, delete the entire archive prefix, including files
left by interrupted exports.

Export and import support restore and migration, not a live clone. Do not
activate the source and imported copies at the same time when integrations own
external resources.

Archives may be moved between MySQL, MariaDB, PostgreSQL, and SQLite
applications when their logical schemas and configured mappings are
compatible. Normal application queries continue to use one default database
engine.

Generated columns are not archived. The destination computes them from the
restored columns, so a generated column may not be a table's `tenant_id`, its
import identity, or the nullable reference that breaks a foreign-key cycle.

Rebuild search indexes and other derived stores after import. For a shared
Scout index, run one explicit global `scout:flush`, then use non-fresh
`scout:import` inside `tenants:run`. Do not use `scout:import --fresh` on a
tenant-scoped model because it would erase the shared index.

<a name="independent-datasets"></a>
#### Independent Datasets

An audit log may outlive the rows it describes. To include it in tenant
exports, implement `TenantArchiveParticipant` and tag the class in a service
provider:

```php
use App\Tenancy\AuditLog;
use Hypervel\Tenancy\Contracts\TenantArchiveParticipant;

$this->app->tag(AuditLog::class, TenantArchiveParticipant::TAG);
```

Give the dataset a stable, unique `key` such as `audit` and a positive integer
`version` for its format. Keep registrations consistent across workers and
each key tied to the same store through import and cleanup.

Tenancy calls your participant with the tenant in scope. Keep progress in
your store or the supplied cursor. A worker may reuse the same participant
for other tenants.

For example, your audit store could record the last event ID for each export
and stream a range of events at a time:

```php
use Closure;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Database\Archive\TenantArchiveDatasetChunk;
use Hypervel\Tenancy\Database\Archive\TenantArchiveResult;

public function export(
    Model&Tenant $tenant, string $operationUuid, ?array $cursor, Closure $write,
): TenantArchiveResult {
    $key = $tenant->getTenantKey();
    $end = $this->events->cutoffForExport($key, $operationUuid);
    $after = $cursor['after'] ?? 0;

    while ($range = $this->events->nextRange($key, $after, $end, 1000)) {
        $after = $range->lastId;

        if (! $write(TenantArchiveDatasetChunk::stream(
            ['after' => $after],
            ['first' => $range->firstId, 'last' => $after],
            $this->events->bytes($key, $range),
        ))) {
            return TenantArchiveResult::incomplete();
        }
    }

    return TenantArchiveResult::complete(['through' => $end]);
}
```

Advance the cursor after each chunk. Use small, string-keyed arrays for the
cursor and metadata. Choose values that survive a JSON round trip. Yield byte
strings and throw if the stream ends early. To archive an existing file,
pass a `TenantArchiveFile` to `TenantArchiveDatasetChunk::file` in place
of the stream. Finish the write outside a database transaction before
returning. When `$write` returns `false`, the chunk is saved. Stop
immediately, even on the last chunk. The next call may only need to
return the same completion metadata.

Use the export UUID to keep the cutoff stable across retries. If a row
refers to that export, implement `UsesTenantExportOperation` on its
[transformer](#archive-transformers). Return a copy bound to the UUID from
`forExport`. Tenancy uses it to filter rows and their global dependencies,
transform rows and declare files. Keep original expiry dates when moving
retained data.

Tenancy calls `validateImport` before creating a tenant or replacing an
unfinished import. Check the source format and summary using
`$manifest->participantOrFail('audit')`. Throw
`TenantImportException::incompatibleDestination(...)` for an unsupported
format. Even an empty dataset needs a matching participant. Before creating
a tenant, Tenancy also calls `ensureDestinationIsEmpty` on every registered
participant, including those absent from the archive. Check the primary
store for existing data. Both checks must be read-only.

Tenancy passes each verified chunk to `import` as a rewound stream. A retry
can deliver it again. For example, your store can claim each range before
writing, verify any existing copy and reject conflicting contents:

```php
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;

public function import(
    Model&Tenant $tenant, TenantArchiveManifest $manifest, array $metadata, mixed $contents,
): TenantArchiveResult {
    $this->events->restoreOnce(
        $tenant->getTenantKey(), $manifest->hash(), $metadata, $contents,
    );

    return TenantArchiveResult::complete();
}

public function discard(Model&Tenant $tenant, string $manifestHash): TenantArchiveResult
{
    $more = $this->events->discardBatch($tenant->getTenantKey(), $manifestHash);

    return $more ? TenantArchiveResult::incomplete() : TenantArchiveResult::complete();
}
```

Finish reading before returning. Use the manifest hash to identify the
import across commands. Ordinary tenant writes stay frozen. Use your store's
own tenant-scoped writes and return `complete()` once the chunk is durable.
Return `incomplete()` after making progress or `blocked()` while waiting
on another service. Tenancy waits for the first configured backoff before
retrying an unfinished import chunk, cleanup pass or blocked export.

Make `discard` safe to repeat, even if the import never wrote a chunk.
Delete only work owned by the supplied hash. Register a separate
[purge cleaner](#purge) for explicit purges.

<a name="import-finalizers"></a>
#### Import Finalizers

If your application needs to set up the destination before serving requests,
implement `TenantImportFinalizer`. For example, you may need to record the
region where you restored the tenant using your application's `app.region`
setting:

```php
use Hypervel\Tenancy\Contracts\TenantImportFinalizer;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\TenantSettings;

class SetTenantRegion implements TenantImportFinalizer
{
    public function __construct(private TenantSettings $settings) {}

    public function finalize(TenantArchiveManifest $manifest, array $skippedRows): void
    {
        $this->settings->set($manifest->tenantKey, 'region', config()->string('app.region'));
    }
}
```

Tag the finalizer in your service provider's `boot` method:

```php
$this->app->tag(SetTenantRegion::class, TenantImportFinalizer::TAG);
```

Finalizers run in registration order with the restored tenant in scope.
Keep the same finalizers registered on all workers until activation.
The `$skippedRows` array contains the number of rows skipped per table.
Keep each step bounded and finish it before returning. A queued job or
child coroutine does not inherit permission to write during setup.

If a step throws, the tenant remains unavailable. Retrying the same archive
runs all finalizers again without replaying rows or datasets. Make each step
safe to repeat and register a [cleaner](#purge) that implements
`CleansDiscardedImports` for external resources.

<a name="postgresql-row-level-security"></a>
### PostgreSQL Row-Level Security

On PostgreSQL 16 or later, row-level security can enforce tenant isolation
alongside the required Eloquent scope. RLS automatically applies to the
configured `database.default` connection. Configure a non-owner runtime role
and a separate management connection:

```env
TENANCY_RLS_ENABLED=true
TENANCY_RLS_MANAGEMENT_CONNECTION=pgsql_management
TENANCY_RLS_OWNER_ROLE=app_owner
```

Apply and verify the policies:

```shell
php artisan tenancy:rls
```

The command creates policies for eligible tenant-owned tables, checks database
permissions, and reports tables that cannot use the standard policy. A
partition's rows can be read directly without its parent's policy, so for a
partitioned table the command also transfers every partition to the owner role
and revokes the runtime role's privileges on it. The command fails while the
runtime role still holds a privilege on a partition through another role or
`PUBLIC`.

Partitions created after the command runs, such as next week's, need the same
protection from the moment they exist. Create and drop them through
`RlsManager::runPartitionDdl`, which runs your callback with a schema builder in
one transaction on the management connection, as the owner role. Before the
transaction commits, it removes the runtime role's and `PUBLIC`'s privileges on
new partitions under roots owned by the configured owner in the runtime
schema. Partitions may live in other schemas. The transaction fails if the
runtime role still has access to one of those partitions:

```php
use Hypervel\Database\Schema\Builder;
use Hypervel\Tenancy\Database\Rls\RlsManager;

app(RlsManager::class)->runPartitionDdl(function (Builder $schema) {
    $schema->createRangePartition('audit_events', 'audit_events_20261005', ['2026-10-05'], ['2026-10-12']);
});
```

Row-level security covers tenant-owned tables only. Grant the runtime role
ordinary privileges on global tables, including tables registered by packages.

Whenever Hypervel uses a database connection, the package compares the desired
tenant and bypass state with the state already applied to that connection. It
updates the database session only when the state has changed.

RLS requires a direct PostgreSQL connection or a pooler using session pooling.
Transaction and statement pooling are not supported because tenant settings
belong to the database session. The management connection must use the same
database and schema as the runtime connection. The application will not start
if the tenant model uses another connection.

List any other named runtime pools that access tenant-owned tables in
`TENANCY_RLS_ADDITIONAL_CONNECTIONS`, separated by commas. Each connection
must reach the same PostgreSQL cluster, database, schema, and table prefix
using the same safe runtime role. Read hosts must be physical replicas of the
same cluster and use the same runtime identity, including through a session
pooler. Read and write configurations may differ in host, port, password, pool
sizing, and recognized transport settings such as TLS and keepalives. Keep
other connection settings consistent. Do not list the management connection.

<a name="optional-integrations"></a>
## Optional Integrations

Each first-party package enables its tenancy integration automatically when its
service provider and `TenancyServiceProvider` are both loaded. Security
integrations do not have an enablement switch. Diagnostic tagging for Telescope
and Sentry can be disabled in each package's own `tenancy` configuration
section (`telescope.tenancy.tag_entries` and `sentry.tenancy.tag_events`).

<a name="saloon"></a>
### Saloon

Saloon automatically scopes both connected OAuth accounts and cached HTTP
responses to the current tenant.

Connected OAuth accounts use Saloon's tenant-aware account model with
`TenantScoped`, including tenant checks for cached authentication and token
renewal. Using an account without a tenant, or reusing its authenticator under
another tenant, throws an exception. Query bypass does not bypass these
credential checks.

For a fresh installation storing connected accounts, generate and run Saloon's
account migration normally:

```shell
php artisan make:oauth-accounts-table
php artisan migrate
```

When Tenancy is enabled, the migration creates `oauth_accounts` with a UUID
account key, a non-null `tenant_id`, a polymorphic owner matching your
application's configured morph key type (integer, UUID, or ULID), and
tenant-prefixed owner and provider indexes. For an existing account table, write
a migration that assigns each account to its known tenant before requiring
`tenant_id`. The integration does not infer ownership.

Add Saloon's `HasOAuthAccounts` trait to your owner model. After validating an
OAuth callback and establishing its tenant, save the returned credentials through
that owner's relation:

```php
$account = $user->oauthAccounts()->create([
    'provider' => 'example',
    'provider_account_id' => $providerAccountId,
    'access_token' => $token->getAccessToken(),
    'refresh_token' => $token->getRefreshToken(),
    'expires_at' => $token->getExpiresAt(),
    'scopes' => $token->getScopes(),
]);

$request->authenticate($oauth->accountAuthenticator($account));
```

Here, `$oauth` is your OAuth connector. The relation fills `tenant_id`.
Saloon encrypts the saved credentials and invalidates their cache after committed
changes. Enable `saloon.oauth_accounts.cache.enabled` and select a shared cache
and lock store, such as Redis, through `saloon.oauth_accounts`. Do not select a `tenant`,
`stack`, or `failover` store for these accounts: Saloon already includes tenant
ownership in its keys and requires shared invalidation and locking. Warm
authentication does not query the account table.

To customize the model, extend Saloon's tenant account model and select your class
during application boot, before using accounts:

```php
use Hypervel\Saloon\Integrations\Tenancy\Models\OAuthAccount as TenantOAuthAccount;
use Hypervel\Saloon\OAuthAccounts;

class OAuthAccount extends TenantOAuthAccount
{
    // Add application relationships or behavior.
}

OAuthAccounts::useAccountModel(OAuthAccount::class);
```

Custom models must retain `TenantScoped` and its guarded Eloquent builder.
The integration validates the final model and registers its table for tenant
data operations. Exports omit provider grants; a fresh authorization reconnects
an imported tenant. Purge deletes accounts through their model so their cached
credentials are invalidated. Normal tenant write guards also apply to account
creation, reconnects, and renewal.

Platform-owned accounts belong to the landlord tenant. Keep the whole operation,
including authentication, inside its context:

```php
$tenancy->forLandlord(function () use ($connector, $request) {
    return $connector->send($request);
});
```

The previous tenant is restored even if the operation throws. Cached
client-credentials grants do not need an account table or a tenant key: Saloon
separates them by their grant credentials, so intentionally shared platform
credentials can reuse one token. Keep merchant headers and other per-call values
on the request or its connector.

Cached Saloon responses automatically include the active tenant in their cache
key across default keys, custom `cacheKey()` keys, reads, writes, invalidation,
and `clearCache()`, alongside any scope returned by
`Saloon::resolveCacheScopeUsing()`. Central requests outside tenant context
remain unscoped. To share genuinely common provider responses across tenants
while keeping any application cache scope intact, override
`sharesCacheAcrossTenants()` on the cacheable request or connector as shown in
[Saloon's caching documentation](/docs/{{version}}/saloon#cache-scopes). See
[Saloon's OAuth documentation](/docs/{{version}}/saloon#connected-oauth-accounts)
for connected-account setup and configuration details.

<a name="sanctum"></a>
### Sanctum

Sanctum personal access tokens are bound to one tenant. When Tenancy is enabled,
Sanctum automatically uses its tenant-aware `TenantPersonalAccessToken` model
and adds `tenant_id` in its stock migration, preserving your application's
configured morph key type (integer, UUID, or ULID). Create a token while its
tenant is current, or while the landlord is current for platform automation
tokens.

If your application uses a custom token model, extend Sanctum's
`PersonalAccessToken`, implement `HasTenantAccess`, and use `TenantBoundToken`:

```php
<?php

namespace App\Models;

use Hypervel\Sanctum\Integrations\Tenancy\Concerns\TenantBoundToken;
use Hypervel\Sanctum\PersonalAccessToken as BasePersonalAccessToken;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class PersonalAccessToken extends BasePersonalAccessToken implements HasTenantAccess
{
    use TenantBoundToken;
}
```

Tell Sanctum to use your custom model during application boot:

```php
Sanctum::usePersonalAccessTokenModel(App\Models\PersonalAccessToken::class);
```

Do not add `TenantScoped` to the token model. On a token-resolved route,
Sanctum must load the token before the current tenant is known. `findToken()`
bypasses the listing scope, then authentication checks ownership. Ordinary
token queries and `$user->tokens()` list, update, or delete only the current
tenant's tokens. Central queries without a tenant remain available for trusted
administration. Eventful instance updates and deletes reject another tenant's
token, including a token returned by `findToken()`.

When token caching is enabled, select a shared cache store. The `tenant` cache
driver cannot serve credential lookups before tenant resolution or central
purge. Purging a tenant deletes its tokens through their models, invalidating
cached entries after commit.

On a domain or path route, the token must belong to the tenant that was already
resolved. On a token-resolved route, a valid token may select only its active,
non-landlord tenant. A landlord token cannot select the landlord without a
landlord surface. Invalid or mismatched tokens are rejected before Sanctum
records successful use. Custom callbacks registered with
`Sanctum::authenticateAccessTokensUsing()` run independently before Tenancy's
ownership check regardless of registration order.

Sanctum recognizes configured tenant surfaces and active tenant domains as
stateful by default (explicit `resolveStatefulRequestsUsing()` or
`resolveStatefulDomainsUsing()` callbacks take precedence). It checks `Referer`
before `Origin` and accepts only an absolute HTTP or HTTPS URL without user
information. An unknown or inactive tenant domain is never considered stateful.
`/sanctum/csrf-cookie` resolves optional tenant domains and verifies bound
sessions automatically, rejecting suspended or inactive tenant hosts rather
than treating them as central.

<a name="jwt"></a>
### JWT

When Tenancy is enabled, [JWT](/docs/{{version}}/jwt) binds every guard-issued
token to the current tenant through a reserved `tid` claim. Direct calls to
`Jwt::encode()` and `Jwt::decode()` stay unchanged for arbitrary signed
payloads.

When you issue a token under an active tenant, the user must implement
`HasTenantAccess` and belong to that tenant. Failed membership checks return
`false` from `attempt()` and throw `AuthorizationException` from direct
issuance (`login()`, `fromUser()`, `tokenById()`). Issuing a token centrally
omits `tid` for shared users and throws `TenantContextMissingException` if you
pass a `TenantScoped` user without an active tenant.

Do not pass `tid` in custom claims or `JwtSubject::getJwtCustomClaims()`.
Refreshing a token preserves its tenant binding even when resetting custom
claims and rechecks tenant membership before issuing a replacement. Reading the
authenticated user or ID, refreshing, logging out, and invalidating a token all
verify that the token belongs to the active tenant before taking effect. On a
token-resolver role targeting the JWT guard, valid tokens select their active,
non-landlord tenant automatically.

Mount `/token/refresh` without `auth:jwt` so expired tokens still reach
`refresh()`. On a domain or path role, keep the route inside the role's ordinary
`tenant.{role}` group so tenant resolution and maintenance checks still apply.
On a token-resolver role, attach `tenancy.resolve:{role}` alone instead of the
full `tenant.{role}` group (which requires an unexpired token to resolve the
tenant before the controller runs):

```php
Route::middleware('tenancy.resolve:jwt-api')
    ->post('/token/refresh', RefreshTokenController::class);
```

When the JWT blacklist is enabled, configure `jwt.blacklist_store` (or your
default cache store) to use a shared store rather than the `tenant` cache
driver so revocations stay readable during token resolution and central flows.

<a name="fortify"></a>
### Fortify

When Tenancy is enabled, [Fortify's](/docs/{{version}}/fortify) built-in routes
automatically resolve optional tenant domains, verify bound tenant sessions, and
enforce tenant access on authenticated account-management routes. `POST /logout`
skips the tenant access check so a revoked or non-member user can still sign
out, and maintenance checks stay off on authentication routes.

Under an active tenant, password login, custom `Fortify::authenticateUsing()`
callbacks, two-factor challenges, and post-registration sign-in all require the
user to belong to that tenant. Two-factor challenges stay bound to the tenant
where they started and cannot be completed on another tenant or centrally.
Login rate limiting partitions per tenant automatically, and central
authentication keeps working unchanged.

When registering a user on a tenant host, Fortify still dispatches the
`Registered` event, but only signs the user in automatically when the user
belongs to that tenant. Tenant-owned (`TenantScoped`) users gain membership
automatically when created under the active tenant. For shared users using
`HasTenantAccessGrants`, grant membership inside your `CreatesNewUsers` action:

```php
use App\Models\User;
use Hypervel\Fortify\Contracts\CreatesNewUsers;
use Hypervel\Support\Facades\Hash;
use Hypervel\Tenancy\Facades\Tenancy;
use SensitiveParameter;

class CreateNewUser implements CreatesNewUsers
{
    public function create(#[SensitiveParameter] array $input): User
    {
        // Validate $input...

        $user = User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => Hash::make($input['password']),
        ]);

        if ($tenant = Tenancy::tenant()) {
            $user->grantTenantAccess($tenant);
        }

        return $user;
    }
}
```

If your application uses path-based tenancy, configure `fortify.prefix` and
`fortify.middleware` in `config/fortify.php` so Fortify keeps its built-in
routes and automatic session, access, and logout behavior without copying the
route definitions:

```php
'prefix' => '{tenant}',

'middleware' => ['web', 'tenancy.resolve:app', 'tenancy.cors'],
```

Use the individual `tenancy.resolve:app` and `tenancy.cors` aliases instead of
the `tenant.app` role group (Fortify appends `tenancy.session` and protects
authenticated management routes with `tenancy.access:optional`, while leaving
`POST /logout` accessible and omitting maintenance checks). During a
path-resolved request, Fortify's named-route redirects keep the active tenant
prefix; literal paths configured under `fortify.redirects.*` are returned
unchanged and need the prefix written in (or a `Fortify::redirectUsing()`
callback). If your application needs separate central authentication routes
alongside tenant routes, call `Fortify::ignoreRoutes()` and register each route
group explicitly.

<a name="passkeys"></a>
### Passkeys

When Tenancy is enabled and `passkeys.relying_party_id` and
`passkeys.allowed_origins` (or `fortify.passkeys.*`) stay `null`,
[Passkeys](/docs/{{version}}/fortify#passkeys) automatically uses the current
tenant's verified serving domain and role origin on domain-resolved requests.
Central and path-tenancy requests fall back to `app.url`. Any explicit config
value (including an empty `[]` allowlist) or `Passkeys::resolveRelyingPartyIdUsing()`
/ `allowedOriginsUsing()` callback always takes precedence.

Passkey logins enforce tenant membership alongside any
`Passkeys::authorizeLoginUsing()` callback. Standalone Passkeys routes
automatically attach optional tenant domain resolution, session verification,
and access checks on authenticated routes. Because standalone Passkeys does not
expose a route prefix option, path-based tenancy applications using Passkeys
without Fortify should call `Passkeys::ignoreRoutes()` during boot and register
the passkey endpoints under `Route::prefix('{tenant}')->middleware(['web', 'tenancy.resolve:app', 'tenancy.cors', 'tenancy.session'])`
(rather than `tenant.app`, which adds access and maintenance checks to login
routes), adding `tenancy.access` on the authenticated management routes. If you
configure a custom `passkeys.guard`, also include `auth.guard:{guard}` and pass
that guard to `tenancy.session:{guard}`.

The `passkeys` table stays global. During a tenant purge, Passkeys
automatically removes credentials owned by `TenantScoped` passkey users
configured under `auth.providers` while leaving other tenants' and shared
users' credentials untouched. Always run `php artisan passkeys:prune-orphans`
centrally rather than inside a tenant scope so PostgreSQL row-level security
cannot hide live owners belonging to other tenants.

<a name="passport"></a>
### Passport

The integration binds each OAuth credential to one tenant while retaining
[Passport's APIs](/docs/{{version}}/passport). It supports one shared
authorization server and separate authorization servers for each tenant.

Choose the client ownership (`tenant` by default, or `shared`) and authorization-server layout (`shared` by default, or `tenant`) through environment variables or `config/passport.php`:

```ini
PASSPORT_TENANCY_CLIENTS=shared
PASSPORT_TENANCY_SERVERS=tenant
```

With `shared`, tenants use the same signing keys, scopes, issuer, and token
lifetimes. Passport's file/config keys and global database key store both
work. Authorization and consent still establish a tenant, but code exchange,
refresh, and device polling may use a tenantless token endpoint. Stored grant
attributes supply the credential's ownership.

With `tenant`, each tenant, including the landlord, has its own database keys
and settings. Set `passport.key_store` to `database`. Resolve the tenant from
its domain, path, or a trusted header before every OAuth endpoint and bearer
authentication. A token-resolver role cannot select a Passport guard in this
mode: the server must be selected before its token can be verified.

#### Application Models and Migrations

Passport automatically selects its stock tenant-aware models from `Hypervel\Passport\Integrations\Tenancy\Models` according to `passport.tenancy.clients` and `passport.tenancy.servers` when Tenancy is enabled. You do not need to define or register boilerplate subclasses unless your application customizes those models.

When you supply custom models, extend Passport's models, implement `HasTenantAccess`, and apply these concerns from `Hypervel\Passport\Integrations\Tenancy\Concerns`:

| Passport model | Concern |
|---|---|
| `Client` | `TenantBoundPassportClient` or `SharedPassportClient` |
| `Token` | `TenantBoundPassportToken` |
| `AuthCode`, `DeviceCode`, `RefreshToken`, `RefreshTokenFamily` | `TenantBoundPassportGrant` |
| `Consent` | `TenantBoundPassportConsent` |
| `PushedAuthorizationRequest` in tenant-server mode | `TenantBoundPassportPushedAuthorizationRequest` |
| `SigningKey` in tenant-server mode | `TenantBoundPassportSigningKey` |

For example, define a custom access token model as follows:

```php
namespace App\Models\OAuth;

use Hypervel\Passport\Integrations\Tenancy\Concerns\TenantBoundPassportToken;
use Hypervel\Passport\Token as BaseToken;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class Token extends BaseToken implements HasTenantAccess
{
    use TenantBoundPassportToken;
}
```

Register only the custom models you override in your application's service provider:

```php
Passport::useClientModel(App\Models\OAuth\Client::class);
Passport::useTokenModel(App\Models\OAuth\Token::class);
Passport::useAuthCodeModel(App\Models\OAuth\AuthCode::class);
Passport::useDeviceCodeModel(App\Models\OAuth\DeviceCode::class);
Passport::useRefreshTokenModel(App\Models\OAuth\RefreshToken::class);
Passport::useRefreshTokenFamilyModel(App\Models\OAuth\RefreshTokenFamily::class);
Passport::useConsentModel(App\Models\OAuth\Consent::class);

// Only for separate tenant servers:
Passport::useSigningKeyModel(App\Models\OAuth\SigningKey::class);
Passport::usePushedAuthorizationRequestModel(App\Models\OAuth\PushedAuthorizationRequest::class);
```

Do not add ordinary `TenantScoped` to credentials or clients. Their concerns
scope listings when a tenant is current, while allowing central operations
and authentication before tenant resolution. Signing keys use ordinary tenant
scoping through their dedicated concern. Every configured Passport model must
use `database.default` so ownership constraints and key/settings transactions
use the same database. Shared servers retain Passport's server-owned pushed
authorization request model without a tenant concern. New consent requires an
active current tenant; approvals for the same user and shared client remain
separate for each tenant.

Choose one client layout for the application, independently of server mode:

- `TenantBoundPassportClient` (`passport.tenancy.clients = tenant`, the default) gives each registration one owner. Create it while that tenant is current. Each tenant also needs its own personal access client if it issues personal access tokens.
- `SharedPassportClient` (`passport.tenancy.clients = shared`) keeps registrations global. Grant or revoke a client's access to each intended tenant with `$client->grantTenantAccess($tenant)` and `$client->revokeTenantAccess($tenant)`. Do not add `HasTenantAccessGrants` to a Passport client; its grant-type API conflicts with Passport's OAuth grant-type method.

An on-demand Passport client on a separate tenant server belongs to the tenant making the first approval. With tenant-owned clients on a shared server, supply the owner's `tenant_id` when issuing the identifier or returning an unsaved client from the resolver. The public identifier must identify one registration across that server. With shared clients, return a stored client with tenant access granted for the intended tenants.

After configuring the models and tenancy mode, run `passport:install` (or publish Passport's normal config and migrations):

```shell
php artisan passport:install
```

Passport's migrations inspect whether Tenancy is enabled and apply the configured `passport.tenancy.clients` and `passport.tenancy.servers` layout automatically, including `oauth_client_tenant` in shared-client mode. `passport:install` runs global `passport:keys` only for shared servers and prompts for a global personal access client only for shared clients.

User IDs and client-owner morph columns follow Hypervel's configured morph key type (unsigned big integers by default, or UUID/ULID when configured before migrating). Preserve provider-specific ownership when adding application foreign keys; there may be more than one user provider. For global UUID client owners on tenant-owned `oauth_clients` that must survive tenant export and import, declare the `owner` morph in `tenancy.schema.global_morphs` (see [Schema Classification](#schema-classification)). Passport registers its own global tables (`oauth_clients` in shared-client mode; `oauth_signing_keys` and `oauth_pushed_authorization_requests` in shared-server mode) and shared-client `client_id` global archive references automatically.
Run `tenancy:schema:check` after configuring your application's relationships.

#### Routes and Authentication

Passport's stock routes do not resolve tenants on their own: configure `passport.middleware` with your tenant resolution middleware so OAuth browser and token endpoints resolve the tenant before authorization runs. When Tenancy is enabled, Passport automatically attaches `tenancy.session` (scoped to `passport.guard` when set) to its session routes and `tenancy.access:optional` to its authenticated endpoints, leaving account switching reachable so non-members on a shared platform session can sign out.

For separate tenant servers, Passport's stock routes work with domain
resolution through `passport.middleware`. To use tenant paths instead,
configure a path-resolved `oauth` role and these Passport settings:

```php
'path' => '{tenant}/oauth',
'middleware' => ['tenancy.resolve:oauth', 'tenancy.require'],
'guard' => null,
```

A null approving guard uses the guard selected by the current role. Device
verification URLs retain the resolved tenant path. Apply the same resolution
to API routes before their Passport middleware.

A shared server uses one advertised authorization entry point, then redirects
to a tenant's browser flow. A tenant-owned client selects its owner. For a shared
client, configure the `oauth` role's `on_unresolved` handler to show your
organization chooser. After a choice, redirect directly to
`tenancy.passport.authorizations.authorize` for the selected tenant, preserving
the original protocol parameters. For PAR, forward only `client_id` and
`request_uri`. Do not return to the shared entry or store a session-wide tenant
selection. That choice does not grant access: authorization checks the client
and user under the selected tenant. A shared-client request with `prompt=none`
returns `interaction_required` instead of opening the chooser.

`TenantUrlGenerator::routeParameters($tenant, $routeName)` supplies the tenant's
configured path value without requiring a serving domain. Pass those parameters
to `route()` for the chosen authorization route, then append the protocol query
with Passport's `RequestParameters::toQuery()` to preserve repeated resources.

Call `Passport::ignoreRoutes()` in your provider's `register` method, then mount
Passport's shared-server routes outside an automatic `web` group (for example in
`withRouting`'s `then` callback). This keeps login, approval and logout on the
shared login host so they use the same browser cookies, while registering
Passport's metadata, central protocol endpoints (`throttle:passport-central` and
`tenancy.credential-tenant`), shared entry controllers, and path-resolved tenant
browser routes from Passport's own definitions with the configured
`passport.guard`, session verification, `tenancy.access:optional` (omitted on
account switch), frame protection and locking intact. Configure the `oauth` role
with a path resolver and browser guard; your tenant applications may still use
their own domains:

```php
use Hypervel\Passport\Passport;

Passport::sharedServerRoutes(role: 'oauth');
```

`sharedServerRoutes()` uses `passport.path` and your configured
`tenancy.resolvers.path.parameter` by default, and registers the central
`passport.clients.register` endpoint only when dynamic client registration is
enabled in shared-client mode. Pass `path` or `tenantPrefix` to override those
prefixes.

Set `passport.guard` to `null` when the role selects the browser guard (the
shipped default is `'web'`), or configure an explicit `passport.guard` so
session verification and authentication target that guard. Login and
confirmation routes must resolve the same tenant, and your application supplies
Passport's login, confirmation, account-selection and consent UI. Use a
server-side session store and shared lock-capable `session.block_store`. Path
resolution supplies the tenant URL default, so resume and decision links stay
with each interaction. An application that already resolves tenants before OAuth
processing may keep the stock routes.

The shared entry adds an authorization redirect. For PAR it also reads the saved
request without consuming it; only the selected tenant's authorization route
consumes the reference. Saved prompt, callback and state remain authoritative.
Neither step runs on ordinary API requests.

Device codes need an owner at creation. Tenant-owned clients can use the shared
device-code endpoint; shared clients use a tenant-resolved endpoint. For example,
configure a device for Acme, request its code at `/acme/oauth/device/code`, then
show the user the shared login site's verification URL. The shared code-entry
controller finds the existing owner before redirecting to its approval screen.
It does not assign ownership from the browser's input.

The `passport-central` limiter defaults to 60 requests per minute per IP. Define
your own named limiter before application boot completes to replace it. It must
not resolve a user before tenancy: use the IP or another safe request identifier.
Introspection remains unthrottled by default, as in Passport.

`tenancy.credential-tenant` permits the named shared protocol endpoints to validate
credentials before establishing their owner; it does not enable ordinary API
guards to load tenant-owned users without resolution. Introspection checks that
the tenant remains active and the inspecting client has access, including refresh
tokens and resource-server clients. The application's introspection policy still
controls resource and audience access. Suspension does not prevent revocation.

Shared-client registration supports anonymous, machine and global-user provisioning
under Passport's registration policy. Tenant-owned provisioning users must use a
tenant-resolved URL. Tenant-owned client layouts must also register there. Give
that route an integration-specific name, such as
`tenancy.passport.clients.register`, instead of `passport.clients.register`; shared
discovery then omits a registration URL that requires a tenant. Mount the ordinary
`ClientRegistrationController@store` with tenant resolution and `throttle:passport`.
Its provisioning tokens must have the default client audience or that endpoint's
canonical URL as their resource audience, including the application's forced
HTTPS and URL-origin settings.

Code exchange, refresh, and device polling recheck the user's membership and
the client's access before committing new credentials. Removing membership
therefore prevents further issuance even when external APIs verify JWTs
locally. An already-issued token at an external API remains valid until expiry
unless that API also checks revocation. Shared-client machine issuance requires
an established tenant; a tenant-owned machine client can supply its owner at
the shared token endpoint.

For token-derived API tenancy, select your Passport-driver guard with a global
user provider. Protect user routes with the role group and guard middleware:

```php
['tenant.{role}', 'auth:{guard}']
```

Replace `{role}` and `{guard}` with the configured names. The role group
includes `tenancy.access`, which rechecks the authenticated user's membership
so removing access also rejects their unexpired tokens on these routes.

Machine routes use `EnsureClientIsResourceOwner` instead of `auth:{guard}`,
since machine tokens have no authenticated user. Tenant-bound browser cookies
retain Passport's provider and CSRF checks and cannot be used to discover a
tenant.

Application client, token, cookie-binding, and inherited grant-attribute callbacks compose with Tenancy regardless of when they are registered during boot; replacing them does not remove tenant checks or `tenant_id` inheritance. Authorization listeners use `AuthorizationUserResolved` and `AuthorizationApproved`, enforcing tenant membership and preserving other listeners' attributes while rechecking the tenant and membership at final approval. Passport authentication callbacks may narrow validity, but cannot make an invalid credential valid.

#### Credential Caching and Data Operations

Use Passport's normal cache with a shared store, such as Redis. Do not select
the `tenant` cache driver. Globally unique credential IDs already separate
entries, and ownership is checked after retrieval. User-provider and Permission
caches retain their existing tenant partitioning.

Ordinary credential queries and user/client token relationships are scoped to
the current tenant. Authentication uses `findToken()` without that listing
scope so it can reject mismatched ownership. Eventful instance writes still
reject cross-tenant credentials. Central queries and `withoutTenantScope()`
remain available for trusted administration.

Tenant exports include tenant-owned client registrations and their hashed
secrets, but exclude tokens, codes, refresh families, consents, tenant-owned pushed
requests, and tenant signing keys. Shared pushed requests are server-owned and
expire through normal Passport pruning.
Imports preserve client UUIDs and require fresh credentials. Purge invalidates
cached tokens, clients, and access grants after commit; shared clients themselves
remain global. Keep refresh replay records until Passport's normal purge rules
allow their removal, even if an old access token has already been deleted.

#### Tenant Settings and Keys

In tenant-server mode, change settings through `TenantSettings`. The resolver
uses the tenant snapshot and Passport's bounded server/key cache. Cached
servers reuse parsed keys across requests.

```php
$settings->set($tenant, 'passport.issuer', 'https://acme.example.com');
$settings->set($tenant, 'passport.tokens_expire_in', 'PT1H');
$settings->set($tenant, 'passport.refresh_tokens_expire_in', 'P30D');
$settings->set($tenant, 'passport.personal_access_tokens_expire_in', 'P30D');
$settings->set($tenant, 'passport.client_credentials_tokens_expire_in', 'PT30M');
$settings->set($tenant, 'passport.scopes', ['reports:read' => 'Read reports']);
$settings->set($tenant, 'passport.resources', ['https://api.acme.example' => 'Acme API']);
$settings->set($tenant, 'passport.dpop_tokens_expire_in', 'PT5M');
$settings->set($tenant, 'passport.dpop_replay_protection', true);
$settings->set($tenant, 'passport.key_rotation_mode', 'automatic');
```

The lifetime settings accept ISO-8601 durations; omitted or null values use
Passport's defaults. Tenant scopes extend the configured scopes. A missing or
null tenant issuer omits `iss`, rather than inheriting the global issuer.
Update individual settings with dot notation so unrelated values, including
the integration-managed `passport.keys_version`, are retained.
Do not set or remove `keys_version` yourself.

Resource definitions extend Passport's global catalog. Omitted or null DPoP
replay protection uses the global policy. Discovery and JWKS responses use ETags
with zero HTTP freshness so a separate response cache does not extend tenant-key
publication delays.

Both server modes can set `passport.remember_consent_for` in tenant settings to
an ISO-8601 duration. Omission uses Passport's configured policy; null remembers
indefinitely and `PT0S` requires another approval next time. This policy belongs
to the tenant granting consent, even when it shares its issuer and keys.

Set `passport.key_activation_delay` above `tenancy.cache.ttl`. New keys are
published before activation so workers can refresh their tenant snapshots.
Key creation, import, rotation, and emergency revocation update the key revision
atomically. Routine database rotation requires no server restart. Emergency
revocation is observed when cached tenant snapshots refresh; it is not an
instantaneous cross-worker notification. OAuth code/refresh encryption and
browser cookies continue to use the application's encryption key.

For separate servers, Passport queues key creation when you create a tenant.
Run a tenant-aware queue worker. If OAuth must be ready before the tenant
can serve traffic, create it in `provisioning` and activate it after setup.
During import, Passport creates the destination key before activation and
reuses it if setup needs to run again.

For a shared server, initialize its global keys with ordinary `passport:keys`.
For separate servers, initialize the landlord and any existing tenants:

```shell
php artisan tenants:run --tenant=landlord -- passport:keys
php artisan tenants:run --all-tenants -- passport:keys
```

The all-tenants command excludes the landlord. Unlike the idempotent
provisioning job, `passport:keys` reports failure if keys already exist. Retry a
tenant whose provisioning failed with `--tenant=<key-or-slug>`. Create each
tenant-owned personal client with `tenants:run --tenant=<key-or-slug> --
passport:client --personal`; shared personal clients instead receive explicit
access grants.

Customer uploads call `SigningKeyRepository::import()` inside `forTenant()` and
outside an application transaction. Uploaded keys activate after the publication
delay; previous generated or uploaded keys remain available for verification
until their token-retention deadline. The existing `passport:keys:*` commands
also work through `tenants:run`.

Passport's configurable database rotation schedule scans due tenants in bounded
batches, including the landlord. It queues automatic rotations and rechecks
policy when each job runs. Use these policies in a customer-facing settings UI:

- **Automatic:** “The platform generates replacement keys when rotation is due,
  including when your current key was uploaded.”
- **Manual:** “Upload replacement keys yourself. We notify you when rotation is
  due; your current key continues working until you replace or revoke it.”

Manual policy emits `Hypervel\Passport\Integrations\Tenancy\Events\PassportKeyRotationDue` with the tenant key, signing-key
row ID, and activation date. Listeners run in that tenant's context; your app
controls reminder frequency. A rotation date is not an expiry date. Running
`passport:keys:rotate --due` for an established tenant honors its policy, while
an explicit rotation without `--due` is an operator action. If you disable
Passport's rotation schedule, arrange key maintenance through your own scheduler.

<a name="openid-connect"></a>
### OpenID Connect

Install `hypervel/oidc` to add identity tokens, UserInfo and relying-party
logout to the [Passport integration](#passport). Configure Passport's client
layout and server mode first. OIDC uses the same credentials, issuer, signing
keys and cache; it does not introduce another tenant registry. See
[OpenID Connect](/docs/{{version}}/oidc) for authentication, claims and logout
configuration.

#### Models and Migrations

OIDC automatically selects its combined stock tenant-aware models from
`Hypervel\Oidc\Integrations\Tenancy\Models` (`TenantClient` or `SharedClient`,
`TenantAuthCode`, `TenantDeviceCode`, `TenantToken`, `TenantRefreshToken`,
`TenantRefreshTokenFamily`, and `TenantClientSession`) whenever Passport and
OIDC are still using their stock defaults, regardless of provider registration
order. You do not need to define boilerplate subclasses unless your application
customizes those models.

Your user model implements OIDC's `OidcAuthenticatable` contract and may use
`HasOidcIdentity`, alongside its existing `HasTenantAccess` implementation.
When supplying custom models, add `HasOidcClientMetadata` to your client model,
add `HasOidcContext` to your auth-code, device-code, access-token,
refresh-token and refresh-family models (both concerns live in
`Hypervel\Oidc\Concerns` and compose with Passport's tenant concerns), and
extend `ClientSession` with `TenantBoundOidcClientSession` if you customize
relying-party sessions:

```php
namespace App\Models\OAuth;

use Hypervel\Oidc\ClientSession as BaseClientSession;
use Hypervel\Oidc\Integrations\Tenancy\Concerns\TenantBoundOidcClientSession;
use Hypervel\Tenancy\Contracts\HasTenantAccess;

class ClientSession extends BaseClientSession implements HasTenantAccess
{
    use TenantBoundOidcClientSession;
}
```

Register custom session models during provider boot with
`Oidc::useClientSessionModel(App\Models\OAuth\ClientSession::class)`, importing
`Hypervel\Oidc\Oidc`. Do not add ordinary `TenantScoped` to this model:
central logout and credential processing must be able to find recorded ownership.
The model must use `database.default` so participation and credential writes
commit together.

Publish and run the normal OIDC configuration and migrations:

```shell
php artisan vendor:publish --tag=oidc-config
php artisan vendor:publish --tag=oidc-migrations
php artisan migrate
```

OIDC's migrations add identity metadata to the Passport tables and create tenant-owned participation with uniqueness on tenant, `sid`, and client, matching your configured `passport.tenancy.clients` foreign-key layout automatically. In shared-client mode, OIDC also registers its `oidc_client_sessions.client_id` global archive reference to `oauth_clients` automatically.

Live participation is excluded from export and removed during tenant purge.
Central session lookup is explicitly exempt from PostgreSQL RLS, like the
other credential lookup tables, with ownership enforced by the integration.
Indexes support participation lookup, tenant purge, global browser and user
logout, and expiry pruning. Import never restores usable browser participation.

#### Server Policy and Routes

With `passport.tenancy.servers = shared`, OIDC policy comes from `config/oidc.php`
even while processing a tenant-owned credential. With `tenant`, the selected
tenant's `settings.oidc` may override `id_token_lifetime` and `scope_claims`.
Omitted values inherit global defaults. Keep `oidc.pairwise_secret` in deployment
configuration, not tenant settings: settings are ordinary JSON included in tenant
snapshots and exports. The issuer already separates subjects derived with one
secret. An application needing independently managed per-issuer secrets can bind
`OidcSettingsResolver` to its secret store. Retain the effective secret when moving
the issuer; changing it changes pairwise subjects. Policy comes from the existing
tenant snapshot, without a separate per-request settings query.

Resolve separate tenant servers before every OIDC endpoint. For domain-based
resolution, configure an `oauth` [role](#roles-and-surfaces) with the domain
resolver and assign serving tenant domains to it. Use the default routes with
these middleware lists in the corresponding configuration files:

```php
// config/passport.php and config/oidc.php
'middleware' => ['tenancy.resolve:oauth', 'tenancy.require'],
```

These lists apply to protocol routes; keep browser-only session, authentication
and CSRF middleware out of them. When Tenancy is enabled, OIDC's stock browser
logout routes (`oidc.logout` and `oidc.logout.confirm`) automatically attach
`tenancy.session` (or `tenancy.session:{guard}` when `passport.guard` is
configured) to verify bound sessions, while intentionally omitting
`tenancy.access` so non-members or revoked users can still sign out.

For path-based resolution, call `Oidc::ignoreRoutes()` in your application
provider's `register()` method, leave `oidc.middleware` empty (or pass
`middleware: []`), and mount OIDC's package-owned routes under the tenant path
outside an automatic `web` group so the protocol POST endpoints do not inherit
CSRF middleware:

```php
use Hypervel\Oidc\Oidc;
use Hypervel\Support\Facades\Route;

Route::prefix('{tenant}')
    ->middleware(['tenancy.resolve:oauth', 'tenancy.require'])
    ->group(function () {
        Oidc::routes();
    });
```

`Oidc::routes()` keeps the same discovery, UserInfo, logout locking, frame
protection, and guard-aware `tenancy.session` middleware as the stock routes.
Use the resolver's tenant parameter name. Discovery must be served at the selected
issuer's canonical URL. Keep each issuer's canonical UserInfo URL in that server's
resource catalog when using resource indicators.

For shared servers, keep discovery and logout central. Configure the stock routes
through `config/oidc.php`:

```php
'middleware' => ['tenancy.credential-tenant'],
```

The marker permits UserInfo's credential validation to resolve ownership; it does
not change discovery or browser logout authentication. The validated token supplies
its owner; the user resolver restores
that context for provider lookup and claim generation, checks current membership,
then restores the caller's context. A pre-resolved different tenant is rejected.
This supports both global and tenant-owned users without changing ordinary API
guard behavior. Keep login, confirmation and consent routes configured as in the
shared Passport flow above.

#### Logout and Maintenance

A shared login can retain participation in several tenants. Browser and user
logout enumerate only that trusted identity's participation across tenants and
load clients and owners in bounded batches. Each notification is queued inside
its recorded owner's context, then the caller's context is restored. Token
refresh does not create another participation row.

Back-channel jobs use the existing `TenantRequired` queue contract. Choose a
durable queue connection without `central: true`; the normal queue context restores
the tenant before signing and delivery. Missing, suspended or archived owners
fail through the existing worker policy rather than falling back to landlord
keys. A changed issuer also fails delivery rather than changing the notification's
identity.

The OIDC package schedules `oidc:prune` centrally to end expired participation
in bounded batches. Configure or disable the task in `oidc.pruning`.
Existing Passport key rotation and retention also cover identity and logout
tokens; no additional OIDC rotation schedule is needed.

<a name="permission"></a>
### Permission

When Hypervel Permission is enabled, Permission automatically configures its
row partition to use a required `tenant_id` (separate from Permission's optional
teams feature) and uses UUID primary keys on its stock `Role` and `Permission`
models.

Permission's stock migration creates the five-table tenant-partitioned schema
automatically, with UUID primary keys, composite same-tenant foreign keys,
tenant-leading unique keys, and `model_id` matching your application's
configured morph key type (integer, UUID, or ULID). For assignments to global
UUID models that must survive tenant export and import, declare the subject in
`tenancy.schema.global_morphs` (see
[Schema Classification](#schema-classification)). If you enable teams later,
`php artisan permission:setup-teams` generates a tenant-aware upgrade migration
that preserves custom table and column names and invalidates affected partition
caches after commit.

Do not add `TenantScoped` to role or permission models. Permission already
applies its partition to queries, relationships, pivot tables, caches, and
optional teams, and rejects mutations on archived tenants and import shells
while leaving reads and cache hits free of extra database work. Custom role and
permission models must extend the package's `Role` and `Permission` models. Raw and bulk database escape hatches remain under caller control and must check
`Tenancy::ensureTenantWriteAllowed('roles')` (passing the target table or model
name) alongside maintaining partition values and clearing affected caches.
Without tenant context, Permission throws `PermissionPartitionNotResolved`
instead of returning global roles.

Do not configure `permission.cache.store` with the `tenant` cache driver
(including inside a `stack` or `failover` store). Permission already separates
every cache entry by tenant partition, and tenant purge and import automatically
invalidate the affected tenant's permission caches.

Permission's maintenance commands (`permission:create-role`,
`permission:create-permission`, `permission:assign-role`, `permission:show`, and
`permission:cache-reset`) run against the active tenant—run them through
`tenants:run` when targeting one or more tenants:

```shell
php artisan tenants:run --tenant=acme -- permission:cache-reset
```

The `permission:setup-teams` command only generates a migration and runs
centrally without a tenant.

For Passport machine routes, enable `permission.use_passport_client_credentials`
and add `HasRoles` and `Authorizable` to the configured client model, as described
in [Passport Client Credentials](/docs/{{version}}/permission#passport-client-credentials).
Resolve tenancy before Permission middleware or Gate checks, and protect machine
routes with `EnsureClientIsResourceOwner`. A shared client may then receive
different assignments in different tenants; the existing Permission partition
also separates its cached assignments. All models assigned through Permission's
assignment tables must share the same key type, so if your users have integer
keys, use Passport scopes to authorize UUID machine clients rather than mixing
subject key types.

<a name="pennant"></a>
### Pennant

When Hypervel Pennant is enabled, Pennant automatically partitions its `array`
and `database` stores by `tenant_id` and blocks database writes—including
first-time resolution of a known feature—on archived tenants and import shells.
Any application guard registered with `Feature::guardWritesUsing()` continues to
run alongside Tenancy's write check.

Pennant's stock migration creates a tenant-partitioned `features` table with
UUID primary keys, a non-null `tenant_id` with a tenant-leading unique index,
and binary `name` and `scope` columns across SQLite, MySQL, MariaDB, and
PostgreSQL so feature rows export and import cleanly between database drivers,
unless `features` is configured with `'partitioned' => false` or targeted at an
external database.

Accessing a partitioned store without an active tenant throws
`FeaturePartitionNotResolved`. Partitioned database stores must use the default
tenant database connection (`null`, `database.default`, or its `::write` route).
Leave the stock `database` store's connection `null` or unsuffixed when your
tenant connection uses `migrations_connection`. An explicit `::write` also runs
the migration on that writer. For flags shared across all tenants, define a
separate store with `'partitioned' => false` on its own physical table as shown in
[Pennant's partitioning documentation](/docs/{{version}}/pennant#partitioning).
Tenancy treats `null`, `database.default`, its `::write` route, and its
configured `migrations_connection` as the tenant database, automatically
registering unpartitioned stores on those connections as global and rejecting
stores that mix partitioned and unpartitioned layouts on the same table. Other
connection names are treated as independent external databases—schema checks
cannot detect an undeclared alias to the tenant database, so use the tenant
connection (or `migrations_connection`) for shared tables on it. See
[Pennant's configuration documentation](/docs/{{version}}/pennant#configuration)
for database store `table` naming rules under Tenancy.

Custom Pennant drivers registered with `Feature::extend()` must declare a
boolean `'partitioned'` option (`true` or `false`) on every configured store
using that driver so Tenancy knows whether the store requires tenant context.

Do not configure a database store's shared `cache.store` with the `tenant` cache
driver (including inside a `stack` or `failover` store). Pennant already
partitions shared cache entries per tenant, and tenant purge and import
automatically invalidate the affected tenant's in-memory and shared caches.

Running `pennant:purge` on a partitioned store purges only the active tenant;
use `tenants:run` to purge across tenants. Running `pennant:purge` on an
explicitly unpartitioned store runs centrally without a tenant:

```shell
php artisan tenants:run --all-tenants -- pennant:purge new-api
php artisan pennant:purge new-api --store=central
```

<a name="ai-sdk"></a>
### AI SDK

When Hypervel AI SDK is enabled, conversations and cached embeddings are scoped
to the current tenant automatically:

- **Conversations and migrations:** The stock AI migration creates `tenant_id`
  columns referencing `tenants`, tenant-leading indexes, and a cascading
  same-tenant foreign key from messages to conversations on the tenant database.
  The built-in database conversation store and models automatically partition
  conversations by `tenant_id` and block writes on archived tenants and import
  shells while allowing reads. Their reads and writes require a current tenant;
  central use, including inside central `Tenancy::withoutTenantScope()`, throws
  `TenantContextMissingException`. Competing `Ai::resolveConversationPartitionUsing()`
  calls are rejected when Tenancy is enabled. Independent custom
  `ConversationStore` backends and raw or bulk writes remain under caller
  control: require a current tenant, scope reads and writes to it, and call
  `Tenancy::ensureTenantWriteAllowed('agent_conversations')` (passing the target
  table, model, or store name) before mutating data. For global UUID
  participants that must survive tenant export and import, declare the
  `participant` morph and its stored morph alias on both configured AI tables
  (`agent_conversations` and `agent_conversation_messages` by default) in
  `tenancy.schema.global_morphs`
  (see [Schema Classification](#schema-classification)).
- **Deferred streams:** A stream, its tool calls, and its callbacks run in the
  tenant that was current when the stream was created, even when consumed
  elsewhere; streams created centrally run without a tenant. Scope bypass and
  cleanup privileges are not carried into the stream.
- **Cached embeddings:** Cached embedding requests automatically include the
  current tenant in their cache key alongside provider credentials, model,
  dimensions, options, and any scope from
  `Ai::resolveEmbeddingsCacheScopeUsing()`. Call `cacheAcrossTenants()` when an
  embedding is safe to share across tenants (see
  [AI SDK caching embeddings](/docs/{{version}}/ai-sdk#embedding-cache-scopes)).
  Provider configuration and API keys remain under application control.

<a name="activity-log"></a>
### Activity Log

When Hypervel Activity Log is installed and `activity_log` is not declared
global, activity records are tenant-owned automatically:

- **Migration and UUID keys:** Publishing and running the stock Activity Log
  migration creates a UUID primary key, a non-null `tenant_id` foreign key
  referencing `tenants`, and a `(tenant_id, created_at, id)` index alongside the
  stock retention indexes. The built-in `Activity` model (and subclasses that do
  not define their own key strategy) automatically generates UUIDv7 primary keys
  for both immediate and buffered writes.
- **Scoping and lifecycle guards:** `activity()`, `LogsActivity`,
  `CausesActivity`, `Activity::query()`, route model binding, and direct saves
  automatically stamp and filter by the current tenant and reject writes on
  archived tenants and import shells while allowing reads. `activity()` and
  `ActivityBuffer` always require a current tenant, even inside central
  `Tenancy::withoutTenantScope()`, whereas direct `Activity::query()` and model
  saves follow `TenantScope` and `TenantScopedObserver` and honor an explicit
  bypass. If you switch tenants in memory on an already-loaded shared subject or
  causer, call `unsetRelations()` before reusing cached relation properties.
- **Operator audit records:** Log platform-level audit events (such as tenant
  archival or purge records) inside `$tenancy->forLandlord(...)` so purging a
  customer tenant removes only that customer's activity log while preserving
  the landlord's audit trail.
- **Buffered writes:** `ActivityBuffer` validates and stamps ownership when
  each entry is added, discards staged entries on transaction rollback, and
  locks the batch's distinct owners through flush commit so deferred batches
  cannot write after a purge write fence. When PostgreSQL RLS is enabled on the
  activity connection, the buffer flushes each consecutive owner group in its
  own restricted RLS session inside a single database transaction without
  bypassing RLS. During import setup, tenant-owned activities are saved
  immediately while the finalizer has permission to write.
- **Cleanup (`activity-log:clean`):** Running `activity-log:clean` under a
  selected tenant (such as through `tenants:run`) cleans only that tenant and
  enforces its write freeze. Running it centrally without a tenant cleans
  expired rows for writable owners including the landlord while preserving rows
  owned by archived, purge-started, and import-frozen tenants. Calling
  `CleanActivityLogAction::execute()` programmatically still requires a tenant.
  Custom `activity-log.actions.clean_log` subclasses and container bindings are
  preserved. To customize which records are deleted, extend
  `TenantCleanActivityLogAction` and override `newEligibleQuery()`. This keeps
  tenant rows locked until each batch commits, both centrally and when you run
  `activity-log:clean` for a selected tenant.
- **Global opt-out and archives:** Add `'activity_log'` to
  `tenancy.schema.global_tables` before migrating to keep the stock incrementing
  ID schema, unscoped `Activity` model, and stock `CleanActivityLogAction`. For
  global UUID causers or subjects that must survive tenant export and import,
  declare the `causer` or `subject` morph on `activity_log` in
  `tenancy.schema.global_morphs` (see
  [Schema Classification](#schema-classification)).

<a name="nested-set"></a>
### Nested Set

When Hypervel Nested Set is installed, tenant-owned trees keep a separate tree
for each tenant. Use the `TenantScopedNode` concern instead of combining
`HasNode` and `TenantScoped` yourself:

```php
<?php

namespace App\Models;

use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\NestedSet\Integrations\Tenancy\Concerns\TenantScopedNode;

class Category extends Model
{
    use HasUuids;
    use TenantScopedNode;

    protected array $fillable = [
        'name',
        'parent_id',
    ];
}
```

Nested set maintenance queries remove global scopes, including the tenant
scope, so `tenant_id` also partitions the tree. Pass it to the nested set
columns as a scope column. Each nested set index then begins with `tenant_id`,
so `tenantUuid` does not need its own index:

```php
Schema::create('categories', function (Blueprint $table) {
    $table->uuid('id')->primary();
    $table->tenantUuid(indexed: false);
    $table->string('name');
    $table->uuidNestedSet(['tenant_id']);
    $table->timestamps();
});
```

A model may split each tenant's tree further by overriding
`getScopeAttributes()`. Keep `tenant_id` first so the indexes still begin with
it, and pass the same columns to the migration, such as
`uuidNestedSet(['tenant_id', 'menu_id'])`:

```php
protected function getScopeAttributes(): array
{
    return ['tenant_id', 'menu_id'];
}
```

Building a query for a model whose scope attributes omit `tenant_id` throws a
`MisconfigurationException`. Outside a bypass, `scoped()` fills in the current
tenant, so `MenuItem::scoped(['menu_id' => $menuId])` selects that menu's tree
for the current tenant.

New nodes receive the current tenant before their position is calculated.
Moves, gap updates, `fixTree`, `rebuildTree`, and their subtree variants require
tenant context and a tenant that accepts writes. They reject a tree or repair
root that belongs to another tenant, even when no rows would change.
Relationships and eager loading match nodes within each tenant's tree, including
under a bypass. To repair a tenant's tree during a bypass, name the tenant:

```php
Tenancy::withoutTenantScope(
    fn () => Category::scoped(['tenant_id' => $tenant->id])->fixTree(),
);
```

A custom builder for the model must extend
`Hypervel\NestedSet\Integrations\Tenancy\TenantNestedSetBuilder` so it keeps
these checks.

<a name="head"></a>
### Head

On domain-resolved tenant requests, automatic and relative canonical URLs
generated by `hypervel/head` default to the active tenant and role's primary
serving domain, preserving the role's port policy. Following Head's standard
normalization, canonical URLs default to `https` even when the application
origin uses `http`; pass `forceHttps: false` to keep the configured HTTP
scheme. Automatic canonicals use the request path without the query string
(matching `Request::url()`), while explicit relative URLs retain their query
strings and fragments. Requests already served on the primary domain reuse the
resolved domain without an extra lookup; requests served on an alias look up
the primary domain only when a canonical tag is rendered.

Path-resolved tenants, header/token roles, and central pages keep the normal
request origin. An explicit absolute canonical URL keeps its own origin, and
registering a custom `Head::resolveCanonicalOriginUsing()` callback always
takes precedence over the tenancy default (including returning `null` to keep
the request's origin).

<a name="telescope"></a>
### Telescope

When `hypervel/telescope` uses the `database` driver on the tenant database,
its monitoring tables (`telescope_entries`, `telescope_entries_tags`, and
`telescope_monitoring`) are automatically registered as global tables, even
when `telescope.enabled` or entry tagging is turned off.

While a tenant is active, Telescope entries automatically receive a
`tenant:{uuid}` tag from the current coroutine context without querying the
database. Set `TELESCOPE_TENANCY_TAG_ENTRIES=false` (or
`telescope.tenancy.tag_entries` to `false` in `config/telescope.php`) to
disable entry tagging while keeping the global table classifications.

<a name="sentry"></a>
### Sentry

While a tenant is active, captured Sentry events automatically receive a
`tenant` tag containing the tenant UUID from the current coroutine context.
Set `SENTRY_TENANCY_TAG_EVENTS=false` (or `sentry.tenancy.tag_events` to
`false` in `config/sentry.php`) to disable tagging.

<a name="horizon"></a>
### Horizon

When `hypervel/horizon` prepares a tenant-scoped job payload, it automatically
appends a `tenant:{uuid}` tag alongside any model tags or custom `tags()`
returned by the job, without duplicating an existing matching tag. Stored
retries and outbox-relayed jobs preserve their original tenant tag regardless
of the active context when retried or relayed. Central jobs, `NotTenantAware`
jobs, and jobs dispatched to central connections do not receive a tenant tag.

<a name="opentelemetry"></a>
### OpenTelemetry

When `hypervel/opentelemetry` is enabled, recorded single-tenant spans receive
the `hypervel.tenant.id` attribute across:

- HTTP server spans (including when resolution runs inside middleware or a child span)
- gRPC server spans
- Queue producer and consumer spans (for tenant-scoped jobs only)
- Single-tenant console commands and nested commands run under an active tenant

Multi-tenant outer spans such as `tenants:run --all-tenants` are never stamped
with a tenant ID, while each per-tenant nested command receives its own span
attribute. Non-recording spans are left untouched, no tenant attribute is added
to the worker-shared OpenTelemetry resource, and no per-tenant metric series
are emitted.

<a name="grpc"></a>
### gRPC

Tenant-aware gRPC calls send only the current tenant UUID. The receiving
application loads the tenant itself and applies its configured role, trust,
tenant requirement, access, and maintenance checks.

Hypervel gRPC registers these middleware aliases and a `tenant.grpc.{role}`
middleware group for each gRPC-compatible role (header, token, and landlord):

| Alias | Purpose |
|---|---|
| `tenancy.grpc.resolve:{role}` | Resolve a trusted header role or select a token role and guard |
| `tenancy.grpc.resolve-token` | Resolve tenancy from the authenticated credential after `tenancy.grpc.resolve` selected a token role |
| `tenancy.grpc.require` | Require an established tenant |
| `tenancy.grpc.access` | Apply `HasTenantAccess` to authenticated callers (`:optional` allows an unresolved central request through) |
| `tenancy.grpc.maintenance` | Reject calls for tenants in maintenance with `StatusCode::Unavailable` and optional `grpc-retry-pushback-ms` metadata |

Attach a role group alongside `auth` on protected RPCs (`tenancy.grpc.access`
allows guests through unless an authentication middleware authenticates the
caller), and use `withoutMiddleware('tenancy.grpc.maintenance')` on routes that
should remain reachable during maintenance:

```php
Grpc::middleware(['tenant.grpc.api-token', 'auth'])->service('billing.v1.Billing', function (): void {
    Grpc::unary('GetBalance', [BillingService::class, 'getBalance']);
});
```

Every tenant-aware route must name a role. A header role uses the configured
`TenantHeaderTrust`, while a token role obtains the tenant from the
authenticated credential and verifies any supplied metadata against it.
Metadata alone never selects a tenant. Invalid tenant input returns `NotFound`,
access denial returns the configured `NotFound` or `PermissionDenied` status,
and maintenance mode returns `Unavailable`.

Generated application clients opt in by extending `TenantAwareClient` or
`TenantRequiredClient`:

```php
use Hypervel\Grpc\Integrations\Tenancy\Client\TenantRequiredClient;

class BillingClient extends TenantRequiredClient
{
    // Generated RPC methods...
}
```

`TenantAwareClient` sends no tenant metadata when there is no current tenant.
`TenantRequiredClient` throws instead. If you supply the metadata yourself, it
must contain exactly one value matching the current tenant. Use
`Tenancy::forTenant()` for cross-tenant work. Retries and streams keep the
tenant that was current when the RPC was created.

Clients read the tenant metadata name from `tenancy.resolvers.header.name`
when they are constructed. Use a valid textual gRPC metadata name without the
`-bin` suffix.

<a name="mcp"></a>
### MCP

When Tenancy is enabled, an MCP route in a tenant route group, such as `Mcp::web('/mcp', AppServer::class)->middleware('tenant.app')`, also allows requests from that tenant or landlord domain's own origin. You do not need to list each tenant domain in `mcp.allowed_origins`.

Private cached client responses are kept separate for each tenant. Public responses are still shared.

<a name="scout"></a>
### Scout

Tenant-scoped Scout models share an index or collection. Scout's Tenancy
integration adds a reserved `__tenant_id` field to each document and limits
every search to the current tenant. Models using both `Searchable` and
`TenantScoped` in your application's `app/Models` directory or an enabled
module's `Models` directory are discovered automatically. List models in
`config/scout.php` under `tenancy.models` only when they live outside those
directories or declare additional indexes beyond `indexableAs()` and
`searchableAs()`:

```php
// config/scout.php
'tenancy' => [
    'models' => [
        App\Models\Deploy::class => [
            'indexes' => [
                'myapp_deploys_popularity_desc',
            ],
        ],
    ],
],
```

Add any extra index names using their full effective names, including
`scout.prefix` when configured. For engines that sync index settings through
`scout:sync-index-settings` (such as Algolia and Meilisearch), a distinct
`searchableAs()` index must also include the prefix. The sync command composes
missing tenant targets automatically when it runs without modifying your
configuration.

When Scout writes a model, the integration stamps the tenant key from that
model. When Scout searches, it combines the current tenant with any filters
added by your application. Application hooks registered through
`Scout::prepareBuilderUsing()`, `Scout::prepareSearchableDocumentUsing()`,
`Scout::prepareIndexSettingsUsing()`, and `Scout::guardModelFlushUsing()` run
first, and tenant isolation is enforced last. Algolia, Meilisearch, Typesense,
and Turbopuffer all enforce these boundaries out of the box, while local
engines (`database`, `collection`, and `null`) rely on Eloquent scoping. Custom
external engines must implement `PreparesPartitionedSearch` (and independently
`DeletesByFilter`, `ConfiguresFilterAttributes`, or `IssuesScopedSearchKeys`
for purge, settings configuration, or browser credentials).

You may add filters through Scout's builder methods and `options()`. Low-level
Scout search callbacks may replace the final search options, so they are
not allowed on a tenant-scoped model unless you use `withoutTenantScope()`.
Direct engine and SDK calls receive no tenant protection. If you configure
Algolia promotion rules on a shared index, keep "Must match active filters"
enabled so promoted hits respect the tenant filter.

Calling `removeAllFromSearch()` would clear the shared index, so the
integration rejects it unless it is forced or called inside
`withoutTenantScope()`. The global `scout:flush` command forces this operation.
Do not use `scout:import --fresh` with tenant-scoped models. To rebuild an
index, run one global flush, then run normal `scout:import` commands through
`tenants:run`.

Purging a tenant deletes only that tenant's documents from each discovered or
declared model's primary write index (including soft-deleted documents, without
applying model or application default search filters). Algolia replicas follow
their primary index. If your application writes to another index itself, it
must also prepare that index, configure its filters, and remove its tenant
documents during purge.

For browser or mobile search, expose short-lived credentials through
`Hypervel\Scout\Integrations\Tenancy\TenantSearchCredentialIssuer`. List the
models browsers may query under `tenancy.credentials` in `config/scout.php` and
set the matching search-only parent key environment variables for your driver
(`ALGOLIA_SEARCH_KEY`, `MEILISEARCH_SEARCH_KEY` and
`MEILISEARCH_SEARCH_KEY_UID`, or `TYPESENSE_SEARCH_KEY`):

```php
// config/scout.php
'tenancy' => [
    'credentials' => [
        'models' => [App\Models\Deploy::class],
        'ttl_seconds' => 300,
    ],
],
```

```php
$credentials = $issuer->issue();

return $credentials->toArray();
```

The issuer returns a `ScopedSearchKey` containing an Algolia secured key,
Meilisearch tenant token, or Typesense scoped search key (Turbopuffer does not
issue browser credentials). Credentials are signed locally without a network
request. Parent keys must allow searches only and must differ from the
configured write or admin key. Restrict a Typesense parent key to the exact
collections you expose, since a scoped key inherits its parent's collection
permissions. Each exposed index must belong to one model, because a browser
credential grants search access to that tenant's documents across the entire
index; run `tenancy:schema:check` before deployment to validate discovered
index ownership across your application.

Your application should provide the credential endpoint so it can choose the
appropriate route and guard. Credentials may be issued only for an active,
non-landlord tenant. They remain valid until their short expiration time. If
you require immediate revocation, keep search requests behind your backend.

<a name="package-development"></a>
## Adding Tenancy Support to a Package

A package can serve both single-tenant and multi-tenant applications. Keep its
optional integration in its own `src/Integrations/Tenancy/` directory. In the
package provider's `boot` method, check whether Tenancy registered its manager.
All configured providers have registered by this point, in either order:

```php
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\TenancyManager;

public function boot(): void
{
    $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');

    if ($this->app->bound(TenancyManager::class)) {
        $this->app->make(TenantTablePolicyRegistrar::class)
            ->registerGlobal(self::class, 'document_formats');

        $this->app->tag(DocumentFileCleaner::class, TenantExternalStateCleaner::TAG);
    }
}
```

Resolve optional services inside the check. The container resolves required
arguments before it calls `boot`, so a Tenancy type on the ordinary boot path
would prevent the package from starting when Tenancy is absent. During a
request or job, `$tenancy->hasTenant()` answers a different question: whether
that operation has a current tenant.

In this example every customer shares the document format catalog. Register
each global table your package owns with `registerGlobal`, or register
package-owned global foreign keys and polymorphic targets with
`registerGlobalReference` and `registerGlobalMorph` (passing `optional: true`
when the source table may not be migrated in every application). Call
`declaresGlobal($table)` when a package needs to check whether a table is
explicitly declared global in config or through the registrar. Tenancy
recognizes tenant-owned tables by their `tenant_id`. Register a
[table policy](#schema-classification) when a table needs special handling, such
as an alternate portable key or an archive transformer. Tag an external cleaner
if the package must remove state outside its tables before rows are purged. Its
`clean` method performs a bounded, idempotent pass and returns a
`TenantExternalStateCleanupResult`.

Keep migrations in `database/migrations`. When only part of a table differs,
define the shared columns once. For example, the same document slug can belong
to different tenants:

```php
use Hypervel\Container\Container;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\TenancyManager;

public function up(): void
{
    $usesTenancy = Container::getInstance()->bound(TenancyManager::class);

    Schema::create('documents', static function (Blueprint $table) use ($usesTenancy): void {
        $table->uuid('id')->primary();
        $table->string('slug');

        if ($usesTenancy) {
            $table->tenantUuid(indexed: false);
            $table->tenantUnique('slug');
        } else {
            $table->unique('slug');
        }
    });
}
```

The tenant-prefixed unique index covers tenant lookups. Apply the same
ownership to your queries and guard raw writes with
`ensureTenantWriteAllowed()`, passing the table or model name to include in a
denied-write error:

```php
$owner = $this->tenancy->tenantOrFail()->getTenantKey();

$documents = $this->database->table('documents')->where('tenant_id', $owner)->get();

$this->tenancy->ensureTenantWriteAllowed('documents');
$this->database->table('documents')->insert(['id' => $id, 'slug' => $slug, 'tenant_id' => $owner]);
```

Use the tenant-aware store whenever Tenancy is registered, including in jobs.
A missing current tenant then fails before a query can access another tenant's
documents. For model-based integrations, see [tenant-owned models](#tenant-owned-models).

When an adapter needs to verify that a package-configured database connection
targets the same physical database as `database.default`, use
`Hypervel\Tenancy\Database\TenantConnectionCompatibility`. Use `forLandlord()`
for deliberate platform-owned writes.

If a whole table exists only for tenant installations, use the migration's
`shouldRun` method:

```php
public function shouldRun(): bool
{
    return Container::getInstance()->bound(TenancyManager::class);
}
```

Applications run `php artisan migrate` normally. A skipped migration has no
entry in the migrations table. An existing table's create migration only runs
once. Adopting tenancy in a populated application requires a migration to
assign existing rows to their owners, backfill keys and apply the constraints.

Use `withoutTenant` for work that must start with an empty tenant context.
For example, a consumer can run a central handler even when its caller has a
tenant:

```php
return $this->tenancy->withoutTenant(static fn () => $next($message));
```

The previous context is restored when the callback returns or throws.
`withoutTenantScope` is the explicit [query scope bypass](#explicit-bypass).

<a name="console-commands"></a>
## Console Commands

The package registers these command groups:

| Command | Purpose |
|---|---|
| `tenancy:install` | Publish configuration and write tenancy environment settings |
| `tenancy:schema:check` | Validate live schema and data-operation configuration |
| `tenancy:explain-host` | Explain how a hostname and optional role resolve |
| `tenancy:rls` | Apply and verify PostgreSQL row-level security |
| `tenants:list` | List customer tenants, optionally by lifecycle status |
| `tenants:create` | Create a tenant |
| `tenants:activate` | Activate a new tenant or resume a suspended tenant |
| `tenants:suspend` | Suspend an active tenant |
| `tenants:maintenance` | Start or end tenant maintenance |
| `tenants:archive` | Archive a tenant and open its recovery window |
| `tenants:restore` | Restore an archived tenant during recovery |
| `tenants:purge:authorize-early` | Irreversibly close the recovery window |
| `tenants:purge` | Show or run permanent tenant purge |
| `tenants:export` | Export an archived tenant to an archive prefix |
| `tenants:import` | Import a finalized tenant archive |
| `tenants:run` | Run one Artisan command in tenant context for selected tenants |
| `tenants:domains:list` | List one tenant's domains |
| `tenants:domains:add` | Add a custom or platform domain |
| `tenants:domains:rename` | Rename a custom domain |
| `tenants:domains:change-type` | Change a custom domain's role |
| `tenants:domains:verify` | Verify custom-domain ownership |
| `tenants:domains:validate` | Validate custom-domain routing |
| `tenants:domains:activate` | Activate a ready custom domain |
| `tenants:domains:enable` | Enable a disabled domain |
| `tenants:domains:disable` | Disable a domain |
| `tenants:domains:make-primary` | Select a role's primary domain |
| `tenants:domains:remove` | Remove a domain |
| `tenants:domains:rebase` | Recompose a platform domain after a base change |
| `tenants:domains:check` | Recheck due custom domains |

Use `php artisan help {command}` for each command's arguments and options.
Tenant arguments accept a canonical UUID or slug. Domain mutation commands use
the stable domain UUID.

The `tenants:run` command forwards the nested command and its arguments as
tokens after `--`:

```shell
php artisan tenants:run --tenant=acme -- scout:import 'App\Models\Deploy'
php artisan tenants:run --all-tenants -- scout:import 'App\Models\Deploy'
```

Tokens after `--` are passed straight to the nested command without reparsing
or double-escaping backslashes. Pass `--no-interaction` to `tenants:run` to run
the nested command without prompts. When calling `tenants:run` programmatically,
pass the tokens as an `artisan_command` array:

```php
Artisan::call('tenants:run', [
    'artisan_command' => ['scout:import', Deploy::class],
    '--tenant' => 'acme',
]);
```

Model pruning follows the same rule: `model:prune` rejects tenant-scoped
`Prunable` and `MassPrunable` models when no tenant is active, while global
models keep pruning centrally. Run tenant-scoped model pruning through
`tenants:run` with explicit `--model` selection:

```shell
php artisan tenants:run --all-tenants -- model:prune --model='App\Models\Invoice'
```

Tenancy's own `tenancy:prune-credentials` command stays a central command and
rejects execution inside a tenant context.

<a name="tenant-aware-application-commands"></a>
### Tenant-Aware Application Commands

Use `TenantAwareCommand` on an application command that should run once for a
selected tenant or once for every customer tenant:

```php
use Hypervel\Console\Command;
use Hypervel\Tenancy\Concerns\TenantAwareCommand;

class RebuildReports extends Command
{
    use TenantAwareCommand;

    protected ?string $signature = 'reports:rebuild';

    public function handle(RebuildTenantReports $reports): int
    {
        $reports->handle();

        return self::SUCCESS;
    }
}
```

The trait adds the `--tenant` and `--all-tenants` options and requires exactly
one of them. A tenant may be selected by UUID or slug. When using
`--all-tenants`, the command continues after an individual tenant fails,
displays a summary, and returns a failing exit status if any tenant failed.
Deferred callbacks run in the context of the tenant that registered them,
before the command moves on to another tenant.

<a name="testing"></a>
## Testing

Add `InteractsWithTenancy` alongside `RefreshDatabase` on feature tests that
need tenant helpers (its setup ensures the landlord row exists in `tenants`, so
the test database must be migrated):

```php
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Tenancy\Testing\InteractsWithTenancy;

class DashboardTest extends TestCase
{
    use InteractsWithTenancy;
    use RefreshDatabase;
}
```

When running tests locally without Redis, set `TENANCY_CACHE_STORE=array` in
`phpunit.xml` or the test environment. If a test uses `Cache::store('tenant')`
or the tenant-cache password broker, also configure `cache.stores.tenant` with
`'driver' => 'tenant'` and `'store' => 'array'`.

The concern provides Laravel-style setup and assertions:

```php
$tenant = Tenant::factory()->create();

// Establish tenant context...
$this->actingAsTenant($tenant)
    ->assertCurrentTenant($tenant);

// Establish landlord context...
$this->actingAsLandlord()
    ->assertCurrentTenant(Tenant::LANDLORD_KEY);

// Run an explicit central operation with no active tenant...
Tenancy::withoutTenant(function (): void {
    $this->assertNoCurrentTenant();
});
```

Use `FakeDnsResolver` when testing custom-domain ownership and routing. The
fake passes both checks by default. Pass DNS outcomes when testing failures:

```php
use Hypervel\Tenancy\Contracts\DnsResolver;
use Hypervel\Tenancy\Enums\DnsVerificationOutcome;
use Hypervel\Tenancy\Testing\FakeDnsResolver;

$this->app->instance(
    DnsResolver::class,
    new FakeDnsResolver(DnsVerificationOutcome::RecordMissing),
);
```

The package includes factories for tenants, domains, access grants, handoff
tokens, and impersonation tokens. Prefer their factory states to manually
changing protected lifecycle columns. For shared users on a domain-resolved
role, use `Tenant::factory()->withDomain()` to provision a serving domain, grant
access to a user, and make authenticated HTTP requests against its generated URL
or named route:

```php
$tenant = Tenant::factory()->withDomain('acme.example.test')->create();
$user = User::factory()->create();
$user->grantTenantAccess($tenant);

$this->actingAs($user)
    ->get(tenant_route($tenant, 'app', 'dashboard'))
    ->assertOk();

$this->actingAs($user)
    ->get(tenant_url($tenant, 'app', '/dashboard'))
    ->assertOk();
```

Tests run in fresh coroutines. Tests using an external service should include
the matching Hypervel testing trait, such as `InteractsWithRedis`,
`InteractsWithMeilisearch`, `InteractsWithTypesense`, or
`InteractsWithAlgolia`. These traits keep the service data isolated between
ParaTest workers.

When testing code that creates a child coroutine, select the tenant before
creating the child and assert that the child received its own copy. Test scope
bypass separately because it is not inherited.

<a name="bypassing-tenant-protection"></a>
## Bypassing Tenant Protection

The package protects normal application code, but the following low-level APIs
remain your application's responsibility:

- `withoutTenantScope()` and `tenancy.bypass` allow global access.
- Direct query builder calls and raw SQL require explicit tenant constraints.
- Quiet Eloquent methods and disabled events bypass observer-based cache
  invalidation and ownership diagnostics.
- Direct Redis, filesystem, Scout engine, search SDK, and gRPC transport calls
  bypass their tenant-aware APIs.
- A raw Scout search callback may replace the final search options and
  therefore requires `withoutTenantScope()`.
- `scout:flush` clears the shared index for every tenant.

Normal tenant-scoped operations throw an exception when their tenant cannot be
verified. Do not catch these exceptions to silently continue without tenant
protection. Their messages explain how to provide the missing tenant or choose
an explicit global operation.
