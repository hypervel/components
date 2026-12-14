<?php

declare(strict_types=1);

namespace Hypervel\Tests\HttpServer;

use Closure;
use Generator;
use Hypervel\ConnectionPool\Events\ConnectionReleasing;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Log\StdoutLoggerInterface;
use Hypervel\Core\Logger\StdoutLogger;
use Hypervel\Database\Pool\ConnectionLease;
use Hypervel\Database\Pool\ConnectionLeaseState;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Http\IterableStreamedResponse;
use Hypervel\Http\Request;
use Hypervel\HttpServer\ResponseBridge;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Swoole\Http\Response as SwooleResponse;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

use function file_put_contents;
use function mkdir;

class ResponseConnectionReleaseTest extends TestCase
{
    use VerifiesDoubles;

    protected string $tempDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDirectory = ParallelTesting::tempDir('ResponseConnectionReleaseTest');
        (new Filesystem)->deleteDirectory($this->tempDirectory);
        mkdir($this->tempDirectory, 0777, true);
        file_put_contents($this->tempDirectory . '/response.txt', 'chunk');
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tempDirectory);

        parent::tearDown();
    }

    /**
     * Configure a pooled session that a response can return before streaming.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('database.connections.response', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'pool' => [
                'testing_enabled' => true,
                'max_connections' => 1,
                'events' => [ConnectionReleasing::class],
            ],
        ]);
    }

    /**
     * @param Closure(string): Response $response
     */
    #[DataProvider('streamedResponses')]
    public function testStreamedContentReleasesIdleSessionsAndPreservesTransactionsAndPins(Closure $response): void
    {
        $observed = [];
        $swooleResponse = Double::for(SwooleResponse::class)->strict();
        $swooleResponse->allows('status')->returns(true);
        $swooleResponse->allows('header')->returns(true);
        $swooleResponse->allows('end')->returns(true);
        $swooleResponse->expects('write')->times(3)->resolves(function () use (&$observed): bool {
            $observed[] = $this->app->make(PoolManager::class)->pool('response')->getBorrowedCount();

            return true;
        });

        $connection = DB::connection('response');
        $send = fn () => ResponseBridge::send(
            $response($this->tempDirectory . '/response.txt'),
            $swooleResponse,
            protocol: 'HTTP/2',
        );

        $connection->selectOne('select 1');
        $send();
        $connection->transaction($send);
        $connection->withPinnedSession(function () use ($connection, $send): void {
            $connection->selectOne('select 1');
            $send();
        });

        $this->assertSame([0, 1, 1], $observed);
    }

    /**
     * @return iterable<string, array{Closure(string): Response}>
     */
    public static function streamedResponses(): iterable
    {
        yield 'stream' => [static fn (): Response => new IterableStreamedResponse(['chunk'])];

        // HTTP/2 file responses are written in chunks rather than handed to sendfile.
        yield 'file' => [static fn (string $path): Response => (new BinaryFileResponse($path))->prepare(Request::create('/'))];
    }

    /**
     * @param Closure(Closure(): void): Response $response
     */
    #[DataProvider('producerStreamedResponses')]
    public function testStreamedProducerQueriesReleaseIdleSessionsBeforeEachWriteAndPreserveTransactionsAndPins(Closure $response): void
    {
        $observed = [];
        $swooleResponse = Double::for(SwooleResponse::class)->strict();
        $swooleResponse->allows('status')->returns(true);
        $swooleResponse->allows('header')->returns(true);
        $swooleResponse->allows('end')->returns(true);
        $swooleResponse->expects('write')->times(6)->resolves(function () use (&$observed): bool {
            $observed[] = $this->app->make(PoolManager::class)->pool('response')->getBorrowedCount();

            return true;
        });

        $connection = DB::connection('response');
        $send = fn () => ResponseBridge::send(
            $response(static function () use ($connection): void {
                $connection->selectOne('select 1');
            }),
            $swooleResponse,
            protocol: 'HTTP/2',
        );

        $send();
        $connection->transaction($send);
        $connection->withPinnedSession($send);

        $this->assertSame([0, 0, 1, 1, 1, 1], $observed);
    }

    /**
     * @return iterable<string, array{Closure(Closure(): void): Response}>
     */
    public static function producerStreamedResponses(): iterable
    {
        yield 'iterable' => [static fn (Closure $query): Response => new IterableStreamedResponse((static function () use ($query): Generator {
            $query();
            yield 'first';
            $query();
            yield 'second';
        })())];

        yield 'callback' => [static fn (Closure $query): Response => new StreamedResponse(static function () use ($query): void {
            $query();
            echo 'first';
            $query();
            echo 'second';
        })];
    }

    public function testCallbackStreamRunsReleaseListenersAndLogsListenerFailures(): void
    {
        $logOutput = new BufferedOutput;
        $this->app->instance(
            StdoutLoggerInterface::class,
            new StdoutLogger($this->app->make(Repository::class), $logOutput),
        );

        $releaseEvents = 0;
        $shouldFailListener = false;

        Event::listen(ConnectionReleasing::class, static function () use (&$releaseEvents, &$shouldFailListener): void {
            ++$releaseEvents;

            if ($shouldFailListener) {
                throw new RuntimeException('Listener failed during output handler release.');
            }
        });

        $observed = [];
        $swooleResponse = Double::for(SwooleResponse::class)->strict();
        $swooleResponse->allows('status')->returns(true);
        $swooleResponse->allows('header')->returns(true);
        $swooleResponse->allows('end')->returns(true);
        $swooleResponse->expects('write')->times(2)->resolves(function () use (&$observed): bool {
            $observed[] = $this->app->make(PoolManager::class)->pool('response')->getBorrowedCount();

            return true;
        });

        $stream = new StreamedResponse(static function () use (&$shouldFailListener): void {
            $connection = DB::connection('response');
            $connection->selectOne('select 1');
            echo 'first';

            $shouldFailListener = true;
            $connection->selectOne('select 1');
            echo 'second';
        });

        ResponseBridge::send($stream, $swooleResponse, protocol: 'HTTP/2');

        $this->assertSame([0, 0], $observed);
        $this->assertSame(2, $releaseEvents);
        $this->assertStringContainsString('Listener failed during output handler release.', $logOutput->fetch());
    }

    public function testCallbackStreamPropagatesIdleReleaseFailuresBeforeWrite(): void
    {
        $failure = new RuntimeException('Idle release aborted write.');
        $lease = Double::for(ConnectionLease::class)->strict();
        $lease->expects('releaseIfIdle')->times(1)->throws($failure);

        $swooleResponse = Double::for(SwooleResponse::class)->strict();
        $swooleResponse->allows('status')->returns(true);
        $swooleResponse->allows('header')->returns(true);
        $swooleResponse->expects('write')->never();
        $swooleResponse->allows('end')->returns(true);

        $stream = new StreamedResponse(static function () use ($lease): void {
            $leaseState = new ConnectionLeaseState;
            $leaseState->leases['failing'] = $lease;
            CoroutineContext::set(ConnectionLeaseState::CONTEXT_KEY, $leaseState);
            echo 'blocked';
        });

        try {
            ResponseBridge::send($stream, $swooleResponse, protocol: 'HTTP/2');
            $this->fail('Expected release failure inside output handler to propagate.');
        } catch (RuntimeException $caught) {
            $this->assertSame($failure, $caught);
        }
    }
}
