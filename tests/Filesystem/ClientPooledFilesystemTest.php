<?php

declare(strict_types=1);

namespace Hypervel\Tests\Filesystem;

use BadMethodCallException;
use Closure;
use DateTimeImmutable;
use Hypervel\Container\Container;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Filesystem\Filesystem as FilesystemContract;
use Hypervel\Contracts\ObjectPool\Factory;
use Hypervel\Contracts\ObjectPool\InvalidatesPool;
use Hypervel\Contracts\ObjectPool\ObjectPool as ObjectPoolContract;
use Hypervel\Database\Pool\PoolManager as DatabasePoolManager;
use Hypervel\Filesystem\ClientPooledFilesystem;
use Hypervel\Filesystem\FilesystemAdapter;
use Hypervel\Filesystem\FilesystemManager;
use Hypervel\Http\IterableStreamedResponse;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Image\ImageException;
use Hypervel\ObjectPool\PoolDefinition;
use Hypervel\ObjectPool\PoolManager;
use Hypervel\ObjectPool\PoolOptions;
use Hypervel\Sentry\Features\Storage\SentryCloudFilesystem;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function basename;
use function dirname;
use function fclose;
use function fwrite;
use function gc_collect_cycles;
use function rewind;
use function stream_get_contents;

class ClientPooledFilesystemTest extends TestCase
{
    use VerifiesDoubles;

    private string $tempDir;

    private Filesystem $driver;

    private LocalFilesystemAdapter $adapter;

    private PoolManager $pools;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = ParallelTesting::tempDir('ClientPooledFilesystem');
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
    #[TestWith(['get'])]
    #[TestWith(['readStream'])]
    #[TestWith(['withDriver'])]
    public function testRemoteOperationsReleaseIdleDatabaseSessionsButPathFormattingDoesNot(string $operation): void
    {
        $this->driver->write('file.txt', 'contents');
        $clientCreations = 0;
        $stackCreations = 0;
        $disk = $this->disk($clientCreations, $stackCreations);
        DB::connection('filesystem_release')->selectOne('select 1');
        $pool = $this->app->make(DatabasePoolManager::class)->pool('filesystem_release');

        $this->assertSame($this->tempDir . '/file.txt', $disk->path('file.txt'));
        $this->assertSame(1, $pool->getBorrowedCount());

        $result = $operation === 'withDriver'
            ? $disk->withDriver(static fn (FilesystemOperator $driver): string => $driver->read('file.txt'))
            : $disk->{$operation}('file.txt');

        try {
            $this->assertSame(0, $pool->getBorrowedCount());
            $this->assertSame('contents', \is_resource($result) ? stream_get_contents($result) : $result);
        } finally {
            if (\is_resource($result)) {
                fclose($result);
            }
        }
    }

    public function testCrossDiskTransfersReleaseSharedClientBeforeWriting(): void
    {
        $definition = new PoolDefinition('filesystem:transfer', 'local-client', 'shared', PoolOptions::fromArray([
            'max_objects' => 1,
            'wait_timeout' => 0.02,
        ]));
        $makeDisk = fn (string $root): ClientPooledFilesystem => new ClientPooledFilesystem(
            $definition,
            static fn (): object => new stdClass,
            static function (object $client) use ($root): FilesystemAdapter {
                $adapter = new LocalFilesystemAdapter($root);

                return new FilesystemAdapter(new Filesystem($adapter), $adapter, ['root' => $root]);
            },
            $this->pools,
            ['root' => $root],
        );
        $source = $makeDisk($this->tempDir . '/source');
        $destination = $makeDisk($this->tempDir . '/destination');
        $source->put('file.txt', 'contents');

        $this->assertTrue($source->copyToDisk($destination, 'file.txt'));
        $this->assertSame('contents', $destination->get('file.txt'));
        $this->assertTrue($source->moveToDisk($destination, 'file.txt', 'moved.txt'));
        $this->assertSame('contents', $destination->get('moved.txt'));
        $this->assertFalse($source->exists('file.txt'));

        $source->put('file.txt', 'retained');
        $failedDestination = Double::for(FilesystemContract::class)->strict();
        $stream = null;
        $failedDestination->expects('writeStream')->with('file.txt', Argument::satisfies(is_resource(...)), [])->resolves(function (string $path, mixed $resource) use (&$stream): bool {
            $stream = $resource;
            $this->assertSame(0, $this->pools->get('filesystem:transfer')->getBorrowedCount());
            $this->assertSame('retained', stream_get_contents($resource));

            return false;
        });

        $this->assertFalse($source->moveToDisk($failedDestination, 'file.txt'));
        $this->assertSame('retained', $source->get('file.txt'));
        $this->assertFalse(\is_resource($stream));
        $this->assertSame(0, $this->pools->get('filesystem:transfer')->getBorrowedCount());
    }

