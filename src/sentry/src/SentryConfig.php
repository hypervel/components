<?php

declare(strict_types=1);

namespace Hypervel\Sentry;

use Hypervel\Contracts\Config\Repository;
use InvalidArgumentException;
use Psr\Log\AbstractLogger;
use SensitiveParameter;
use Sentry\DataCollection\DataCollectionOptions;
use Sentry\Dsn;
use Sentry\Options;
use Stringable;

use function array_key_exists;
use function in_array;
use function is_array;
use function is_string;
use function strtolower;

/**
 * @internal
 */
class SentryConfig
{
    public const array DATA_COLLECTION_DEFAULTS = [
        'user_info' => false,
        'cookies' => ['mode' => 'off'],
        'http_headers' => [
            'request' => ['mode' => 'off'],
            'response' => ['mode' => 'off'],
        ],
        'http_bodies' => [],
        'url_query_params' => ['mode' => 'off'],
        'gen_ai' => ['inputs' => false, 'outputs' => false],
        'database_query_data' => false,
        'queues' => false,
        'stack_frame_variables' => false,
        'frame_context_lines' => 5,
    ];

    private const array BREADCRUMB_DEFAULTS = [
        'logs' => true,
        'cache' => true,
        'storage' => true,
        'sql_queries' => true,
        'sql_transactions' => true,
        'queue_info' => true,
        'command_info' => true,
        'http_client_requests' => true,
        'notifications' => true,
    ];

    private const array CRONS_DEFAULTS = [
        'monitor_scheduled_tasks' => false,
        'exclude_scheduled_tasks' => [],
    ];

    private const array TRACING_DEFAULTS = [
        'queue_job_transactions' => true,
        'queue_jobs' => true,
        'sql_queries' => true,
        'sql_origin' => true,
        'sql_origin_threshold_ms' => 100,
        'views' => true,
        'http_client_requests' => true,
        'http_client_requests_origin' => true,
        'http_client_requests_origin_threshold_ms' => 250,
        'cache' => true,
        'storage' => true,
        'redis_commands' => false,
        'redis_origin' => true,
        'notifications' => true,
        'missing_routes' => false,
        'continue_after_response' => true,
        'gen_ai' => true,
        'gen_ai_invoke_agent' => true,
        'gen_ai_chat' => true,
        'gen_ai_execute_tool' => true,
        'gen_ai_embeddings' => true,
        'gen_ai_evaluate' => true,
    ];

    /**
     * Create a new Sentry configuration reader.
     */
    public function __construct(
        private readonly Repository $config,
        private readonly string $root,
    ) {
    }

    /**
     * Determine if a DSN is configured.
     */
    public function hasDsnSet(): bool
    {
        return ! self::dsnIsDisabled($this->all()['dsn']);
    }

