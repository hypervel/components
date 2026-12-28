<?php

declare(strict_types=1);

namespace Hypervel\Tests\Filesystem;

use DateTimeImmutable;
use Google\Cloud\Core\AnonymousCredentials;
use Google\Cloud\Core\Exception\ServiceException;
use Google\Cloud\Core\Upload\AbstractUploader;
use Google\Cloud\Storage\Bucket;
use Google\Cloud\Storage\StorageClient;
use Google\Cloud\Storage\StorageObject;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\InflateBodyStream;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\CancellationError;
use Hypervel\Coroutine\Exceptions\ForeignCancellationException;
use Hypervel\Filesystem\FilesystemManager;
use Hypervel\Filesystem\FilesystemOperatorAdapter;
use Hypervel\Filesystem\GoogleCloudStorageAdapter;
use Hypervel\Filesystem\ReadThroughFilesystemAdapter;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\GoogleCloudStorage\GoogleCloudStorageAdapter as FlysystemGoogleCloudAdapter;
use League\Flysystem\PathTraversalDetected;
use League\Flysystem\UnableToProvideChecksum;
use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function base64_encode;
use function fclose;
use function fread;
use function ftruncate;
use function fwrite;
use function gzencode;
use function Hypervel\Coroutine\parallel;
use function is_resource;
use function md5;
use function rewind;
use function stream_get_contents;
use function stream_set_timeout;
use function stream_socket_pair;

class GoogleCloudStorageAdapterTest extends TestCase
{
    use VerifiesDoubles;

    public function testResumableUploadPreservesCancellation(): void
    {
        $cancellation = new CanceledException('Upload canceled.');
        $requests = 0;
        $adapter = $this->managedAdapter(function (RequestInterface $request) use ($cancellation, &$requests): Response {
            if (++$requests === 1) {
                $this->assertSame('POST', $request->getMethod());
                $this->assertStringContainsString('uploadType=resumable', $request->getUri()->getQuery());

                return new Response(200, ['Location' => 'https://storage.googleapis.com/upload/resume']);
            }

            $this->assertSame('PUT', $request->getMethod());

            throw $cancellation;
        });
        $source = fopen('php://temp', 'w+b');
        ftruncate($source, AbstractUploader::RESUMABLE_LIMIT + 1);
        $caught = null;

        try {
            $adapter->put('upload.bin', $source, ['metadata' => ['contentType' => 'application/octet-stream']]);
        } catch (Throwable $exception) {
            $caught = $exception;
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
        }

        $this->assertSame(2, $requests);
        $this->assertNotNull($caught, 'Cancellation must escape instead of returning a failed write.');
        $this->assertTrue(Coroutine::causedByCancellation($caught));
    }