    public function testReadThroughDisksReleaseSharedClientBorrowsBeforeCopyingAndProcessingListings(): void
    {
        $definition = new PoolDefinition('filesystem:shared-read-through', 'local-client', 'shared', PoolOptions::fromArray([
            'max_objects' => 1,
            'wait_timeout' => 0.02,
        ]));
        $makeDisk = fn (string $root): ClientPooledFilesystem => new ClientPooledFilesystem(
            $definition,
            static fn (): object => new stdClass,
            static function (object $client) use ($root): FilesystemAdapter {
                $adapter = new LocalFilesystemAdapter($root);

                return new FilesystemAdapter(new Filesystem($adapter), $adapter, ['root' => $root]);
            },
            $this->pools,
            ['root' => $root],
        );
        $primary = $makeDisk($this->tempDir . '/primary');
        $fallback = $makeDisk($this->tempDir . '/fallback');
        $manager = new FilesystemManager($this->app);
        $manager->set('read-primary', new SentryCloudFilesystem($primary, [], false, false));
        $manager->set('read-fallback', new SentryCloudFilesystem($fallback, [], false, false));
        $readThrough = $manager->build([
            'driver' => 'read-through',
            'primary' => 'read-primary',
            'fallback' => 'read-fallback',
        ]);
        $fallback->put('source.txt', 'contents');

        $this->assertTrue($readThrough->copy('source.txt', 'destination.txt'));
        $this->assertSame('contents', $primary->get('destination.txt'));
        $this->assertSame('contents', $fallback->get('source.txt'));
        $this->assertSame(0, $this->pools->get($definition->identity)->getBorrowedCount());

        foreach ($readThrough->getDriver()->listContents('', false) as $entry) {
            $this->assertSame(0, $this->pools->get($definition->identity)->getBorrowedCount());
            $this->assertSame('contents', $readThrough->get($entry->path()));
        }

        $stream = $readThrough->readStream('source.txt');

        try {
            $this->assertSame('contents', stream_get_contents($stream));
            $this->assertSame(0, $this->pools->get($definition->identity)->getBorrowedCount());
            $this->assertSame('contents', $primary->get('source.txt'));
        } finally {
            fclose($stream);
        }

        $fallback->put('unpromoted.txt', 'fallback contents');
        $uncopied = $manager->build([
            'driver' => 'read-through',
            'primary' => 'read-primary',
            'fallback' => 'read-fallback',
            'copy' => false,
        ]);
        $stream = $uncopied->readStream('unpromoted.txt');

        try {
            $this->assertSame('fallback contents', stream_get_contents($stream));
            $this->assertSame(1, $this->pools->get($definition->identity)->getBorrowedCount());
        } finally {
            fclose($stream);
        }

        $this->assertSame(0, $this->pools->get($definition->identity)->getBorrowedCount());
        $this->assertFalse($primary->exists('unpromoted.txt'));
    }

