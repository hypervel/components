<?php

declare(strict_types=1);

namespace Hypervel\Tests\HttpServer;

use Closure;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Http\IterableStreamedResponse;
use Hypervel\Http\Request;
use Hypervel\HttpServer\ResponseBridge;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use Swoole\Http\Response as SwooleResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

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
            'pool' => ['testing_enabled' => true, 'max_connections' => 1],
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
}
