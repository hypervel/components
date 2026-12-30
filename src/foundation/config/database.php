<?php

declare(strict_types=1);

use Hypervel\Support\Arr;
use Hypervel\Support\Number;
use Pdo\Mysql;

$redisBase = [
    'url' => env('REDIS_URL'),
    'host' => env('REDIS_HOST', '127.0.0.1'),
    'username' => env('REDIS_USERNAME'),
    'password' => env('REDIS_PASSWORD'),
    'port' => Number::tryParseNonNegativeInteger(env('REDIS_PORT', 6379)),
    'database' => Number::tryParseNonNegativeInteger(env('REDIS_DB', 0)),
    'pool' => [
        'min_retained_connections' => (int) env('REDIS_MIN_RETAINED_CONNECTIONS', 1),
        'max_connections' => (int) env('REDIS_MAX_CONNECTIONS', 10),
        'connect_timeout' => 10.0,
        'wait_timeout' => 3.0,
        'heartbeat_interval' => ($duration = env('REDIS_HEARTBEAT_INTERVAL')) === null ? null : (float) $duration,
        'heartbeat_timeout' => (float) env('REDIS_HEARTBEAT_TIMEOUT', 1.0),
        'idle_check_interval' => null,
        'max_idle_time' => ($duration = env('REDIS_MAX_IDLE_TIME', 60)) === null ? null : (float) $duration,
        'max_lifetime' => ($duration = env('REDIS_MAX_LIFETIME')) === null ? null : (float) $duration,
    ],
];

// An explicit null can disable an inherited pool duration.
$missing = new stdClass;
$supplied = static fn (mixed $value): bool => $value !== $missing;
$redisPoolOverrides = static function (array $settings) use ($supplied): array {
    $settings = array_filter($settings, $supplied);
    foreach ($settings as $key => $value) {
        if ($key === 'min_retained_connections' || $key === 'max_connections') {
            $settings[$key] = Number::tryParseNonNegativeInteger($value);
        } elseif (is_numeric($value)) {
            $settings[$key] = (float) $value;
        }
    }

    return $settings;
};