    public function testSynchronousOperationsBuildFreshStacksAroundOnePooledClient(): void
    {
        $clientCreations = 0;
        $stackCreations = 0;
        $disk = $this->disk($clientCreations, $stackCreations);

        $this->assertTrue($disk->put('file.txt', 'contents'));
        $this->assertTrue($disk->exists('file.txt'));
        $this->assertSame('contents', $disk->get('file.txt'));

        $this->assertSame(1, $clientCreations);
        $this->assertSame(3, $stackCreations);
        $this->assertSame(0, $this->pools->get('filesystem:test')->getBorrowedCount());
        $this->assertSame(1, $this->pools->get('filesystem:test')->getIdleCount());
    }

    public function testImageDefersAndBalancesItsClientBorrowUntilMaterialization(): void
    {
        $this->driver->write('image.bin', 'contents');
        $clientCreations = 0;
        $stackCreations = 0;
        $disk = $this->disk($clientCreations, $stackCreations);

        $image = $disk->image('image.bin');

        $this->assertSame(0, $clientCreations);
        $this->assertSame(0, $stackCreations);
        $this->assertSame('contents', $image->toBytes());
        $this->assertSame(1, $clientCreations);
        $this->assertSame(1, $stackCreations);
        $this->assertSame(0, $this->pools->get('filesystem:test')->getBorrowedCount());

        $this->assertSame('contents', $image->toBytes());
        $this->assertSame(1, $stackCreations);
    }

    public function testMissingImageReleasesItsClientBorrowAndReportsTheCallerPath(): void
    {
        $clientCreations = 0;
        $stackCreations = 0;
        $disk = $this->disk($clientCreations, $stackCreations);
        $image = $disk->image('missing.bin');

        try {
            $image->toBytes();
            $this->fail('Expected the missing image to be rejected.');
        } catch (ImageException $exception) {
            $this->assertSame('Unable to read image from path [missing.bin].', $exception->getMessage());
        }

        $this->assertSame(1, $clientCreations);
        $this->assertSame(1, $stackCreations);
        $this->assertSame(0, $this->pools->get('filesystem:test')->getBorrowedCount());
    }

    public function testSynchronousFlysystemMethodsAndConditionableUseTheProxyBoundary(): void
    {
        $clientCreations = 0;
        $stackCreations = 0;
        $disk = $this->disk($clientCreations, $stackCreations);

        $disk->write('raw.txt', 'raw contents');
        $this->assertTrue($disk->has('raw.txt'));
        $this->assertSame('raw contents', $disk->read('raw.txt'));
        $this->assertSame(12, $disk->fileSize('raw.txt'));
        $this->assertSame('public', $disk->visibility('raw.txt'));
        $disk->createDirectory('raw-directory');

        $this->assertTrue($this->driver->directoryExists('raw-directory'));
        $this->assertSame($disk, $disk->when(true, function (ClientPooledFilesystem $proxy): void {
            $this->assertSame($proxy, $proxy->unless(
                false,
                fn (ClientPooledFilesystem $candidate) => $this->assertSame($proxy, $candidate),
            ));
        }));
        $this->assertSame(1, $clientCreations);
        $this->assertSame(6, $stackCreations);
        $this->assertSame(0, $this->pools->get('filesystem:test')->getBorrowedCount());
    }

    public function testCallbacksAreStoredPerDiskAndAppliedToEveryFreshStack(): void
    {
        $clientCreations = 0;
        $stackCreations = 0;
        $disk = $this->disk($clientCreations, $stackCreations);
        $expiration = new DateTimeImmutable('+1 hour');
        $disk->buildTemporaryUrlsUsing(
            static fn (string $path): string => 'temporary://' . $path,
        );
        $disk->buildTemporaryUploadUrlsUsing(
            static fn (string $path): array => ['url' => 'upload://' . $path, 'headers' => []],
        );

        $this->assertSame('temporary://first.txt', $disk->temporaryUrl('first.txt', $expiration));
        $this->assertSame('temporary://second.txt', $disk->temporaryUrl('second.txt', $expiration));
        $this->assertSame(
            ['url' => 'upload://third.txt', 'headers' => []],
            $disk->temporaryUploadUrl('third.txt', $expiration),
        );
        $this->assertSame(3, $stackCreations);

        $disk->buildTemporaryUrlsUsing(null);
        $disk->buildTemporaryUploadUrlsUsing(null);

        $this->assertFalse($disk->providesTemporaryUrls());
        $this->assertFalse($disk->providesTemporaryUploadUrls());
    }

