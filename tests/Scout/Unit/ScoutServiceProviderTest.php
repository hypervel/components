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
use Http\Client\Common\HttpMethodsClient;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Telescope\TelescopeTag;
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
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use ReflectionProperty;
use stdClass;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\Http\Server;
use Swoole\Http\Request as ServerRequest;
use Swoole\Http\Response as ServerResponse;
use Typesense\Client as TypesenseClient;

use function array_fill;
use function array_unique;
use function dirname;
use function Hypervel\Coroutine\parallel;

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
            'typesense' => (new ReflectionProperty(TypesenseClient::class, 'config'))->getValue($this->app->make(TypesenseClient::class))->getClient(),
        };
        if ($client instanceof HttpMethodsClient) {
            $client = (new ReflectionProperty(HttpMethodsClient::class, 'httpClient'))->getValue($client);
        }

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

    public function testTypesenseClientUsesGuzzle(): void
    {
        $this->app->make('config')->set('scout.typesense.client-settings', [
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'localhost', 'port' => '8108', 'protocol' => 'http'],
            ],
        ]);

        // Flush so it resolves with the config we just set.
        $this->app->forgetInstance(TypesenseClient::class);

        $typesense = $this->app->make(TypesenseClient::class);

        // Access the internal client via reflection to verify Guzzle was injected.
        $config = (new ReflectionProperty($typesense, 'config'))->getValue($typesense);
        $client = $config->getClient();

        // When a PSR-18 ClientInterface is passed directly (not HttpMethodsClient),
        // Configuration::getClient() wraps it in HttpMethodsClient. Verify the
        // underlying client is Guzzle.
        if ($client instanceof HttpMethodsClient) {
            $inner = (new ReflectionProperty(HttpMethodsClient::class, 'httpClient'))->getValue($client);
            $this->assertInstanceOf(GuzzleClient::class, $inner);
        } else {
            $this->assertInstanceOf(GuzzleClient::class, $client);
        }
    }

    public function testTypesenseClientRespectsExplicitClientConfig(): void
    {
        $customClient = new GuzzleClient(['timeout' => 99]);

        $this->app->make('config')->set('scout.typesense.client-settings', [
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'localhost', 'port' => '8108', 'protocol' => 'http'],
            ],
            'client' => $customClient,
        ]);

        // Flush the singleton so it re-resolves with the new config.
        $this->app->forgetInstance(TypesenseClient::class);

        $typesense = $this->app->make(TypesenseClient::class);

        $config = (new ReflectionProperty($typesense, 'config'))->getValue($typesense);
        $client = $config->getClient();

        // When a user provides their own client, it should be used as-is
        // (not overwritten by our default GuzzleClient).
        $this->assertSame($customClient, $client);
    }

    public function testMeilisearchClientUsesExplicitGuzzle(): void
    {
        // Closes the pre-existing gap where the binding fell through to
        // Psr18ClientDiscovery::find(). Verifies our explicit Guzzle injection
        // reaches the adapter's inner PSR-18 client.
        $client = $this->app->make(MeilisearchClient::class);

        // Meilisearch\Client::$http is the MeilisearchClientAdapter
        // (Meilisearch\Http\Client); that adapter's private $http is the
        // PSR-18 implementation we injected.
        $adapter = (new ClassInvoker($client))->http;
        $psr18 = (new ClassInvoker($adapter))->http;

        $this->assertInstanceOf(GuzzleClient::class, $psr18);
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

    public function testTypesenseClientHasScoutTelescopeTags(): void
    {
        $this->app->make('config')->set('scout.typesense.client-settings', [
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'localhost', 'port' => '8108', 'protocol' => 'http'],
            ],
        ]);
        $this->app->forgetInstance(TypesenseClient::class);

        $typesense = $this->app->make(TypesenseClient::class);

        $config = (new ReflectionProperty($typesense, 'config'))->getValue($typesense);
        $client = $config->getClient();

        // Typesense wraps injected PSR-18 clients in HttpMethodsClient; the
        // real Guzzle sits inside its $httpClient property.
        if ($client instanceof HttpMethodsClient) {
            /** @var GuzzleClient $client */
            $client = (new ReflectionProperty(HttpMethodsClient::class, 'httpClient'))->getValue($client);
        }

        $this->assertSame(
            [TelescopeTag::Scout, TelescopeTag::Typesense],
            $client->getConfig('telescope_tags'),
        );
    }
}