return [
    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'sqlite'),

    /*
    |--------------------------------------------------------------------------
    | Database Connection Pools
    |--------------------------------------------------------------------------
    |
    | Database connections may define a "pool" array for long-lived workers.
    | Heartbeats validate idle connections, while max lifetime recycling
    | rotates old idle connection generations before they are reused.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Hypervel. You're free to add / remove connections.
    | A connection may set "migrations_connection" to route migrations
    | through another named connection. When omitted, migrations use the
    | selected connection itself.
    |
    | MySQL and MariaDB connections emulate prepared statements by default,
    | and PostgreSQL connections send each query with its values in one
    | round trip. Hypervel runs each prepared query only once, so a separate
    | prepare on the server would only add a round trip.
    |
    */

    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'prefix_indexes' => null,
            'mask_bindings_in_exception_messages' => (bool) env('DB_MASK_BINDINGS', false),
            'foreign_key_constraints' => (bool) env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
            'transaction_mode' => 'DEFERRED',
            'pragmas' => [],
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => (int) env('DB_PORT', 3306),
            'database' => env('DB_DATABASE', 'hypervel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => env('DB_PREFIX', ''),
            'prefix_indexes' => true,
            'mask_bindings_in_exception_messages' => (bool) env('DB_MASK_BINDINGS', false),
            'strict' => true,
            'engine' => null,
            'emulate_prepares' => (bool) env('DB_EMULATE_PREPARES', true),
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
            'pool' => [
                'min_retained_connections' => (int) env('DB_MIN_RETAINED_CONNECTIONS', 1),
                'max_connections' => (int) env('DB_MAX_CONNECTIONS', 10),
                'connect_timeout' => 10.0,
                'wait_timeout' => 3.0,
                'heartbeat_interval' => ($duration = env('DB_HEARTBEAT_INTERVAL')) === null ? null : (float) $duration,
                'heartbeat_timeout' => (float) env('DB_HEARTBEAT_TIMEOUT', 1.0),
                'idle_check_interval' => null,
                'max_idle_time' => ($duration = env('DB_MAX_IDLE_TIME', 60)) === null ? null : (float) $duration,
                'max_lifetime' => ($duration = env('DB_MAX_LIFETIME')) === null ? null : (float) $duration,
            ],
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => (int) env('DB_PORT', 3306),
            'database' => env('DB_DATABASE', 'hypervel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => env('DB_PREFIX', ''),
            'prefix_indexes' => true,
            'mask_bindings_in_exception_messages' => (bool) env('DB_MASK_BINDINGS', false),
            'strict' => true,
            'engine' => null,
            'emulate_prepares' => (bool) env('DB_EMULATE_PREPARES', true),
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
            'pool' => [
                'min_retained_connections' => (int) env('DB_MIN_RETAINED_CONNECTIONS', 1),
                'max_connections' => (int) env('DB_MAX_CONNECTIONS', 10),
                'connect_timeout' => 10.0,
                'wait_timeout' => 3.0,
                'heartbeat_interval' => ($duration = env('DB_HEARTBEAT_INTERVAL')) === null ? null : (float) $duration,
                'heartbeat_timeout' => (float) env('DB_HEARTBEAT_TIMEOUT', 1.0),
                'idle_check_interval' => null,
                'max_idle_time' => ($duration = env('DB_MAX_IDLE_TIME', 60)) === null ? null : (float) $duration,
                'max_lifetime' => ($duration = env('DB_MAX_LIFETIME')) === null ? null : (float) $duration,
            ],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => (int) env('DB_PORT', 5432),
            'database' => env('DB_DATABASE', 'hypervel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => env('DB_PREFIX', ''),
            'prefix_indexes' => true,
            'mask_bindings_in_exception_messages' => (bool) env('DB_MASK_BINDINGS', false),
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            'pool' => [
                'min_retained_connections' => (int) env('DB_MIN_RETAINED_CONNECTIONS', 1),
                'max_connections' => (int) env('DB_MAX_CONNECTIONS', 10),
                'connect_timeout' => 10.0,
                'wait_timeout' => 3.0,
                'heartbeat_interval' => ($duration = env('DB_HEARTBEAT_INTERVAL')) === null ? null : (float) $duration,
                'heartbeat_timeout' => (float) env('DB_HEARTBEAT_TIMEOUT', 1.0),
                'idle_check_interval' => null,
                'max_idle_time' => ($duration = env('DB_MAX_IDLE_TIME', 60)) === null ? null : (float) $duration,
                'max_lifetime' => ($duration = env('DB_MAX_LIFETIME')) === null ? null : (float) $duration,
            ],
        ],

        'pgsql-pooled' => [
            'driver' => 'pgsql',
            'url' => env('DB_POOLED_URL'),
            // An empty host lets the PostgreSQL CLI choose its own destination.
            'host' => ($host = env('DB_POOLED_HOST', env('DB_HOST'))) === '' ? null : $host,
            'port' => (int) env('DB_POOLED_PORT', 6432),
            'database' => env('DB_POOLED_DATABASE', env('DB_DATABASE', 'hypervel')),
            'username' => env('DB_POOLED_USERNAME', env('DB_USERNAME', 'root')),
            'password' => env('DB_POOLED_PASSWORD', env('DB_PASSWORD', '')),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => env('DB_PREFIX', ''),
            'prefix_indexes' => true,
            'mask_bindings_in_exception_messages' => (bool) env('DB_MASK_BINDINGS', false),
            'search_path' => 'public',
            'sslmode' => env('DB_POOLED_SSLMODE', env('DB_SSLMODE', 'prefer')),
            'migrations_connection' => 'pgsql',
            'pool' => [
                'min_retained_connections' => (int) env('DB_POOLED_MIN_RETAINED_CONNECTIONS', 1),
                'max_connections' => (int) env('DB_POOLED_MAX_CONNECTIONS', 20),
                'connect_timeout' => 10.0,
                'wait_timeout' => 3.0,
                'heartbeat_interval' => ($duration = env('DB_POOLED_HEARTBEAT_INTERVAL')) === null ? null : (float) $duration,
                'heartbeat_timeout' => (float) env('DB_POOLED_HEARTBEAT_TIMEOUT', 1.0),
                'idle_check_interval' => null,
                'max_idle_time' => ($duration = env('DB_POOLED_MAX_IDLE_TIME', 60)) === null ? null : (float) $duration,
                'max_lifetime' => ($duration = env('DB_POOLED_MAX_LIFETIME')) === null ? null : (float) $duration,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    | Omitting update_date_on_publish leaves published migration timestamps
    | unchanged.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Cache, session, queue and Reverb override individual settings from
    | $redisBase. To change the endpoint of a shared URL, set the connection's
    | own URL or remove its base so credentials stay with their destination.
    |
    */

    'redis' => [
        'options' => [
            'prefix' => env('REDIS_PREFIX', app_id() . ':'),
            'max_retries' => Number::tryParseNonNegativeInteger(env('REDIS_MAX_RETRIES', 3)),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => Number::tryParseNonNegativeInteger(env('REDIS_BACKOFF_BASE', 100)),
            'backoff_cap' => Number::tryParseNonNegativeInteger(env('REDIS_BACKOFF_CAP', 1000)),
        ],

        'default' => $redisBase,

        'cache' => array_filter([
            'base' => $redisBase,
            'url' => env('REDIS_CACHE_URL', $missing),
            'host' => env('REDIS_CACHE_HOST', $missing),
            'username' => env('REDIS_CACHE_USERNAME', $missing),
            'password' => env('REDIS_CACHE_PASSWORD', $missing),
            'port' => env('REDIS_CACHE_PORT', $missing),
            'database' => env('REDIS_CACHE_DB', $missing),
            'options' => Arr::whereNotNull([
                'max_retries' => env('REDIS_CACHE_MAX_RETRIES'),
                'backoff_algorithm' => env('REDIS_CACHE_BACKOFF_ALGORITHM'),
                'backoff_base' => env('REDIS_CACHE_BACKOFF_BASE'),
                'backoff_cap' => env('REDIS_CACHE_BACKOFF_CAP'),
            ]),
            'pool' => $redisPoolOverrides([
                'min_retained_connections' => env('REDIS_CACHE_MIN_RETAINED_CONNECTIONS', $missing),
                'max_connections' => env('REDIS_CACHE_MAX_CONNECTIONS', $missing),
                'heartbeat_interval' => env('REDIS_CACHE_HEARTBEAT_INTERVAL', $missing),
                'heartbeat_timeout' => env('REDIS_CACHE_HEARTBEAT_TIMEOUT', $missing),
                'max_idle_time' => env('REDIS_CACHE_MAX_IDLE_TIME', $missing),
                'max_lifetime' => env('REDIS_CACHE_MAX_LIFETIME', $missing),
            ]),
        ], $supplied),

        'session' => array_filter([
            'base' => $redisBase,
            'url' => env('REDIS_SESSION_URL', $missing),
            'host' => env('REDIS_SESSION_HOST', $missing),
            'username' => env('REDIS_SESSION_USERNAME', $missing),
            'password' => env('REDIS_SESSION_PASSWORD', $missing),
            'port' => env('REDIS_SESSION_PORT', $missing),
            'database' => env('REDIS_SESSION_DB', $missing),
            'options' => Arr::whereNotNull([
                'max_retries' => env('REDIS_SESSION_MAX_RETRIES'),
                'backoff_algorithm' => env('REDIS_SESSION_BACKOFF_ALGORITHM'),
                'backoff_base' => env('REDIS_SESSION_BACKOFF_BASE'),
                'backoff_cap' => env('REDIS_SESSION_BACKOFF_CAP'),
            ]),
            'pool' => $redisPoolOverrides([
                'min_retained_connections' => env('REDIS_SESSION_MIN_RETAINED_CONNECTIONS', $missing),
                'max_connections' => env('REDIS_SESSION_MAX_CONNECTIONS', $missing),
                'heartbeat_interval' => env('REDIS_SESSION_HEARTBEAT_INTERVAL', $missing),
                'heartbeat_timeout' => env('REDIS_SESSION_HEARTBEAT_TIMEOUT', $missing),
                'max_idle_time' => env('REDIS_SESSION_MAX_IDLE_TIME', $missing),
                'max_lifetime' => env('REDIS_SESSION_MAX_LIFETIME', $missing),
            ]),
        ], $supplied),

        'queue' => array_filter([
            'base' => $redisBase,
            'url' => env('REDIS_QUEUE_URL', $missing),
            'host' => env('REDIS_QUEUE_HOST', $missing),
            'username' => env('REDIS_QUEUE_USERNAME', $missing),
            'password' => env('REDIS_QUEUE_PASSWORD', $missing),
            'port' => env('REDIS_QUEUE_PORT', $missing),
            'database' => env('REDIS_QUEUE_DB', $missing),
            'options' => Arr::whereNotNull([
                'max_retries' => env('REDIS_QUEUE_MAX_RETRIES'),
                'backoff_algorithm' => env('REDIS_QUEUE_BACKOFF_ALGORITHM'),
                'backoff_base' => env('REDIS_QUEUE_BACKOFF_BASE'),
                'backoff_cap' => env('REDIS_QUEUE_BACKOFF_CAP'),
            ]),
            'pool' => $redisPoolOverrides([
                'min_retained_connections' => env('REDIS_QUEUE_MIN_RETAINED_CONNECTIONS', $missing),
                'max_connections' => env('REDIS_QUEUE_MAX_CONNECTIONS', $missing),
                'heartbeat_interval' => env('REDIS_QUEUE_HEARTBEAT_INTERVAL', $missing),
                'heartbeat_timeout' => env('REDIS_QUEUE_HEARTBEAT_TIMEOUT', $missing),
                'max_idle_time' => env('REDIS_QUEUE_MAX_IDLE_TIME', $missing),
                'max_lifetime' => env('REDIS_QUEUE_MAX_LIFETIME', $missing),
            ]),
        ], $supplied),

        'reverb' => array_filter([
            'base' => $redisBase,
            'url' => env('REDIS_REVERB_URL', $missing),
            'host' => env('REDIS_REVERB_HOST', $missing),
            'username' => env('REDIS_REVERB_USERNAME', $missing),
            'password' => env('REDIS_REVERB_PASSWORD', $missing),
            'port' => env('REDIS_REVERB_PORT', $missing),
            'database' => env('REDIS_REVERB_DB', $missing),
            'options' => Arr::whereNotNull([
                'max_retries' => env('REDIS_REVERB_MAX_RETRIES'),
                'backoff_algorithm' => env('REDIS_REVERB_BACKOFF_ALGORITHM'),
                'backoff_base' => env('REDIS_REVERB_BACKOFF_BASE'),
                'backoff_cap' => env('REDIS_REVERB_BACKOFF_CAP'),
            ]),
            'pool' => $redisPoolOverrides([
                'min_retained_connections' => env('REDIS_REVERB_MIN_RETAINED_CONNECTIONS', $missing),
                'max_connections' => env('REDIS_REVERB_MAX_CONNECTIONS', $missing),
                'heartbeat_interval' => env('REDIS_REVERB_HEARTBEAT_INTERVAL', $missing),
                'heartbeat_timeout' => env('REDIS_REVERB_HEARTBEAT_TIMEOUT', $missing),
                'max_idle_time' => env('REDIS_REVERB_MAX_IDLE_TIME', $missing),
                'max_lifetime' => env('REDIS_REVERB_MAX_LIFETIME', $missing),
            ]),
        ], $supplied),
    ],
];