    public function testServeCallbackRunsWithoutBorrowingAClient(): void
    {
        $clientCreations = 0;
        $stackCreations = 0;
        $disk = $this->disk($clientCreations, $stackCreations);
        $expected = new Response('custom');
        $disk->serveUsing(function (Request $request, string $path, array $headers) use ($expected): Response {
            $this->assertSame('/download', $request->getPathInfo());
            $this->assertSame('file.txt', $path);
            $this->assertSame(['X-Test' => 'yes'], $headers);

            return $expected;
        });

        $result = $disk->serve(
            Request::create('/download'),
            'file.txt',
            headers: ['X-Test' => 'yes'],
        );

        $this->assertSame($expected, $result);
        $this->assertSame(0, $clientCreations);
        $this->assertSame(0, $stackCreations);
    }

    public function testBorrowScopedAccessorsExposeOnlyTheCurrentBorrow(): void
    {
        $clientCreations = 0;
        $stackCreations = 0;
        $disk = $this->disk($clientCreations, $stackCreations);

        $client = $disk->withClient(function (object $client): object {
            $this->assertSame(1, $this->pools->get('filesystem:test')->getBorrowedCount());

            return $client;
        });
        $driver = $disk->withDriver(fn (object $driver): object => $driver);
        $adapter = $disk->withAdapter(fn (object $adapter): object => $adapter);

        $this->assertInstanceOf(ClientPooledFilesystemClient::class, $client);
        $this->assertSame($this->driver, $driver);
        $this->assertSame($this->adapter, $adapter);
        $this->assertSame(1, $clientCreations);
        $this->assertSame(3, $stackCreations);
        $this->assertSame(0, $this->pools->get('filesystem:test')->getBorrowedCount());
    }

    #[DataProvider('rejectedInternalProvider')]
    public function testBorrowedInternalsCannotEscape(string $method): void
    {
        $clientCreations = 0;
        $stackCreations = 0;
        $disk = $this->disk($clientCreations, $stackCreations);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Pooled disks do not expose borrowed internals.');

        $disk->{$method}();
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
        $clientCreations = 0;
        $stackCreations = 0;
        $disk = $this->disk($clientCreations, $stackCreations);

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIsOrContains('an unmapped call could return a lazy result');

        $disk->listContents('', true);
    }

    public function testReadStreamKeepsTheClientBorrowedUntilTheStreamCloses(): void
    {
        $this->driver->write('file.txt', 'streamed');
        $clientCreations = 0;
        $stackCreations = 0;
        $releaseCalls = 0;
        $disk = $this->disk(
            $clientCreations,
            $stackCreations,
            function (object $client) use (&$releaseCalls): void {
                ++$releaseCalls;
            },
        );

        $stream = $disk->readStream('file.txt');
        $this->assertIsResource($stream);
        $this->assertSame(1, $this->pools->get('filesystem:test')->getBorrowedCount());
        $this->assertSame(0, $releaseCalls);
        $this->assertSame('streamed', stream_get_contents($stream));

        fclose($stream);

        $this->assertSame(0, $this->pools->get('filesystem:test')->getBorrowedCount());
        $this->assertSame(1, $releaseCalls);
    }

    public function testBufferedReadStreamReleasesTheClientBeforeConsumption(): void
    {
        $clientCreations = 0;
        $stackCreations = 0;
        $releaseCalls = 0;
        $buffer = fopen('php://temp', 'w+b');
        fwrite($buffer, 'buffered contents');
        rewind($buffer);

        $stack = Double::for(FilesystemAdapter::class)->strict();
        $stack->expects('readStream')->with('file.txt')->returns($buffer);
        $disk = $this->disk(
            $clientCreations,
            $stackCreations,
            static function (object $client) use (&$releaseCalls): void {
                ++$releaseCalls;
            },
            static fn (object $client): FilesystemAdapter => $stack,
        );

        try {
            $stream = $disk->readStream('file.txt');

            $this->assertSame(0, $this->pools->get('filesystem:test')->getBorrowedCount());
            $this->assertSame(1, $releaseCalls);
            $this->assertSame('buffered contents', stream_get_contents($stream));
        } finally {
            fclose($buffer);
        }
    }

