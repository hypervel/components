<?php

declare(strict_types=1);

use Hypervel\Tenancy\Enums\PassportServers;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantAccessGrant;
use Hypervel\Tenancy\Resolution\DenyAllTenantHeaderTrust;
use Hypervel\Tenancy\UnconfiguredDnsResolver;

return [
    /*
    |--------------------------------------------------------------------------
    | Tenant Models
    |--------------------------------------------------------------------------
    |
    | The following models represent tenants and access grants. You may extend
    | the package models when your application needs additional relationships
    | or attributes.
    |
    */

    'tenant_model' => Tenant::class,

    'access_grants' => [
        'model' => TenantAccessGrant::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Passport Authorization Servers
    |--------------------------------------------------------------------------
    |
    | A shared server uses one set of OAuth settings and signing keys. Choose
    | "tenant" when each tenant operates its own authorization server with
    | settings and signing keys stored in the database.
    |
    */

    'passport' => [
        'servers' => PassportServers::Shared,
    ],

    /*
    |--------------------------------------------------------------------------
    | Application Surfaces
    |--------------------------------------------------------------------------
    |
    | Here you may define hostnames that select an application role without
    | first resolving a tenant domain. The landlord surface may have one
    | hostname and must use a different registrable domain from tenant and
    | central surfaces so browser cookies remain isolated.
    |
    */

    'surfaces' => [
        'central' => env_array('TENANCY_CENTRAL_HOSTNAMES', ['localhost', '127.0.0.1']),
        'landlord' => env_array('TENANCY_LANDLORD_HOSTNAMES'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Domain Roles
    |--------------------------------------------------------------------------
    |
    | Here you may define the roles used by your application surfaces. Each
    | role selects an authentication guard, tenant resolver, session policy,
    | and optional non-default port. It also determines what happens when a
    | tenant cannot be resolved and whether non-primary domains are served or
    | redirected by default. You may add roles for other tenant-facing
    | surfaces, such as member portals or APIs.
    |
    */

    'roles' => [
        'app' => [
            'guard' => 'web',
            'requires_tenant' => true,
            'session' => 'platform',
            'resolver' => env('TENANCY_APP_RESOLVER', 'domain'),
            'port' => null,
            'on_unresolved' => 'abort',
            'canonical_default' => 'redirect',
        ],
        'central' => [
            'guard' => 'web',
            'requires_tenant' => false,
            'session' => 'platform',
            'resolver' => 'domain',
            'port' => null,
            'on_unresolved' => 'abort',
            'canonical_default' => 'serve',
        ],
        'landlord' => [
            'guard' => 'web',
            'requires_tenant' => true,
            'session' => 'isolated',
            'resolver' => 'domain',
            'port' => null,
            'on_unresolved' => 'abort',
            'canonical_default' => 'serve',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenant Resolvers
    |--------------------------------------------------------------------------
    |
    | Path resolution reads the named route parameter using the selected
    | binding field. You may limit which binding fields routes are allowed to
    | select. Header resolution accepts only a tenant UUID after the configured
    | trust service approves the request. By default, every header request is
    | denied.
    |
    */

    'resolvers' => [
        'path' => [
            'parameter' => 'tenant',
            'binding_field' => 'slug',
            'allowed_binding_fields' => ['id', 'slug', 'short_key'],
        ],
        'header' => [
            'name' => 'X-Tenant',
            'trust' => DenyAllTenantHeaderTrust::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenant URLs
    |--------------------------------------------------------------------------
    |
    | This option determines which role supplies the primary domain for tenant
    | URLs generated outside an HTTP request. Set it to null when your
    | application uses path tenancy on one shared origin.
    |
    */

    'urls' => [
        'origin_role' => env('TENANCY_URL_ORIGIN_ROLE', 'app'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Requests
    |--------------------------------------------------------------------------
    |
    | Tenant surfaces may make cross-origin requests only when the origin
    | belongs to the same tenant and its directional role pair is listed
    | below. Landlord origins use a separate exact allowlist and are denied by
    | default.
    |
    */

    'cors' => [
        'allowed_role_pairs' => [
            // ['origin' => 'app', 'target' => 'api'],
        ],
        'landlord_origins' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenant Sessions
    |--------------------------------------------------------------------------
    |
    | The session mode determines whether platform sessions remain on one host
    | or may be shared between platform tenant hosts. Shared sessions require
    | an explicit cookie domain. Individual roles may still require isolation.
    |
    */

    'session' => [
        'mode' => env('TENANCY_SESSION_MODE', 'strict'),
        'platform_cookie_domain' => env('TENANCY_PLATFORM_COOKIE_DOMAIN'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Session Handoff and Impersonation
    |--------------------------------------------------------------------------
    |
    | Handoff and impersonation links remain valid for the configured number
    | of seconds and may be used only once. Consumed impersonation records
    | remain available for the configured audit period.
    |
    */

    'handoff' => [
        'ttl_seconds' => 60,
    ],

    'impersonation' => [
        'ttl_seconds' => 300,
        'retention_days' => 90,
    ],

    /*
    |--------------------------------------------------------------------------
    | Model Behavior
    |--------------------------------------------------------------------------
    |
    | When enabled, retrieved tenant-scoped models receive the current tenant
    | as their loaded tenant relationship without an additional database
    | query. Leave this disabled when your application rarely reads it.
    |
    */

    'models' => [
        'hydrate_tenant_relation' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Reserved Slugs
    |--------------------------------------------------------------------------
    |
    | The package rejects tenant slugs listed here so they cannot collide with
    | common application routes. The landlord slug is always reserved and does
    | not need to be added to this list.
    |
    */

    'slugs' => [
        'reserved' => [
            'admin',
            'api',
            'app',
            'assets',
            'billing',
            'dashboard',
            'docs',
            'help',
            'login',
            'logout',
            'mail',
            'register',
            'settings',
            'status',
            'support',
            'www',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Access Denials
    |--------------------------------------------------------------------------
    |
    | Tenant access failures return 404 by default so an unauthorized user
    | cannot confirm that a tenant exists. You may use 403 when that disclosure
    | is acceptable. Only 403 and 404 are supported.
    |
    */

    'access_denial_status' => 404,

    /*
    |--------------------------------------------------------------------------
    | Resolution Cache
    |--------------------------------------------------------------------------
    |
    | Tenant and domain lookups use the configured cache store. A stack store
    | can keep frequently used records in worker memory while sharing them
    | between workers through Redis. Unknown tenants and domains use a shorter
    | lifetime to avoid repeated database queries.
    |
    */

    'cache' => [
        'store' => env('TENANCY_CACHE_STORE', 'stack'),
        'ttl' => 300,
        'negative_ttl' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenant Domains
    |--------------------------------------------------------------------------
    |
    | Platform domains may use different base domains in each environment.
    | Custom domains are rechecked after the configured interval and may be
    | disabled after repeated missing or malformed DNS responses; timeouts do
    | not count. If your application uses custom domains, you must provide a
    | resolver for ownership and routing checks.
    |
    */

    'domains' => [
        'dns_resolver' => UnconfiguredDnsResolver::class,
        'reverify_after_hours' => 24,
        'disable_after_failures' => 7,
        'platform_domains' => is_string($baseDomain = env('TENANCY_PLATFORM_BASE_DOMAIN')) && $baseDomain !== ''
            ? [
                'app' => [
                    'base_domain' => $baseDomain,
                    'role' => 'app',
                    'primary' => true,
                ],
            ]
            : [],

        // If you disable these checks, run tenants:domains:check regularly yourself.
        'checks' => [
            'enabled' => (bool) env('TENANCY_DOMAIN_CHECKS_ENABLED', true),
            'schedule' => env('TENANCY_DOMAIN_CHECKS_SCHEDULE', '32 * * * *'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Credential Pruning
    |--------------------------------------------------------------------------
    |
    | The scheduler prunes handoff and impersonation tokens. If you disable
    | this task, run tenancy:prune-credentials to remove old token records.
    |
    */

    'credential_pruning' => [
        'enabled' => (bool) env('TENANCY_CREDENTIAL_PRUNING_ENABLED', true),
        'schedule' => env('TENANCY_CREDENTIAL_PRUNING_SCHEDULE', '9 2 * * *'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenant Redis Keys
    |--------------------------------------------------------------------------
    |
    | When working directly with Redis, the tenant_scoped_key() helper places
    | the tenant UUID between this prefix and your application key. List every
    | Redis connection containing these keys so a tenant purge can remove them.
    |
    */

    'redis' => [
        'prefix' => 'tenant',
        'purge_connections' => ['default'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Observability Integrations
    |--------------------------------------------------------------------------
    |
    | When their service providers are loaded, the following integrations may
    | add tenant context to supported observability tools. Security
    | integrations are enabled automatically and are not controlled here.
    |
    */

    'integrations' => [
        'telescope' => true,
        'sentry' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenant Search
    |--------------------------------------------------------------------------
    |
    | Here you may list each tenant-scoped searchable model and any index names
    | Scout cannot discover from indexableAs() or searchableAs(). When a Scout
    | prefix is configured, every additional index name must include it. For
    | Algolia and Meilisearch, a different index returned by searchableAs()
    | must also include the prefix. Direct search credentials use separate
    | search-only parent keys, and a Typesense parent key must cover exactly
    | the collections exposed by the listed models.
    |
    */

    'scout' => [
        'models' => [
            // App\Models\Deploy::class => ['indexes' => ['myapp_deploys_popularity_desc']],
        ],
        'credentials' => [
            'models' => [
                // App\Models\Deploy::class,
            ],
            'ttl_seconds' => 300,
            'algolia' => [
                'parent_key' => env('TENANCY_SCOUT_ALGOLIA_SEARCH_KEY'),
            ],
            'meilisearch' => [
                'parent_key' => env('TENANCY_SCOUT_MEILISEARCH_SEARCH_KEY'),
                'parent_key_uid' => env('TENANCY_SCOUT_MEILISEARCH_SEARCH_KEY_UID'),
            ],
            'typesense' => [
                'parent_key' => env('TENANCY_SCOUT_TYPESENSE_SEARCH_KEY'),
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | PostgreSQL Row-Level Security
    |--------------------------------------------------------------------------
    |
    | PostgreSQL row-level security provides an additional safeguard over the
    | required Eloquent tenant scope. When enabled, the runtime connection must
    | authenticate as a non-owner role. The separate management connection
    | must be able to assume the NOLOGIN, non-superuser role that owns the
    | protected tables and has no BYPASSRLS. Use a direct connection or a
    | connection pooler in session mode.
    |
    */

    'rls' => [
        'enabled' => (bool) env('TENANCY_RLS_ENABLED', false),
        'additional_connections' => array_values(array_filter(
            array_map(
                trim(...),
                explode(',', (string) env('TENANCY_RLS_ADDITIONAL_CONNECTIONS', '')),
            ),
            static fn (string $connection): bool => $connection !== '',
        )),
        'management_connection' => env('TENANCY_RLS_MANAGEMENT_CONNECTION'),
        'owner_role' => env('TENANCY_RLS_OWNER_ROLE'),
        'tenant_variable' => 'app.current_tenant',
        'bypass_variable' => 'app.tenant_bypass',
    ],

    /*
    |--------------------------------------------------------------------------
    | Schema Classification
    |--------------------------------------------------------------------------
    |
    | Tables with a direct tenant_id column are discovered automatically.
    | Framework infrastructure tables without tenant_id are treated as global
    | by default. List any additional application global tables below, unless
    | the package that owns them registers them. You may also define foreign
    | key and polymorphic relationships from tenant-owned data to global
    | records.
    |
    */

    'schema' => [
        'global_tables' => [],
        'global_references' => [
            // [
            //     'table' => 'orders',
            //     'columns' => ['currency_id'],
            //     'foreign_table' => 'currencies',
            //     'foreign_columns' => ['id'],
            //     'compatibility_columns' => ['code'],
            // ],
        ],
        'global_morphs' => [
            // [
            //     'table' => 'tenant_access_grants',
            //     'morph' => 'subject',
            //     'alias' => 'user',
            //     'target_table' => 'users',
            //     'target_key' => 'id',
            //     'compatibility_columns' => ['email'],
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Data Retention and Export
    |--------------------------------------------------------------------------
    |
    | Archived tenants remain recoverable for the configured number of days
    | before they may be purged. Tenant exports are written to the selected
    | filesystem disk. Exports read from the primary by default. Before enabling
    | replica reads, check the replication requirements in the tenancy guide.
    |
    */

    'purge' => [
        'grace_days' => 30,
    ],

    'export' => [
        'disk' => env('TENANCY_EXPORT_DISK'),
        'use_read_replica' => (bool) env('TENANCY_EXPORT_USE_READ_REPLICA', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Data Operation Queue
    |--------------------------------------------------------------------------
    |
    | Purge, export, and import use the durable asynchronous queue, chunk
    | sizes, retries, timeouts, and lock store configured below. The lock store
    | must support refreshable distributed locks so only one operation may
    | change a tenant at a time.
    |
    */

    'data_operations' => [
        'chunk_size' => 1000,
        'chunks_per_delivery' => 100,
        'connection' => env('TENANCY_DATA_OPERATIONS_CONNECTION', 'tenancy-data'),
        'queue' => env('TENANCY_DATA_OPERATIONS_QUEUE', 'tenancy-data'),
        'tries' => 15,
        'backoff' => [60, 300],
        'sqs_visibility_timeout' => ($timeout = env('TENANCY_DATA_OPERATIONS_SQS_VISIBILITY_TIMEOUT')) === null ? null : (int) $timeout,
        'lock_store' => env('TENANCY_DATA_OPERATIONS_LOCK_STORE', 'redis'),
        'timeout' => 3600,
        'overlap_expire_after' => 7200,
    ],
];
