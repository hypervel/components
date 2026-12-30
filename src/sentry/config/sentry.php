<?php

declare(strict_types=1);

use Hypervel\Sentry\Features\AiIntegration;
use Hypervel\Sentry\Features\CacheIntegration;
use Hypervel\Sentry\Features\ClassificationIntegration;
use Hypervel\Sentry\Features\ConsoleIntegration;
use Hypervel\Sentry\Features\ConsoleSchedulingIntegration;
use Hypervel\Sentry\Features\HttpClientIntegration;
use Hypervel\Sentry\Features\LogIntegration;
use Hypervel\Sentry\Features\NotificationsIntegration;
use Hypervel\Sentry\Features\PennantPackageIntegration;
use Hypervel\Sentry\Features\QueueIntegration;
use Hypervel\Sentry\Features\Storage\Integration as StorageIntegration;

/*
 * Sentry Hypervel SDK configuration file.
 *
 * @see https://docs.sentry.io/platforms/php/guides/laravel/configuration/options/
 */
$organizationId = env('SENTRY_ORG_ID');
$sampleRate = env('SENTRY_SAMPLE_RATE');
$tracesSampleRate = env('SENTRY_TRACES_SAMPLE_RATE');
$profilesSampleRate = env('SENTRY_PROFILES_SAMPLE_RATE');
$profileSessionSampleRate = env('SENTRY_PROFILE_SESSION_SAMPLE_RATE');
$logFlushThreshold = env('SENTRY_LOG_FLUSH_THRESHOLD');