    public function testNonResourceReadStreamResultReleasesImmediately(): void
    {
        $clientCreations = 0;
        $stackCreations = 0;
        $stack = Double::for(FilesystemAdapter::class)->strict();
        $stack->expects('readStream')->with('missing.txt')->returns(null);
        $disk = $this->disk(
            $clientCreations,
            $stackCreations,
            stackFactory: static fn (object $client): FilesystemAdapter => $stack,
        );

        $this->assertNull($disk->readStream('missing.txt'));
        $this->assertSame(0, $this->pools->get('filesystem:test')->getBorrowedCount());
        $this->assertSame(1, $this->pools->get('filesystem:test')->getIdleCount());
    }

    public function testInvalidStackFactoryResultDiscardsTheBorrowedClient(): void
    {
        $clientCreations = 0;
        $stackCreations = 0;
        $disk = $this->disk(
            $clientCreations,
            $stackCreations,
            stackFactory: static fn (object $client): object => new stdClass,
        );

        try {
            $disk->exists('file.txt');
            $this->fail('Expected an invalid stack to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('stack factories must return', $exception->getMessage());
        }

        $this->assertSame(0, $this->pools->get('filesystem:test')->getManagedCount());
        $this->assertSame(0, $this->pools->get('filesystem:test')->getBorrowedCount());
    }

    public function testDiscardFailureDoesNotMaskAStackFactoryFailure(): void
    {
        $container = Container::getInstance();
        $client = new ClientPooledFilesystemClient;
        $stackFailure = new RuntimeException('stack failed');
        $discardFailure = new RuntimeException('discard failed');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($discardFailure));
        $container->instance(ExceptionHandler::class, $handler);

        $pool = Double::for(ObjectPoolContract::class)->strict();
        $pool->expects('borrow')->returns($client);
        $pool->expects('discard')->with(Argument::same($client))->throws($discardFailure);
        $factory = Double::for(Factory::class)->strict();
        $factory->expects('getOrCreate')->returns($pool);
        $disk = new ClientPooledFilesystem(
            $this->definition(),
            static fn (): object => $client,
            static function () use ($stackFailure): never {
                throw $stackFailure;
            },
            $factory,
            ['driver' => 's3'],
        );

        try {
            $disk->exists('file.txt');
            $this->fail('Expected stack construction to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($stackFailure, $exception);
        }

        gc_collect_cycles();
    }

    public function testInvalidatePoolMakesTheNextOperationCreateAFreshClient(): void
    {
        $this->driver->write('file.txt', 'contents');
        $clientCreations = 0;
        $stackCreations = 0;
        $disk = $this->disk($clientCreations, $stackCreations);

        $this->assertInstanceOf(InvalidatesPool::class, $disk);
        $this->assertTrue($disk->exists('file.txt'));
        $this->assertTrue($disk->invalidatePool());
        $this->assertFalse($disk->invalidatePool());
        $this->assertTrue($disk->exists('file.txt'));

        $this->assertSame(2, $clientCreations);
        $this->assertSame('filesystem:test', $disk->getPoolName());
        $this->assertEquals($this->definition(), $disk->getDefinition());
        $this->assertSame(['driver' => 's3', 'nested' => ['value' => true]], $disk->getConfig());
    }

    public function testResponseUsesShortBorrowsAndReleasesTheStreamLease(): void
    {
        $this->driver->write('file.txt', '0123456789');
        $request = Request::create('/file.txt', 'GET', server: ['HTTP_RANGE' => 'bytes=4-6']);
        RequestContext::set($request);
        $clientCreations = 0;
        $stackCreations = 0;
        $releaseCalls = 0;
        $disk = $this->disk(
            $clientCreations,
            $stackCreations,
            function (object $client) use (&$releaseCalls): void {
                ++$releaseCalls;
            },
        );

        $result = $disk->response('file.txt');

        $this->assertInstanceOf(IterableStreamedResponse::class, $result);
        $this->assertSame(206, $result->getStatusCode());
        $this->assertSame(0, $this->pools->get('filesystem:test')->getBorrowedCount());
        $this->assertSame(1, $clientCreations);
        $this->assertSame(2, $stackCreations);
        $this->assertSame(2, $releaseCalls);

        $content = '';
        $this->assertTrue($result->streamTo(
            static function (string $chunk) use (&$content): bool {
                $content .= $chunk;

                return true;
            }
        ));

        $this->assertSame('456', $content);
        $this->assertSame(0, $this->pools->get('filesystem:test')->getBorrowedCount());
        $this->assertSame(1, $clientCreations);
        $this->assertSame(3, $stackCreations);
        $this->assertSame(3, $releaseCalls);
    }

    public function testOperationExceptionStaysPrimaryWhenReleaseCallbackAlsoThrows(): void
    {
        $container = Container::getInstance();
        $operationFailure = new RuntimeException('operation failed');
        $releaseFailure = new RuntimeException('release failed');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($releaseFailure));
        $container->instance(ExceptionHandler::class, $handler);
        $clientCreations = 0;
        $stackCreations = 0;
        $stack = Double::for(FilesystemAdapter::class)->strict();
        $stack->expects('get')->with('file.txt')->throws($operationFailure);
        $disk = $this->disk(
            $clientCreations,
            $stackCreations,
            static function (object $client) use ($releaseFailure): never {
                throw $releaseFailure;
            },
            static fn (object $client): FilesystemAdapter => $stack,
        );

        try {
            $disk->get('file.txt');
            $this->fail('Expected the operation failure to propagate.');
        } catch (Throwable $exception) {
            $this->assertSame($operationFailure, $exception);
        }

        $this->assertSame(0, $this->pools->get('filesystem:test')->getManagedCount());
    }

