<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator;

use Generator;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Saloon\Exceptions\Request\ServerException;
use Hypervel\Saloon\Http\Auth\TokenAuthenticator;
use Hypervel\Saloon\Http\Faking\MockClient;
use Hypervel\Saloon\Http\Faking\MockResponse;
use Hypervel\Saloon\Http\PendingRequest;
use Hypervel\Saloon\SaloonManager;
use Hypervel\Saloon\SaloonServiceProvider;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\AnalysedSdkConnector;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\ProviderResponse;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Events\WatchNodes;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Nodes\ListNodes;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Submit\Submit;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

use function array_map;
use function count;
use function iterator_to_array;
use function str_repeat;
use function strlen;

class GeneratedSdkTest extends TestCase
{
    /**
     * Exercise generated classes through the ordinary Saloon application binding.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [SaloonServiceProvider::class];
    }

    public function testConfiguredResponseOwnsProviderFailureAndExceptionBehavior(): void
    {
        $connector = new AnalysedSdkConnector(new TokenAuthenticator('tenant-key'));
        $response = $connector->send(new Submit, new MockClient([
            new MockResponse('', 204, ['X-Provider-Error' => 'true']),
        ]));

        $this->assertInstanceOf(ProviderResponse::class, $response);
        $this->assertTrue($response->failed());
        $this->assertNull($response->dto());
        $this->assertInstanceOf(ServerException::class, $response->toException());
        $this->expectException(ServerException::class);
        $response->throw();
    }

    public function testResourcesAndPaginationUseTheConcreteConnectorAndWireCursor(): void
    {
        $connector = new AnalysedSdkConnector(new TokenAuthenticator('tenant-key'), 'https://tenant.test?base=yes');
        $queries = [];
        $fake = $this->app->make(SaloonManager::class)->fake([
            ListNodes::class => static function (PendingRequest $pending) use (&$queries): MockResponse {
                $queries[] = $pending->uri()->getQuery();

                return new MockResponse(['items' => [['name' => 'node']], 'next' => count($queries) === 1 ? false : 'done'], headers: ['Content-Type' => 'application/json']);
            },
        ]);

        $response = $connector->nodes()->listNodes();
        $this->assertSame('node', $response->dto()[0]->name);
        $this->assertSame('Bearer tenant-key', $response->toPsrRequest()->getHeaderLine('Authorization'));
        $queries = [];
        $items = iterator_to_array($connector->paginate(new ListNodes)->items());
        $this->assertSame(['node', 'node'], array_map(static fn ($item) => $item->name, $items));
        $this->assertSame(['base=yes', 'base=yes&cursor=false'], $queries);
        $fake->assertSentCount(3);
    }

    public function testTypedRecordStreamsStayLazyThroughSaloonSending(): void
    {
        $reads = 0;
        $stream = new PumpStream(static function () use (&$reads): string|false {
            $first = "{\"name\":\"first\"}\n";

            return match (++$reads) {
                1 => $first . str_repeat(' ', 8192 - strlen($first)),
                2 => "\n{\"name\":\"second\"}\n",
                default => false,
            };
        });
        $fake = new class($stream) extends MockResponse {
            /**
             * Supply an incremental body through the public fake-response contract.
             */
            public function __construct(private StreamInterface $stream)
            {
                parent::__construct('', headers: ['Content-Type' => 'application/x-ndjson']);
            }

            /**
             * Keep the non-seekable response stream intact.
             */
            public function createPsrResponse(): ResponseInterface
            {
                return new PsrResponse(200, $this->headers(), $this->stream);
            }
        };
        $connector = new AnalysedSdkConnector(new TokenAuthenticator('tenant-key'));
        $request = new WatchNodes;
        $response = $connector->send($request, new MockClient([$fake]));
        $records = $response->dto();

        $this->assertSame(['stream' => true], $request->options());
        $this->assertFalse($request->cachingEnabled());
        $this->assertInstanceOf(Generator::class, $records);
        $this->assertSame(0, $reads);
        $this->assertSame('first', $records->current()->name);
        $this->assertSame(1, $reads);
        $records->next();
        $this->assertSame('second', $records->current()->name);
    }
}
