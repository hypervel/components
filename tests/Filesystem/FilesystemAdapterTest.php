<?php

declare(strict_types=1);

namespace Hypervel\Tests\Filesystem;

use DateTimeInterface;
use GuzzleHttp\Handler\InflateBodyStream;
use GuzzleHttp\Psr7\CachingStream;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Stream;
use Hypervel\Container\Container;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Filesystem\Factory as FilesystemFactory;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Filesystem\FilesystemAdapter;
use Hypervel\Filesystem\FilesystemManager;
use Hypervel\Filesystem\LocalFilesystemAdapter as HypervelLocalFilesystemAdapter;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Exceptions\Handler;
use Hypervel\Http\IterableStreamedResponse;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Http\StreamWrapper;
use Hypervel\Http\UploadedFile;
use Hypervel\Image\Image;
use Hypervel\Image\ImageException;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Json;
use Hypervel\Support\Testing\Fakes\ExceptionHandlerFake;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use JsonException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter as FlysystemAdapter;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Ftp\FtpAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\PathTraversalDetected;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToProvideChecksum;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\ExpectationFailedException;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Swoole\Runtime;
use Throwable;

use function basename;
use function dirname;
use function file_put_contents;
use function fwrite;
use function get_class;
use function implode;
use function is_resource;
use function is_writable;
use function json_encode;
use function rewind;
use function str_contains;
use function str_repeat;
use function stream_get_contents;
use function stream_get_meta_data;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function tmpfile;

class FilesystemAdapterTest extends TestCase
{
    use VerifiesDoubles;

    private $tempDir;

    private $filesystem;

