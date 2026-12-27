<?php

declare(strict_types=1);

namespace Hypervel\Tests\Filesystem;

use BadMethodCallException;
use DateTimeImmutable;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Filesystem\Cloud;
use Hypervel\Contracts\Filesystem\Filesystem as FilesystemContract;
use Hypervel\Filesystem\FilesystemAdapter;
use Hypervel\Filesystem\ScopedCloudFilesystemProxy;
use Hypervel\Filesystem\ScopedFilesystemProxy;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Http\UploadedFile;
use Hypervel\Image\ImageException;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use League\Flysystem\CorruptedPathDetected;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\PathTraversalDetected;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use TypeError;

use function basename;
use function dirname;
use function fclose;
use function file_put_contents;
use function fwrite;
use function Hypervel\Coroutine\parallel;
use function is_resource;
use function method_exists;
use function rewind;
use function usleep;

class ScopedFilesystemProxyTest extends TestCase
{
    use VerifiesDoubles;

    private string $tempDir;

    private FilesystemAdapter $disk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = ParallelTesting::tempDir('ScopedFilesystemProxy');
        $filesystem = new Filesystem(new LocalFilesystemAdapter(dirname($this->tempDir)));
        $filesystem->deleteDirectory(basename($this->tempDir));
        $adapter = new LocalFilesystemAdapter($this->tempDir);
        $this->disk = new FilesystemAdapter(new Filesystem($adapter), $adapter, ['root' => $this->tempDir]);
    }

    protected function tearDown(): void
    {
        $filesystem = new Filesystem(new LocalFilesystemAdapter(dirname($this->tempDir)));
        $filesystem->deleteDirectory(basename($this->tempDir));

        parent::tearDown();
    }

    #[TestWith(['copyToDisk', false, null])]
    #[TestWith(['copyToDisk', false, 'copy.txt'])]
    #[TestWith(['copyToDisk', true, 'copy.txt'])]
    #[TestWith(['moveToDisk', false, null])]
    #[TestWith(['moveToDisk', false, 'copy.txt'])]
    #[TestWith(['moveToDisk', true, 'copy.txt'])]
    public function testTransfersUseContractMethodsAndResolveSourceOnce(string $method, bool $sameDisk, ?string $to): void
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'contents');
        rewind($stream);
        $source = Double::for(FilesystemContract::class)->strict();
        $source->expects('readStream')->with('tenant/file.txt')->returns($stream);
        $destination = $sameDisk ? $source : Double::for(FilesystemContract::class)->strict();
        $destination->expects('writeStream')
            ->with(($sameDisk ? 'tenant/' : '') . ($to ?? 'file.txt'), $stream, ['visibility' => 'public'])->returns(true);

        if ($method === 'moveToDisk') {
            $source->expects('delete')->with('tenant/file.txt')->returns(true);
        }

        $diskCalls = $prefixCalls = 0;
        $proxy = new ScopedFilesystemProxy(
            function () use ($source, &$diskCalls): FilesystemContract {
                ++$diskCalls;

                return $source;
            },
            function () use (&$prefixCalls): string {
                ++$prefixCalls;

                return 'tenant';
            },
        );

        $this->assertTrue($proxy->{$method}($sameDisk ? $proxy : $destination, 'file.txt', $to, 'public'));
        $this->assertSame(1, $diskCalls);
        $this->assertSame(1, $prefixCalls);
        $this->assertFalse(is_resource($stream));
    }

    #[TestWith(['copyToDisk', null, false])]
    #[TestWith(['moveToDisk', null, false])]
    #[TestWith(['copyToDisk', './file.txt', false])]
    #[TestWith(['moveToDisk', 'dir/../file.txt', false])]
    #[TestWith(['moveToDisk', 'tenant/file.txt', true])]
    public function testTransfersRejectSameScopedDiskAndPath(string $method, ?string $to, bool $innerDestination): void
    {
        $proxy = new ScopedFilesystemProxy($this->disk, static fn (): string => 'tenant');
        $proxy->put('file.txt', 'contents');

        try {
            $proxy->{$method}($innerDestination ? $this->disk : $proxy, 'file.txt', $to);
            $this->fail('Expected a same-path transfer to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Cannot copy a file to the same disk and path.', $exception->getMessage());
        }

        $this->assertSame('contents', $proxy->get('file.txt'));
    }

    #[DataProvider('mappedMethodProvider')]
    public function testEveryMappedMethodPrefixesExactlyOnce(
        string $method,
        array $arguments,
        array $innerArguments,
        mixed $innerResult,
        mixed $expectedResult,
    ): void {
        $inner = $this->expectInnerCall($method, $innerArguments, $innerResult);
        $prefixCalls = 0;
        $proxy = new ScopedFilesystemProxy($inner, function () use (&$prefixCalls): string {
            ++$prefixCalls;

            return 'tenant';
        });

        $result = $proxy->{$method}(...$arguments);

        $this->assertSame($expectedResult, $result);
        $this->assertSame(1, $prefixCalls);
    }

    #[DataProvider('mappedMethodProvider')]
    public function testEveryMappedMethodResolvesTheDiskExactlyOnce(
        string $method,
        array $arguments,
        array $innerArguments,
        mixed $innerResult,
        mixed $expectedResult,
    ): void {
        $inner = $this->expectInnerCall($method, $innerArguments, $innerResult);
        $diskCalls = 0;
        $proxy = new ScopedFilesystemProxy(
            function () use ($inner, &$diskCalls): FilesystemContract {
                ++$diskCalls;

                return $inner;
            },
            static fn (): string => 'tenant',
        );

        $result = $proxy->{$method}(...$arguments);

        $this->assertSame($expectedResult, $result);
        $this->assertSame(1, $diskCalls);
    }

    public static function mappedMethodProvider(): array
    {
        $request = Request::create('/file.txt');
        $response = new Response('response');
        $streamedResponse = new StreamedResponse;
        $expiration = new DateTimeImmutable('+1 hour');

        return [
            'path' => ['path', ['file.txt'], ['tenant/file.txt'], '/root/tenant/file.txt', '/root/tenant/file.txt'],
            'has' => ['has', ['file.txt'], ['tenant/file.txt'], true, true],
            'read' => ['read', ['file.txt'], ['tenant/file.txt'], 'contents', 'contents'],
            'fileSize' => ['fileSize', ['file.txt'], ['tenant/file.txt'], 8, 8],
            'visibility' => ['visibility', ['file.txt'], ['tenant/file.txt'], 'private', 'private'],
            'write' => ['write', ['file.txt', 'contents', ['visibility' => 'private']], ['tenant/file.txt', 'contents', ['visibility' => 'private']], null, null],
            'createDirectory' => ['createDirectory', ['dir', ['visibility' => 'private']], ['tenant/dir', ['visibility' => 'private']], null, null],
            'exists' => ['exists', ['file.txt'], ['tenant/file.txt'], true, true],
            'missing' => ['missing', ['file.txt'], ['tenant/file.txt'], false, false],
            'fileExists' => ['fileExists', ['file.txt'], ['tenant/file.txt'], true, true],
            'fileMissing' => ['fileMissing', ['file.txt'], ['tenant/file.txt'], false, false],
            'directoryExists' => ['directoryExists', ['dir'], ['tenant/dir'], true, true],
            'directoryMissing' => ['directoryMissing', ['dir'], ['tenant/dir'], false, false],
            'get' => ['get', ['file.txt'], ['tenant/file.txt'], 'contents', 'contents'],
            'json' => ['json', ['file.json', JSON_THROW_ON_ERROR], ['tenant/file.json', JSON_THROW_ON_ERROR], ['ok' => true], ['ok' => true]],
            'json scalar' => ['json', ['value.json'], ['tenant/value.json', 0], 'value', 'value'],
            'response' => ['response', ['file.txt', 'name.txt', ['X-Test' => 'yes'], 'attachment'], ['tenant/file.txt', 'name.txt', ['X-Test' => 'yes'], 'attachment'], $streamedResponse, $streamedResponse],
            'serve' => ['serve', [$request, 'file.txt', 'name.txt', ['X-Test' => 'yes']], [Argument::same($request), 'tenant/file.txt', 'name.txt', ['X-Test' => 'yes']], $response, $response],
            'download' => ['download', ['file.txt', 'name.txt', ['X-Test' => 'yes']], ['tenant/file.txt', 'name.txt', ['X-Test' => 'yes']], $streamedResponse, $streamedResponse],
            'put boolean' => ['put', ['file.txt', 'contents', ['visibility' => 'private']], ['tenant/file.txt', 'contents', ['visibility' => 'private']], true, true],
            'put stored path' => ['put', ['file.txt', 'contents'], ['tenant/file.txt', 'contents', []], 'tenant/stored.txt', 'stored.txt'],
            'getVisibility' => ['getVisibility', ['file.txt'], ['tenant/file.txt'], 'private', 'private'],
            'setVisibility' => ['setVisibility', ['file.txt', 'public'], ['tenant/file.txt', 'public'], true, true],
            'prepend' => ['prepend', ['file.txt', 'before', '|'], ['tenant/file.txt', 'before', '|'], true, true],
            'append' => ['append', ['file.txt', 'after', '|'], ['tenant/file.txt', 'after', '|'], true, true],
            'delete string' => ['delete', ['file.txt'], ['tenant/file.txt'], true, true],
            'delete array' => ['delete', [['a.txt', 'b.txt']], [['tenant/a.txt', 'tenant/b.txt']], true, true],
            'copy' => ['copy', ['from.txt', 'to.txt'], ['tenant/from.txt', 'tenant/to.txt'], true, true],
            'move' => ['move', ['from.txt', 'to.txt'], ['tenant/from.txt', 'tenant/to.txt'], true, true],
            'size' => ['size', ['file.txt'], ['tenant/file.txt'], 10, 10],
            'checksum' => ['checksum', ['file.txt', ['algo' => 'sha256']], ['tenant/file.txt', ['algo' => 'sha256']], 'hash', 'hash'],
            'mimeType' => ['mimeType', ['file.txt'], ['tenant/file.txt'], 'text/plain', 'text/plain'],
            'lastModified' => ['lastModified', ['file.txt'], ['tenant/file.txt'], 123, 123],
            'readStreamRange' => ['readStreamRange', ['file.txt', 2, 4], ['tenant/file.txt', 2, 4], null, null],
            'temporaryUrl' => ['temporaryUrl', ['file.txt', $expiration, ['option' => true]], ['tenant/file.txt', Argument::same($expiration), ['option' => true]], 'https://temporary', 'https://temporary'],
            'temporaryUploadUrl' => ['temporaryUploadUrl', ['file.txt', $expiration, ['option' => true]], ['tenant/file.txt', Argument::same($expiration), ['option' => true]], ['url' => 'https://upload'], ['url' => 'https://upload']],
            'files at root' => ['files', [], ['tenant', false], ['tenant/a.txt', 'tenant/dir/b.txt'], ['a.txt', 'dir/b.txt']],
            'files recursive' => ['files', ['dir', true], ['tenant/dir', true], ['tenant/dir/a.txt'], ['dir/a.txt']],
            'allFiles' => ['allFiles', ['dir'], ['tenant/dir'], ['tenant/dir/a.txt'], ['dir/a.txt']],
            'directories at root' => ['directories', [], ['tenant', false], ['tenant/dir'], ['dir']],
            'directories recursive' => ['directories', ['dir', true], ['tenant/dir', true], ['tenant/dir/nested'], ['dir/nested']],
            'allDirectories' => ['allDirectories', ['dir'], ['tenant/dir'], ['tenant/dir/nested'], ['dir/nested']],
            'makeDirectory' => ['makeDirectory', ['dir'], ['tenant/dir'], true, true],
            'deleteDirectory' => ['deleteDirectory', ['dir'], ['tenant/dir'], true, true],
        ];
    }

    /**
     * Expect the mapped call on its declared adapter or Flysystem boundary.
     */
    private function expectInnerCall(string $method, array $arguments, mixed $result): FilesystemAdapter
    {
        if (method_exists(FilesystemAdapter::class, $method)) {
            $inner = $target = Double::for(FilesystemAdapter::class)->strict();
        } else {
            $target = Double::for(FilesystemOperator::class)->strict();
            $inner = new FilesystemAdapter($target, $this->disk->getAdapter());
        }

        $expectation = $target->expects($method)->with(...$arguments);

        if ($result !== null) {
            $expectation->returns($result);
        }

        return $inner;
    }

    public function testFlysystemMethodsAndConditionableUseTheScopedBoundary(): void
    {
        $prefixCalls = 0;
        $proxy = new ScopedFilesystemProxy($this->disk, function () use (&$prefixCalls): string {
            ++$prefixCalls;

            return 'tenant';
        });

        $this->assertSame($proxy, $proxy->when(true, function (ScopedFilesystemProxy $filesystem): ScopedFilesystemProxy {
            $filesystem->write('raw.txt', 'contents', ['visibility' => 'private']);

            return $filesystem;
        }));
        $this->assertTrue($proxy->has('raw.txt'));
        $this->assertSame('contents', $proxy->read('raw.txt'));
        $this->assertSame(8, $proxy->fileSize('raw.txt'));
        $this->assertSame('private', $proxy->visibility('raw.txt'));
        $proxy->createDirectory('raw-directory');
        $this->assertSame($proxy, $proxy->unless(false, function (ScopedFilesystemProxy $filesystem): ScopedFilesystemProxy {
            $this->assertSame('contents', $filesystem->read('raw.txt'));

            return $filesystem;
        }));

        $this->assertSame(7, $prefixCalls);
        $this->assertSame('contents', $this->disk->read('tenant/raw.txt'));
        $this->assertTrue($this->disk->directoryExists('tenant/raw-directory'));
        $this->assertFalse($this->disk->exists('raw.txt'));
    }

    public function testReadAndWriteStreamsAreMappedWithoutConsumingDeferredResults(): void
    {
        $inner = Double::for(FilesystemAdapter::class)->strict();
        $readStream = fopen('php://temp', 'r+');
        $writeStream = fopen('php://temp', 'r+');
        $this->assertIsResource($readStream);
        $this->assertIsResource($writeStream);
        $inner->expects('readStream')->with('tenant/read.txt')->returns($readStream);
        $inner->expects('writeStream')->with('tenant/write.txt', $writeStream, ['visibility' => 'private'])->returns(true);
        $prefixCalls = 0;
        $proxy = new ScopedFilesystemProxy($inner, function () use (&$prefixCalls): string {
            ++$prefixCalls;

            return 'tenant';
        });

        $this->assertSame($readStream, $proxy->readStream('read.txt'));
        $this->assertSame(1, $prefixCalls);
        $this->assertTrue($proxy->writeStream('write.txt', $writeStream, ['visibility' => 'private']));
        $this->assertSame(2, $prefixCalls);

        fclose($readStream);
        fclose($writeStream);
    }

    public function testPutFileOverloadsPrefixAndStripReturnedPaths(): void
    {
        $path = $this->tempDir . '/upload.txt';
        file_put_contents($path, 'upload');
        $upload = new UploadedFile($path, 'upload.txt', test: true);
        $inner = Double::for(FilesystemAdapter::class)->strict();
        $inner->expects('putFile')
            ->with('tenant', Argument::same($upload), [])
            ->returns('tenant/generated.txt');
        $inner->expects('putFileAs')
            ->with('tenant/named.txt', Argument::same($upload), '', [])
            ->returns('tenant/named.txt');
        $prefixCalls = 0;
        $proxy = new ScopedFilesystemProxy($inner, function () use (&$prefixCalls): string {
            ++$prefixCalls;

            return 'tenant';
        });

        $this->assertSame('generated.txt', $proxy->putFile($upload));
        $this->assertSame(1, $prefixCalls);
        $this->assertSame('named.txt', $proxy->putFileAs($upload, 'named.txt'));
        $this->assertSame(2, $prefixCalls);
    }

    public function testPutFileAsRejectsFinalTargetEscapeBeforeWriting(): void
    {
        $path = $this->tempDir . '/upload.txt';
        file_put_contents($path, 'upload');
        $upload = new UploadedFile($path, 'upload.txt', test: true);
        $proxy = new ScopedFilesystemProxy($this->disk, static fn (): string => 'tenant');

        try {
            $proxy->putFileAs('dir', $upload, '../../evil.txt');
            $this->fail('Expected the final upload target to reject traversal.');
        } catch (PathTraversalDetected) {
            $this->assertFalse($this->disk->exists('evil.txt'));
        }

        $this->assertSame('safe.txt', $proxy->putFileAs('dir', $upload, '../safe.txt'));
        $this->assertTrue($this->disk->exists('tenant/safe.txt'));
    }

    public function testImageCapturesTheNormalizedPrefixAndResolvedDiskBeforeLazyReading(): void
    {
        $readCalls = 0;
        $first = Double::for(FilesystemContract::class)->strict();
        $first->expects('get')
            ->with('tenants/first/photo.jpg')
            ->resolves(function () use (&$readCalls): string {
                ++$readCalls;

                return 'first image';
            });
        $second = Double::for(FilesystemContract::class)->strict();
        $second->expects('get')->never();
        $currentDisk = $first;
        $currentPrefix = 'tenants/first/images/..';
        $diskCalls = 0;
        $prefixCalls = 0;
        $proxy = new ScopedFilesystemProxy(
            function () use (&$currentDisk, &$diskCalls): FilesystemContract {
                ++$diskCalls;

                return $currentDisk;
            },
            function () use (&$currentPrefix, &$prefixCalls): string {
                ++$prefixCalls;

                return $currentPrefix;
            },
        );

        $image = $proxy->image('photo.jpg');

        $this->assertSame(1, $prefixCalls);
        $this->assertSame(1, $diskCalls);
        $this->assertSame(0, $readCalls);

        $currentDisk = $second;
        $currentPrefix = 'tenants/second';

        $this->assertSame('first image', $image->toBytes());
        $this->assertSame(1, $prefixCalls);
        $this->assertSame(1, $diskCalls);
        $this->assertSame(1, $readCalls);
    }

    public function testImageFailsClosedForAnEmptyPrefixAtCreation(): void
    {
        $proxy = new ScopedFilesystemProxy($this->disk, static fn (): string => '');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('returned an empty prefix');

        $proxy->image('photo.jpg');
    }

    public function testImageHonorsExplicitRootPassthrough(): void
    {
        $this->disk->put('photo.jpg', 'root image');
        $proxy = new ScopedFilesystemProxy($this->disk, static fn (): string => '.', true);

        $image = $proxy->image('photo.jpg');

        $this->assertSame('root image', $image->toBytes());
    }

    public function testMissingImageReportsOnlyTheCallerPath(): void
    {
        $inner = Double::for(FilesystemContract::class)->strict();
        $inner->expects('get')->with('secret-tenant/missing.jpg')->returns(null);
        $proxy = new ScopedFilesystemProxy($inner, static fn (): string => 'secret-tenant');
        $image = $proxy->image('missing.jpg');

        try {
            $image->toBytes();
            $this->fail('Expected the missing image read to fail.');
        } catch (ImageException $exception) {
            $this->assertSame(
                'Unable to read image from path [missing.jpg].',
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString('secret-tenant', $exception->getMessage());
        }
    }

    public function testNoPathMethodsDoNotResolveThePrefix(): void
    {
        $inner = Double::for(FilesystemAdapter::class)->strict();
        $inner->expects('providesTemporaryUrls')->returns(true);
        $inner->expects('providesTemporaryUploadUrls')->returns(false);
        $inner->expects('getConfig')->returns(['driver' => 'local']);
        $proxy = new ScopedFilesystemProxy(
            $inner,
            static fn (): never => throw new RuntimeException('prefix must not be resolved'),
        );

        $this->assertTrue($proxy->providesTemporaryUrls());
        $this->assertFalse($proxy->providesTemporaryUploadUrls());
        $this->assertSame(['driver' => 'local'], $proxy->getConfig());
    }

    public function testNoPathMethodsResolveTheDiskOncePerCallWithoutResolvingThePrefix(): void
    {
        $inner = Double::for(FilesystemAdapter::class)->strict();
        $inner->expects('providesTemporaryUrls')->returns(true);
        $inner->expects('providesTemporaryUploadUrls')->returns(false);
        $inner->expects('getConfig')->returns(['driver' => 'local']);
        $diskCalls = 0;
        $proxy = new ScopedFilesystemProxy(
            function () use ($inner, &$diskCalls): FilesystemContract {
                ++$diskCalls;

                return $inner;
            },
            static fn (): never => throw new RuntimeException('prefix must not be resolved'),
        );

        $this->assertTrue($proxy->providesTemporaryUrls());
        $this->assertFalse($proxy->providesTemporaryUploadUrls());
        $this->assertSame(['driver' => 'local'], $proxy->getConfig());
        $this->assertSame(3, $diskCalls);
    }

    public function testEveryAssertionMapsPathsAndReturnsTheScopedProxy(): void
    {
        $inner = Double::for(FilesystemAdapter::class)->strict();
        $inner->expects('assertExists')->with(['tenant/a.txt', 'tenant/b.txt'], 'content');
        $inner->expects('assertMissing')->with(['tenant/c.txt', 'tenant/d.txt']);
        $inner->expects('assertCount')->with('tenant/dir', 2, true);
        $inner->expects('assertDirectoryEmpty')->with('tenant/empty');
        $inner->expects('assertDirectoryEmpty')->with('tenant');
        $prefixCalls = 0;
        $proxy = new ScopedFilesystemProxy($inner, function () use (&$prefixCalls): string {
            ++$prefixCalls;

            return 'tenant';
        });

        $this->assertSame($proxy, $proxy->assertExists(['a.txt', 'b.txt'], 'content'));
        $this->assertSame($proxy, $proxy->assertMissing(['c.txt', 'd.txt']));
        $this->assertSame($proxy, $proxy->assertCount('dir', 2, true));
        $this->assertSame($proxy, $proxy->assertDirectoryEmpty('empty'));
        $this->assertSame($proxy, $proxy->assertEmpty());
        $this->assertSame(5, $prefixCalls);
    }

    #[DataProvider('emptyPrefixProvider')]
    public function testNormalizedEmptyPrefixesFailClosed(string $prefix): void
    {
        $proxy = new ScopedFilesystemProxy($this->disk, static fn (): string => $prefix);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('returned an empty prefix');

        $proxy->exists('file.txt');
    }

    public static function emptyPrefixProvider(): array
    {
        return [
            'empty' => [''],
            'current directory' => ['.'],
            'resolved traversal' => ['tenant/..'],
        ];
    }

    public function testRootPassthroughMustBeExplicit(): void
    {
        $this->disk->put('file.txt', 'contents');
        $proxy = new ScopedFilesystemProxy($this->disk, static fn (): string => '.', true);

        $this->assertSame('contents', $proxy->get('file.txt'));
    }

    #[DataProvider('traversalProvider')]
    public function testTraversalAndCorruptedPathsAreRejected(string $path, string $exception): void
    {
        $proxy = new ScopedFilesystemProxy($this->disk, static fn (): string => 'tenant');

        $this->expectException($exception);

        $proxy->exists($path);
    }

    public static function traversalProvider(): array
    {
        return [
            'parent traversal' => ['../secret', PathTraversalDetected::class],
            'backslash traversal' => ['..\secret', PathTraversalDetected::class],
            'nul' => ["file\0.txt", CorruptedPathDetected::class],
            'control character' => ["file\x1F.txt", CorruptedPathDetected::class],
        ];
    }

    public function testPrefixTraversalIsRejected(): void
    {
        $proxy = new ScopedFilesystemProxy($this->disk, static fn (): string => '../tenant');

        $this->expectException(PathTraversalDetected::class);

        $proxy->exists('file.txt');
    }

    public function testInternalTraversalNormalizesWhilePercentEncodingRemainsLiteral(): void
    {
        $inner = Double::for(FilesystemAdapter::class)->strict();
        $inner->expects('exists')->with('tenant/b.txt')->returns(true);
        $inner->expects('exists')->with('tenant/%2e%2e%2fsecret')->returns(true);
        $proxy = new ScopedFilesystemProxy($inner, static fn (): string => 'tenant');

        $this->assertTrue($proxy->exists('a/../b.txt'));
        $this->assertTrue($proxy->exists('%2e%2e%2fsecret'));
    }

    #[DataProvider('foreignReturnedPathProvider')]
    public function testReturnedPathsOutsideTheNormalizedPrefixFailClosed(string $returned): void
    {
        $inner = Double::for(FilesystemAdapter::class)->strict();
        $inner->expects('files')->with('tenant', false)->returns([$returned]);
        $proxy = new ScopedFilesystemProxy($inner, static fn (): string => 'tenant');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('outside the resolved prefix');

        $proxy->files();
    }

    public static function foreignReturnedPathProvider(): array
    {
        return [
            'foreign path' => ['outside/file.txt'],
            'normalized escape' => ['tenant/../outside'],
        ];
    }

    public function testPrefixIsResolvedPerOperationAndIsolatedAcrossCoroutines(): void
    {
        $proxy = new ScopedFilesystemProxy(
            $this->disk,
            static fn (): string => CoroutineContext::get('filesystem.scope'),
        );

        parallel([
            function () use ($proxy): void {
                CoroutineContext::set('filesystem.scope', 'first');
                usleep(5000);
                $proxy->put('file.txt', 'first');
            },
            function () use ($proxy): void {
                CoroutineContext::set('filesystem.scope', 'second');
                usleep(5000);
                $proxy->put('file.txt', 'second');
            },
        ]);

        $this->assertSame('first', $this->disk->get('first/file.txt'));
        $this->assertSame('second', $this->disk->get('second/file.txt'));
    }

    public function testDiskIsResolvedPerOperation(): void
    {
        $first = Double::for(FilesystemContract::class)->strict();
        $first->expects('get')->with('tenant/file.txt')->returns('first');
        $second = Double::for(FilesystemContract::class)->strict();
        $second->expects('get')->with('tenant/file.txt')->returns('second');
        $current = $first;
        $diskCalls = 0;
        $proxy = new ScopedFilesystemProxy(
            function () use (&$current, &$diskCalls): FilesystemContract {
                ++$diskCalls;

                return $current;
            },
            static fn (): string => 'tenant',
        );

        $this->assertSame('first', $proxy->get('file.txt'));
        $current = $second;
        $this->assertSame('second', $proxy->get('file.txt'));
        $this->assertSame(2, $diskCalls);
    }

    public function testDiskResolverIsIsolatedAcrossCoroutines(): void
    {
        $firstAdapter = new LocalFilesystemAdapter($this->tempDir . '/first-disk');
        $first = new FilesystemAdapter(
            new Filesystem($firstAdapter),
            $firstAdapter,
            ['root' => $this->tempDir . '/first-disk'],
        );
        $secondAdapter = new LocalFilesystemAdapter($this->tempDir . '/second-disk');
        $second = new FilesystemAdapter(
            new Filesystem($secondAdapter),
            $secondAdapter,
            ['root' => $this->tempDir . '/second-disk'],
        );
        $proxy = new ScopedFilesystemProxy(
            static fn (): FilesystemContract => match (CoroutineContext::get('filesystem.disk')) {
                'first' => $first,
                'second' => $second,
            },
            static fn (): string => 'tenant',
        );

        parallel([
            function () use ($proxy): void {
                CoroutineContext::set('filesystem.disk', 'first');
                usleep(5000);
                $proxy->put('file.txt', 'first');
            },
            function () use ($proxy): void {
                CoroutineContext::set('filesystem.disk', 'second');
                usleep(5000);
                $proxy->put('file.txt', 'second');
            },
        ]);

        $this->assertSame('first', $first->get('tenant/file.txt'));
        $this->assertSame('second', $second->get('tenant/file.txt'));
    }

    public function testWrongResolverReturnTypeFailsNaturally(): void
    {
        $proxy = new ScopedFilesystemProxy($this->disk, static fn (): array => []);

        $this->expectException(TypeError::class);

        $proxy->exists('file.txt');
    }

    public function testWrongDiskResolverReturnTypeFailsNaturally(): void
    {
        $proxy = new ScopedFilesystemProxy(
            static fn (): array => [],
            static fn (): string => 'tenant',
        );

        $this->expectException(TypeError::class);

        $proxy->exists('file.txt');
    }

    #[DataProvider('rejectedMethodProvider')]
    public function testInternalsAndSharedStateMutatorsAreRejected(string $method): void
    {
        $proxy = new ScopedFilesystemProxy($this->disk, static fn (): string => 'tenant');

        $this->expectException(RuntimeException::class);
        $proxy->{$method}(null);
    }

    public static function rejectedMethodProvider(): array
    {
        return [
            'driver' => ['getDriver'],
            'adapter' => ['getAdapter'],
            'client' => ['getClient'],
            'serve callback' => ['serveUsing'],
            'temporary URL callback' => ['buildTemporaryUrlsUsing'],
            'temporary upload callback' => ['buildTemporaryUploadUrlsUsing'],
        ];
    }

    public function testUnknownMethodsAndUnsupportedInnerCapabilitiesAreRejected(): void
    {
        $proxy = new ScopedFilesystemProxy($this->disk, static fn (): string => 'tenant');

        try {
            $proxy->listContents('');
            $this->fail('Expected the unknown method to be rejected.');
        } catch (BadMethodCallException $exception) {
            $this->assertStringContainsString('unmapped calls could bypass', $exception->getMessage());
        }

        $inner = Double::for(FilesystemContract::class)->strict();
        $proxy = new ScopedFilesystemProxy($inner, static fn (): string => 'tenant');

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIsOrContains('does not support [temporaryUrl]');
        $proxy->temporaryUrl('file.txt', new DateTimeImmutable('+5 minutes'));
    }

    public function testDiskResolverCannotExposeInternalsOrUnknownMethods(): void
    {
        $diskCalls = 0;
        $proxy = new ScopedFilesystemProxy(
            function () use (&$diskCalls): FilesystemContract {
                ++$diskCalls;

                return $this->disk;
            },
            static fn (): string => 'tenant',
        );

        try {
            $proxy->getDriver();
            $this->fail('Expected inner driver access to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('unscoped internals', $exception->getMessage());
        }

        try {
            $proxy->listContents('');
            $this->fail('Expected the unknown method to be rejected.');
        } catch (BadMethodCallException $exception) {
            $this->assertStringContainsString('unmapped calls could bypass', $exception->getMessage());
        }

        $this->assertSame(0, $diskCalls);
    }

    public function testResolvedDiskWithoutMappedCapabilityIsRejected(): void
    {
        $inner = Double::for(FilesystemContract::class)->strict();
        $proxy = new ScopedFilesystemProxy(
            static fn (): FilesystemContract => $inner,
            static fn (): string => 'tenant',
        );

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIsOrContains('does not support [temporaryUrl]');

        $proxy->temporaryUrl('file.txt', new DateTimeImmutable('+5 minutes'));
    }

    public function testCloudVariantMapsUrlAndResolvesPrefixOnce(): void
    {
        $inner = Double::for(Cloud::class)->strict();
        $inner->expects('url')->with('tenant/file.txt')->returns('https://example.test/file.txt');
        $prefixCalls = 0;
        $proxy = new ScopedCloudFilesystemProxy($inner, function () use (&$prefixCalls): string {
            ++$prefixCalls;

            return 'tenant';
        });

        $this->assertSame('https://example.test/file.txt', $proxy->url('file.txt'));
        $this->assertSame(1, $prefixCalls);
    }

    public function testCloudVariantResolvesTheDiskOnce(): void
    {
        $inner = Double::for(Cloud::class)->strict();
        $inner->expects('url')->with('tenant/file.txt')->returns('https://example.test/file.txt');
        $diskCalls = 0;
        $proxy = new ScopedCloudFilesystemProxy(
            function () use ($inner, &$diskCalls): Cloud {
                ++$diskCalls;

                return $inner;
            },
            static fn (): string => 'tenant',
        );

        $this->assertSame('https://example.test/file.txt', $proxy->url('file.txt'));
        $this->assertSame(1, $diskCalls);
    }

    public function testCloudVariantInheritsLazyImageScoping(): void
    {
        $readCalls = 0;
        $inner = Double::for(Cloud::class)->strict();
        $inner->expects('get')
            ->with('tenant/photo.jpg')
            ->resolves(function () use (&$readCalls): string {
                ++$readCalls;

                return 'cloud image';
            });
        $proxy = new ScopedCloudFilesystemProxy($inner, static fn (): string => 'tenant');

        $image = $proxy->image('photo.jpg');

        $this->assertSame(0, $readCalls);
        $this->assertSame('cloud image', $image->toBytes());
        $this->assertSame(1, $readCalls);
    }

    public function testCloudVariantRejectsANonCloudResolvedDisk(): void
    {
        $inner = Double::for(FilesystemContract::class)->strict();
        $proxy = new ScopedCloudFilesystemProxy(
            static fn (): FilesystemContract => $inner,
            static fn (): string => 'tenant',
        );

        $this->expectException(TypeError::class);

        $proxy->url('file.txt');
    }
}
