<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Unit;

use Algolia\AlgoliaSearch\Algolia;
use Algolia\AlgoliaSearch\Api\SearchClient as AlgoliaSearchClient;
use Algolia\AlgoliaSearch\Http\GuzzleHttpClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Telescope\TelescopeTag;
use Hypervel\Coroutine\Coroutine as FrameworkCoroutine;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Foundation\Application as HypervelApplication;
use Hypervel\Scout\Engines\MeilisearchRetryPolicy;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Support\ClassInvoker;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\TestCase;
use Meilisearch\Client as MeilisearchClient;
use Meilisearch\Exceptions\ApiException;
use Meilisearch\Http\Client as MeilisearchHttpClient;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Swoole\Coroutine;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\Http\Server;
use Swoole\Http\Request as ServerRequest;
use Swoole\Http\Response as ServerResponse;
use Typesense\Client as TypesenseClient;
use Typesense\Exceptions\TypesenseClientError;

use function array_fill;
use function array_unique;
use function dirname;
use function file;
use function get_error_handler;
use function Hypervel\Coroutine\parallel;
use function implode;
use function restore_error_handler;
use function set_error_handler;
use function trigger_error;
use function unlink;

class ScoutServiceProviderTest extends TestCase
{
    protected function getPackageProviders(Application $app): array
    {
        return [ScoutServiceProvider::class];
    }

    public function testSdkTransportRetainsConnectionsAcrossConcurrentBursts(): void
    {
        $ready = new Channel(4);
        $arrived = 0;
        $server = new Server('127.0.0.1', 0, false, false);
        $server->handle('/', static function (ServerRequest $request, ServerResponse $response) use ($ready, &$arrived): void {
            if (++$arrived % 4 === 0) {
                for ($index = 0; $index < 4; ++$index) {
                    $ready->push(true);
                }
            }

            if ($ready->pop(2) !== true) {
                $response->status(503);
                $response->end('Not all requests reached the barrier.');
                return;
            }

            $response->end((string) $request->server['remote_port']);
        });
        $serverId = Coroutine::create(fn (): bool => $server->start());
        $provider = new ClassInvoker(new ScoutServiceProvider($this->app));
        $client = new GuzzleClient([
            'handler' => $provider->createHttpHandler(),
            'proxy' => '',
            'version' => '1.1',
            'timeout' => 3,
        ]);
        $requests = array_fill(0, 4, static fn (): string => (string) $client->get('http://127.0.0.1:' . $server->port)->getBody());

        try {
            $first = parallel($requests);
            $second = parallel($requests);
            $this->assertCount(4, array_unique($first));
            $this->assertEqualsCanonicalizing($first, $second);
        } finally {
            $server->shutdown();
            Coroutine::join([$serverId], 1);
        }
    }

    #[DataProvider('sdkClients')]
    public function testSdkRequestsReleaseIdleDatabaseSessionsAndPreservePinnedScopes(string $sdk): void
    {
        config(['database.connections.sdk_leases' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'pool' => ['testing_enabled' => true, 'max_connections' => 1],
        ]]);
        config(['scout.typesense.client-settings' => [
            'api_key' => 'test-key',
            'nodes' => [['host' => 'localhost', 'port' => '8108', 'protocol' => 'http']],
        ]]);

        $client = match ($sdk) {
            'algolia' => (new ReflectionProperty(GuzzleHttpClient::class, 'client'))->getValue(Algolia::getHttpClient()),
            'meilisearch' => (new ClassInvoker((new ClassInvoker($this->app->make(MeilisearchClient::class)))->http))->http,
            'typesense' => $this->typesenseTransport(),
        };

        $pool = $this->app->make(PoolManager::class)->pool('sdk_leases');
        $observed = [];
        $client->getConfig('handler')->setHandler(new MockHandler(array_fill(0, 3, function () use ($pool, &$observed): Response {
            $observed[] = $pool->getBorrowedCount();

            return new Response(200);
        })));
        $connection = DB::connection('sdk_leases');
        $send = function () use ($connection, $client): void {
            $connection->selectOne('select 1');
            $client->get('http://example.test');
        };