    private $adapter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = ParallelTesting::tempDir('FilesystemAdapter');
        $filesystem = new Filesystem(new LocalFilesystemAdapter(dirname($this->tempDir)));
        $filesystem->deleteDirectory(basename($this->tempDir));
        $this->filesystem = new Filesystem(
            $this->adapter = new LocalFilesystemAdapter($this->tempDir)
        );
    }

    protected function tearDown(): void
    {
        if (Coroutine::inCoroutine()) {
            Runtime::enableCoroutine(0);
        }

        $filesystem = new Filesystem(
            new LocalFilesystemAdapter(dirname($this->tempDir))
        );
        $filesystem->deleteDirectory(basename($this->tempDir));

        unset($this->tempDir, $this->filesystem, $this->adapter);

        parent::tearDown();
    }

    public function testResponse(): void
    {
        $this->setRequestContext();

        $this->filesystem->write('file.txt', 'Hello World');
        $files = new FilesystemAdapter($this->filesystem, $this->adapter);
        $response = $files->response('file.txt');

        $this->assertInstanceOf(IterableStreamedResponse::class, $response);
        $this->assertSame('text/plain', $response->headers->get('Content-Type'));
        $this->assertSame('inline; filename=file.txt', $response->headers->get('Content-Disposition'));
        $this->assertSame('Hello World', $this->streamedContent($response));
    }

    public function testMimeTypeIsNotCalledAlreadyProvidedToResponse(): void
    {
        $this->setRequestContext();

        $this->filesystem->write('file.txt', 'Hello World');

        $files = Double::for(new FilesystemAdapter($this->filesystem, $this->adapter))->passthru();
        $files->expects('mimeType')->never();

        $files->response('file.txt', null, [
            'Content-Type' => 'text/x-custom',
        ]);
    }

    public function testSizeIsNotCalledAlreadyProvidedToResponse(): void
    {
        $this->setRequestContext();

        $this->filesystem->write('file.txt', 'Hello World');

        $files = Double::for(new FilesystemAdapter($this->filesystem, $this->adapter))->passthru();
        $files->expects('size')->never();

        $files->response('file.txt', null, [
            'Content-Length' => 11,
        ]);
    }

    public function testIntegerHeaderValuesAreNormalizedToString(): void
    {
        $this->setRequestContext();

        $this->filesystem->write('file.txt', 'Hello World');
        $files = new FilesystemAdapter($this->filesystem, $this->adapter);
        $response = $files->response('file.txt', null, [
            'X-Custom-Count' => 42,
        ]);

        $this->assertSame('42', $response->headers->get('X-Custom-Count'));
    }

    public function testFallbackNameCalledAlreadyProvidedToResponse(): void
    {
        $this->setRequestContext();

        $this->filesystem->write('file.txt', 'Hello World');
        $files = new FilesystemAdapter($this->filesystem, $this->adapter);
        $response = $files->response('file.txt', null, [
            'Content-Disposition' => 'attachment',
        ]);

        $this->assertSame('attachment', $response->headers->get('Content-Disposition'));
    }

    public function testResponseStreamsTheRequestedRangeFromALocalDisk(): void
    {
        $request = Request::create('/file.txt', 'GET', server: ['HTTP_RANGE' => 'bytes=3-5']);
        RequestContext::set($request);
        $this->filesystem->write('file.txt', '0123456789');
        $files = new FilesystemAdapter($this->filesystem, $this->adapter);

        $result = $files->response('file.txt');

        $this->assertInstanceOf(IterableStreamedResponse::class, $result);
        $this->assertSame(206, $result->getStatusCode());
        $this->assertSame('bytes 3-5/10', $result->headers->get('Content-Range'));
        $this->assertSame('345', $this->streamedContent($result));
    }

    public function testServeUsesTheSuppliedRequestForRangeHandling(): void
    {
        RequestContext::set(Request::create('/file.txt', 'GET'));
        $request = Request::create('/file.txt', 'GET', server: ['HTTP_RANGE' => 'bytes=6-8']);
        $this->filesystem->write('file.txt', '0123456789');
        $files = new FilesystemAdapter($this->filesystem, $this->adapter);

        $result = $files->serve($request, 'file.txt');

        $this->assertInstanceOf(IterableStreamedResponse::class, $result);
        $this->assertSame(206, $result->getStatusCode());
        $this->assertSame('bytes 6-8/10', $result->headers->get('Content-Range'));
        $this->assertSame('678', $this->streamedContent($result));
    }

    public function testDownload(): void
    {
        $this->setRequestContext();

        $this->filesystem->write('file.txt', 'Hello World');
        $files = new FilesystemAdapter($this->filesystem, $this->adapter);
        $response = $files->download('file.txt', 'hello.txt');
        $this->assertInstanceOf(IterableStreamedResponse::class, $response);
        $this->assertSame('attachment; filename=hello.txt', $response->headers->get('Content-Disposition'));
    }

    public function testDownloadNonAsciiFilename(): void
    {
        $this->setRequestContext();

        $this->filesystem->write('file.txt', 'Hello World');
        $files = new FilesystemAdapter($this->filesystem, $this->adapter);
        $response = $files->download('file.txt', 'привет.txt');
        $this->assertInstanceOf(IterableStreamedResponse::class, $response);
        $this->assertSame("attachment; filename=privet.txt; filename*=utf-8''%D0%BF%D1%80%D0%B8%D0%B2%D0%B5%D1%82.txt", $response->headers->get('Content-Disposition'));
    }

    public function testDownloadNonAsciiEmptyFilename(): void
    {
        $this->setRequestContext();

        $this->filesystem->write('привет.txt', 'Hello World');
        $files = new FilesystemAdapter($this->filesystem, $this->adapter);
        $response = $files->download('привет.txt');
        $this->assertInstanceOf(IterableStreamedResponse::class, $response);
        $this->assertSame('attachment; filename=privet.txt; filename*=utf-8\'\'%D0%BF%D1%80%D0%B8%D0%B2%D0%B5%D1%82.txt', $response->headers->get('Content-Disposition'));
    }

    public function testDownloadPercentInFilename(): void
    {
        $this->setRequestContext();

        $this->filesystem->write('Hello%World.txt', 'Hello World');
        $files = new FilesystemAdapter($this->filesystem, $this->adapter);
        $response = $files->download('Hello%World.txt', 'Hello%World.txt');
        $this->assertInstanceOf(IterableStreamedResponse::class, $response);
        $this->assertSame('attachment; filename=HelloWorld.txt; filename*=utf-8\'\'Hello%25World.txt', $response->headers->get('Content-Disposition'));
    }

    public function testDownloadFilenameWithoutAsciiEquivalent(): void
    {
        $this->setRequestContext();

        $this->filesystem->write('file.txt', 'Hello World');
        $files = new FilesystemAdapter($this->filesystem, $this->adapter);
        $response = $files->download('file.txt', '請求書');

        $this->assertInstanceOf(IterableStreamedResponse::class, $response);
        $this->assertSame('attachment; filename=___; filename*=utf-8\'\'%E8%AB%8B%E6%B1%82%E6%9B%B8', $response->headers->get('Content-Disposition'));
    }

    public function testExists(): void
    {
        $this->filesystem->write('file.txt', 'Hello World');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $this->assertTrue($filesystemAdapter->exists('file.txt'));
        $this->assertTrue($filesystemAdapter->fileExists('file.txt'));
    }

    public function testMissing(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $this->assertTrue($filesystemAdapter->missing('file.txt'));
        $this->assertTrue($filesystemAdapter->fileMissing('file.txt'));
    }

    public function testDirectoryExists(): void
    {
        $this->filesystem->write('/foo/bar/file.txt', 'Hello World');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $this->assertTrue($filesystemAdapter->directoryExists('/foo/bar'));
    }

    public function testDirectoryMissing(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $this->assertTrue($filesystemAdapter->directoryMissing('/foo/bar'));
    }

    public function testPath(): void
    {
        $this->filesystem->write('file.txt', 'Hello World');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter, [
            'root' => $this->tempDir . DIRECTORY_SEPARATOR,
        ]);
        $this->assertEquals($this->tempDir . DIRECTORY_SEPARATOR . 'file.txt', $filesystemAdapter->path('file.txt'));
    }

    #[TestWith(['../../../.env'])]
    #[TestWith(['..\..\..\.env'])]
    #[TestWith(['/../../../.env'])]
    #[TestWith(['..'])]
    #[TestWith(['foo/../../../.env'])]
    public function testPathRejectsTraversalOutsideOfTheRoot(string $path): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter, [
            'root' => $this->tempDir . DIRECTORY_SEPARATOR,
        ]);

        $this->expectException(PathTraversalDetected::class);

        $filesystemAdapter->path($path);
    }

    public function testPathRejectsTraversalOutsideOfThePrefix(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter, [
            'root' => $this->tempDir . DIRECTORY_SEPARATOR,
            'prefix' => 'scoped',
        ]);

        $this->assertSame(
            $this->tempDir . DIRECTORY_SEPARATOR . 'scoped' . DIRECTORY_SEPARATOR . 'file.txt',
            $filesystemAdapter->path('file.txt')
        );

        $this->expectException(PathTraversalDetected::class);

        $filesystemAdapter->path('../file.txt');
    }

    public function testPathResolvesRelativeSegmentsTheSameWayTheDriverDoes(): void
    {
        $this->filesystem->write('foo/bar.txt', 'Hello World');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter, [
            'root' => $this->tempDir . DIRECTORY_SEPARATOR,
        ]);

        $expected = $this->tempDir . DIRECTORY_SEPARATOR . 'foo/bar.txt';

        $this->assertSame($expected, $filesystemAdapter->path('foo/bar.txt'));
        $this->assertSame($expected, $filesystemAdapter->path('/foo/bar.txt'));
        $this->assertSame($expected, $filesystemAdapter->path('foo/./bar.txt'));
        $this->assertSame($expected, $filesystemAdapter->path('foo/baz/../bar.txt'));

        $this->assertSame('Hello World', $filesystemAdapter->get('foo/baz/../bar.txt'));
        $this->assertSame('Hello World', file_get_contents($filesystemAdapter->path('foo/baz/../bar.txt')));
    }

    public function testGet(): void
    {
        $this->filesystem->write('file.txt', 'Hello World');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $this->assertSame('Hello World', $filesystemAdapter->get('file.txt'));
    }

    public function testGetFileNotFound(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $this->assertNull($filesystemAdapter->get('file.txt'));
    }

    public function testJsonReturnsDecodedJsonData(): void
    {
        $this->filesystem->write('file.json', '{"foo": "bar"}');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $this->assertSame(['foo' => 'bar'], $filesystemAdapter->json('file.json'));
    }

    public function testJsonReturnsNullIfJsonDataIsInvalid(): void
    {
        $this->filesystem->write('file.json', '{"foo":');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $this->assertNull($filesystemAdapter->json('file.json'));
    }

    public function testJsonReturnsNullIfFileIsMissing(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $this->assertNull($filesystemAdapter->json('missing.json'));
    }

    public function testJsonReadsTheMaximumSupportedNestingDepth(): void
    {
        $value = 'leaf';

        for ($index = 0; $index < Json::MAXIMUM_NESTING_DEPTH; ++$index) {
            $value = ['value' => $value];
        }

        $this->filesystem->write('file.json', Json::encode($value));

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $this->assertSame($value, $filesystemAdapter->json('file.json'));
    }

    public function testJsonRejectsOneLevelOverTheMaximumNestingDepth(): void
    {
        $value = 'leaf';

        for ($index = 0; $index <= Json::MAXIMUM_NESTING_DEPTH; ++$index) {
            $value = ['value' => $value];
        }

        $this->filesystem->write(
            'file.json',
            json_encode($value, JSON_THROW_ON_ERROR, Json::MAXIMUM_NESTING_DEPTH + 1)
        );

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $this->assertNull($filesystemAdapter->json('file.json'));
    }

    public function testJsonSupportsThrowingDecodeFlags(): void
    {
        $this->filesystem->write('file.json', '{"foo":');

        $this->expectException(JsonException::class);

        (new FilesystemAdapter($this->filesystem, $this->adapter))->json('file.json', JSON_THROW_ON_ERROR);
    }

    public function testJsonReturnsDecodedScalarData(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        foreach ([
            'boolean.json' => ['true', true],
            'float.json' => ['1.5', 1.5],
            'integer.json' => ['42', 42],
            'null.json' => ['null', null],
            'string.json' => ['"value"', 'value'],
        ] as $path => [$json, $expected]) {
            $this->filesystem->write($path, $json);

            $this->assertSame($expected, $filesystemAdapter->json($path));
        }
    }

    public function testImage(): void
    {
        $file = UploadedFile::fake()->image('photo.jpg', 100, 100);
        $this->filesystem->write('photo.jpg', file_get_contents($file->getRealPath()));
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $image = $filesystemAdapter->image('photo.jpg');

        $this->assertInstanceOf(Image::class, $image);
        $this->assertSame([100, 100], $image->dimensions());
    }

    public function testMissingImageFailsLazilyWithCallerPath(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $image = $filesystemAdapter->image('missing.jpg');

        $this->expectException(ImageException::class);
        $this->expectExceptionMessageIsOrContains('Unable to read image from path [missing.jpg].');

        $image->toBytes();
    }

    public function testMimeTypeNotDetected(): void
    {
        $this->filesystem->write('unknown.mime-type', '');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $this->assertFalse($filesystemAdapter->mimeType('unknown.mime-type'));
    }

    public function testPut(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $filesystemAdapter->put('file.txt', 'Something inside');
        $this->assertStringEqualsFile($this->tempDir . '/file.txt', 'Something inside');
    }

    public function testPrepend(): void
    {
        file_put_contents($this->tempDir . '/file.txt', 'World');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $filesystemAdapter->prepend('file.txt', 'Hello ');
        $this->assertStringEqualsFile($this->tempDir . '/file.txt', 'Hello ' . PHP_EOL . 'World');
    }

    public function testPrependDoesNotOverwriteAnUnreadableExistingFile(): void
    {
        $driver = Double::for(FilesystemOperator::class)->strict();
        $driver->expects('fileExists')->with('file.txt')->returns(true);
        $driver->expects('read')->with('file.txt')->throws(UnableToReadFile::fromLocation('file.txt'));
        $driver->expects('write')->never();
        $filesystemAdapter = new FilesystemAdapter($driver, $this->adapter);

        $this->assertFalse($filesystemAdapter->prepend('file.txt', 'Hello '));
    }

    public function testAppend(): void
    {
        file_put_contents($this->tempDir . '/file.txt', 'Hello ');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $filesystemAdapter->append('file.txt', 'Moon');
        $this->assertStringEqualsFile($this->tempDir . '/file.txt', 'Hello ' . PHP_EOL . 'Moon');
    }

    public function testAppendDoesNotOverwriteAnUnreadableExistingFile(): void
    {
        $driver = Double::for(FilesystemOperator::class)->strict();
        $driver->expects('fileExists')->with('file.txt')->returns(true);
        $driver->expects('read')->with('file.txt')->throws(UnableToReadFile::fromLocation('file.txt'));
        $driver->expects('write')->never();
        $filesystemAdapter = new FilesystemAdapter($driver, $this->adapter);

        $this->assertFalse($filesystemAdapter->append('file.txt', 'Moon'));
    }

    public function testDelete(): void
    {
        file_put_contents($this->tempDir . '/file.txt', 'Hello World');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $this->assertTrue($filesystemAdapter->delete('file.txt'));
        $this->assertFileDoesNotExist($this->tempDir . '/file.txt');
    }

    public function testDeleteReturnsTrueWhenFileNotFound(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $this->assertTrue($filesystemAdapter->delete('file.txt'));
    }

    public function testCopy(): void
    {
        $data = '33232';
        mkdir($this->tempDir . '/foo');
        file_put_contents($this->tempDir . '/foo/foo.txt', $data);

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $filesystemAdapter->copy('/foo/foo.txt', '/foo/foo2.txt');

        $this->assertFileExists($this->tempDir . '/foo/foo.txt');
        $this->assertEquals($data, file_get_contents($this->tempDir . '/foo/foo.txt'));

        $this->assertFileExists($this->tempDir . '/foo/foo2.txt');
        $this->assertEquals($data, file_get_contents($this->tempDir . '/foo/foo2.txt'));
    }

    public function testMove(): void
    {
        $data = '33232';
        mkdir($this->tempDir . '/foo');
        file_put_contents($this->tempDir . '/foo/foo.txt', $data);

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $filesystemAdapter->move('/foo/foo.txt', '/foo/foo2.txt');

        $this->assertFileDoesNotExist($this->tempDir . '/foo/foo.txt');

        $this->assertFileExists($this->tempDir . '/foo/foo2.txt');
        $this->assertEquals($data, file_get_contents($this->tempDir . '/foo/foo2.txt'));
    }

    public function testCopyToDisk(): void
    {
        $this->filesystem->write('file.txt', 'Hello World');

        $backupFilesystem = new Filesystem($backupAdapter = new LocalFilesystemAdapter($this->tempDir . '/backup'));

        $filesystemFactory = Double::for(FilesystemFactory::class)->strict();
        $filesystemFactory->expects('disk')->returns(new FilesystemAdapter($backupFilesystem, $backupAdapter));

        Container::getInstance()->instance(FilesystemFactory::class, $filesystemFactory);

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $filesystemAdapter->copyToDisk('backup', 'file.txt');

        $this->assertFileExists($this->tempDir . '/file.txt');
        $this->assertFileExists($this->tempDir . '/backup/file.txt');
    }

    public function testMoveToDisk(): void
    {
        $this->filesystem->write('file.txt', 'Hello World');

        $backupFilesystem = new Filesystem($backupAdapter = new LocalFilesystemAdapter($this->tempDir . '/backup'));

        $filesystemFactory = Double::for(FilesystemFactory::class)->strict();
        $filesystemFactory->expects('disk')->returns(new FilesystemAdapter($backupFilesystem, $backupAdapter));

        Container::getInstance()->instance(FilesystemFactory::class, $filesystemFactory);

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $filesystemAdapter->moveToDisk('backup', 'file.txt', 'copy.txt');

        $this->assertFileDoesNotExist($this->tempDir . '/file.txt');
        $this->assertFileExists($this->tempDir . '/backup/copy.txt');
    }

    public function testCopyToDiskRejectsSameDiskAndPath(): void
    {
        $this->filesystem->write('file.txt', 'Hello World');

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $filesystemFactory = Double::for(FilesystemFactory::class)->strict();
        $filesystemFactory->expects('disk')->returns($filesystemAdapter);

        Container::getInstance()->instance(FilesystemFactory::class, $filesystemFactory);

        $this->expectException(InvalidArgumentException::class);

        $filesystemAdapter->copyToDisk('local', 'file.txt');
    }

    public function testCopyToDiskWithFilesystem(): void
    {
        $this->filesystem->write('file.txt', 'Hello World');

        $backupFilesystem = new Filesystem($backupAdapter = new LocalFilesystemAdapter($this->tempDir . '/backup'));

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $filesystemAdapter->copyToDisk(new FilesystemAdapter($backupFilesystem, $backupAdapter), 'file.txt');

        $this->assertFileExists($this->tempDir . '/file.txt');
        $this->assertFileExists($this->tempDir . '/backup/file.txt');
    }

    public function testMoveToDiskWithFilesystem(): void
    {
        $this->filesystem->write('file.txt', 'Hello World');

        $backupFilesystem = new Filesystem($backupAdapter = new LocalFilesystemAdapter($this->tempDir . '/backup'));

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $filesystemAdapter->moveToDisk(new FilesystemAdapter($backupFilesystem, $backupAdapter), 'file.txt', 'copy.txt');

        $this->assertFileDoesNotExist($this->tempDir . '/file.txt');
        $this->assertFileExists($this->tempDir . '/backup/copy.txt');
    }

    #[TestWith(['copyToDisk', null])]
    #[TestWith(['copyToDisk', './file.txt'])]
    #[TestWith(['moveToDisk', 'dir/../file.txt'])]
    public function testCopyToDiskWithFilesystemRejectsSameDiskAndPath(string $method, ?string $to): void
    {
        $this->filesystem->write('file.txt', 'Hello World');

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        try {
            $filesystemAdapter->{$method}($filesystemAdapter, 'file.txt', $to);
            $this->fail('Expected a same-path transfer to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Cannot copy a file to the same disk and path.', $exception->getMessage());
        }

        $this->assertSame('Hello World', $filesystemAdapter->get('file.txt'));
    }

    public function testCopyToDiskWithOptions(): void
    {
        $this->filesystem->write('file.txt', 'Hello World');

        $backupFilesystem = new Filesystem($backupAdapter = new LocalFilesystemAdapter($this->tempDir . '/backup'));
        $destination = Double::for(FilesystemAdapter::class)->passthru(new FilesystemAdapter($backupFilesystem, $backupAdapter));

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $this->assertTrue($filesystemAdapter->copyToDisk($destination, 'file.txt', 'copy.txt', [
            'visibility' => 'public',
            'CacheControl' => 'max-age=31536000',
        ]));
        $this->assertTrue($filesystemAdapter->copyToDisk($destination, 'file.txt', options: 'private'));

        $destination->received('writeStream')->with('copy.txt', Argument::any(), [
            'visibility' => 'public',
            'CacheControl' => 'max-age=31536000',
        ]);
        $destination->received('writeStream')->with('file.txt', Argument::any(), [
            'visibility' => 'private',
        ]);

        $this->assertFileExists($this->tempDir . '/file.txt');
        $this->assertStringEqualsFile($this->tempDir . '/backup/copy.txt', 'Hello World');
        $this->assertStringEqualsFile($this->tempDir . '/backup/file.txt', 'Hello World');
    }

    public function testMoveToDiskWithOptions(): void
    {
        $this->filesystem->write('first.txt', 'First');
        $this->filesystem->write('second.txt', 'Second');

        $backupFilesystem = new Filesystem($backupAdapter = new LocalFilesystemAdapter($this->tempDir . '/backup'));
        $destination = Double::for(FilesystemAdapter::class)->passthru(new FilesystemAdapter($backupFilesystem, $backupAdapter));

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $this->assertTrue($filesystemAdapter->moveToDisk($destination, 'first.txt', 'moved.txt', [
            'visibility' => 'public',
            'CacheControl' => 'max-age=31536000',
        ]));
        $this->assertTrue($filesystemAdapter->moveToDisk($destination, 'second.txt', options: 'public'));

        $destination->received('writeStream')->with('moved.txt', Argument::any(), [
            'visibility' => 'public',
            'CacheControl' => 'max-age=31536000',
        ]);
        $destination->received('writeStream')->with('second.txt', Argument::any(), [
            'visibility' => 'public',
        ]);

        $this->assertFileDoesNotExist($this->tempDir . '/first.txt');
        $this->assertFileDoesNotExist($this->tempDir . '/second.txt');
        $this->assertStringEqualsFile($this->tempDir . '/backup/moved.txt', 'First');
        $this->assertStringEqualsFile($this->tempDir . '/backup/second.txt', 'Second');
    }

    public function testCopyToDiskAndMoveToDiskSetVisibility(): void
    {
        $this->filesystem->write('first.txt', 'First', ['visibility' => 'public']);
        $this->filesystem->write('second.txt', 'Second', ['visibility' => 'public']);

        $backupFilesystem = new Filesystem(
            $backupAdapter = new LocalFilesystemAdapter($this->tempDir . '/backup'),
            ['visibility' => 'public']
        );
        $destination = new FilesystemAdapter($backupFilesystem, $backupAdapter);

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $filesystemAdapter->copyToDisk($destination, 'first.txt', 'copied.txt', 'private');
        $filesystemAdapter->moveToDisk($destination, 'second.txt', 'moved.txt', ['visibility' => 'private']);

        $this->assertSame('private', $destination->getVisibility('copied.txt'));
        $this->assertSame('private', $destination->getVisibility('moved.txt'));
    }

    public function testStream(): void
    {
        $this->filesystem->write('file.txt', $original_content = 'Hello World');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $readStream = $filesystemAdapter->readStream('file.txt');
        $filesystemAdapter->writeStream('copy.txt', $readStream);
        $this->assertEquals($original_content, $filesystemAdapter->get('copy.txt'));
    }

    public function testStreamBetweenFilesystems(): void
    {
        $secondFilesystem = new Filesystem(new LocalFilesystemAdapter($this->tempDir . '/second'));
        $this->filesystem->write('file.txt', $original_content = 'Hello World');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $secondFilesystemAdapter = new FilesystemAdapter($secondFilesystem, $this->adapter);
        $readStream = $filesystemAdapter->readStream('file.txt');
        $secondFilesystemAdapter->writeStream('copy.txt', $readStream);
        $this->assertEquals($original_content, $secondFilesystemAdapter->get('copy.txt'));
    }

    public function testStreamToExistingFileOverwrites(): void
    {
        $this->filesystem->write('file.txt', 'Hello World');
        $this->filesystem->write('existing.txt', 'Dear Kate');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $readStream = $filesystemAdapter->readStream('file.txt');
        $filesystemAdapter->writeStream('existing.txt', $readStream);
        $this->assertSame('Hello World', $filesystemAdapter->read('existing.txt'));
    }

    public function testReadStreamNonExistentFileReturnsNull(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $this->assertNull($filesystemAdapter->readStream('nonexistent.txt'));
    }

    public function testReadStreamRangeBoundsASeekableStream(): void
    {
        $this->filesystem->write('file.txt', '0123456789');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $stream = $filesystemAdapter->readStreamRange('file.txt', 3, 5);

        $this->assertIsResource($stream);
        $this->assertSame('345', stream_get_contents($stream));
        fclose($stream);
    }

    public function testReadStreamRangeBoundsRangesBeginningAtZeroAndSingleBytes(): void
    {
        $this->filesystem->write('file.txt', '0123456789');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        foreach ([[0, 2, '012'], [4, 4, '4']] as [$start, $end, $expected]) {
            $stream = $filesystemAdapter->readStreamRange('file.txt', $start, $end);

            $this->assertIsResource($stream);
            $this->assertSame($expected, stream_get_contents($stream));
            fclose($stream);
        }
    }

    public function testReadStreamRangeResolvesSuffixAgainstFileSize(): void
    {
        $this->filesystem->write('file.txt', '0123456789');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $stream = $filesystemAdapter->readStreamRange('file.txt', null, 3);

        $this->assertIsResource($stream);
        $this->assertSame('789', stream_get_contents($stream));
        fclose($stream);
    }

    public function testReadStreamRangeAllowsASuffixLargerThanTheFile(): void
    {
        $this->filesystem->write('file.txt', '0123456789');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $stream = $filesystemAdapter->readStreamRange('file.txt', null, 20);

        $this->assertIsResource($stream);
        $this->assertSame('0123456789', stream_get_contents($stream));
        fclose($stream);
    }

    public function testReadStreamRangeLeavesOpenEndedRangesUnbounded(): void
    {
        $this->filesystem->write('file.txt', '0123456789');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $stream = $filesystemAdapter->readStreamRange('file.txt', 3, null);

        $this->assertIsResource($stream);
        $this->assertSame('3456789', stream_get_contents($stream));
        fclose($stream);
    }

    public function testReadStreamRangeWithoutBoundsDelegatesToTheFullStream(): void
    {
        $stream = tmpfile();
        $this->assertIsResource($stream);
        $filesystemAdapter = Double::for(new FilesystemAdapter($this->filesystem, $this->adapter))->passthru();
        $filesystemAdapter->expects('readStream')->with('file.txt')->returns($stream);

        $this->assertSame($stream, $filesystemAdapter->readStreamRange('file.txt', null, null));

        fclose($stream);
    }

    public function testReadStreamRangeRejectsInvalidArgumentsBeforeFileIo(): void
    {
        $invalidRanges = [
            [-1, 2],
            [1, -2],
            [3, 2],
            [null, 0],
        ];

        foreach ($invalidRanges as [$start, $end]) {
            $filesystemAdapter = Double::for(new FilesystemAdapter($this->filesystem, $this->adapter))->passthru();
            $filesystemAdapter->expects('readStream')->never();
            $filesystemAdapter->expects('size')->never();

            try {
                $filesystemAdapter->readStreamRange('file.txt', $start, $end);
                $this->fail('Expected the invalid stream range to be rejected.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('A stream range must be', $exception->getMessage());
            }
        }
    }

    public function testReadStreamRangeDiscardsBytesFromANonSeekableStream(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($sockets);
        [$reader, $writer] = $sockets;
        fwrite($writer, '0123456789');
        fclose($writer);
        $metadata = stream_get_meta_data($reader);
        $this->assertFalse($metadata['seekable']);
        $filesystemAdapter = Double::for(new FilesystemAdapter($this->filesystem, $this->adapter))->passthru();
        $filesystemAdapter->expects('readStream')->with('file.txt')->returns($reader);

        $stream = $filesystemAdapter->readStreamRange('file.txt', 3, 5);

        $this->assertIsResource($stream);
        $this->assertNotSame($reader, $stream);
        $this->assertSame('345', stream_get_contents($stream));
        fclose($stream);
        $this->assertFalse(is_resource($reader));
    }

    public function testReadStreamRangeClosesTheSourceWithABoundedWrapper(): void
    {
        $source = tmpfile();
        $this->assertIsResource($source);
        fwrite($source, '0123456789');
        rewind($source);
        $filesystemAdapter = Double::for(new FilesystemAdapter($this->filesystem, $this->adapter))->passthru();
        $filesystemAdapter->expects('readStream')->with('file.txt')->returns($source);

        $stream = $filesystemAdapter->readStreamRange('file.txt', 3, 5);

        $this->assertIsResource($stream);
        fclose($stream);
        $this->assertFalse(is_resource($source));
    }

    public function testReadStreamRangeReturnsNullAndClosesAStalledStreamByDefault(): void
    {
        [$reader, $writer] = $this->openStalledNonSeekableStream();
        $filesystemAdapter = Double::for(new FilesystemAdapter($this->filesystem, $this->adapter))->passthru();
        $filesystemAdapter->expects('readStream')->with('file.txt')->returns($reader);

        $this->assertNull($filesystemAdapter->readStreamRange('file.txt', 3, 5));

        $this->assertFalse(is_resource($reader));
        fclose($writer);
    }

    public function testReadStreamRangeThrowsAndClosesAStalledStreamWhenConfigured(): void
    {
        [$reader, $writer] = $this->openStalledNonSeekableStream();
        $filesystemAdapter = Double::for(new FilesystemAdapter(
            $this->filesystem,
            $this->adapter,
            ['throw' => true],
        ))->passthru();
        $filesystemAdapter->expects('readStream')->with('file.txt')->returns($reader);
        $failure = null;

        try {
            $filesystemAdapter->readStreamRange('file.txt', 3, 5);
        } catch (UnableToReadFile $exception) {
            $failure = $exception;
        } finally {
            fclose($writer);
        }

        $this->assertInstanceOf(UnableToReadFile::class, $failure);
        $this->assertInstanceOf(RuntimeException::class, $failure->getPrevious());
        $this->assertStringContainsString(
            'The stream returned no data while positioning at the requested range.',
            $failure->getMessage(),
        );
        $this->assertFalse(is_resource($reader));
    }

    public function testReadStreamRangeReportsAndClosesAStalledStreamWhenConfigured(): void
    {
        [$reader, $writer] = $this->openStalledNonSeekableStream();
        $exceptionHandler = Double::for(ExceptionHandler::class)->strict();
        $exceptionHandler->expects('report')
            ->with(Argument::capture($exception));
        Container::getInstance()->bind(ExceptionHandler::class, static fn () => $exceptionHandler);
        $filesystemAdapter = Double::for(new FilesystemAdapter(
            $this->filesystem,
            $this->adapter,
            ['report' => true],
        ))->passthru();
        $filesystemAdapter->expects('readStream')->with('file.txt')->returns($reader);

        $this->assertNull($filesystemAdapter->readStreamRange('file.txt', 3, 5));

        $this->assertInstanceOf(UnableToReadFile::class, $exception);
        $this->assertInstanceOf(RuntimeException::class, $exception->getPrevious());

        $this->assertFalse(is_resource($reader));
        fclose($writer);
    }

    public function testReadStreamRangePreservesCancellationAndClosesTheSourceWithoutReporting(): void
    {
        $exceptionHandler = Double::for(ExceptionHandler::class)->strict();
        $exceptionHandler->expects('report')->never();
        Container::getInstance()->bind(ExceptionHandler::class, static fn () => $exceptionHandler);
        $originalHookFlags = Runtime::getHookFlags();
        Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($sockets);
        [$reader, $writer] = $sockets;
        $this->assertFalse(stream_get_meta_data($reader)['seekable']);
        $filesystemAdapter = Double::for(new FilesystemAdapter(
            $this->filesystem,
            $this->adapter,
            ['report' => true, 'throw' => false],
        ))->passthru();
        $filesystemAdapter->expects('readStream')->with('file.txt')->returns($reader);
        $failure = null;

        try {
            $coroutine = EngineCoroutine::create(function () use ($filesystemAdapter, &$failure): void {
                try {
                    $filesystemAdapter->readStreamRange('file.txt', 3, 5);
                } catch (Throwable $exception) {
                    $failure = $exception;
                }
            });

            $this->assertTrue(EngineCoroutine::exists($coroutine->getId()));
            $this->assertTrue(EngineCoroutine::cancelById($coroutine->getId(), throwException: true));
            $this->assertFalse(EngineCoroutine::exists($coroutine->getId()));
            $this->assertInstanceOf(CanceledException::class, $failure);
            $this->assertFalse(is_resource($reader));
        } finally {
            if (is_resource($reader)) {
                fclose($reader);
            }

            if (is_resource($writer)) {
                fclose($writer);
            }

            Runtime::enableCoroutine($originalHookFlags);
        }
    }

    public function testStreamInvalidResourceThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $filesystemAdapter->writeStream('file.txt', 'foo bar');
    }

    public function testPutWithStreamInterface(): void
    {
        file_put_contents($this->tempDir . '/foo.txt', 'some-data');

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $stream = fopen($this->tempDir . '/foo.txt', 'r');
        $guzzleStream = new Stream($stream);
        $filesystemAdapter->put('bar.txt', $guzzleStream);
        fclose($stream);

        $this->assertSame('some-data', $filesystemAdapter->get('bar.txt'));
    }

    public function testPutWithDecodedStreamPreservesProducerCancellationAndClosesTheBody(): void
    {
        $failure = new RuntimeException('Read cleanup failed.', previous: new CanceledException);
        $body = new InflateBodyStream(new PumpStream(static fn () => throw $failure));
        $adapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $caught = null;

        try {
            $adapter->put('bar.txt', $body);
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($failure, $caught);
        $this->assertFalse($body->isReadable());
    }

    public function testPutWithStreamAllowsTheWriterToCloseItsInput(): void
    {
        $body = new CachingStream(new Stream(fopen('php://temp', 'w+b')));
        $driver = Double::for(FilesystemOperator::class)->strict();
        $driver->expects('writeStream')->resolves(
            static function (string $path, mixed $stream): void {
                fclose($stream);
            },
        );
        $adapter = new FilesystemAdapter($driver, $this->adapter);

        $this->assertTrue($adapter->put('bar.txt', $body));
        $this->assertFalse($body->isReadable());
    }

    public function testPutFileAs(): void
    {
        file_put_contents($filePath = $this->tempDir . '/foo.txt', 'uploaded file content');

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $uploadedFile = new UploadedFile($filePath, basename($filePath), null, UPLOAD_ERR_OK, true);

        $storagePath = $filesystemAdapter->putFileAs('/', $uploadedFile, 'new.txt');

        $this->assertSame('new.txt', $storagePath);

        $this->assertFileExists($filePath);

        $filesystemAdapter->assertExists($storagePath);

        $this->assertSame('uploaded file content', $filesystemAdapter->read($storagePath));

        $filesystemAdapter->assertExists(
            $storagePath,
            'uploaded file content'
        );
    }

    public function testPutFileAsWithAbsoluteFilePath(): void
    {
        file_put_contents($filePath = $this->tempDir . '/foo.txt', 'normal file content');

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $storagePath = $filesystemAdapter->putFileAs('/', $filePath, 'new.txt');

        $this->assertSame('normal file content', $filesystemAdapter->read($storagePath));
    }

    public function testPutFileAsWithoutPath(): void
    {
        file_put_contents($filePath = $this->tempDir . '/foo.txt', 'normal file content');

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $storagePath = $filesystemAdapter->putFileAs($filePath, 'new.txt');

        $this->assertSame('normal file content', $filesystemAdapter->read($storagePath));
    }

    public function testPutFileAsReturnsFalseWhenTheSourceCannotBeOpened(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $this->assertFalse($filesystemAdapter->putFileAs('/', $this->tempDir . '/missing.txt', 'new.txt'));
        $this->assertFalse($filesystemAdapter->exists('new.txt'));
    }

    public function testPutFileAsThrowsWhenTheSourceCannotBeOpenedAndExceptionsAreEnabled(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter, ['throw' => true]);

        $this->expectException(UnableToWriteFile::class);

        $filesystemAdapter->putFileAs('/', $this->tempDir . '/missing.txt', 'new.txt');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPutFileAsClosesTheSourceWhenWritingThrows(bool $writerClosesStream): void
    {
        file_put_contents($filePath = $this->tempDir . '/foo.txt', 'normal file content');

        $stream = null;
        $filesystemAdapter = Double::for(new FilesystemAdapter($this->filesystem, $this->adapter))->passthru();
        $filesystemAdapter->expects('put')->resolves(
            function (string $path, mixed $contents, mixed $options) use (&$stream, $writerClosesStream): never {
                $stream = $contents;

                if ($writerClosesStream) {
                    fclose($stream);
                }

                throw UnableToWriteFile::atLocation($path);
            }
        );

        try {
            $filesystemAdapter->putFileAs('/', $filePath, 'new.txt');
            $this->fail('Expected the write failure to be thrown.');
        } catch (UnableToWriteFile) {
            $this->assertFalse(is_resource($stream));
        }
    }

    public function testPutFileAsAllowsTheDriverToCloseTheSource(): void
    {
        file_put_contents($filePath = $this->tempDir . '/foo.txt', 'normal file content');
        $filesystemAdapter = Double::for(new FilesystemAdapter($this->filesystem, $this->adapter))->passthru();
        $filesystemAdapter->expects('put')->resolves(
            function (string $path, mixed $contents, mixed $options): bool {
                $this->assertSame('new.txt', $path);
                $this->assertSame('normal file content', stream_get_contents($contents));
                fclose($contents);

                return true;
            },
        );

        $this->assertSame('new.txt', $filesystemAdapter->putFileAs('/', $filePath, 'new.txt'));
    }

    public function testPutFile(): void
    {
        file_put_contents($filePath = $this->tempDir . '/foo.txt', 'uploaded file content');

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $uploadedFile = new UploadedFile($filePath, basename($filePath), null, UPLOAD_ERR_OK, true);

        $storagePath = $filesystemAdapter->putFile('/', $uploadedFile);

        $this->assertSame(44, strlen($storagePath)); // random 40 characters + ".txt"

        $this->assertFileExists($filePath);

        $filesystemAdapter->assertExists($storagePath);

        $filesystemAdapter->assertExists(
            $storagePath,
            'uploaded file content'
        );
    }

    public function testPutFileWithAbsoluteFilePath(): void
    {
        file_put_contents($filePath = $this->tempDir . '/foo.txt', 'uploaded file content');

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $storagePath = $filesystemAdapter->putFile('/', $filePath);

        $this->assertSame(44, strlen($storagePath)); // random 40 characters + ".txt"

        $filesystemAdapter->assertExists($storagePath);

        $filesystemAdapter->assertExists(
            $storagePath,
            'uploaded file content'
        );
    }

    public function testPutFileWithoutPath(): void
    {
        file_put_contents($filePath = $this->tempDir . '/foo.txt', 'normal file content');

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $storagePath = $filesystemAdapter->putFile($filePath);

        $this->assertSame('normal file content', $filesystemAdapter->read($storagePath));
    }

    #[RequiresFunction('ftp_connect')]
    public function testCreateFtpDriver(): void
    {
        $filesystem = new FilesystemManager(new Application);

        $driver = $filesystem->createFtpDriver([
            'host' => 'ftp.example.com',
            'username' => 'admin',
            'permPublic' => 0700,
            'unsupportedParam' => true,
        ]);

        $this->assertInstanceOf(FtpAdapter::class, $driver->getAdapter());

        $config = $driver->getConfig();
        $this->assertEquals(0700, $config['permPublic']);
        $this->assertSame('ftp.example.com', $config['host']);
        $this->assertSame('admin', $config['username']);
    }

    public function testWithDriverAndWithAdapterRunTheCallbackWithTheDisksOwnDriverAndAdapter(): void
    {
        $disk = new FilesystemAdapter($this->filesystem, $this->adapter);

        $this->assertSame($this->filesystem, $disk->withDriver(static fn (FilesystemOperator $driver): FilesystemOperator => $driver));
        $this->assertSame($this->adapter, $disk->withAdapter(static fn (FlysystemAdapter $adapter): FlysystemAdapter => $adapter));
    }

    public function testMacroable(): void
    {
        $this->filesystem->write('foo.txt', 'Hello World');

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $filesystemAdapter->macro('getFoo', function () {
            return $this->get('foo.txt');
        });

        $this->assertSame('Hello World', $filesystemAdapter->getFoo());
    }

    public function testTemporaryUrlWithCustomCallback(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $filesystemAdapter->buildTemporaryUrlsUsing(function ($path, DateTimeInterface $expiration, $options) {
            return $path . $expiration->toString() . implode('', $options);
        });

        $path = 'foo';
        $expiration = CarbonImmutable::create(2021, 18, 12, 13);
        $options = ['bar' => 'baz'];

        $this->assertSame(
            $path . $expiration->toString() . implode('', $options),
            $filesystemAdapter->temporaryUrl($path, $expiration, $options)
        );
    }

    public function testTemporaryUrlCallbacksSupportStaticFirstClassAndBoundClosures(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $expiration = CarbonImmutable::create(2021, 12, 18, 13);
        $handler = new FilesystemTemporaryUrlCallbackHandler;

        $filesystemAdapter->buildTemporaryUrlsUsing(static fn (): string => 'static');
        $this->assertSame('static', $filesystemAdapter->temporaryUrl('file.txt', $expiration));

        $filesystemAdapter->buildTemporaryUrlsUsing(filesystemTemporaryUrlCallback(...));
        $this->assertSame('function:file.txt', $filesystemAdapter->temporaryUrl('file.txt', $expiration));

        $filesystemAdapter->buildTemporaryUrlsUsing($handler->temporaryUrl(...));
        $this->assertSame('method:file.txt', $filesystemAdapter->temporaryUrl('file.txt', $expiration));

        $filesystemAdapter->buildTemporaryUrlsUsing(function (): string {
            return get_class($this);
        });
        $this->assertSame(FilesystemAdapter::class, $filesystemAdapter->temporaryUrl('file.txt', $expiration));

        $filesystemAdapter->buildTemporaryUploadUrlsUsing(static fn (): array => ['kind' => 'static']);
        $this->assertSame(
            ['kind' => 'static'],
            $filesystemAdapter->temporaryUploadUrl('file.txt', $expiration),
        );

        $filesystemAdapter->buildTemporaryUploadUrlsUsing(filesystemTemporaryUploadUrlCallback(...));
        $this->assertSame(
            ['kind' => 'function', 'path' => 'file.txt'],
            $filesystemAdapter->temporaryUploadUrl('file.txt', $expiration),
        );

        $filesystemAdapter->buildTemporaryUploadUrlsUsing($handler->temporaryUploadUrl(...));
        $this->assertSame(
            ['kind' => 'method', 'path' => 'file.txt'],
            $filesystemAdapter->temporaryUploadUrl('file.txt', $expiration),
        );

        $filesystemAdapter->buildTemporaryUploadUrlsUsing(function (): array {
            return ['class' => get_class($this)];
        });
        $this->assertSame(
            ['class' => FilesystemAdapter::class],
            $filesystemAdapter->temporaryUploadUrl('file.txt', $expiration),
        );
    }

    public function testLocalAdapterOverridesInvokeNormalizedStaticCallbacksDirectly(): void
    {
        $filesystemAdapter = (new HypervelLocalFilesystemAdapter($this->filesystem, $this->adapter))
            ->diskName('local');
        $expiration = CarbonImmutable::create(2021, 12, 18, 13);
        $filesystemAdapter->buildTemporaryUrlsUsing(static fn (): string => 'local-static');
        $filesystemAdapter->buildTemporaryUploadUrlsUsing(
            static fn (): array => ['kind' => 'local-static'],
        );

        $this->assertSame('local-static', $filesystemAdapter->temporaryUrl('file.txt', $expiration));
        $this->assertSame(
            ['kind' => 'local-static'],
            $filesystemAdapter->temporaryUploadUrl('file.txt', $expiration),
        );
    }

    public function testDirectLocalAdapterWithoutADiskNameReportsUnsupportedServingCapabilities(): void
    {
        $filesystemAdapter = (new HypervelLocalFilesystemAdapter($this->filesystem, $this->adapter))
            ->shouldServeSignedUrls(true, static fn (): object => new stdClass);

        $this->assertFalse($filesystemAdapter->providesTemporaryUrls());
        $this->assertFalse($filesystemAdapter->providesTemporaryUploadUrls());

        foreach ([
            'This driver does not support creating temporary URLs.' => fn () => $filesystemAdapter->temporaryUrl('file.txt', now()->addMinute()),
            'This driver does not support creating temporary upload URLs.' => fn () => $filesystemAdapter->temporaryUploadUrl('file.txt', now()->addMinute()),
        ] as $expectedMessage => $operation) {
            $failure = null;

            try {
                $operation();
            } catch (RuntimeException $exception) {
                $failure = $exception;
            }

            $this->assertInstanceOf(RuntimeException::class, $failure);
            $this->assertSame($expectedMessage, $failure->getMessage());
        }
    }

    public function testCallbackMutatorsCanClearPreviouslyConfiguredCallbacks(): void
    {
        $serveCalled = false;
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $filesystemAdapter->serveUsing(function () use (&$serveCalled): Response {
            $serveCalled = true;

            return new Response;
        });
        $filesystemAdapter->buildTemporaryUrlsUsing(static fn (): string => 'temporary');
        $filesystemAdapter->buildTemporaryUploadUrlsUsing(static fn (): array => ['url' => 'temporary']);

        $this->assertTrue($filesystemAdapter->providesTemporaryUrls());
        $this->assertTrue($filesystemAdapter->providesTemporaryUploadUrls());

        $filesystemAdapter->serveUsing(null);
        $filesystemAdapter->buildTemporaryUrlsUsing(null);
        $filesystemAdapter->buildTemporaryUploadUrlsUsing(null);

        $this->assertFalse($filesystemAdapter->providesTemporaryUrls());
        $this->assertFalse($filesystemAdapter->providesTemporaryUploadUrls());

        $this->setRequestContext();
        $this->filesystem->write('file.txt', 'contents');
        $filesystemAdapter->serve(Request::create('/file.txt'), 'file.txt');
        $this->assertFalse($serveCalled);
    }

    #[DataProvider('canceledFilesystemOperations')]
    public function testCancellationBypassesTheFilesystemFailurePolicy(string $method, array $arguments, string $driverMethod, Throwable $failure): void
    {
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->never();
        $this->app->instance(ExceptionHandler::class, $handler);
        $driver = Double::for(Filesystem::class)->strict();
        $driver->expects($driverMethod)->throws($failure);
        $adapter = new FilesystemAdapter($driver, $this->adapter, ['throw' => false, 'report' => true]);
        $stream = $method === 'writeStream' ? fopen('php://memory', 'w+b') : null;

        if ($stream !== null) {
            $arguments[1] = $stream;
        }

        $caught = null;

        try {
            $adapter->{$method}(...$arguments);
        } catch (Throwable $exception) {
            $caught = $exception;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $this->assertSame($failure, $caught);
    }

    /**
     * Cover the public operations that apply the disk's failure policy.
     */
    public static function canceledFilesystemOperations(): array
    {
        $cancellation = new CanceledException('Filesystem operation canceled.');

        return [
            'read' => ['get', ['file'], 'read', UnableToReadFile::fromLocation('file', previous: $cancellation)],
            'read stream' => ['readStream', ['file'], 'readStream', UnableToReadFile::fromLocation('file', previous: $cancellation)],
            'write' => ['put', ['file', 'contents'], 'write', UnableToWriteFile::atLocation('file', previous: $cancellation)],
            'write stream' => ['writeStream', ['file', null], 'writeStream', UnableToWriteFile::atLocation('file', previous: $cancellation)],
            'visibility' => ['setVisibility', ['file', 'private'], 'setVisibility', UnableToSetVisibility::atLocation('file', previous: $cancellation)],
            'delete' => ['delete', ['file'], 'delete', UnableToDeleteFile::atLocation('file', previous: $cancellation)],
            'copy' => ['copy', ['file', 'copy'], 'copy', UnableToCopyFile::fromLocationTo('file', 'copy', $cancellation)],
            'move' => ['move', ['file', 'moved'], 'move', UnableToMoveFile::fromLocationTo('file', 'moved', $cancellation)],
            'checksum' => ['checksum', ['file'], 'checksum', new UnableToProvideChecksum('Canceled.', 'file', $cancellation)],
            'mime type' => ['mimeType', ['file'], 'mimeType', UnableToRetrieveMetadata::mimeType('file', previous: $cancellation)],
            'create directory' => ['makeDirectory', ['directory'], 'createDirectory', UnableToCreateDirectory::atLocation('directory', previous: $cancellation)],
            'delete directory' => ['deleteDirectory', ['directory'], 'deleteDirectory', UnableToDeleteDirectory::atLocation('directory', previous: $cancellation)],
        ];
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRangeReadPreservesCancellationFromTheStreamProducerAndClosesTheStream(bool $closeThrows): void
    {
        $failure = new RuntimeException('Read cleanup failed.', previous: new CanceledException);
        $closeFailure = new RuntimeException('Stream close failed.');
        $body = new CachingStream(new PumpStream(static fn () => throw $failure));
        if ($closeThrows) {
            $body = FnStream::decorate($body, [
                'close' => static function () use ($body, $closeFailure): never {
                    $body->close();

                    throw $closeFailure;
                },
            ]);
        }
        $stream = StreamWrapper::detach($body);
        $driver = Double::for(FilesystemOperator::class)->strict();
        $driver->expects('readStream')->returns($stream);
        $adapter = new FilesystemAdapter($driver, $this->adapter);
        $caught = null;

        try {
            $adapter->readStreamRange('file', 3, 5);
        } catch (Throwable $exception) {
            $caught = $exception;
        } finally {
            $closed = ! is_resource($stream);

            if (! $closed) {
                fclose($stream);
            }
        }

        $this->assertSame($closeThrows ? $closeFailure : $failure, $caught);
        if ($closeThrows) {
            $this->assertSame($failure, $caught->getPrevious());
        }
        $this->assertTrue(Coroutine::causedByCancellation($caught));
        $this->assertTrue($closed);
    }

    public function testThrowExceptionsForGet(): void
    {
        $adapter = new FilesystemAdapter($this->filesystem, $this->adapter, ['throw' => true]);

        $this->expectException(UnableToReadFile::class);
        $adapter->get('/foo.txt');
    }

    public function testThrowExceptionsForReadStream(): void
    {
        $adapter = new FilesystemAdapter($this->filesystem, $this->adapter, ['throw' => true]);

        $this->expectException(UnableToReadFile::class);
        $adapter->readStream('/foo.txt');
    }

    public function testThrowExceptionsForPut(): void
    {
        $this->filesystem->write('foo.txt', 'Hello World');

        chmod($this->tempDir . '/foo.txt', 0400);

        try {
            if (is_writable($this->tempDir . '/foo.txt')) {
                $this->markTestSkipped('The current user can write to files without write permission.');
            }

            $adapter = new FilesystemAdapter($this->filesystem, $this->adapter, ['throw' => true]);

            $this->expectException(UnableToWriteFile::class);
            $adapter->put('/foo.txt', 'Hello World!');
        } finally {
            chmod($this->tempDir . '/foo.txt', 0600);
        }
    }

    public function testThrowExceptionsForMimeType(): void
    {
        $this->filesystem->write('unknown.mime-type', '');

        $adapter = new FilesystemAdapter($this->filesystem, $this->adapter, ['throw' => true]);

        $this->expectException(UnableToRetrieveMetadata::class);
        $adapter->mimeType('unknown.mime-type');
    }

    public function testReportExceptionsForGet(): void
    {
        $container = Container::getInstance();

        $exceptionHandler = new ExceptionHandlerFake(new Handler($container));

        $container->bind(ExceptionHandler::class, function () use ($exceptionHandler): ExceptionHandler {
            return $exceptionHandler;
        });

        $adapter = new FilesystemAdapter($this->filesystem, $this->adapter, ['report' => true]);

        try {
            $adapter->get('/foo.txt');
        } catch (UnableToReadFile) {
            $this->fail('Exception was thrown.');
        }

        $exceptionHandler->assertReported(fn (UnableToReadFile $exception): bool => str_contains($exception->getMessage(), 'Unable to read file from location: foo.txt.'));
    }

    public function testReportExceptionsForReadStream(): void
    {
        $container = Container::getInstance();

        $exceptionHandler = new ExceptionHandlerFake(new Handler($container));

        $container->bind(ExceptionHandler::class, function () use ($exceptionHandler): ExceptionHandler {
            return $exceptionHandler;
        });

        $adapter = new FilesystemAdapter($this->filesystem, $this->adapter, ['report' => true]);

        try {
            $adapter->readStream('/foo.txt');
        } catch (UnableToReadFile) {
            $this->fail('Exception was thrown.');
        }

        $exceptionHandler->assertReported(fn (UnableToReadFile $exception): bool => str_contains($exception->getMessage(), 'Unable to read file from location: foo.txt.'));
    }

    public function testReportExceptionsForPut(): void
    {
        $this->filesystem->write('foo.txt', 'Hello World');

        chmod($this->tempDir . '/foo.txt', 0400);

        try {
            if (is_writable($this->tempDir . '/foo.txt')) {
                $this->markTestSkipped('The current user can write to files without write permission.');
            }

            $container = Container::getInstance();

            $exceptionHandler = new ExceptionHandlerFake(new Handler($container));

            $container->bind(ExceptionHandler::class, function () use ($exceptionHandler): ExceptionHandler {
                return $exceptionHandler;
            });

            $adapter = new FilesystemAdapter($this->filesystem, $this->adapter, ['report' => true]);

            $adapter->put('/foo.txt', 'Hello World!');
        } catch (UnableToWriteFile) {
            $this->fail('Exception was thrown.');
        } finally {
            chmod($this->tempDir . '/foo.txt', 0600);
        }

        $exceptionHandler->assertReported(fn (UnableToWriteFile $exception): bool => str_contains($exception->getMessage(), 'Unable to write file at location: foo.txt.'));
    }

    public function testReportExceptionsForMimeType(): void
    {
        $container = Container::getInstance();

        $exceptionHandler = new ExceptionHandlerFake(new Handler($container));

        $container->bind(ExceptionHandler::class, function () use ($exceptionHandler): ExceptionHandler {
            return $exceptionHandler;
        });

        $this->filesystem->write('unknown.mime-type', '');

        $adapter = new FilesystemAdapter($this->filesystem, $this->adapter, ['report' => true]);

        try {
            $adapter->mimeType('unknown.mime-type');
        } catch (UnableToRetrieveMetadata) {
            $this->fail('Exception was thrown.');
        }

        $exceptionHandler->assertReported(fn (UnableToRetrieveMetadata $exception): bool => str_contains($exception->getMessage(), 'Unable to retrieve the mime_type for file at location: unknown.mime-type.'));
    }

    public function testGetAllFiles(): void
    {
        $this->filesystem->write('body.txt', 'Hello World');
        $this->filesystem->write('file1.txt', 'Hello World');
        $this->filesystem->write('file.txt', 'Hello World');
        $this->filesystem->write('existing.txt', 'Dear Kate');

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $this->assertSame(['body.txt', 'existing.txt', 'file.txt', 'file1.txt'], $filesystemAdapter->files());
    }

    public function testProvidesTemporaryUrls(): void
    {
        $localAdapter = new class($this->tempDir) extends LocalFilesystemAdapter {
            public function getTemporaryUrl($path, DateTimeInterface $expiration, $options): string
            {
                return $path . $expiration->toString() . implode('', $options);
            }
        };
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $localAdapter);

        $this->assertTrue($filesystemAdapter->providesTemporaryUrls());
    }

    public function testProvidesTemporaryUrlsWithCustomCallback(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $filesystemAdapter->buildTemporaryUrlsUsing(function ($path, DateTimeInterface $expiration, $options) {
            return $path . $expiration->toString() . implode('', $options);
        });

        $this->assertTrue($filesystemAdapter->providesTemporaryUrls());
    }

    public function testProvidesTemporaryUrlsForS3Adapter(): void
    {
        $filesystem = new FilesystemManager(new Application);
        $filesystemAdapter = $filesystem->createS3Driver([
            'region' => 'us-west-1',
            'bucket' => 'hypervel',
        ]);

        $this->assertTrue($filesystemAdapter->providesTemporaryUrls());
    }

    public function testUsesRightSeperatorForS3Adapter(): void
    {
        $filesystem = new FilesystemManager(new Application);
        $filesystemAdapter = $filesystem->createS3Driver([
            'region' => 'us-west-1',
            'bucket' => 'hypervel',
            'root' => 'something',
            'directory_separator' => '\\',
        ]);

        $path = $filesystemAdapter->path('different');
        $this->assertStringContainsString('/', $path);
        $this->assertStringNotContainsString('\\', $path);
    }

    public function testProvidesTemporaryUrlsForAdapterWithoutTemporaryUrlSupport(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $this->assertFalse($filesystemAdapter->providesTemporaryUrls());
    }

    public function testPrefixesUrls(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter, ['url' => 'https://example.org/', 'prefix' => 'images']);

        $this->assertSame('https://example.org/images/picture.jpeg', $filesystemAdapter->url('picture.jpeg'));
    }

    public function testLocalUrlsEncodeRawPathsAndPreservePrefixes(): void
    {
        $path = 'nested/report%2F v?x#y+z.txt';
        $encodedPath = 'nested/report%252F%20v%3Fx%23y%2Bz.txt';

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $this->assertSame('/storage/' . $encodedPath, $filesystemAdapter->url($path));
        $this->assertSame('/storage/leading.txt', $filesystemAdapter->url('/leading.txt'));
        $this->assertSame('/storage/foo.txt', $filesystemAdapter->url('/public/foo.txt'));

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter, [
            'prefix' => 'my images',
        ]);
        $this->assertSame(
            '/storage/my%20images/' . $encodedPath,
            $filesystemAdapter->url($path),
        );

        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter, [
            'url' => 'https://example.org/storage/',
            'prefix' => 'images',
        ]);
        $this->assertSame(
            'https://example.org/storage/images/' . $encodedPath,
            $filesystemAdapter->url($path),
        );
        $this->assertSame(
            'https://example.org/storage/images/leading.txt',
            $filesystemAdapter->url('/leading.txt'),
        );
        $this->assertSame(
            'https://example.org/storage/images/avatars/1.jpg',
            $filesystemAdapter->url('avatars//1.jpg'),
        );
    }

    public function testFtpUrlsEncodeRawPathsWithAndWithoutAConfiguredBaseUrl(): void
    {
        $path = 'nested/report%2F v?x#y+z.txt';
        $encodedPath = 'nested/report%252F%20v%3Fx%23y%2Bz.txt';

        $filesystemAdapter = new class($this->filesystem, $this->adapter) extends FilesystemAdapter {
            /**
             * Get the FTP URL for the given path.
             */
            public function ftpUrl(string $path): string
            {
                return $this->getFtpUrl($path);
            }
        };
        $this->assertSame($encodedPath, $filesystemAdapter->ftpUrl($path));

        $filesystemAdapter = new class($this->filesystem, $this->adapter, ['url' => 'https://ftp.example.com/files']) extends FilesystemAdapter {
            /**
             * Get the FTP URL for the given path.
             */
            public function ftpUrl(string $path): string
            {
                return $this->getFtpUrl($path);
            }
        };
        $this->assertSame(
            'https://ftp.example.com/files/' . $encodedPath,
            $filesystemAdapter->ftpUrl($path),
        );
    }

    public function testGetChecksum(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);
        $filesystemAdapter->write('path.txt', 'contents of file');

        $this->assertSame('730bed78bccf58c2cfe44c29b71e5e6b', $filesystemAdapter->checksum('path.txt'));
        $this->assertSame('a5c3556d', $filesystemAdapter->checksum('path.txt', ['checksum_algo' => 'crc32']));
    }

    public function testUsesRightSeperatorForS3AdapterWithoutDoublePrefixing(): void
    {
        $filesystem = new FilesystemManager(new Application);
        $filesystemAdapter = $filesystem->createS3Driver([
            'region' => 'us-west-1',
            'bucket' => 'hypervel',
            'root' => 'my-root',
            'prefix' => 'someprefix',
            'directory_separator' => '\\',
        ]);

        $path = $filesystemAdapter->path('different');
        $this->assertSame('my-root/someprefix/different', $path);
    }

    public function testTemporaryUploadUrlWithCustomCallback(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $filesystemAdapter->buildTemporaryUploadUrlsUsing(function ($path, DateTimeInterface $expiration, $options) {
            return [
                'url' => $path . $expiration->toString() . implode('', $options),
                'headers' => ['X-Custom' => 'header'],
            ];
        });

        $path = 'foo';
        $expiration = CarbonImmutable::create(2021, 18, 12, 13);
        $options = ['bar' => 'baz'];

        $result = $filesystemAdapter->temporaryUploadUrl($path, $expiration, $options);

        $this->assertSame($path . $expiration->toString() . implode('', $options), $result['url']);
        $this->assertSame(['X-Custom' => 'header'], $result['headers']);
    }

    public function testProvidesTemporaryUploadUrls(): void
    {
        $localAdapter = new class($this->tempDir) extends LocalFilesystemAdapter {
            public function temporaryUploadUrl($path, $expiration, $options): array
            {
                return [
                    'url' => $path,
                    'headers' => [],
                ];
            }
        };
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $localAdapter);

        $this->assertTrue($filesystemAdapter->providesTemporaryUploadUrls());
    }

    public function testProvidesTemporaryUploadUrlsWithCustomCallback(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $filesystemAdapter->buildTemporaryUploadUrlsUsing(function ($path, DateTimeInterface $expiration, $options) {
            return [
                'url' => $path . $expiration->toString() . implode('', $options),
                'headers' => [],
            ];
        });

        $this->assertTrue($filesystemAdapter->providesTemporaryUploadUrls());
    }

    public function testProvidesTemporaryUploadUrlsForS3Adapter(): void
    {
        $filesystem = new FilesystemManager(new Application);
        $filesystemAdapter = $filesystem->createS3Driver([
            'region' => 'us-west-1',
            'bucket' => 'hypervel',
        ]);

        $this->assertTrue($filesystemAdapter->providesTemporaryUploadUrls());
    }

    public function testProvidesTemporaryUploadUrlsForAdapterWithoutTemporaryUploadUrlSupport(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $this->assertFalse($filesystemAdapter->providesTemporaryUploadUrls());
    }

    #[TestWith(['assertExists'])]
    #[TestWith(['assertMissing'])]
    public function testFilesystemAssertionsRejectEmptyPathLists(string $method): void
    {
        $disk = new FilesystemAdapter($this->filesystem, $this->adapter);

        $this->expectException(AssertionFailedError::class);
        $disk->{$method}([]);
    }

    public function testAssertEmpty(): void
    {
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $filesystemAdapter->assertEmpty();
    }

    public function testAssertEmptyFailsWhenDiskContainsFiles(): void
    {
        $this->filesystem->write('foo/file.txt', 'Hello World');
        $filesystemAdapter = new FilesystemAdapter($this->filesystem, $this->adapter);

        $this->expectExceptionObject(new ExpectationFailedException('Disk is not empty.'));

        $filesystemAdapter->assertEmpty();
    }

    public function testStreamStopsOnFailedWrite(): void
    {
        // Create a large file that requires multiple chunks (64 KiB each)
        $content = str_repeat('x', 256 * 1024); // 256 KiB = 4 chunks
        $this->filesystem->write('large.txt', $content);

        RequestContext::set(Request::create('/test', 'GET'));
        $files = new FilesystemAdapter($this->filesystem, $this->adapter);
        $response = $files->response('large.txt');
        $writeCount = 0;

        $this->assertInstanceOf(IterableStreamedResponse::class, $response);
        $this->assertTrue($response->streamTo(
            static function (string $chunk) use (&$writeCount): bool {
                ++$writeCount;

                return $writeCount < 2;
            }
        ));
        $this->assertSame(2, $writeCount);
    }

    protected function setRequestContext(): void
    {
        RequestContext::set(Request::create('/test', 'GET'));
    }

    private function streamedContent(IterableStreamedResponse $response): string
    {
        $content = '';

        $this->assertTrue($response->streamTo(
            static function (string $chunk) use (&$content): bool {
                $content .= $chunk;

                return true;
            }
        ));

        return $content;
    }

    /**
     * Open a non-seekable stream that currently has no readable data.
     *
     * @return array{0: resource, 1: resource}
     */
    private function openStalledNonSeekableStream(): array
    {
        Runtime::enableCoroutine(0);
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($sockets);
        [$reader, $writer] = $sockets;
        $this->assertTrue(stream_set_blocking($reader, false));
        $this->assertFalse(stream_get_meta_data($reader)['seekable']);

        return [$reader, $writer];
    }
}

function filesystemTemporaryUrlCallback(
    string $path,
    DateTimeInterface $expiration,
    array $options,
): string {
    return 'function:' . $path;
}

function filesystemTemporaryUploadUrlCallback(
    string $path,
    DateTimeInterface $expiration,
    array $options,
): array {
    return ['kind' => 'function', 'path' => $path];
}

class FilesystemTemporaryUrlCallbackHandler
{
    /**
     * Build a temporary URL through a first-class instance method.
     */
    public function temporaryUrl(string $path, DateTimeInterface $expiration, array $options): string
    {
        return 'method:' . $path;
    }

    /**
     * Build a temporary upload URL through a first-class instance method.
     */
    public function temporaryUploadUrl(string $path, DateTimeInterface $expiration, array $options): array
    {
        return ['kind' => 'method', 'path' => $path];
    }
}