return [
    // @see https://docs.sentry.io/concepts/key-terms/dsn-explainer/
    'dsn' => env('SENTRY_HYPERVEL_DSN', env('SENTRY_DSN')),

    // Set to true to use the default Spotlight endpoint, a URL string to use
    // a custom endpoint, or false to disable Spotlight.
    // @see https://spotlightjs.com/
    // @phpstan-ignore hypervel.uncastEnvValue (true, false or a custom endpoint URL, which SentryConfig reads)
    'spotlight' => env('SENTRY_SPOTLIGHT', false),

    // @see: https://docs.sentry.io/platforms/php/guides/laravel/configuration/options/#logger
    // 'logger' => Sentry\Logger\DebugFileLogger::class, // By default this will log to `storage_path('logs/sentry.log')`

    // The release version of your application
    // Example with dynamic git hash: trim(exec('git --git-dir ' . base_path('.git') . ' log --pretty="%h" -n1 HEAD'))
    'release' => env('SENTRY_RELEASE'),

    // When left empty or `null` the Hypervel environment will be used (usually discovered from `APP_ENV` in your `.env`)
    'environment' => env('SENTRY_ENVIRONMENT'),

    // Override the organization ID used for trace continuation checks.
    'org_id' => $organizationId === null ? null : (int) $organizationId,

    // @see: https://docs.sentry.io/platforms/php/guides/laravel/configuration/options/#sample_rate
    'sample_rate' => $sampleRate === null ? 1.0 : (float) $sampleRate,

    // @see: https://docs.sentry.io/platforms/php/guides/laravel/configuration/options/#traces_sample_rate
    'traces_sample_rate' => $tracesSampleRate === null ? null : (float) $tracesSampleRate,

    // @see: https://docs.sentry.io/platforms/php/guides/laravel/configuration/options/#profiles_sample_rate
    'profiles_sample_rate' => $profilesSampleRate === null ? null : (float) $profilesSampleRate,

    // Continuous profiling samples the whole worker while running manually or during sampled transactions.
    'profile_session_sample_rate' => $profileSessionSampleRate === null ? null : (float) $profileSessionSampleRate,
    'profile_lifecycle' => env('SENTRY_PROFILE_LIFECYCLE', 'manual'),

    // Only continue incoming traces when the organization IDs are compatible with this SDK instance.
    'strict_trace_continuation' => (bool) env('SENTRY_STRICT_TRACE_CONTINUATION', false),

    // @see: https://docs.sentry.io/platforms/php/guides/laravel/configuration/options/#enable_logs
    'enable_logs' => (bool) env('SENTRY_ENABLE_LOGS', false),

    // @see: https://docs.sentry.io/platforms/php/guides/laravel/configuration/options/#enable_metrics
    'enable_metrics' => (bool) env('SENTRY_ENABLE_METRICS', true),

    // @see: https://docs.sentry.io/platforms/php/guides/laravel/configuration/options/#log_flush_threshold
    'log_flush_threshold' => $logFlushThreshold === null ? null : (int) $logFlushThreshold,

    // The minimum log level that will be sent to Sentry as logs using the `sentry_logs` logging channel
    'logs_channel_level' => env('SENTRY_LOG_LEVEL', env('LOG_LEVEL', 'debug')),

    // @see: https://docs.sentry.io/platforms/php/guides/laravel/configuration/options/#send_default_pii
    'send_default_pii' => filter_var(env('SENTRY_SEND_DEFAULT_PII', false), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
        ?? throw new InvalidArgumentException('SENTRY_SEND_DEFAULT_PII must be a boolean.'),

    // Null follows send_default_pii. In a collection settings array, cache keys
    // and Redis arguments require an explicit 'database_query_data' => true.
    'data_collection' => null,

    // @see: https://docs.sentry.io/platforms/php/guides/laravel/configuration/options/#ignore_exceptions
    // 'ignore_exceptions' => [],

    // @see: https://docs.sentry.io/platforms/php/guides/laravel/configuration/options/#ignore_transactions
    'ignore_transactions' => [
        // Ignore Hypervel's default health URL
        '/up',

        // Ignore the Hypervel Horizon and Hypervel Telescope routes
        '/^\/(horizon|telescope)(\/|$)/',
    ],

    // Breadcrumb specific configuration
    'breadcrumbs' => [
        // Capture Hypervel logs as breadcrumbs
        'logs' => (bool) env('SENTRY_BREADCRUMBS_LOGS_ENABLED', true),

        // Capture Hypervel cache events (hits, writes etc.) as breadcrumbs.
        // When Sentry is active, this enables repository events for every configured cache store.
        'cache' => (bool) env('SENTRY_BREADCRUMBS_CACHE_ENABLED', true),

        // Capture filesystem operations as breadcrumbs
        'storage' => (bool) env('SENTRY_BREADCRUMBS_STORAGE_ENABLED', true),

        // Capture SQL queries as breadcrumbs
        'sql_queries' => (bool) env('SENTRY_BREADCRUMBS_SQL_QUERIES_ENABLED', true),

        // Capture SQL query bindings (parameters) in SQL query breadcrumbs, ignored when `data_collection` is set
        'sql_bindings' => (bool) env('SENTRY_BREADCRUMBS_SQL_BINDINGS_ENABLED', false),

        // Capture SQL transactions (begin, commit, rollbacks) as breadcrumbs
        'sql_transactions' => (bool) env('SENTRY_BREADCRUMBS_SQL_TRANSACTIONS_ENABLED', true),

        // Capture queue job information as breadcrumbs
        'queue_info' => (bool) env('SENTRY_BREADCRUMBS_QUEUE_INFO_ENABLED', true),

        // Capture command information as breadcrumbs
        'command_info' => (bool) env('SENTRY_BREADCRUMBS_COMMAND_JOBS_ENABLED', true),

        // Capture HTTP client request information as breadcrumbs
        'http_client_requests' => (bool) env('SENTRY_BREADCRUMBS_HTTP_CLIENT_REQUESTS_ENABLED', true),

        // Capture send notifications as breadcrumbs
        'notifications' => (bool) env('SENTRY_BREADCRUMBS_NOTIFICATIONS_ENABLED', true),
    ],

    // Crons monitoring specific configuration
    'crons' => [
        // Monitor every scheduled task as if `->sentryMonitor()` was called on it
        'monitor_scheduled_tasks' => (bool) env('SENTRY_CRONS_MONITOR_SCHEDULED_TASKS', false),

        // Monitor slugs, commands with their arguments, job classes or task descriptions of tasks that are not monitored automatically, `*` is a wildcard
        'exclude_scheduled_tasks' => [],
    ],

    // Performance monitoring specific configuration
    'tracing' => [
        // Trace queue jobs as their own transactions (this enables tracing for queue jobs)
        'queue_job_transactions' => (bool) env('SENTRY_TRACE_QUEUE_ENABLED', true),

        // Capture queue jobs as spans when executed on the sync driver
        'queue_jobs' => (bool) env('SENTRY_TRACE_QUEUE_JOBS_ENABLED', true),

        // Capture SQL queries as spans
        'sql_queries' => (bool) env('SENTRY_TRACE_SQL_QUERIES_ENABLED', true),

        // Capture SQL query bindings (parameters) in SQL query spans, ignored when `data_collection` is set
        'sql_bindings' => (bool) env('SENTRY_TRACE_SQL_BINDINGS_ENABLED', false),

        // Capture where the SQL query originated from on the SQL query spans
        'sql_origin' => (bool) env('SENTRY_TRACE_SQL_ORIGIN_ENABLED', true),

        // Define a threshold in milliseconds for SQL queries to resolve their origin
        'sql_origin_threshold_ms' => (int) env('SENTRY_TRACE_SQL_ORIGIN_THRESHOLD_MS', 100),

        // Capture views rendered as spans
        'views' => (bool) env('SENTRY_TRACE_VIEWS_ENABLED', true),

        // Capture HTTP client requests as spans
        'http_client_requests' => (bool) env('SENTRY_TRACE_HTTP_CLIENT_REQUESTS_ENABLED', true),

        // Capture where the HTTP client request originated from on the HTTP client request spans
        'http_client_requests_origin' => (bool) env('SENTRY_TRACE_HTTP_CLIENT_REQUESTS_ORIGIN_ENABLED', true),

        // Define a threshold in milliseconds for HTTP client requests to resolve their origin
        'http_client_requests_origin_threshold_ms' => (int) env('SENTRY_TRACE_HTTP_CLIENT_REQUESTS_ORIGIN_THRESHOLD_MS', 250),

        // Capture Hypervel cache events (hits, writes etc.) as spans.
        // When Sentry is active, this enables repository events for every configured cache store.
        'cache' => (bool) env('SENTRY_TRACE_CACHE_ENABLED', true),

        // Capture filesystem operations as spans
        'storage' => (bool) env('SENTRY_TRACE_STORAGE_ENABLED', true),

        // Capture Redis operations as spans (this enables Redis events in Hypervel)
        'redis_commands' => (bool) env('SENTRY_TRACE_REDIS_COMMANDS', false),

        // Capture where the Redis command originated from on the Redis command spans
        'redis_origin' => (bool) env('SENTRY_TRACE_REDIS_ORIGIN_ENABLED', true),

        // Capture send notifications as spans
        'notifications' => (bool) env('SENTRY_TRACE_NOTIFICATIONS_ENABLED', true),

        // Enable tracing for requests without a matching route (404's)
        'missing_routes' => (bool) env('SENTRY_TRACE_MISSING_ROUTES_ENABLED', false),

        // Continue tracing through after-response work, such as jobs dispatched with `dispatch(...)->afterResponse()`
        'continue_after_response' => (bool) env('SENTRY_TRACE_CONTINUE_AFTER_RESPONSE', true),

        // Capture AI agent interactions as spans (requires hypervel/ai)
        'gen_ai' => (bool) env('SENTRY_TRACE_GEN_AI_ENABLED', true),

        // Capture AI invoke_agent spans
        'gen_ai_invoke_agent' => (bool) env('SENTRY_TRACE_GEN_AI_INVOKE_AGENT_ENABLED', true),

        // Capture AI chat spans
        'gen_ai_chat' => (bool) env('SENTRY_TRACE_GEN_AI_CHAT_ENABLED', true),

        // Capture AI execute_tool spans
        'gen_ai_execute_tool' => (bool) env('SENTRY_TRACE_GEN_AI_EXECUTE_TOOL_ENABLED', true),

        // Capture AI embeddings spans
        'gen_ai_embeddings' => (bool) env('SENTRY_TRACE_GEN_AI_EMBEDDINGS_ENABLED', true),

        // Capture AI evaluate spans for classifications (requires hypervel/ai)
        'gen_ai_evaluate' => (bool) env('SENTRY_TRACE_GEN_AI_EVALUATE_ENABLED', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Hypervel-Specific Configuration
    |--------------------------------------------------------------------------
    |
    | These options configure additional SDK integrations, the features that
    | instrument your application, and the transport pool that sends events
    | to Sentry asynchronously.
    |
    */

    // Additional SDK integrations to register (resolved from the container)
    'integrations' => [],

    // The features that instrument the application. Remove a feature to skip it entirely,
    // or add your own class that extends `Hypervel\Sentry\Features\Feature`.
    'features' => [
        LogIntegration::class,
        CacheIntegration::class,
        QueueIntegration::class,
        ConsoleIntegration::class,
        StorageIntegration::class,
        HttpClientIntegration::class,
        NotificationsIntegration::class,
        PennantPackageIntegration::class,
        ConsoleSchedulingIntegration::class,
        AiIntegration::class,
        ClassificationIntegration::class,
        // AgentHintIntegration is intentionally omitted; Hypervel documents installation directly and provides sentry:publish and sentry:test.
    ],

    // HTTP timeout for the Sentry SDK transport (seconds)
    'http_timeout' => (float) env('SENTRY_HTTP_TIMEOUT', 2.0),

    // Events are skipped when every HTTP transport is busy. Increase max_objects to handle larger bursts.
    'pool' => [
        'max_objects' => 10,
        'max_lifetime' => 60.0,
    ],

    // Tag captured events with the active tenant key when Hypervel Tenancy is enabled.
    'tenancy' => [
        'tag_events' => (bool) env('SENTRY_TENANCY_TAG_EVENTS', true),
    ],
];
