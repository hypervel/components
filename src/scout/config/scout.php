<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Default Search Engine
    |--------------------------------------------------------------------------
    |
    | This option controls the default search connection that gets used while
    | using Scout. This connection is used when syncing all models to the
    | search service. You should adjust this based on your needs.
    |
    | Supported: "algolia", "meilisearch", "typesense", "turbopuffer",
    |            "database", "collection", "null"
    |
    */

    'driver' => env('SCOUT_DRIVER', 'collection'),

    /*
    |--------------------------------------------------------------------------
    | Index Prefix
    |--------------------------------------------------------------------------
    |
    | Here you may specify a prefix that will be applied to all search index
    | names used by Scout. This prefix may be useful if you have multiple
    | "tenants" or applications sharing the same search infrastructure.
    |
    */

    'prefix' => env('SCOUT_PREFIX', app_id() . '_'),

    /*
    |--------------------------------------------------------------------------
    | Queue Configuration
    |--------------------------------------------------------------------------
    |
    | This option allows you to control if the operations that sync your data
    | with your search engines are queued. When enabled, all automatic data
    | syncing will get queued for better performance.
    |
    | By default, Hypervel Scout defers indexing until the HTTP response has
    | been emitted and performs indexing immediately outside HTTP requests.
    | Set 'enabled' to true to use the queue system instead for durability
    | and retries. Omitting the enabled member keeps this non-queued mode.
    |
    */

    'queue' => [
        'enabled' => (bool) env('SCOUT_QUEUE', false),
        'connection' => env('SCOUT_QUEUE_CONNECTION'),
        'queue' => env('SCOUT_QUEUE_NAME'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Database Transactions
    |--------------------------------------------------------------------------
    |
    | This option determines if your data will only be synced with your search
    | indexes after the open parent database transactions have committed. This
    | prevents discarded data from being synchronized with your indexes.
    |
    */

    'after_commit' => (bool) env('SCOUT_AFTER_COMMIT', false),

    /*
    |--------------------------------------------------------------------------
    | Job Configuration
    |--------------------------------------------------------------------------
    |
    | These options control how queued Scout jobs are retried and failed. Null
    | values allow the queue worker or a custom Scout job to decide.
    |
    */

    'jobs' => [
        'tries' => null,
        'backoff' => null,
        'max_exceptions' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Chunk Sizes
    |--------------------------------------------------------------------------
    |
    | These options allow you to control the maximum chunk size when you are
    | mass importing data into the search engine. This allows you to fine
    | tune each of these chunk sizes based on the power of the servers.
    | Omitted members use a chunk size of 500.
    |
    */

    'chunk' => [
        'searchable' => 500,
        'unsearchable' => 500,
    ],

    /*
    |--------------------------------------------------------------------------
    | Command Concurrency
    |--------------------------------------------------------------------------
    |
    | This option controls the maximum number of concurrent coroutines used
    | when running bulk import/flush operations via Scout commands. Higher
    | values speed up imports but consume more resources. This only affects
    | console commands, not HTTP request indexing.
    |
    */

    'command_concurrency' => (int) env('SCOUT_COMMAND_CONCURRENCY', 50),

    /*
    |--------------------------------------------------------------------------
    | Soft Deletes
    |--------------------------------------------------------------------------
    |
    | This option allows you to control whether to keep soft deleted records
    | in the search indexes. Maintaining soft deleted records can be useful
    | if your application still needs to search for the records later.
    |
    */

    'soft_delete' => (bool) env('SCOUT_SOFT_DELETE', false),

    /*
    |--------------------------------------------------------------------------
    | Identify User
    |--------------------------------------------------------------------------
    |
    | This option allows you to control whether to notify the search engine
    | of the user performing the search. This is sometimes useful if the
    | engine supports any analytics based on this application's users.
    |
    | Supported engines: "algolia"
    |
    */

    'identify' => (bool) env('SCOUT_IDENTIFY', false),

    /*
    |--------------------------------------------------------------------------
    | Algolia Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your Algolia settings. Algolia is a cloud hosted
    | search engine which works great with Scout out of the box. Just plug
    | in your application ID and admin API key to get started searching.
    | Timeout values are measured in seconds; null leaves the corresponding
    | Algolia SDK default unchanged.
    |
    */

    'algolia' => [
        'id' => env('ALGOLIA_APP_ID', ''),
        'secret' => env('ALGOLIA_SECRET', ''),
        'search_key' => env('ALGOLIA_SEARCH_KEY'),
        'connect_timeout' => null,
        'read_timeout' => null,
        'write_timeout' => null,
        'index-settings' => [
            // Per-index settings can be defined here:
            // 'users' => [
            //     'searchableAttributes' => ['id', 'name', 'email'],
            //     'attributesForFaceting' => ['filterOnly(email)'],
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Meilisearch Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your Meilisearch settings. Meilisearch is an open
    | source search engine with minimal configuration. Below, you can state
    | the host and key information for your own Meilisearch installation.
    | Omitted host and retry members use the values shown below.
    | Timeouts are in seconds. Null keeps the HTTP client's defaults.
    |
    | See: https://www.meilisearch.com/docs/learn/configuration/instance_options
    |
    */

    'meilisearch' => [
        'host' => env('MEILISEARCH_HOST', 'http://localhost:7700'),
        'key' => env('MEILISEARCH_KEY'),
        'search_key' => env('MEILISEARCH_SEARCH_KEY'),
        'search_key_uid' => env('MEILISEARCH_SEARCH_KEY_UID'),
        'connect_timeout' => null,
        'timeout' => null,

        // HTTP retries on connection errors and 5xx/429 responses, with exponential
        // backoff starting at initial_retry_delay_ms. Set retries to 0 to disable.
        'retries' => (int) env('MEILISEARCH_RETRIES', 3),
        'initial_retry_delay_ms' => (int) env('MEILISEARCH_INITIAL_RETRY_DELAY_MS', 100),

        'index-settings' => [
            // Per-index settings can be defined here:
            // 'users' => [
            //     'filterableAttributes' => ['id', 'name', 'email'],
            //     'sortableAttributes' => ['created_at'],
            //     'embedders' => [
            //         'default' => [
            //             'source' => 'userProvided',
            //             'dimensions' => 1536,
            //         ],
            //     ],
            // ],
        ],
        'model-settings' => [
            // Per-model settings can be defined here:
            // App\Models\User::class => [
            //     'embedding' => [
            //         'embedder' => 'default',
            //         'dimensions' => 1536,
            //     ],
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Typesense Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your Typesense settings. Typesense is a fast,
    | typo-tolerant search engine optimized for instant search experiences.
    | Set the timeout in seconds to limit each HTTP attempt, including the
    | connection. Null leaves the total time unlimited.
    |
    | See: https://typesense.org/docs/
    |
    */

    'typesense' => [
        'client-settings' => [
            'api_key' => env('TYPESENSE_API_KEY', 'xyz'),
            'nodes' => [
                [
                    'host' => env('TYPESENSE_HOST', 'localhost'),
                    'port' => env('TYPESENSE_PORT', '8108'),
                    'path' => env('TYPESENSE_PATH', ''),
                    'protocol' => env('TYPESENSE_PROTOCOL', 'http'),
                ],
            ],
            'nearest_node' => [
                'host' => env('TYPESENSE_HOST', 'localhost'),
                'port' => env('TYPESENSE_PORT', '8108'),
                'path' => env('TYPESENSE_PATH', ''),
                'protocol' => env('TYPESENSE_PROTOCOL', 'http'),
            ],
            'connection_timeout_seconds' => (int) env('TYPESENSE_CONNECTION_TIMEOUT_SECONDS', 2),
            'healthcheck_interval_seconds' => (int) env('TYPESENSE_HEALTHCHECK_INTERVAL_SECONDS', 30),
            'num_retries' => (int) env('TYPESENSE_NUM_RETRIES', 3),
            'retry_interval_seconds' => (int) env('TYPESENSE_RETRY_INTERVAL_SECONDS', 1),
        ],
        // 'max_total_results' => (int) env('TYPESENSE_MAX_TOTAL_RESULTS', 1000),
        'model-settings' => [
            // Per-model settings can be defined here:
            // App\Models\User::class => [
            //     'collection-schema' => [
            //         'fields' => [
            //             ['name' => 'id', 'type' => 'string'],
            //             ['name' => 'name', 'type' => 'string'],
            //             ['name' => 'created_at', 'type' => 'int64'],
            //         ],
            //         'default_sorting_field' => 'created_at',
            //     ],
            //     'search-parameters' => [
            //         'query_by' => 'name',
            //     ],
            //     'embedding' => [
            //         'attribute' => 'embedding',
            //         'dimensions' => 1536,
            //     ],
            // ],
        ],
        'import_action' => env('TYPESENSE_IMPORT_ACTION', 'upsert'),
        'timeout' => null,
        'search_key' => env('TYPESENSE_SEARCH_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Turbopuffer Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your Turbopuffer connection and the schema and
    | searchable attributes defined by each of your application's models.
    | Turbopuffer is a scalable engine with full-text and vector search.
    | Timeouts are measured in seconds. Omitted region, timeout, and retry
    | members use the values shown below.
    |
    */

    'turbopuffer' => [
        'api_key' => env('TURBOPUFFER_API_KEY'),
        'region' => env('TURBOPUFFER_REGION', 'gcp-us-central1'),
        'base_url' => env('TURBOPUFFER_BASE_URL'),
        'timeout' => (int) env('TURBOPUFFER_TIMEOUT', 60),
        'connect_timeout' => (int) env('TURBOPUFFER_CONNECT_TIMEOUT', 5),
        'retries' => (int) env('TURBOPUFFER_RETRIES', 3),
        'model-settings' => [
            // Per-model settings can be defined here:
            // App\Models\User::class => [
            //     'searchable-attributes' => [
            //         'name' => 2,
            //         'email' => 1,
            //     ],
            //     'embedding' => [
            //         'attribute' => 'embedding',
            //         'dimensions' => 1536,
            //     ],
            //     'schema' => [
            //         'name' => ['type' => 'string', 'full_text_search' => true],
            //         'email' => ['type' => 'string', 'full_text_search' => true],
            //         'embedding' => ['type' => '[1536]f32', 'ann' => true],
            //     ],
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenancy
    |--------------------------------------------------------------------------
    |
    | Tenant-scoped searchable models in your application and enabled module
    | Models directories are discovered automatically. List models here when
    | they live outside those directories or declare additional index names
    | beyond indexableAs() and searchableAs(). Browser search credentials only
    | expose models explicitly listed under credentials.models. Omitted
    | models, credentials.models, or credentials.ttl_seconds entries default
    | to [], [], and 300 seconds respectively.
    |
    */

    'tenancy' => [
        'models' => [
            // App\Models\Deploy::class => ['indexes' => ['myapp_deploys_popularity_desc']],
        ],
        'credentials' => [
            'models' => [
                // App\Models\Deploy::class,
            ],
            'ttl_seconds' => 300,
        ],
    ],
];
