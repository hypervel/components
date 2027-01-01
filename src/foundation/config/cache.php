<?php

declare(strict_types=1);

use Hypervel\Cache\SwooleStore;

$prefix = env('CACHE_PREFIX', app_id() . '_cache:');

$databaseStore = [
    'driver' => 'database',
    'connection' => env('DB_CACHE_CONNECTION'),
    'table' => env('DB_CACHE_TABLE', 'cache'),
    'lock_connection' => env('DB_CACHE_LOCK_CONNECTION'),
    'lock_table' => env('DB_CACHE_LOCK_TABLE', 'cache_locks'),
    'lock_lottery' => [2, 100],
    'lock_timeout' => 86400,
];

$redisStore = [
    'driver' => 'redis',
    'connection' => env('REDIS_CACHE_CONNECTION', 'cache'),
    'tag_mode' => env('REDIS_CACHE_TAG_MODE', 'all'), // 'any' requires Redis 8.0+ or Valkey 9.0+.
    'lock_connection' => env('REDIS_CACHE_LOCK_CONNECTION', 'cache'),
];

return [
    /*
    |--------------------------------------------------------------------------
    | Default Cache Store
    |--------------------------------------------------------------------------
    |
    | This option controls the default cache store that will be used by the
    | framework. This connection is utilized if another isn't explicitly
    | specified when running a cache operation inside the application.
    |
    */

    'default' => env('CACHE_STORE', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Coordination Store
    |--------------------------------------------------------------------------
    |
    | All processes must share one store for locks and worker signals.
    | Select redis-coordination to use Redis instead of the database.
    | Keep its prefix separate so clearing application data spares signals.
    |
    */

    'coordination_store' => env('CACHE_COORDINATION_STORE', 'database-coordination'),

    /*
    |--------------------------------------------------------------------------
    | Scheduled Cache Pruning
    |--------------------------------------------------------------------------
    |
    | Expired database entries and stale Redis tag references are pruned from
    | the default store and its stack layers. Database pruning includes
    | the coordination store. Set stores to select explicit targets instead.
    | Keep the scheduler running so expired rows and tag indexes don't build up.
    |
    */

    'pruning' => [
        // Remove expired rows from the selected database cache stores.
        'database' => [
            'enabled' => (bool) env('CACHE_DATABASE_PRUNING_ENABLED', true),
            'schedule' => env('CACHE_DATABASE_PRUNING_SCHEDULE', '11 * * * *'),
            'stores' => null,
        ],

        // Remove stale references from the selected Redis tag indexes.
        'stale_tags' => [
            'enabled' => (bool) env('CACHE_STALE_TAG_PRUNING_ENABLED', true),
            'schedule' => env('CACHE_STALE_TAG_PRUNING_SCHEDULE', '43 3 * * *'),
            'stores' => null,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Cache Stores
    |--------------------------------------------------------------------------
    |
    | Here you may define all of the cache "stores" for your application as
    | well as their drivers. You may even define multiple stores for the
    | same cache driver to group types of items stored in your caches.
    |
    | Supported drivers: "array", "worker-array", "database", "file",
    |                    "redis", "swoole", "stack", "session", "null"
    |
    | Database and Redis stores inherit the global prefix when their prefix
    | is omitted or null. Null connection and lock connection names select
    | their manager's default.
    |
    | File stores use the operating system's permissions unless "permission"
    | sets one mode for cache files and generated directories. Cache repository
    | events are enabled by default. Set "events" to false to disable them
    | for a store.
    |
    */

    'stores' => [
        'null' => ['driver' => 'null'],

        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],

        'worker-array' => [
            'driver' => 'worker-array',
            'serialize' => false,
        ],

        'session' => [
            'driver' => 'session',
            'key' => env('SESSION_CACHE_KEY', '_cache'),
        ],

        'database' => $databaseStore,
        'database-coordination' => [...$databaseStore, 'prefix' => '_coordination:' . $prefix],

        'file' => [
            'driver' => 'file',
            'path' => storage_path('framework/cache/data'),
            'lock_path' => storage_path('framework/cache/data'),
        ],

        'redis' => $redisStore,
        'redis-coordination' => [...$redisStore, 'prefix' => '_coordination:' . $prefix],

        'swoole' => [
            'driver' => 'swoole',
            'table' => 'default',
            'memory_limit_buffer' => 0.05,
            'eviction_policy' => SwooleStore::EVICTION_POLICY_LRU,
            'eviction_proportion' => 0.05,
            'eviction_interval' => 10000, // milliseconds
            'interval_refresh_interval' => 1000, // milliseconds
        ],

        'stack' => [
            'driver' => 'stack',
            'stores' => [
                'swoole' => [
                    'ttl' => 3, // seconds
                ],
                'redis',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Serializable Classes
    |--------------------------------------------------------------------------
    |
    | This global value determines the classes that PHP cache stores may
    | unserialize. False allows only classes contributed by framework, package,
    | and application providers; an array also allows the classes listed here;
    | null or true allows every class. False is the secure default because
    | unserializing arbitrary classes can expose gadget chains when cache
    | payloads are forged. Native PhpRedis serializers handle deserialization
    | themselves, so this policy does not apply to those connections.
    |
    */

    'serializable_classes' => false,

    /*
    |--------------------------------------------------------------------------
    | Swoole Tables Configuration
    |--------------------------------------------------------------------------
    */

    'swoole_tables' => [
        'default' => [
            'rows' => 1024,
            'bytes' => 10240,
            'conflict_proportion' => 0.2,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Cache Key Prefix
    |--------------------------------------------------------------------------
    |
    | When utilizing the database or Redis cache stores, there might be other
    | applications using the same cache. For that reason, you may prefix
    | every cache key to avoid collisions.
    |
    */

    'prefix' => $prefix,
];