    public static function configuredDsn(#[SensitiveParameter] mixed $value, string $root): ?Dsn
    {
        if (self::dsnIsDisabled($value)) {
            return null;
        }

        if ($value instanceof Dsn) {
            return $value;
        }

        // The SDK silently falls back to SENTRY_DSN when an option fails validation.
        return self::tryParseDsn($value) ?? throw new InvalidArgumentException(
            "Invalid [{$root}.dsn]. Correct or remove the DSN in your configuration or environment (SENTRY_HYPERVEL_DSN or SENTRY_DSN)."
        );
    }

    private static function dsnIsDisabled(mixed $value): bool
    {
        // Keep feature activation in sync with the disabled values accepted by Sentry's Options::validateDsnOption().
        return $value === null || $value === false
            || (is_string($value) && in_array(strtolower($value), ['', 'false', '(false)', 'empty', '(empty)', 'null', '(null)'], true));
    }

    public static function tryParseDsn(#[SensitiveParameter] mixed $value): ?Dsn
    {
        if (! is_string($value)) {
            return null;
        }

        try {
            return Dsn::createFromString($value);
        } catch (InvalidArgumentException) {
            // The SDK includes the supplied credentials in the exception message.
            return null;
        }
    }

    /**
     * Determine if Spotlight is enabled.
     */
    public function hasSpotlightEnabled(): bool
    {
        return self::configHasSpotlightEnabled($this->all());
    }

    /**
     * Determine if the SDK can record spans.
     */
    public function canRecordSpans(): bool
    {
        $config = $this->all();
        $enableTracing = $config['enable_tracing'] ?? null;
        $tracesSampleRate = $config['traces_sample_rate'];

        // Mirror Options::__construct()'s legacy enable_tracing default and Options::isTracingEnabled().
        $tracingEnabled = $enableTracing === true
            || ($enableTracing !== false
                && ($tracesSampleRate !== null
                    || ($config['traces_sampler'] ?? null) !== null));

        return self::configHasActiveEndpoint($config) && $tracingEnabled;
    }

    /**
     * Determine if the SDK can record breadcrumbs.
     */
    public function canRecordBreadcrumbs(): bool
    {
        $config = $this->all();

        return self::configHasActiveEndpoint($config)
            && ($config['max_breadcrumbs'] ?? Options::DEFAULT_MAX_BREADCRUMBS) > 0;
    }

    /**
     * Determine whether captured Sentry events should include the active tenant tag.
     */
    public function shouldTagTenant(): bool
    {
        return $this->config->boolean($this->root . '.tenancy.tag_events');
    }

    /**
     * Retrieve the merged Sentry configuration.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $config = $this->config->array($this->root);
        $config['breadcrumbs'] = $this->config->array($this->root . '.breadcrumbs', [])
            + self::BREADCRUMB_DEFAULTS;
        $config['crons'] = $this->config->array($this->root . '.crons', [])
            + self::CRONS_DEFAULTS;
        $config['tracing'] = $this->config->array($this->root . '.tracing', [])
            + self::TRACING_DEFAULTS;

        return $config;
    }

    /** @param array<string, mixed> $config */
    public function dataCollection(array $config): DataCollectionOptions
    {
        foreach (['send_default_pii' => 'user_info', 'context_lines' => 'frame_context_lines'] as $key => $replacement) {
            if (array_key_exists($key, $config)) {
                throw new InvalidArgumentException("Replace [{$this->root}.{$key}] with explicit [{$this->root}.data_collection.{$replacement}] settings.");
            }
        }
        foreach (['breadcrumbs', 'tracing'] as $group) {
            if (array_key_exists('sql_bindings', $config[$group])) {
                throw new InvalidArgumentException("Replace [{$this->root}.{$group}.sql_bindings] with [{$this->root}.data_collection.database_query_data].");
            }
        }

        $options = $this->config->array($this->root . '.data_collection') + self::DATA_COLLECTION_DEFAULTS;
        foreach (['http_headers', 'gen_ai'] as $group) {
            if (! is_array($options[$group])) {
                throw new InvalidArgumentException("[{$this->root}.data_collection.{$group}] must be an array.");
            }
            $options[$group] += self::DATA_COLLECTION_DEFAULTS[$group];
        }
        foreach (['cookies', 'url_query_params', 'stack_frame_variables'] as $key) {
            $options[$key] = $this->collectionFilter($options[$key], $key);
        }
        foreach (['request', 'response'] as $direction) {
            $options['http_headers'][$direction] = $this->collectionFilter($options['http_headers'][$direction], 'http_headers.' . $direction);
        }

        // The SDK logs invalid options and falls back to broader collection.
        return new DataCollectionOptions($options, new class($this->root) extends AbstractLogger {
            public function __construct(private readonly string $root)
            {
            }

            public function log(mixed $level, string|Stringable $message, array $context = []): never
            {
                throw new InvalidArgumentException("Invalid [{$this->root}.data_collection]. {$message}");
            }
        });
    }

    private function collectionFilter(mixed $filter, string $name): mixed
    {
        if ($filter === []) {
            return ['mode' => 'off'];
        }
        if (is_array($filter) && ! isset($filter['mode'])) {
            throw new InvalidArgumentException("Set [{$this->root}.data_collection.{$name}.mode] to off, allowList or denyList.");
        }

        return $filter;
    }

    /**
     * Determine if Spotlight is enabled in the given configuration.
     *
     * @param array<string, mixed> $config
     */
    private static function configHasSpotlightEnabled(array $config): bool
    {
        $spotlight = $config['spotlight'];

        // Match the SDK's disabled handling for the environment string '0'.
        return $spotlight === true || (is_string($spotlight) && ! empty($spotlight));
    }

    /**
     * Determine if the given configuration has an active endpoint.
     *
     * @param array<string, mixed> $config
     */
    private static function configHasActiveEndpoint(array $config): bool
    {
        return ! self::dsnIsDisabled($config['dsn']) || self::configHasSpotlightEnabled($config);
    }
}