    public function testReleaseCancellationSupersedesAnOperationFailure(): void
    {
        $operationFailure = new RuntimeException('operation failed');
        $releaseCancellation = new CanceledException('release canceled');
        $clientCreations = 0;
        $stackCreations = 0;
        $stack = Double::for(FilesystemAdapter::class)->strict();
        $stack->expects('get')->with('file.txt')->throws($operationFailure);
        $disk = $this->disk(
            $clientCreations,
            $stackCreations,
            static function () use ($releaseCancellation): never {
                throw $releaseCancellation;
            },
            static fn (): FilesystemAdapter => $stack,
        );

        try {
            $disk->get('file.txt');
            $this->fail('Expected release cancellation to propagate.');
        } catch (Throwable $exception) {
            $this->assertSame($releaseCancellation, $exception);
        }

        $this->assertSame(0, $this->pools->get('filesystem:test')->getManagedCount());
    }

    private function definition(): PoolDefinition
    {
        return new PoolDefinition(
            'filesystem:test',
            's3',
            'auto:test',
            PoolOptions::fromArray([
                'max_lifetime' => null,
                'pool_idle_timeout' => null,
            ]),
        );
    }

    private function disk(
        int &$clientCreations,
        int &$stackCreations,
        ?Closure $releaseCallback = null,
        ?Closure $stackFactory = null,
    ): ClientPooledFilesystem {
        return new ClientPooledFilesystem(
            $this->definition(),
            function () use (&$clientCreations): object {
                ++$clientCreations;

                return new ClientPooledFilesystemClient;
            },
            function (object $client) use (&$stackCreations, $stackFactory): mixed {
                ++$stackCreations;

                return $stackFactory !== null
                    ? $stackFactory($client)
                    : new FilesystemAdapter($this->driver, $this->adapter, ['root' => $this->tempDir]);
            },
            $this->pools,
            ['driver' => 's3', 'nested' => ['value' => true]],
            $releaseCallback,
        );
    }
}

class ClientPooledFilesystemClient
{
}