    public function testCanceledRequestIsNotRetried(): void
    {
        $requests = 0;
        $adapter = $this->managedAdapter(function () use (&$requests): never {
            ++$requests;

            throw new CanceledException('Delete canceled.');
        });
        $caught = null;

        try {
            $adapter->delete('file.txt');
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame(1, $requests);
        $this->assertNotNull($caught, 'Cancellation must escape instead of returning a failed delete.');
        $this->assertTrue(Coroutine::causedByCancellation($caught));
    }

    public function testAnotherCoroutinesCancellationIsRetriedAsAnOrdinaryFailure(): void
    {
        $requests = 0;
        $adapter = $this->managedAdapter(function () use (&$requests): never {
            ++$requests;

            throw new ForeignCancellationException('Shared work was canceled.', previous: new CanceledException);
        });

        $this->assertFalse($adapter->delete('file.txt'));
        $this->assertSame(4, $requests);
    }

    public function testReadStreamThrowsTheFailureCarriedThroughTheClient(): void
    {
        $cancellation = new CanceledException('read canceled');
        $object = Double::for(StorageObject::class)->strict();
        $object->expects('downloadAsStream')->throws(new CancellationError($cancellation));
        $bucket = Double::for(Bucket::class)->strict();
        $bucket->expects('object')->with('file.txt')->returns($object);
        $client = Double::for(StorageClient::class)->strict();
        $client->expects('bucket')->with('bucket')->returns($bucket);
        $adapter = $this->adapter($client, ['bucket' => 'bucket']);
        $caught = null;

        try {
            $adapter->readStream('file.txt');
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($cancellation, $caught);
    }

    public function testChecksumReadsTheHashFromThePrefixedObject(): void
    {
        $object = Double::for(StorageObject::class)->strict();
        $object->expects('info')->returns(['md5Hash' => base64_encode(md5('contents', true))]);
        $bucket = Double::for(Bucket::class)->strict();
        $bucket->expects('object')->with('root/file.txt')->returns($object);
        $client = Double::for(StorageClient::class)->strict();
        $client->expects('bucket')->with('bucket')->returns($bucket);
        $adapter = $this->adapter($client, ['bucket' => 'bucket', 'root' => 'root']);

        $this->assertSame(md5('contents'), $adapter->checksum('file.txt'));

        $this->expectException(PathTraversalDetected::class);

        $adapter->checksum('../secret.txt');
    }

    public function testChecksumLeavesOtherAlgorithmsToFlysystem(): void
    {
        $driver = Double::for(Filesystem::class)->strict();
        $driver->expects('checksum')->with('file.txt', ['checksum_algo' => 'sha256'])->returns('calculated');
        $adapter = new GoogleCloudStorageAdapter(
            $driver,
            Double::for(FlysystemGoogleCloudAdapter::class)->strict(),
            ['bucket' => 'bucket'],
            Double::for(StorageClient::class)->strict(),
        );

        $this->assertSame('calculated', $adapter->checksum('file.txt', ['checksum_algo' => 'sha256']));
    }

    public function testChecksumPreservesCancellation(): void
    {
        $object = Double::for(StorageObject::class)->strict();
        $object->expects('info')->throws(new CancellationError(new CanceledException('checksum canceled')));
        $bucket = Double::for(Bucket::class)->strict();
        $bucket->expects('object')->with('file.txt')->returns($object);
        $client = Double::for(StorageClient::class)->strict();
        $client->expects('bucket')->with('bucket')->returns($bucket);
        $adapter = $this->adapter($client, ['bucket' => 'bucket']);
        $caught = null;

        try {
            $adapter->checksum('file.txt');
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(UnableToProvideChecksum::class, $caught);
        $this->assertTrue(Coroutine::causedByCancellation($caught));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testReadThroughPromotionRetainsItsStreamAfterGoogleUploads(bool $fails): void
    {
        $uploads = 0;
        $client = new StorageClient([
            'projectId' => 'test-project',
            'credentialsFetcher' => new AnonymousCredentials,
            'retries' => 0,
            'httpHandler' => function (RequestInterface $request, array $options) use (&$uploads, $fails): Response {
                if ($request->getMethod() === 'HEAD') {
                    throw RequestException::create($request, new Response(404));
                }

                $this->assertSame('POST', $request->getMethod());
                $this->assertStringContainsString('fallback contents', (string) $request->getBody());
                ++$uploads;

                if ($fails) {
                    throw RequestException::create($request, new Response(400));
                }

                return new Response(200, ['Content-Type' => 'application/json'], '{"name":"file.txt","generation":"1"}');
            },
        ]);
        $primary = new Filesystem(new FlysystemGoogleCloudAdapter($client->bucket('test-bucket')));
        $source = fopen('php://temp', 'w+b');
        fwrite($source, 'fallback contents');
        rewind($source);
        $fallback = Double::for(FilesystemOperator::class)->strict();
        $fallback->expects('readStream')->with('file.txt')->returns($source);
        $fallback->expects('visibility')->with('file.txt')->returns('private');
        $adapter = new ReadThroughFilesystemAdapter($primary, $fallback);
        $stream = null;

        try {
            $stream = $adapter->readStream('file.txt');

            $this->assertSame(1, $uploads);
            $this->assertIsResource($stream);
            $this->assertSame('fallback contents', stream_get_contents($stream));
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }

            if (is_resource($source)) {
                fclose($source);
            }
        }
    }

    public function testUrlUsesTheConfiguredApiUriOrBucketEndpoint(): void
    {
        $client = Double::for(StorageClient::class)->strict();
        $path = 'nested/report%2F v?x#y+z.txt';
        $encodedPath = 'nested/report%252F%20v%3Fx%23y%2Bz.txt';

        $this->assertSame(
            'https://storage.googleapis.com/bucket/tenant/' . $encodedPath,
            $this->adapter($client, ['bucket' => 'bucket', 'root' => 'tenant'])->url($path),
        );
        $this->assertSame(
            'https://cdn.example.com/storage/tenant/' . $encodedPath,
            $this->adapter($client, [
                'bucket' => 'bucket',
                'root' => 'tenant',
                'storageApiUri' => 'https://cdn.example.com/storage',
            ])->url($path),
        );
        $this->assertSame(
            $this->adapter($client, ['bucket' => 'bucket', 'root' => 'tenant'])->url('avatars/1.jpg'),
            $this->adapter($client, ['bucket' => 'bucket', 'root' => 'tenant'])->url('avatars//1.jpg'),
        );
    }

    public function testReportsTemporaryUrlCapabilitiesAndCreatesTemporaryUploadUrls(): void
    {
        $expiration = new DateTimeImmutable('+5 minutes');
        $object = Double::for(StorageObject::class)->strict();
        $object->expects('signedUrl')
            ->with(Argument::same($expiration), [
                'bucketBoundHostname' => 'cdn.example.com',
                'scheme' => 'https',
            ])
            ->returns('https://cdn.example.com/tenant/avatars/report.pdf?X-Goog-Signature=download');
        $object->expects('signedUrl')
            ->with(Argument::same($expiration), [
                'version' => 'v4',
                'contentType' => 'application/pdf',
                'contentMd5' => '1B2M2Y8AsgTpgAmY7PhCfg==',
                'headers' => ['x-goog-meta-source' => 'hypervel'],
                'method' => 'PUT',
                'bucketBoundHostname' => 'cdn.example.com',
                'scheme' => 'https',
            ])
            ->returns('https://cdn.example.com/tenant/avatars/report.pdf?X-Goog-Signature=signed');
        $object->expects('signedUrl')
            ->with(Argument::same($expiration), [
                'bucketBoundHostname' => 'custom.example.com',
            ])
            ->returns('https://custom.example.com/tenant/override.pdf?X-Goog-Signature=override');
        $object->expects('signedUrl')
            ->with(Argument::same($expiration), [
                'version' => 'v4',
                'method' => 'PUT',
            ])
            ->times(2)
            ->returns('https://storage.googleapis.com/bucket/plain.txt?X-Goog-Signature=signed');
        $bucket = Double::for(Bucket::class)->strict();
        $bucket->expects('object')->times(2)->with('tenant/avatars/report.pdf')->returns($object);
        $bucket->expects('object')->with('tenant/override.pdf')->returns($object);
        $bucket->expects('object')->times(2)->with('plain.txt')->returns($object);
        $client = Double::for(StorageClient::class)->strict();
        $client->expects('bucket')->times(5)->with('bucket')->returns($bucket);
        $adapter = $this->adapter($client, [
            'bucket' => 'bucket',
            'root' => 'tenant',
            'storageApiUri' => 'https://cdn.example.com',
        ]);
        $pathPrefixedUriAdapter = $this->adapter($client, [
            'bucket' => 'bucket',
            'storageApiUri' => 'https://cdn.example.com/storage',
        ]);
        $plainAdapter = $this->adapter($client, ['bucket' => 'bucket']);

        $this->assertTrue($adapter->providesTemporaryUrls());
        $this->assertTrue($adapter->providesTemporaryUploadUrls());
        $this->assertSame(
            'https://cdn.example.com/tenant/avatars/report.pdf?X-Goog-Signature=download',
            $adapter->temporaryUrl('avatars//report.pdf', $expiration),
        );
        $this->assertSame(
            [
                'url' => 'https://cdn.example.com/tenant/avatars/report.pdf?X-Goog-Signature=signed',
                'headers' => [
                    'x-goog-meta-source' => 'hypervel',
                    'Content-Type' => 'application/pdf',
                    'Content-MD5' => '1B2M2Y8AsgTpgAmY7PhCfg==',
                ],
            ],
            $adapter->temporaryUploadUrl('avatars//report.pdf', $expiration, [
                'contentType' => 'application/pdf',
                'contentMd5' => '1B2M2Y8AsgTpgAmY7PhCfg==',
                'headers' => ['x-goog-meta-source' => 'hypervel'],
                'method' => 'GET',
            ]),
        );
        $this->assertSame(
            'https://custom.example.com/tenant/override.pdf?X-Goog-Signature=override',
            $adapter->temporaryUrl('override.pdf', $expiration, [
                'bucketBoundHostname' => 'custom.example.com',
            ]),
        );
        $this->assertSame(
            [
                'url' => 'https://storage.googleapis.com/bucket/plain.txt?X-Goog-Signature=signed',
                'headers' => [],
            ],
            $pathPrefixedUriAdapter->temporaryUploadUrl('plain.txt', $expiration),
        );
        $this->assertSame(
            [
                'url' => 'https://storage.googleapis.com/bucket/plain.txt?X-Goog-Signature=signed',
                'headers' => [],
            ],
            $plainAdapter->temporaryUploadUrl('plain.txt', $expiration),
        );
    }

    public function testOperatorPreservesNativeRangedReads(): void
    {
        $object = Double::for(StorageObject::class)->strict();
        $object->expects('downloadAsStream')
            ->with([
                'restOptions' => [
                    'stream' => true,
                    'headers' => ['Range' => 'bytes=3-5'],
                ],
            ])
            ->returns(Utils::streamFor('range-body'));
        $bucket = Double::for(Bucket::class)->strict();
        $bucket->expects('object')->with('tenant/file.txt')->returns($object);
        $client = Double::for(StorageClient::class)->strict();
        $client->expects('bucket')->with('bucket')->returns($bucket);
        $operator = $this->adapter($client, [
            'bucket' => 'bucket',
            'root' => 'tenant',
        ])->getOperator();

        $this->assertInstanceOf(FilesystemOperatorAdapter::class, $operator);
        $resource = $operator->readStreamRange('file.txt', 3, 5);
        $this->assertIsResource($resource);
        $this->assertSame('range-body', stream_get_contents($resource));
        fclose($resource);
    }

    public function testReadStreamNormalizesPathsAndRejectsTraversal(): void
    {
        $object = Double::for(StorageObject::class)->strict();
        $object->expects('downloadAsStream')
            ->with(['restOptions' => ['stream' => true]])
            ->returns(Utils::streamFor('normalized'));
        $bucket = Double::for(Bucket::class)->strict();
        $bucket->expects('object')->with('tenant/file.txt')->returns($object);
        $client = Double::for(StorageClient::class)->strict();
        $client->expects('bucket')->with('bucket')->returns($bucket);
        $adapter = $this->adapter($client, [
            'bucket' => 'bucket',
            'root' => 'tenant',
        ]);

        $resource = $adapter->readStream('./file.txt');
        $this->assertIsResource($resource);
        $this->assertSame('normalized', stream_get_contents($resource));
        fclose($resource);

        $this->expectException(PathTraversalDetected::class);

        $adapter->readStream('../secret.txt');
    }

    public function testReadStreamRangeSendsANativeRangeHeaderForThePrefixedObject(): void
    {
        $stream = Utils::streamFor('range-body');
        $object = Double::for(StorageObject::class)->strict();
        $object->expects('downloadAsStream')
            ->with([
                'restOptions' => [
                    'stream' => true,
                    'headers' => ['Range' => 'bytes=3-5'],
                ],
            ])
            ->returns($stream);
        $bucket = Double::for(Bucket::class)->strict();
        $bucket->expects('object')->with('tenant/file.txt')->returns($object);
        $client = Double::for(StorageClient::class)->strict();
        $client->expects('bucket')->with('bucket')->returns($bucket);
        $adapter = $this->adapter($client, [
            'bucket' => 'bucket',
            'root' => 'tenant',
            'stream_reads' => true,
        ]);

        $resource = $adapter->readStreamRange('file.txt', 3, 5);

        $this->assertIsResource($resource);
        $this->assertSame('range-body', stream_get_contents($resource));
        fclose($resource);
    }

    public function testReadStreamRangeSupportsOpenAndSuffixRangesWithoutForcingStreaming(): void
    {
        $object = Double::for(StorageObject::class)->strict();
        $object->expects('downloadAsStream')
            ->with(['restOptions' => ['headers' => ['Range' => 'bytes=3-']]])
            ->returns(Utils::streamFor('open'));
        $object->expects('downloadAsStream')
            ->with(['restOptions' => ['headers' => ['Range' => 'bytes=-3']]])
            ->returns(Utils::streamFor('suffix'));
        $bucket = Double::for(Bucket::class)->strict();
        $bucket->expects('object')->times(2)->with('file.txt')->returns($object);
        $client = Double::for(StorageClient::class)->strict();
        $client->expects('bucket')->times(2)->with('bucket')->returns($bucket);
        $adapter = $this->adapter($client, [
            'bucket' => 'bucket',
            'stream_reads' => false,
        ]);

        $open = $adapter->readStreamRange('file.txt', 3, null);
        $suffix = $adapter->readStreamRange('file.txt', null, 3);

        $this->assertSame('open', stream_get_contents($open));
        $this->assertSame('suffix', stream_get_contents($suffix));
        fclose($open);
        fclose($suffix);
    }

    public function testReadStreamRangeWithoutBoundsDelegatesToTheFullStream(): void
    {
        $body = Utils::streamFor('full-body');
        $object = Double::for(StorageObject::class)->strict();
        $object->expects('downloadAsStream')
            ->with(['restOptions' => ['stream' => true]])
            ->returns($body);
        $bucket = Double::for(Bucket::class)->strict();
        $bucket->expects('object')->with('file.txt')->returns($object);
        $client = Double::for(StorageClient::class)->strict();
        $client->expects('bucket')->with('bucket')->returns($bucket);
        $adapter = $this->adapter($client, ['bucket' => 'bucket']);

        $stream = $adapter->readStreamRange('file.txt', null, null);

        $this->assertIsResource($stream);
        $this->assertSame('full-body', stream_get_contents($stream));
        fclose($stream);
    }

    public function testReadStreamDefaultsToLazyCoroutineSafeStreaming(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($sockets);
        [$reader, $writer] = $sockets;
        $this->assertTrue(stream_set_timeout($reader, 1));
        $object = Double::for(StorageObject::class)->strict();
        $object->expects('downloadAsStream')
            ->with(['restOptions' => ['stream' => true]])
            ->returns(Utils::streamFor($reader));
        $bucket = Double::for(Bucket::class)->strict();
        $bucket->expects('object')->with('file.txt')->returns($object);
        $client = Double::for(StorageClient::class)->strict();
        $client->expects('bucket')->with('bucket')->returns($bucket);
        $adapter = $this->adapter($client, ['bucket' => 'bucket']);
        $stream = null;

        try {
            $stream = $adapter->readStream('file.txt');

            $this->assertIsResource($stream);

            $results = parallel([
                'read' => static fn (): string|false => fread($stream, 8),
                'write' => static fn (): int|false => fwrite($writer, 'streamed'),
            ]);

            $this->assertSame('streamed', $results['read']);
            $this->assertSame(8, $results['write']);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            } elseif (is_resource($reader)) {
                fclose($reader);
            }

            if (is_resource($writer)) {
                fclose($writer);
            }
        }
    }

    public function testReadStreamRangeRejectsInvalidArgumentsBeforeClientIo(): void
    {
        $adapter = $this->adapter(Double::for(StorageClient::class)->strict(), ['bucket' => 'bucket']);

        foreach ([[-1, 2], [1, -2], [3, 2], [null, 0]] as [$start, $end]) {
            try {
                $adapter->readStreamRange('file.txt', $start, $end);
                $this->fail('Expected the invalid stream range to be rejected.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('A stream range must be', $exception->getMessage());
            }
        }
    }

    public function testReadStreamRangeWrapsClientFailures(): void
    {
        $object = Double::for(StorageObject::class)->strict();
        $object->expects('downloadAsStream')->throws(new RuntimeException('GCS failed'));
        $bucket = Double::for(Bucket::class)->strict();
        $bucket->expects('object')->with('file.txt')->returns($object);
        $client = Double::for(StorageClient::class)->strict();
        $client->expects('bucket')->with('bucket')->returns($bucket);
        $adapter = $this->adapter($client, ['bucket' => 'bucket', 'throw' => true]);

        $this->expectException(UnableToReadFile::class);
        $this->expectExceptionMessageIsOrContains('GCS failed');

        $adapter->readStreamRange('file.txt', 3, 5);
    }

    #[TestWith([false, false], 'direct whole read')]
    #[TestWith([false, true], 'direct range read')]
    #[TestWith([true, false], 'wrapped whole read')]
    #[TestWith([true, true], 'wrapped range read')]
    public function testReadStreamRangePreservesCancellationWithoutReporting(bool $wrapped, bool $range): void
    {
        $cancellation = new CanceledException('read canceled');
        $failure = $wrapped ? new ServiceException('SDK request canceled.', 0, $cancellation) : $cancellation;
        $exceptionHandler = Double::for(ExceptionHandler::class)->strict();
        $exceptionHandler->expects('report')->never();
        Container::getInstance()->bind(ExceptionHandler::class, static fn () => $exceptionHandler);
        $object = Double::for(StorageObject::class)->strict();
        $object->expects('downloadAsStream')->throws($failure);
        $bucket = Double::for(Bucket::class)->strict();
        $bucket->expects('object')->with('file.txt')->returns($object);
        $client = Double::for(StorageClient::class)->strict();
        $client->expects('bucket')->with('bucket')->returns($bucket);
        $adapter = $this->adapter($client, [
            'bucket' => 'bucket',
            'report' => true,
            'throw' => false,
        ]);

        $caught = null;

        try {
            $range ? $adapter->readStreamRange('file.txt', 3, 5) : $adapter->readStream('file.txt');
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertNotNull($caught);
        $this->assertSame($failure, $caught);
    }

    public function testReadStreamRangeRejectsAResultWithoutAResourceWhenConfigured(): void
    {
        $stream = Double::for(StreamInterface::class)->strict();
        $stream->allows('isReadable')->returns(false);
        $stream->allows('isWritable')->returns(false);
        $object = Double::for(StorageObject::class)->strict();
        $object->expects('downloadAsStream')->returns($stream);
        $bucket = Double::for(Bucket::class)->strict();
        $bucket->expects('object')->with('file.txt')->returns($object);
        $client = Double::for(StorageClient::class)->strict();
        $client->expects('bucket')->with('bucket')->returns($bucket);
        $adapter = $this->adapter($client, ['bucket' => 'bucket', 'throw' => true]);

        $this->expectException(UnableToReadFile::class);
        $this->expectExceptionMessageIsOrContains('The stream must be readable, writable, or both.');

        $adapter->readStreamRange('file.txt', 3, 5);
    }

    public function testReadFailuresReturnNullWhenExceptionsAreDisabled(): void
    {
        $object = Double::for(StorageObject::class)->strict();
        $object->expects('downloadAsStream')->times(2)->throws(new RuntimeException('GCS failed'));
        $bucket = Double::for(Bucket::class)->strict();
        $bucket->expects('object')->with('plain.txt')->returns($object);
        $bucket->expects('object')->with('range.txt')->returns($object);
        $client = Double::for(StorageClient::class)->strict();
        $client->expects('bucket')->times(2)->with('bucket')->returns($bucket);
        $adapter = $this->adapter($client, ['bucket' => 'bucket']);

        $this->assertNull($adapter->readStream('plain.txt'));
        $this->assertNull($adapter->readStreamRange('range.txt', 3, 5));
    }

    public function testNonResourceReturnsNullWhenExceptionsAreDisabled(): void
    {
        $stream = Utils::streamFor('contents');
        fclose($stream->detach());
        $object = Double::for(StorageObject::class)->strict();
        $object->expects('downloadAsStream')->returns($stream);
        $bucket = Double::for(Bucket::class)->strict();
        $bucket->expects('object')->with('file.txt')->returns($object);
        $client = Double::for(StorageClient::class)->strict();
        $client->expects('bucket')->with('bucket')->returns($bucket);
        $adapter = $this->adapter($client, ['bucket' => 'bucket']);

        $this->assertNull($adapter->readStream('file.txt'));
    }

    #[TestWith([false], 'decoded contents')]
    #[TestWith([true], 'producer cancellation')]
    public function testDecodedReadStreamPreservesCancellationAndClosesItsBody(bool $cancel): void
    {
        $failure = new RuntimeException('Read cleanup failed.', previous: new CanceledException);
        $native = fopen('php://temp', 'w+b');
        fwrite($native, gzencode('contents'));
        rewind($native);
        $body = new InflateBodyStream($cancel
            ? new PumpStream(static fn () => throw $failure)
            : Utils::streamFor($native));
        $object = Double::for(StorageObject::class)->strict();
        $object->expects('downloadAsStream')->returns($body);
        $bucket = Double::for(Bucket::class)->strict();
        $bucket->expects('object')->with('file.gz')->returns($object);
        $client = Double::for(StorageClient::class)->strict();
        $client->expects('bucket')->with('bucket')->returns($bucket);
        $adapter = $this->adapter($client, ['bucket' => 'bucket']);
        $resource = $adapter->readStream('file.gz');
        $caught = null;

        try {
            try {
                $contents = stream_get_contents($resource);
            } catch (Throwable $exception) {
                $caught = $exception;
            }

            fclose($resource);

            if ($cancel) {
                $this->assertSame($failure, $caught);
            } else {
                $this->assertNull($caught);
                $this->assertSame('contents', $contents);
                $this->assertFalse(is_resource($native));
            }
        } finally {
            if (is_resource($resource)) {
                fclose($resource);
            }
            $body->close();
            if (is_resource($native)) {
                fclose($native);
            }
        }
    }

    /**
     * Build a disk through the manager around a client that sends its requests to the given handler.
     */
    private function managedAdapter(callable $handler): GoogleCloudStorageAdapter
    {
        return (new FilesystemManager(new Container))->createGcsDriver([
            'bucket' => 'test-bucket',
            'project_id' => 'test-project',
            'client' => [
                'credentialsFetcher' => new AnonymousCredentials,
                'restDelayFunction' => static fn () => null,
                'httpHandler' => $handler,
            ],
        ]);
    }

    /**
     * Build an adapter around the given client.
     */
    private function adapter(StorageClient $client, array $config): GoogleCloudStorageAdapter
    {
        return new GoogleCloudStorageAdapter(
            Double::for(FilesystemOperator::class)->strict(),
            Double::for(FlysystemGoogleCloudAdapter::class)->strict(),
            $config,
            $client,
        );
    }
}
