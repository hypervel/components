<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Sentry\Fixtures;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Http\Kernel as HttpKernel;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Redis\RedisConfig;
use Hypervel\Redis\RedisManager;
use Hypervel\Routing\Contracts\CallableDispatcher;
use Hypervel\Routing\Contracts\ControllerDispatcher;
use Hypervel\Sentry\SentryServiceProvider;
use Hypervel\Tests\Sentry\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionFunction;
use ReflectionProperty;

use function array_any;
use function array_filter;
use function array_key_exists;
use function array_values;
use function class_alias;
use function class_exists;
use function count;
use function dirname;
use function file_put_contents;
use function getenv;
use function is_array;
use function is_object;
use function is_string;
use function json_encode;
use function ksort;
use function preg_match;
use function str_starts_with;

// The baseline's Sentry test base has the same helpers under its old name.
if (! class_exists(TestCase::class)) {
    class_alias(\Hypervel\Tests\Sentry\SentryTestCase::class, TestCase::class);
}

/**
 * Record what Sentry registers in each configuration, without timing it.
 *
 * Run from either checkout: INVENTORY_OUT=/path/out.jsonl ./vendor/bin/phpunit --no-progress <this file>
 */
class SentryInstrumentationInventory extends TestCase
{
    private const array BREADCRUMB_TOGGLES = [
        'logs', 'cache', 'storage', 'sql_queries', 'sql_transactions',
        'queue_info', 'command_info', 'http_client_requests', 'notifications',
    ];

    private const array TRACING_TOGGLES = [
        'queue_job_transactions', 'queue_jobs', 'sql_queries', 'sql_origin', 'views',
        'http_client_requests', 'http_client_requests_origin', 'cache', 'storage', 'redis_origin',
        'notifications', 'missing_routes', 'continue_after_response',
        'gen_ai', 'gen_ai_invoke_agent', 'gen_ai_chat', 'gen_ai_execute_tool', 'gen_ai_embeddings', 'gen_ai_evaluate',
    ];

    /**
     * Configure the application before providers boot.
     */
    protected function setUp(): void
    {
        $this->setupConfig = $this->providedData()[0];

        parent::setUp();
    }

    /**
     * Expand toggle overrides into complete breadcrumb and tracing sections.
     *
     * Package config merges only top-level keys, and the baseline reads some nested keys without defaults,
     * so a lone nested override would drop the other shipped values there.
     */
    protected function getPackageProviders(ApplicationContract $app): array
    {
        $shipped = require dirname((new ReflectionClass(SentryServiceProvider::class))->getFileName()) . '/../config/sentry.php';
        $config = ['sentry.breadcrumbs' => $shipped['breadcrumbs'], 'sentry.tracing' => $shipped['tracing']];

        foreach ($this->setupConfig as $key => $value) {
            if (preg_match('/^sentry\.(breadcrumbs|tracing)\.(.+)$/', $key, $matches)) {
                $config["sentry.{$matches[1]}"][$matches[2]] = $value;
            } else {
                $config[$key] = $value;
            }
        }

        $this->setupConfig = $config;

        return parent::getPackageProviders($app);
    }

    #[DataProvider('configurations')]
    public function testInventory(array $config): void
    {
        $listeners = [];
        foreach ($this->app->make('events')->getRawListeners() as $event => $eventListeners) {
            $count = count(array_filter($eventListeners, $this->isSentryListener(...)));
            if ($count > 0) {
                $listeners[$event] = $count;
            }
        }
        ksort($listeners);

        $redisConfig = (new ReflectionProperty(RedisManager::class, 'config'))->getValue($this->app->make(RedisManager::class));
        $handler = new MockHandler([new Response]);
        (new Client(['handler' => $handler]))->get('https://example.com');

        $views = $this->app->make('view');
        $inventory = [
            'name' => $this->dataName(),
            'listeners' => $listeners,
            'middleware' => array_values(array_filter(
                $this->app->make(HttpKernel::class)->getGlobalMiddleware(),
                static fn (mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, 'Hypervel\Sentry\\'),
            )),
            'guzzle_instrumentation' => $handler->getLastRequest()->hasHeader('sentry-trace'),
            'after_created_callbacks' => count((new ReflectionProperty(Coroutine::class, 'afterCreatedCallbacks'))->getValue()),
            'callable_dispatcher' => $this->app->make(CallableDispatcher::class)::class,
            'controller_dispatcher' => $this->app->make(ControllerDispatcher::class)::class,
            'view_observer_registered' => array_any(
                (new ReflectionProperty($views, 'renderingObservers'))->getValue($views),
                $this->isSentryListener(...),
            ),
            'redis_events_override' => (new ReflectionProperty(RedisConfig::class, 'eventsOverride'))->getValue($redisConfig),
        ];

        file_put_contents(getenv('INVENTORY_OUT'), json_encode($inventory, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);

        if (array_key_exists('sentry.dsn', $config) && $config['sentry.dsn'] === null) {
            $this->assertSame([], $inventory['listeners']);
            $this->assertSame([], $inventory['middleware']);
            $this->assertFalse($inventory['guzzle_instrumentation']);
            $this->assertSame(0, $inventory['after_created_callbacks']);
            $this->assertFalse($inventory['view_observer_registered']);
        }
    }

    /**
     * Provide complete configurations and individual disabled toggles.
     */
    public static function configurations(): iterable
    {
        $sampled = ['sentry.traces_sample_rate' => 1.0];

        yield 'disabled' => [['sentry.dsn' => null]];
        yield 'errors-only' => [[]];
        yield 'unsampled' => [['sentry.traces_sample_rate' => 0.0]];
        yield 'sampled' => [$sampled];

        $allOff = $sampled;
        foreach (self::BREADCRUMB_TOGGLES as $toggle) {
            $allOff["sentry.breadcrumbs.{$toggle}"] = false;
        }
        foreach (self::TRACING_TOGGLES as $toggle) {
            $allOff["sentry.tracing.{$toggle}"] = false;
        }
        yield 'sampled, all toggles off' => [$allOff];

        foreach (self::BREADCRUMB_TOGGLES as $toggle) {
            yield "sampled, breadcrumbs.{$toggle} off" => [[...$sampled, "sentry.breadcrumbs.{$toggle}" => false]];
        }
        foreach (self::TRACING_TOGGLES as $toggle) {
            yield "sampled, tracing.{$toggle} off" => [[...$sampled, "sentry.tracing.{$toggle}" => false]];
        }
        yield 'sampled, database query data on' => [[...$sampled, 'sentry.data_collection' => ['database_query_data' => true]]];
        yield 'sampled, tracing.redis_commands on' => [[...$sampled, 'sentry.tracing.redis_commands' => true]];
    }

    /**
     * Determine whether a raw listener belongs to the Sentry package.
     */
    private function isSentryListener(mixed $listener): bool
    {
        if (is_array($listener) && is_object($listener[0] ?? null)) {
            return str_starts_with($listener[0]::class, 'Hypervel\Sentry\\');
        }

        if (is_string($listener)) {
            return str_starts_with($listener, 'Hypervel\Sentry\\');
        }

        if ($listener instanceof Closure) {
            $function = new ReflectionFunction($listener);
            $owner = $function->getClosureThis() ?? $function->getClosureScopeClass()?->getName();
            $class = is_object($owner) ? $owner::class : (string) $owner;

            return str_starts_with($class, 'Hypervel\Sentry\\');
        }

        return false;
    }
}