        $send();
        $connection->transaction($send);
        $connection->withPinnedSession($send);

        $this->assertSame([0, 1, 1], $observed);
    }

    /**
     * Provide the SDK clients constructed with the shared HTTP transport.
     */
    public static function sdkClients(): array
    {
        return [['algolia'], ['meilisearch'], ['typesense']];
    }

    /**
     * Get the Guzzle transport behind Scout's Typesense adapter.
     */
    private function typesenseTransport(): GuzzleClient
    {
        $config = (new ClassInvoker($this->app->make(TypesenseClient::class)))->config;

        return (new ClassInvoker($config->getClient()))->client;
    }

    #[TestWith([null])]
    #[TestWith([15])]
    public function testTypesenseClientUsesGuzzle(?int $timeout): void
    {
        config([
            'scout.typesense.client-settings.connection_timeout_seconds' => 4,
            'scout.typesense.timeout' => $timeout,
        ]);
        $client = $this->typesenseTransport();

        $this->assertSame(4, $client->getConfig('connect_timeout'));
        $this->assertSame($timeout, $client->getConfig('timeout'));
        $this->assertSame([TelescopeTag::Scout, TelescopeTag::Typesense], $client->getConfig('telescope_tags'));

        $logger = (new ClassInvoker($this->app->make(TypesenseClient::class)))->config->getLogger();
        $this->assertFalse($logger->isHandling(Level::Notice));
        $this->assertTrue($logger->isHandling(Level::Warning));
    }

    public function testTypesenseDebugWritesKeepEveryRecordAndLeaveSiblingWarningsAlone(): void
    {
        config(['scout.typesense.client-settings.log_level' => Level::Debug->value]);
        $logger = (new ClassInvoker($this->app->make(TypesenseClient::class)))->config->getLogger();
        $handler = $logger->getHandlers()[0];
        $path = storage_path('typesense.log');
        (new ReflectionProperty($handler, 'url'))->setValue($handler, $path);

        $warnings = [];
        $previous = set_error_handler(static function (int $level, string $message) use (&$warnings): void {
            $warnings[] = $message;
        });

        try {
            parallel([
                static fn () => $logger->debug('first'),
                static fn () => $logger->debug('second'),
                static fn () => $logger->debug('third'),
                static fn (): bool => trigger_error('sibling', E_USER_WARNING),
            ]);

            $this->assertSame(['sibling'], $warnings);
            $records = file($path);
            $this->assertCount(3, $records);
            foreach (['first', 'second', 'third'] as $message) {
                $this->assertStringContainsString("typesense.DEBUG: {$message}", implode('', $records));
            }
        } finally {
            restore_error_handler();
            $handler->close();
            @unlink($path);
        }
        $this->assertSame($previous, get_error_handler());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTypesenseDoesNotRetryCanceledWrites(bool $cleanupFailed): void
    {
        config(['scout.typesense.client-settings.retry_interval_seconds' => 0]);
        $typesense = $this->app->make(TypesenseClient::class);
        $client = $this->typesenseTransport();
        $failure = new CanceledException;
        if ($cleanupFailed) {
            $failure = new RuntimeException('Cleanup failed.', previous: $failure);
        }
        $mock = new MockHandler([$failure, new Response(200, [], '{"success":true}')]);
        $client->getConfig('handler')->setHandler($mock);

        try {
            $typesense->collections['posts']->documents->import([['id' => '1']], ['action' => 'create']);
            $this->fail('The canceled write was retried.');
        } catch (TypesenseClientError $exception) {
            $this->assertSame($failure, $exception->getPrevious());
            $this->assertTrue(FrameworkCoroutine::causedByCancellation($exception));
            $this->assertSame($cleanupFailed, $this->app->make(ExceptionHandler::class)->shouldReport($exception));
        }

        $this->assertSame(1, $mock->count());
    }

    public function testTypesenseClientRespectsExplicitClientConfig(): void
    {
        $customClient = new GuzzleClient(['timeout' => 99]);
        $logger = new Logger('custom');

        config(['scout.typesense.client-settings' => [
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'localhost', 'port' => '8108', 'protocol' => 'http'],
            ],
            'client' => $customClient,
            'logger' => $logger,
        ]]);

        $config = (new ClassInvoker($this->app->make(TypesenseClient::class)))->config;

        $this->assertSame($customClient, $config->getClient());
        $this->assertSame($logger, $config->getLogger());
    }

    #[TestWith([null, null])]
    #[TestWith([4, 15])]
    public function testMeilisearchClientUsesExplicitGuzzle(?int $connectTimeout, ?int $timeout): void
    {
        config([
            'scout.meilisearch.connect_timeout' => $connectTimeout,
            'scout.meilisearch.timeout' => $timeout,
        ]);
        $client = $this->app->make(MeilisearchClient::class);

        // PSR-18 discovery can select a client that is unsafe to share across coroutines.
        $adapter = (new ClassInvoker($client))->http;
        $transport = (new ClassInvoker($adapter))->http;

        $this->assertInstanceOf(GuzzleClient::class, $transport);
        $this->assertSame($connectTimeout, $transport->getConfig('connect_timeout'));
        $this->assertSame($timeout, $transport->getConfig('timeout'));
    }

    public function testMeilisearchClientIdentifiesScout(): void
    {
        $adapter = (new ClassInvoker($this->app->make(MeilisearchClient::class)))->http;

        $this->assertStringStartsWith(
            'Meilisearch Hypervel Scout (v' . HypervelApplication::VERSION . ');',
            (new ClassInvoker($adapter))->headers['User-Agent'],
        );
    }

    public function testAlgoliaClientIsRegistered(): void
    {
        // Algolia4SearchConfig throws if appId or apiKey is empty, so seed
        // non-empty credentials before resolving.
        $this->app->make('config')->set('scout.algolia.id', 'test-app-id');
        $this->app->make('config')->set('scout.algolia.secret', 'test-secret');
        $this->app->forgetInstance(AlgoliaSearchClient::class);

        $client = $this->app->make(AlgoliaSearchClient::class);

        $this->assertInstanceOf(AlgoliaSearchClient::class, $client);
    }

    public function testNullAlgoliaTimeoutsPreserveSdkDefaults(): void
    {
        $this->app->make('config')->set('scout.algolia.id', 'test-app-id');
        $this->app->make('config')->set('scout.algolia.secret', 'test-secret');
        $this->app->forgetInstance(AlgoliaSearchClient::class);

        $client = $this->app->make(AlgoliaSearchClient::class);
        $configuration = (new ClassInvoker($client))->config;

        $this->assertSame(2, $configuration->getConnectTimeout());
        $this->assertSame(5, $configuration->getReadTimeout());
        $this->assertSame(30, $configuration->getWriteTimeout());
    }

    public function testAlgoliaTimeoutsOverrideSdkDefaults(): void
    {
        $this->app->make('config')->set([
            'scout.algolia.id' => 'test-app-id',
            'scout.algolia.secret' => 'test-secret',
            'scout.algolia.connect_timeout' => 11,
            'scout.algolia.read_timeout' => 12,
            'scout.algolia.write_timeout' => 13,
        ]);
        $this->app->forgetInstance(AlgoliaSearchClient::class);

        $client = $this->app->make(AlgoliaSearchClient::class);
        $configuration = (new ClassInvoker($client))->config;

        $this->assertSame(11, $configuration->getConnectTimeout());
        $this->assertSame(12, $configuration->getReadTimeout());
        $this->assertSame(13, $configuration->getWriteTimeout());
    }

    public function testAlgoliaSdkUsesExplicitGuzzleAfterProviderBoot(): void
    {
        $wrapper = Algolia::getHttpClient();

        $this->assertInstanceOf(GuzzleHttpClient::class, $wrapper);

        $inner = (new ClassInvoker($wrapper))->client;

        $this->assertInstanceOf(GuzzleClient::class, $inner);
        $this->assertSame(
            [TelescopeTag::Scout, TelescopeTag::Algolia],
            $inner->getConfig('telescope_tags'),
        );
    }

    public function testAlgoliaClientUsesExplicitGuzzle(): void
    {
        // Pins the behaviour: provider boot configures the Algolia SDK to use
        // our Guzzle-backed HTTP client before the client binding is resolved.
        $this->app->make('config')->set('scout.algolia.id', 'test-app-id');
        $this->app->make('config')->set('scout.algolia.secret', 'test-secret');
        $this->app->forgetInstance(AlgoliaSearchClient::class);

        $this->app->make(AlgoliaSearchClient::class);

        $wrapper = Algolia::getHttpClient();
        $this->assertInstanceOf(GuzzleHttpClient::class, $wrapper);

        // GuzzleHttpClient stores the injected Guzzle in a private $client
        // property (see vendor/algolia/algoliasearch-client-php/lib/Http/
        // GuzzleHttpClient.php). Verify it's a real GuzzleHttp\Client.
        $inner = (new ClassInvoker($wrapper))->client;
        $this->assertInstanceOf(GuzzleClient::class, $inner);
    }

    public function testAlgoliaClientHasScoutTelescopeTags(): void
    {
        $this->app->make('config')->set('scout.algolia.id', 'test-app-id');
        $this->app->make('config')->set('scout.algolia.secret', 'test-secret');
        $this->app->forgetInstance(AlgoliaSearchClient::class);

        $this->app->make(AlgoliaSearchClient::class);

        /** @var GuzzleClient $inner */
        $inner = (new ClassInvoker(Algolia::getHttpClient()))->client;

        $this->assertSame(
            [TelescopeTag::Scout, TelescopeTag::Algolia],
            $inner->getConfig('telescope_tags'),
        );
    }

    public function testMeilisearchClientHasScoutTelescopeTags(): void
    {
        /** @var MeilisearchClient $client */
        $client = $this->app->make(MeilisearchClient::class);

        $adapter = (new ClassInvoker($client))->http;
        /** @var GuzzleClient $psr18 */
        $psr18 = (new ClassInvoker($adapter))->http;

        $this->assertSame(
            [TelescopeTag::Scout, TelescopeTag::Meilisearch],
            $psr18->getConfig('telescope_tags'),
        );
    }

    public function testMeilisearchClientAddsRetryMiddlewareWhenRetriesEnabled(): void
    {
        $this->app->make('config')->set('scout.meilisearch.retries', 1);
        $this->app->make('config')->set('scout.meilisearch.initial_retry_delay_ms', 1);
        $this->app->forgetInstance(MeilisearchClient::class);

        /** @var MeilisearchClient $client */
        $client = $this->app->make(MeilisearchClient::class);

        /** @var MeilisearchHttpClient $adapter */
        $adapter = (new ClassInvoker($client))->http;
        /** @var GuzzleClient $psr18 */
        $psr18 = (new ClassInvoker($adapter))->http;
        /** @var HandlerStack $stack */
        $stack = $psr18->getConfig('handler');

        $this->assertInstanceOf(HandlerStack::class, $stack);

        config(['database.connections.retry_leases' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'pool' => ['testing_enabled' => true, 'max_connections' => 1],
        ]]);
        $pool = $this->app->make(PoolManager::class)->pool('retry_leases');
        $mock = new MockHandler([
            static function (): Response {
                // Response instrumentation can query the database before a retry.
                DB::connection('retry_leases')->selectOne('select 1');

                return new Response(500, ['Content-Type' => 'application/json'], '{"message":"server error"}');
            },
            function () use ($pool): Response {
                $this->assertSame(0, $pool->getBorrowedCount());

                return new Response(200, ['Content-Type' => 'application/json'], '{}');
            },
        ]);

        $stack->setHandler($mock);

        $result = $adapter->post('/test', new stdClass);

        $this->assertSame([], $result);
        $this->assertSame(0, $mock->count(), 'both queued responses should be consumed by one retry');
    }

    public function testMeilisearchClientOmitsRetryMiddlewareWhenRetriesDisabled(): void
    {
        $this->app->make('config')->set('scout.meilisearch.retries', 0);
        $this->app->forgetInstance(MeilisearchClient::class);

        /** @var MeilisearchClient $client */
        $client = $this->app->make(MeilisearchClient::class);

        /** @var MeilisearchHttpClient $adapter */
        $adapter = (new ClassInvoker($client))->http;
        /** @var GuzzleClient $psr18 */
        $psr18 = (new ClassInvoker($adapter))->http;
        /** @var HandlerStack $stack */
        $stack = $psr18->getConfig('handler');

        $this->assertInstanceOf(HandlerStack::class, $stack);

        $mock = new MockHandler([
            new Response(500, ['Content-Type' => 'application/json'], '{"message":"server error"}'),
            new Response(200, ['Content-Type' => 'application/json'], '{}'),
        ]);

        $stack->setHandler($mock);

        $thrown = null;

        try {
            $adapter->post('/test', new stdClass);
        } catch (ApiException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown);
        $this->assertSame(1, $mock->count(), 'only the first response should be consumed when retries are disabled');
    }

    public function testPartialMeilisearchConfigUsesShippedDefaults(): void
    {
        $shippedConfig = $this->withEnvironmentValues([
            'MEILISEARCH_HOST' => null,
            'MEILISEARCH_RETRIES' => null,
            'MEILISEARCH_INITIAL_RETRY_DELAY_MS' => null,
        ], fn (): array => require dirname(__DIR__, 3) . '/src/scout/config/scout.php');
        $meilisearchConfig = $shippedConfig['meilisearch'];

        $this->app->make('config')->set('scout.meilisearch', ['key' => null]);
        $this->app->forgetInstance(MeilisearchClient::class);

        /** @var MeilisearchClient $client */
        $client = $this->app->make(MeilisearchClient::class);

        /** @var MeilisearchHttpClient $adapter */
        $adapter = (new ClassInvoker($client))->http;
        /** @var GuzzleClient $psr18 */
        $psr18 = (new ClassInvoker($adapter))->http;
        /** @var HandlerStack $stack */
        $stack = $psr18->getConfig('handler');

        $delays = [];
        $requests = [];
        $failure = static function (RequestInterface $request, array $options) use (&$delays, &$requests): Response {
            $delays[] = $options['delay'] ?? null;
            $requests[] = (string) $request->getUri();

            return new Response(500, ['Content-Type' => 'application/json'], '{"message":"server error"}');
        };
        $mock = new MockHandler(array_fill(0, $meilisearchConfig['retries'] + 2, $failure));
        $stack->setHandler($mock);
        $thrown = null;

        try {
            $adapter->post('/test', new stdClass);
        } catch (ApiException $exception) {
            $thrown = $exception;
        }

        $expectedDelays = [null];

        for ($attempt = 1; $attempt <= $meilisearchConfig['retries']; ++$attempt) {
            $expectedDelays[] = MeilisearchRetryPolicy::nextDelayMs(
                $attempt,
                $meilisearchConfig['initial_retry_delay_ms'],
            );
        }

        $this->assertNotNull($thrown);
        $this->assertSame($meilisearchConfig['host'] . '/test', $requests[0]);
        $this->assertSame($expectedDelays, $delays);
        $this->assertSame(1, $mock->count());
    }
}
