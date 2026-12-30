<?php

declare(strict_types=1);

namespace Hypervel\Tests\Filesystem;

use BadMethodCallException;
use Closure;
use GuzzleHttp\Psr7\CachingStream;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\StreamWrapper;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Filesystem\Filesystem as FilesystemContract;
use Hypervel\Database\Pool\PoolManager as DatabasePoolManager;
use Hypervel\Filesystem\FilesystemAdapter;
use Hypervel\Filesystem\FilesystemPoolProxy;
use Hypervel\Filesystem\ScopedFilesystemProxy;
use Hypervel\Http\IterableStreamedResponse;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Image\ImageException;
use Hypervel\ObjectPool\PoolDefinition;
use Hypervel\ObjectPool\PoolManager;
use Hypervel\ObjectPool\PoolOptions;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function basename;
use function dirname;
use function fstat;
use function ftell;
use function fwrite;
use function is_resource;
use function rewind;
use function stream_get_contents;
use function strlen;

class FilesystemPoolProxyTest extends TestCase
{
    use VerifiesDoubles;

    private string $tempDir;

    private Filesystem $driver;

    private LocalFilesystemAdapter $adapter;

    private PoolManager $pools;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = ParallelTesting::tempDir('FilesystemPoolProxy');
        $filesystem = new Filesystem(new LocalFilesystemAdapter(dirname($this->tempDir)));
        $filesystem->deleteDirectory(basename($this->tempDir));
        $this->adapter = new LocalFilesystemAdapter($this->tempDir);
        $this->driver = new Filesystem($this->adapter);
        $this->pools = new PoolManager;
    }

    protected function tearDownInCoroutine(): void
    {
        $this->pools->purgeAll();
    }

    protected function tearDown(): void
    {
        $filesystem = new Filesystem(new LocalFilesystemAdapter(dirname($this->tempDir)));
        $filesystem->deleteDirectory(basename($this->tempDir));

        parent::tearDown();
    }

    #[WithConfig('database.connections.filesystem_release', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'pool' => ['testing_enabled' => true, 'max_connections' => 1],
    ])]
    #[TestWith(['url'])]
    #[TestWith(['readStream'])]
    #[TestWith(['withDriver'])]
    public function testRemoteOperationsReleaseIdleDatabaseSessionsButPathFormattingDoesNot(string $operation): void
    {
        $this->driver->write('file.txt', 'contents');
        $adapter = Double::for(new FilesystemAdapter($this->driver, $this->adapter, ['root' => $this->tempDir]))->passthru();
        if ($operation === 'url') {
            $adapter->expects('url')->with('file.txt')->returns('https://storage.example/file.txt');
        }
        $proxy = $this->proxy(static fn (): FilesystemAdapter => $adapter);
        $connection = DB::connection('filesystem_release');
        $connection->selectOne('select 1');
        $pool = $this->app->make(DatabasePoolManager::class)->pool('filesystem_release');

        $this->assertSame($this->tempDir . '/file.txt', $proxy->path('file.txt'));
        $this->assertSame(1, $pool->getBorrowedCount());

        $result = $operation === 'withDriver'
            ? $proxy->withDriver(static fn (FilesystemOperator $driver): string => $driver->read('file.txt'))
            : $proxy->{$operation}('file.txt');

        try {
            $this->assertSame(0, $pool->getBorrowedCount());
            $this->assertSame(
                $operation === 'url' ? 'https://storage.example/file.txt' : 'contents',
                is_resource($result) ? stream_get_contents($result) : $result,
            );
        } finally {
            if (is_resource($result)) {
                fclose($result);
            }
        }
    }

    public function testSynchronousOperationsUseAndReleaseAWholeDriver(): void
    {
        $creations = 0;
        $proxy = $this->proxy(function () use (&$creations): FilesystemAdapter {
            ++$creations;

            return $this->filesystem();
        });

        $this->assertTrue($proxy->put('file.txt', 'contents'));
        $this->assertTrue($proxy->exists('file.txt'));
        $this->assertSame('contents', $proxy->get('file.txt'));
        $this->assertSame(1, $creations);
        $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());
        $this->assertSame(1, $this->pools->get('filesystem:driver')->getIdleCount());
    }

    public function testJsonReturnsScalarDataAndReleasesTheDriver(): void
    {
        $this->driver->write('value.json', '"value"');
        $proxy = $this->proxy(fn (): FilesystemAdapter => $this->filesystem());

        $this->assertSame('value', $proxy->json('value.json'));
        $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());
    }

    public function testImageDefersAndBalancesTheWholeDriverLease(): void
    {
        $this->driver->write('photo.jpg', 'image bytes');
        $creations = 0;
        $releaseCalls = 0;
        $proxy = $this->proxy(
            function () use (&$creations): FilesystemAdapter {
                ++$creations;

                return $this->filesystem();
            },
            function (object $filesystem) use (&$releaseCalls): void {
                ++$releaseCalls;
            },
        );

        $image = $proxy->image('photo.jpg');

        $this->assertSame(0, $creations);
        $this->assertFalse($this->pools->has('filesystem:driver'));
        $this->assertSame('image bytes', $image->toBytes());
        $this->assertSame(1, $creations);
        $this->assertSame(1, $releaseCalls);
        $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());

        $this->assertSame('image bytes', $image->toBytes());
        $this->assertSame(1, $releaseCalls);
    }

    public function testMissingImageReleasesTheWholeDriverLease(): void
    {
        $releaseCalls = 0;
        $proxy = $this->proxy(
            fn (): FilesystemAdapter => $this->filesystem(),
            function (object $filesystem) use (&$releaseCalls): void {
                ++$releaseCalls;
            },
        );
        $image = $proxy->image('missing.jpg');

        try {
            $image->toBytes();
            $this->fail('Expected the missing image read to fail.');
        } catch (ImageException $exception) {
            $this->assertSame(
                'Unable to read image from path [missing.jpg].',
                $exception->getMessage(),
            );
        }

        $this->assertSame(1, $releaseCalls);
        $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());
    }

    #[TestWith([null, 'Omit the content'])]
    #[TestWith(['', 'Unexpected content'])]
    public function testScopedPooledDiskPreservesOmittedAndExplicitContent(?string $content, string $message): void
    {
        $disk = new ScopedFilesystemProxy(
            $this->proxy(fn (): FilesystemAdapter => $this->filesystem()),
            static fn (): string => 'tenant',
        );
        $this->driver->write('tenant/report.txt', 'Ready');
        $disk->assertExists('report.txt');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains($message);
        $disk->assertExists('report.txt', $content);
    }

    public function testAssertEmptyReturnsTheProxyAndReleasesTheDriver(): void
    {
        $proxy = $this->proxy(fn (): FilesystemAdapter => $this->filesystem());

        $this->assertSame($proxy, $proxy->assertEmpty());
        $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());
    }

    public function testSynchronousFlysystemMethodsAndConditionableUseTheProxyBoundary(): void
    {
        $proxy = $this->proxy(fn (): FilesystemAdapter => $this->filesystem());

        $proxy->write('raw.txt', 'raw contents');
        $this->assertTrue($proxy->has('raw.txt'));
        $this->assertSame('raw contents', $proxy->read('raw.txt'));
        $this->assertSame(12, $proxy->fileSize('raw.txt'));
        $this->assertSame('public', $proxy->visibility('raw.txt'));
        $proxy->createDirectory('raw-directory');

        $this->assertTrue($this->driver->directoryExists('raw-directory'));
        $this->assertSame($proxy, $proxy->when(true, function (FilesystemPoolProxy $candidate) use ($proxy): void {
            $this->assertSame($proxy, $candidate);
            $this->assertSame($proxy, $candidate->unless(false, static fn (): null => null));
        }));
        $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());
    }

    public function testEveryCallbackSlotIsWrittenOnEveryBorrowAcrossSharedProxies(): void
    {
        $inner = null;
        $first = $this->proxy(function () use (&$inner): InspectableFilesystemAdapter {
            return $inner = $this->inspectableFilesystem();
        });
        $second = $this->proxy(fn (): InspectableFilesystemAdapter => $this->inspectableFilesystem());
        $first->serveUsing(static fn (): Response => new Response('served'));
        $first->buildTemporaryUrlsUsing(static fn (): string => 'first-url');
        $first->buildTemporaryUploadUrlsUsing(static fn (): array => ['url' => 'first-upload']);

        $this->assertFalse($first->exists('file.txt'));
        $this->assertInstanceOf(InspectableFilesystemAdapter::class, $inner);
        $this->assertTrue($inner->hasServeCallback());
        $this->assertSame('first-url', $first->temporaryUrl('file.txt', now()->addHour()));
        $this->assertSame(
            ['url' => 'first-upload'],
            $first->temporaryUploadUrl('file.txt', now()->addHour()),
        );

        $this->assertFalse($second->exists('file.txt'));
        $this->assertFalse($inner->hasServeCallback());
        $this->assertFalse($second->providesTemporaryUrls());
        $this->assertFalse($second->providesTemporaryUploadUrls());
    }

    public function testCrossDiskTransfersReleaseTheOnlyDriverBeforeWriting(): void
    {
        $proxy = new FilesystemPoolProxy(
            new PoolDefinition('filesystem:transfer', 'custom', 'transfer', PoolOptions::fromArray([
                'max_objects' => 1,
                'wait_timeout' => 0.02,
            ])),
            fn (): FilesystemAdapter => $this->filesystem(),
            $this->pools,
            ['driver' => 'custom'],
        );
        $this->driver->write('file.txt', 'contents');

        $this->assertTrue($proxy->copyToDisk($proxy, 'file.txt', 'copy.txt'));
        $this->assertSame('contents', $this->driver->read('copy.txt'));
        $this->assertTrue($proxy->moveToDisk($proxy, 'file.txt', 'moved.txt'));
        $this->assertSame('contents', $this->driver->read('moved.txt'));
        $this->assertFalse($this->driver->fileExists('file.txt'));
        $this->assertSame(0, $this->pools->get('filesystem:transfer')->getBorrowedCount());
    }

    public function testReadStreamKeepsTheWholeDriverBorrowedUntilClose(): void
    {
        $this->driver->write('file.txt', 'streamed');
        $releaseCalls = 0;
        $proxy = $this->proxy(
            fn (): FilesystemAdapter => $this->filesystem(),
            function (object $filesystem) use (&$releaseCalls): void {
                ++$releaseCalls;
            },
        );

        $stream = $proxy->readStream('file.txt');
        $this->assertIsResource($stream);
        $this->assertSame(1, $this->pools->get('filesystem:driver')->getBorrowedCount());
        $this->assertSame(0, $releaseCalls);
        $this->assertSame('streamed', stream_get_contents($stream));

        fclose($stream);

        $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());
        $this->assertSame(1, $releaseCalls);
    }

    #[DataProvider('bufferedReadProvider')]
    public function testBufferedReadsReleaseTheWholeDriverImmediately(string $uri, ?int $start, ?int $end, string $expected): void
    {
        $driver = Double::for(FilesystemOperator::class)->strict();
        $driver->expects('readStream')->with('file.txt')->resolves(static function () use ($uri): mixed {
            $stream = fopen($uri, 'w+b');
            fwrite($stream, '0123456789');
            rewind($stream);

            return $stream;
        });
        $proxy = $this->proxy(fn (): FilesystemAdapter => new FilesystemAdapter($driver, $this->adapter));
        $stream = $start === null
            ? $proxy->readStream('file.txt')
            : $proxy->readStreamRange('file.txt', $start, $end);

        try {
            $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());
            $this->assertSame(1, $this->pools->get('filesystem:driver')->getIdleCount());
            $this->assertSame(0, ftell($stream));
            $this->assertSame(strlen($expected), fstat($stream)['size']);
            $this->assertSame($expected, stream_get_contents($stream));
            rewind($stream);
            $this->assertSame($expected, stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
    }

    /**
     * Provide buffered streams and byte ranges.
     *
     * @return array<string, array{string, ?int, ?int, string}>
     */
    public static function bufferedReadProvider(): array
    {
        return [
            'temporary stream' => ['php://temp', null, null, '0123456789'],
            'memory stream' => ['php://memory', null, null, '0123456789'],
            'range spilled to disk' => ['php://temp/maxmemory:1', 3, 5, '345'],
        ];
    }

    public function testCachedLiveRangeKeepsTheWholeDriverBorrowedUntilClose(): void
    {
        $reads = 0;
        $source = new PumpStream(static function (int $length) use (&$reads): string|false {
            return ++$reads === 1 ? 'remote bytes' : false;
        });
        $range = StreamWrapper::getResource(new LimitStream(new CachingStream($source), 3));
        $driver = Double::for(FilesystemOperator::class)->strict();
        $driver->expects('readStream')->with('file.txt')->returns($range);
        $proxy = $this->proxy(fn (): FilesystemAdapter => new FilesystemAdapter($driver, $this->adapter));
        $stream = $proxy->readStream('file.txt');

        try {
            $this->assertSame(0, $reads);
            $this->assertSame(1, $this->pools->get('filesystem:driver')->getBorrowedCount());
            $this->assertSame('rem', stream_get_contents($stream));
            $this->assertSame(1, $reads);
        } finally {
            fclose($stream);
        }

        $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());
    }

    public function testOperatorReadsPropagateFailuresAndReleaseTheWholeDriver(): void
    {
        $proxy = $this->proxy(fn (): FilesystemAdapter => $this->filesystem());
        $operator = $proxy->getOperator();
        $operator->write('file.txt', 'contents');
        $stream = $operator->readStream('file.txt');

        try {
            $this->assertSame('contents', stream_get_contents($stream));
            $this->assertSame(1, $this->pools->get('filesystem:driver')->getBorrowedCount());
        } finally {
            fclose($stream);
        }

        try {
            $operator->readStream('missing.txt');
            $this->fail('Expected a raw read failure even though the disk does not throw.');
        } catch (UnableToReadFile $exception) {
            $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());
        }
    }

    public function testBoundedReadStreamKeepsTheWholeDriverBorrowedUntilClose(): void
    {
        $this->driver->write('file.txt', '0123456789');
        $releaseCalls = 0;
        $proxy = $this->proxy(
            fn (): FilesystemAdapter => $this->filesystem(),
            function (object $filesystem) use (&$releaseCalls): void {
                ++$releaseCalls;
            },
        );

        $stream = $proxy->readStreamRange('file.txt', 3, 5);

        $this->assertIsResource($stream);
        $this->assertSame(1, $this->pools->get('filesystem:driver')->getBorrowedCount());
        $this->assertSame(0, $releaseCalls);
        $this->assertSame('345', stream_get_contents($stream));

        fclose($stream);

        $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());
        $this->assertSame(1, $releaseCalls);
    }

    public function testBorrowScopedAccessorsExposeOnlyTheCurrentDriverBorrow(): void
    {
        $proxy = $this->proxy(fn (): FilesystemAdapter => $this->filesystem());

        $driver = $proxy->withDriver(function (object $driver): object {
            $this->assertSame(1, $this->pools->get('filesystem:driver')->getBorrowedCount());

            return $driver;
        });
        $adapter = $proxy->withAdapter(fn (object $adapter): object => $adapter);

        $this->assertSame($this->driver, $driver);
        $this->assertSame($this->adapter, $adapter);
        $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('does not support [getClient] access');
        $proxy->withClient(static fn (object $client): object => $client);
    }

    #[DataProvider('rejectedInternalProvider')]
    public function testBorrowedInternalsCannotEscape(string $method): void
    {
        $proxy = $this->proxy(fn (): FilesystemAdapter => $this->filesystem());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Pooled disks do not expose borrowed internals.');

        $proxy->{$method}();
    }

    public static function rejectedInternalProvider(): array
    {
        return [
            'driver' => ['getDriver'],
            'adapter' => ['getAdapter'],
            'client' => ['getClient'],
        ];
    }

    public function testUnknownMethodsAreRejectedInsteadOfDynamicallyForwarded(): void
    {
        $proxy = $this->proxy(fn (): FilesystemAdapter => $this->filesystem());

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIsOrContains('an unmapped call could return a lazy result');

        $proxy->listContents('', true);
    }

    public function testContractOnlyFilesystemPoolsWhenCallbacksAreUnset(): void
    {
        $filesystem = Double::for(FilesystemContract::class)->strict();
        $filesystem->expects('exists')->with('file.txt')->returns(true);
        $proxy = $this->proxy(static fn (): FilesystemContract => $filesystem);

        $this->assertTrue($proxy->exists('file.txt'));
        $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());
        $this->assertSame(1, $this->pools->get('filesystem:driver')->getIdleCount());
    }

    public function testSupportsFlysystemReportsWhetherThePooledDriverIsAFilesystemAdapter(): void
    {
        $adapterProxy = $this->proxy(fn (): FilesystemAdapter => $this->filesystem());
        $this->assertTrue($adapterProxy->supportsFlysystem());
        $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());
        $this->assertSame(1, $this->pools->get('filesystem:driver')->getIdleCount());

        $this->pools->purgeAll();

        $contractProxy = $this->proxy(static fn (): FilesystemContract => Double::for(FilesystemContract::class)->strict());
        $this->assertFalse($contractProxy->supportsFlysystem());
        $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());

        $this->pools->purgeAll();

        $scopedProxy = $this->proxy(fn (): ScopedFilesystemProxy => new ScopedFilesystemProxy(
            $this->filesystem(),
            static fn (): string => 'tenant',
        ));
        $this->assertFalse($scopedProxy->supportsFlysystem());
        $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());
    }

    public function testSettingCallbacksOnAContractOnlyFilesystemFailsAndDiscardsIt(): void
    {
        $filesystem = Double::for(FilesystemContract::class)->strict();
        $proxy = $this->proxy(static fn (): FilesystemContract => $filesystem);
        $proxy->buildTemporaryUrlsUsing(static fn (): string => 'url');

        try {
            $proxy->exists('file.txt');
            $this->fail('Expected the callback capability check to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('cannot receive serve or temporary URL callbacks', $exception->getMessage());
            $this->assertStringContainsString($filesystem::class, $exception->getMessage());
        }

        $this->assertSame(0, $this->pools->get('filesystem:driver')->getManagedCount());
    }

    public function testResponseUsesShortBorrowsAndClosesTheStreamLease(): void
    {
        $this->driver->write('file.txt', '0123456789');
        $request = Request::create('/file.txt', 'GET', server: ['HTTP_RANGE' => 'bytes=2-4']);
        RequestContext::set($request);
        $releaseCalls = 0;
        $proxy = $this->proxy(
            fn (): FilesystemAdapter => $this->filesystem(),
            function (object $filesystem) use (&$releaseCalls): void {
                ++$releaseCalls;
            },
        );

        $result = $proxy->response('file.txt');

        $this->assertInstanceOf(IterableStreamedResponse::class, $result);
        $this->assertSame(206, $result->getStatusCode());
        $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());
        $this->assertSame(2, $releaseCalls);

        $content = '';
        $this->assertTrue($result->streamTo(
            static function (string $chunk) use (&$content): bool {
                $content .= $chunk;

                return true;
            }
        ));

        $this->assertSame('234', $content);
        $this->assertSame(0, $this->pools->get('filesystem:driver')->getBorrowedCount());
        $this->assertSame(3, $releaseCalls);
    }

    public function testConfigDefinitionAndInvalidationSurfaces(): void
    {
        $creations = 0;
        $proxy = $this->proxy(function () use (&$creations): FilesystemAdapter {
            ++$creations;

            return $this->filesystem();
        });

        $this->assertFalse($proxy->exists('missing.txt'));
        $this->assertSame(['driver' => 'custom'], $proxy->getConfig());
        $this->assertEquals($this->definition(), $proxy->getDefinition());
        $this->assertSame('filesystem:driver', $proxy->getPoolName());
        $this->assertTrue($proxy->invalidatePool());
        $this->assertFalse($proxy->invalidatePool());
        $this->assertFalse($proxy->exists('missing.txt'));
        $this->assertSame(2, $creations);
    }

    public function testReleaseCancellationSupersedesABorrowedAccessorFailure(): void
    {
        $operationFailure = new RuntimeException('operation failed');
        $releaseCancellation = new CanceledException('release canceled');
        $proxy = $this->proxy(
            fn (): FilesystemAdapter => $this->filesystem(),
            static function () use ($releaseCancellation): never {
                throw $releaseCancellation;
            },
        );

        try {
            $proxy->withDriver(static function () use ($operationFailure): never {
                throw $operationFailure;
            });
            $this->fail('Expected release cancellation to propagate.');
        } catch (Throwable $exception) {
            $this->assertSame($releaseCancellation, $exception);
        }

        $this->assertSame(0, $this->pools->get('filesystem:driver')->getManagedCount());
    }

    private function definition(): PoolDefinition
    {
        return new PoolDefinition(
            'filesystem:driver',
            'custom',
            'auto:driver',
            PoolOptions::fromArray([
                'max_lifetime' => null,
                'pool_idle_timeout' => null,
            ]),
        );
    }

    private function proxy(Closure $createCallback, ?Closure $releaseCallback = null): FilesystemPoolProxy
    {
        return new FilesystemPoolProxy(
            $this->definition(),
            $createCallback,
            $this->pools,
            ['driver' => 'custom'],
            $releaseCallback,
        );
    }

    private function filesystem(): FilesystemAdapter
    {
        return new FilesystemAdapter($this->driver, $this->adapter, ['root' => $this->tempDir]);
    }

    private function inspectableFilesystem(): InspectableFilesystemAdapter
    {
        return new InspectableFilesystemAdapter($this->driver, $this->adapter, ['root' => $this->tempDir]);
    }
}

class InspectableFilesystemAdapter extends FilesystemAdapter
{
    /**
     * Determine if a serve callback is currently configured.
     */
    public function hasServeCallback(): bool
    {
        return $this->serveCallback !== null;
    }
}
