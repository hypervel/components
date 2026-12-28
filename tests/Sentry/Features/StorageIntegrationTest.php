<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\Features;

use Aws\Credentials\Credentials;
use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Storage\Bucket;
use Google\Cloud\Storage\StorageClient;
use Google\Cloud\Storage\StorageObject;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Utils;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\ObjectPool\Factory as PoolFactory;
use Hypervel\Filesystem\AwsS3V3Adapter;
use Hypervel\Filesystem\ClientPooledFilesystem;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Filesystem\FilesystemAdapter;
use Hypervel\Filesystem\FilesystemManager;
use Hypervel\Filesystem\FilesystemOperatorAdapter;
use Hypervel\Filesystem\FilesystemPoolProxy;
use Hypervel\Filesystem\GoogleCloudStorageAdapter;
use Hypervel\Filesystem\ScopedFilesystemProxy;
use Hypervel\Http\File;
use Hypervel\ObjectPool\PoolFingerprint;
use Hypervel\Sentry\Features\Storage\DecoratedFilesystem;
use Hypervel\Sentry\Features\Storage\Integration;
use Hypervel\Sentry\Features\Storage\SentryCloudFilesystem;
use Hypervel\Sentry\Features\Storage\SentryFilesystem;
use Hypervel\Sentry\Features\Storage\SentryFilesystemAdapter;
use Hypervel\Sentry\Features\Storage\SentryS3V3Adapter;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Storage;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Sentry\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\GoogleCloudStorage\GoogleCloudStorageAdapter as FlysystemGoogleCloudAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Sentry\Breadcrumb;
use Sentry\Tracing\Span;

use function array_map;
use function array_slice;
use function fclose;
use function sort;
use function stream_get_contents;

class StorageIntegrationTest extends TestCase
{
    use VerifiesDoubles;

    protected array $defaultSetupConfig = [
        'sentry.traces_sample_rate' => 1.0,
    ];

    public function testCreatesSpansFor(): void
    {
        $this->resetApplicationWithConfig([
            'filesystems.disks' => Integration::configureDisks(config('filesystems.disks')),
        ]);

        Storage::put('data.json', '{"a":1}');

        $transaction = $this->startTransaction();

        Storage::put('foo', 'bar');
        $fooContent = Storage::get('foo');
        Storage::assertExists('foo', 'bar');
        Storage::delete('foo');
        Storage::delete(['foo', 'bar']);
        Storage::files();
        Storage::assertMissing(['foo', 'bar']);
        $jsonContent = Storage::json('data.json');

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertArrayHasKey(1, $spans);
        $span = $spans[1];
        $this->assertSame('file.put', $span->getOp());
        $this->assertSame('foo (3 B)', $span->getDescription());
        $this->assertSame(['path' => 'foo', 'disk' => 'local', 'driver' => 'local'], $span->getData());

        $this->assertArrayHasKey(2, $spans);
        $span = $spans[2];
        $this->assertSame('file.get', $span->getOp());
        $this->assertSame('foo', $span->getDescription());
        $this->assertSame(['path' => 'foo', 'disk' => 'local', 'driver' => 'local'], $span->getData());
        $this->assertSame('bar', $fooContent);

        $this->assertArrayHasKey(3, $spans);
        $span = $spans[3];
        $this->assertSame('file.assertExists', $span->getOp());
        $this->assertSame('foo', $span->getDescription());
        $this->assertSame(['path' => 'foo', 'disk' => 'local', 'driver' => 'local'], $span->getData());

        $this->assertArrayHasKey(4, $spans);
        $span = $spans[4];
        $this->assertSame('file.delete', $span->getOp());
        $this->assertSame('foo', $span->getDescription());
        $this->assertSame(['path' => 'foo', 'disk' => 'local', 'driver' => 'local'], $span->getData());

        $this->assertArrayHasKey(5, $spans);
        $span = $spans[5];
        $this->assertSame('file.delete', $span->getOp());
        $this->assertSame('2 paths', $span->getDescription());
        $this->assertSame(['paths' => ['foo', 'bar'], 'disk' => 'local', 'driver' => 'local'], $span->getData());

        $this->assertArrayHasKey(6, $spans);
        $span = $spans[6];
        $this->assertSame('file.files', $span->getOp());
        $this->assertNull($span->getDescription());
        $this->assertSame(['directory' => null, 'recursive' => false, 'disk' => 'local', 'driver' => 'local'], $span->getData());

        $this->assertArrayHasKey(7, $spans);
        $span = $spans[7];
        $this->assertSame('file.assertMissing', $span->getOp());
        $this->assertSame('2 paths', $span->getDescription());
        $this->assertSame(['paths' => ['foo', 'bar'], 'disk' => 'local', 'driver' => 'local'], $span->getData());

        $this->assertCount(9, $spans);
        $span = $spans[8];
        $this->assertSame('file.json', $span->getOp());
        $this->assertSame('data.json', $span->getDescription());
        $this->assertSame(['path' => 'data.json', 'disk' => 'local', 'driver' => 'local'], $span->getData());
        $this->assertSame(['a' => 1], $jsonContent);

        Storage::delete('data.json');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCrossDiskTransfersPreserveIdentityAndTracing(bool $scoped): void
    {
        $root = ParallelTesting::tempDir('SentryCrossDiskTransfers');
        $files = new Filesystem;
        $files->deleteDirectory($root);
        $files->ensureDirectoryExists($root);

        try {
            $this->resetApplicationWithConfig([
                'filesystems.disks' => Integration::configureDisks([
                    'source' => ['driver' => $scoped ? 'dynamic-scoped' : 'local', 'root' => $root . '/source'],
                ]),
            ]);
            $manager = $this->app->make(FilesystemManager::class);
            $manager->extend('dynamic-scoped', static function (Container $app, array $config): ScopedFilesystemProxy {
                $adapter = new LocalFilesystemAdapter($config['root']);

                return new ScopedFilesystemProxy(
                    new FilesystemAdapter(new Flysystem($adapter), $adapter),
                    static fn (): string => 'tenant',
                );
            });
            $source = Storage::disk('source');
            $this->assertInstanceOf($scoped ? SentryFilesystem::class : SentryFilesystemAdapter::class, $source);
            $source->put('file.txt', 'contents');

            try {
                $source->moveToDisk('source', 'file.txt');
                $this->fail('Expected a same-path move to be rejected.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('Cannot copy a file to the same disk and path.', $exception->getMessage());
            }

            $this->assertSame('contents', $source->get('file.txt'));
            $adapter = new LocalFilesystemAdapter($root . '/destination');
            $destination = new FilesystemAdapter(new Flysystem($adapter), $adapter);
            $transaction = $this->startTransaction();

            $this->assertTrue($source->copyToDisk($destination, 'file.txt', options: ['visibility' => 'public']));
            $this->assertTrue($source->moveToDisk('source', 'file.txt', 'moved.txt'));
            $spans = $transaction->getSpanRecorder()->getSpans();

            $this->assertCount(3, $spans);
            $this->assertSame('file.copyToDisk', $spans[1]->getOp());
            $this->assertSame('file.moveToDisk', $spans[2]->getOp());
            $this->assertSame([
                'from' => 'file.txt', 'to' => 'file.txt',
                'disk' => 'source', 'driver' => $scoped ? 'dynamic-scoped' : 'local',
            ], $spans[1]->getData());
            $this->assertSame([
                'from' => 'file.txt', 'to' => 'moved.txt', 'destination_disk' => 'source',
                'disk' => 'source', 'driver' => $scoped ? 'dynamic-scoped' : 'local',
            ], $spans[2]->getData());
            $this->assertSame('contents', $destination->get('file.txt'));
            $this->assertSame('public', $destination->getVisibility('file.txt'));
            $this->assertSame('contents', $source->get('moved.txt'));
            $this->assertFalse($source->exists('file.txt'));
        } finally {
            $files->deleteDirectory($root);
        }
    }

    public function testOptionsAreForwardedWithoutBeingRecorded(): void
    {
        $root = ParallelTesting::tempDir('SentryStorageOptions');
        $files = new Filesystem;
        $files->deleteDirectory($root);
        $files->ensureDirectoryExists($root);

        try {
            $files->put($root . '/upload.txt', 'contents');
            $upload = new File($root . '/upload.txt');
            $adapter = new LocalFilesystemAdapter($root . '/disk');
            $filesystem = new FilesystemAdapter(new Flysystem($adapter), $adapter);
            $disk = new SentryFilesystemAdapter($filesystem, ['disk' => 'plain'], true, true);
            $options = ['visibility' => 'public', 'SSECustomerKey' => 'dummy-key'];
            $expiration = new DateTimeImmutable('+5 minutes');
            $temporaryUrlOptions = null;
            $disk->buildTemporaryUrlsUsing(
                static function (string $path, DateTimeInterface $expiration, array $options) use (&$temporaryUrlOptions): string {
                    $temporaryUrlOptions = $options;

                    return "https://files.test/{$path}";
                },
            );
            $transaction = $this->startTransaction();

            $disk->put('put.txt', 'contents', $options);
            $stored = $disk->putFile($upload, $options);
            $disk->putFileAs($upload, 'named.txt', $options);
            $disk->temporaryUrl('put.txt', $expiration, $options);

            $expected = [
                ['path' => 'put.txt', 'disk' => 'plain'],
                ['path' => $upload, 'disk' => 'plain'],
                ['path' => $upload, 'file' => 'named.txt', 'disk' => 'plain'],
                ['path' => 'put.txt', 'expiration' => $expiration, 'disk' => 'plain'],
            ];
            $this->assertSame($expected, array_map(
                static fn (Span $span): array => $span->getData(),
                array_slice($transaction->getSpanRecorder()->getSpans(), 1),
            ));
            $this->assertSame($expected, array_map(
                static fn (Breadcrumb $breadcrumb): array => $breadcrumb->getMetadata(),
                $this->getCurrentSentryBreadcrumbs(),
            ));
            $this->assertSame('public', $filesystem->getVisibility('put.txt'));
            $this->assertSame('public', $filesystem->getVisibility($stored));
            $this->assertSame('public', $filesystem->getVisibility('named.txt'));
            $this->assertSame($options, $temporaryUrlOptions);
        } finally {
            $files->deleteDirectory($root);
        }
    }

    public function testDoesntCreateSpansWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'filesystems.disks' => Integration::configureDisks(config('filesystems.disks'), false),
        ]);

        $transaction = $this->startTransaction();

        Storage::exists('foo');

        $this->assertCount(1, $transaction->getSpanRecorder()->getSpans());
    }

    public function testAdapterSpecificOperationsAndFluentAssertionsRemainInstrumented(): void
    {
        $this->resetApplicationWithConfig([
            'filesystems.disks' => Integration::configureDisks(config('filesystems.disks')),
        ]);

        $disk = Storage::disk('local');
        $disk->put('foo.txt', 'bar');
        $disk->makeDirectory('empty');
        $transaction = $this->startTransaction();

        $result = $disk
            ->assertExists('foo.txt')
            ->assertMissing('missing')
            ->assertDirectoryEmpty('empty');

        $this->assertSame($disk, $result);
        $this->assertTrue($result->exists('foo.txt'));
        $this->assertTrue($disk->fileExists('foo.txt'));
        $this->assertTrue($disk->directoryExists('empty'));
        $this->assertIsString($disk->checksum('foo.txt'));
        $this->assertIsString($disk->mimeType('foo.txt'));

        $operations = array_map(
            static fn (Span $span): ?string => $span->getOp(),
            $transaction->getSpanRecorder()->getSpans(),
        );

        $this->assertSame([
            null,
            'file.assertExists',
            'file.assertMissing',
            'file.assertDirectoryEmpty',
            'file.exists',
            'file.fileExists',
            'file.directoryExists',
            'file.checksum',
            'file.mimeType',
        ], $operations);

        $disk->delete(['foo.txt']);
        $disk->deleteDirectory('empty');
    }

    public function testPlainFilesystemExistenceChecksRemainInstrumented(): void
    {
        $root = ParallelTesting::tempDir('SentryFilesystemExistence');
        $files = new Filesystem;
        $files->deleteDirectory($root);
        $files->ensureDirectoryExists($root);

        try {
            $adapter = new LocalFilesystemAdapter($root);
            $filesystem = new FilesystemAdapter(new Flysystem($adapter), $adapter);
            $filesystem->put('file.txt', 'contents');
            $filesystem->makeDirectory('empty');
            $disk = new SentryFilesystem($filesystem, ['disk' => 'plain'], true, false);
            $transaction = $this->startTransaction();

            $this->assertTrue($disk->fileExists('file.txt'));
            $this->assertFalse($disk->fileExists('empty'));
            $this->assertTrue($disk->directoryExists('empty'));
            $this->assertFalse($disk->directoryExists('file.txt'));
            $this->assertTrue($disk->exists('empty'));

            $spans = array_slice($transaction->getSpanRecorder()->getSpans(), 1);
            $this->assertSame([
                'file.fileExists',
                'file.fileExists',
                'file.directoryExists',
                'file.directoryExists',
                'file.exists',
            ], array_map(static fn (Span $span): ?string => $span->getOp(), $spans));
            $this->assertSame(['path' => 'file.txt', 'disk' => 'plain'], $spans[0]->getData());
        } finally {
            $files->deleteDirectory($root);
        }
    }

    public function testTemporaryUrlCapabilitiesAndCallbacksDelegateToWrappedAdapter(): void
    {
        $disks = config('filesystems.disks');
        $disks['local']['serve'] = true;
        $disks['plain'] = [
            'driver' => 'local',
            'root' => storage_path('framework/testing/disks/plain'),
        ];

        $this->resetApplicationWithConfig([
            'filesystems.disks' => Integration::configureDisks($disks),
        ]);

        $served = Storage::disk('local');
        $plain = Storage::disk('plain');

        $this->assertTrue($served->providesTemporaryUrls());
        $this->assertTrue($served->providesTemporaryUploadUrls());
        $this->assertFalse($plain->providesTemporaryUrls());
        $this->assertFalse($plain->providesTemporaryUploadUrls());

        $expiration = new DateTimeImmutable('+5 minutes');
        $plain->buildTemporaryUrlsUsing(
            static fn (string $path): string => "https://files.test/{$path}",
        );
        $plain->buildTemporaryUploadUrlsUsing(
            static fn (string $path): array => ['url' => "https://uploads.test/{$path}", 'headers' => ['X-Test' => 'true']],
        );

        $this->assertTrue($plain->providesTemporaryUrls());
        $this->assertTrue($plain->providesTemporaryUploadUrls());
        $this->assertSame('https://files.test/foo.txt', $plain->temporaryUrl('foo.txt', $expiration));
        $this->assertSame(
            ['url' => 'https://uploads.test/foo.txt', 'headers' => ['X-Test' => 'true']],
            $plain->temporaryUploadUrl('foo.txt', $expiration),
        );
    }

    #[DataProvider('adapterDecoratorPairs')]
    public function testEveryConcreteAdapterMethodHasExplicitDecoratorOwnership(
        string $baseClass,
        string $decoratorClass,
        array $expectedInherited,
    ): void {
        $base = new ReflectionClass($baseClass);
        $decorator = new ReflectionClass($decoratorClass);
        $inherited = [];

        foreach ($base->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic()) {
                continue;
            }

            if ($decorator->getMethod($method->getName())->getDeclaringClass()->getName() === $baseClass) {
                $inherited[] = $method->getName();
            }
        }

        sort($inherited);

        // These methods either compose instrumented methods on the outer adapter,
        // own outer response/config state, or provide generic fluent/macro behavior.
        $this->assertSame($expectedInherited, $inherited);
    }

    /**
     * Provide every concrete adapter and Sentry decorator pair.
     *
     * @return array<string, array{class-string, class-string, list<string>}>
     */
    public static function adapterDecoratorPairs(): array
    {
        return [
            'filesystem adapter' => [
                FilesystemAdapter::class,
                SentryFilesystemAdapter::class,
                [
                    'assertCount',
                    'assertEmpty',
                    'getAdapter',
                    'getDriver',
                    'macroCall',
                    'serveUsing',
                    'unless',
                    'when',
                    'withAdapter',
                ],
            ],
            'S3 adapter' => [
                AwsS3V3Adapter::class,
                SentryS3V3Adapter::class,
                [
                    'getClient',
                    'unless',
                    'when',
                ],
            ],
        ];
    }

    public function testTransformedServedLocalDiskKeepsItsRouteAndTelemetry(): void
    {
        $disks = config('filesystems.disks');
        $disks['local']['serve'] = true;
        $disks['local']['url'] = '/sentry-storage';

        $this->resetApplicationWithConfig([
            'filesystems.disks' => Integration::configureDisks($disks),
        ]);

        Storage::put('served.txt', 'served through Sentry');
        $url = Storage::temporaryUrl('served.txt', new DateTimeImmutable('+5 minutes'));
        $transaction = $this->startTransaction();

        $this->assertNotNull(Route::getRoutes()->getByName('storage.local'));
        $this->assertStringContainsString('/sentry-storage/served.txt', $url);

        $response = $this->get($url);

        $response->assertOk();
        $this->assertSame('served through Sentry', $response->streamedContent());
        $this->assertContains(
            'file.mimeType',
            array_map(
                static fn (Span $span): ?string => $span->getOp(),
                $transaction->getSpanRecorder()->getSpans(),
            ),
        );

        Storage::delete('served.txt');
    }

    public function testCloudAndRangeOperationsRemainInstrumented(): void
    {
        $this->resetApplicationWithConfig([
            'filesystems.disks' => Integration::configureDisks(config('filesystems.disks')),
        ]);

        $disk = Storage::disk('local');
        $disk->put('range.txt', 'abcdef');
        $transaction = $this->startTransaction();

        $this->assertStringEndsWith('/range.txt', $disk->url('range.txt'));
        $stream = $disk->readStreamRange('range.txt', 1, 3);
        $this->assertIsResource($stream);
        $this->assertSame('bcd', stream_get_contents($stream));
        fclose($stream);

        $operations = array_map(
            static fn (Span $span): ?string => $span->getOp(),
            $transaction->getSpanRecorder()->getSpans(),
        );

        $this->assertSame([null, 'file.url', 'file.readStreamRange'], $operations);

        $disk->delete('range.txt');
    }

    public function testNestedScopedDisksUseOneOuterDecoratorAndLogicalName(): void
    {
        $disks = [
            'parent' => [
                'driver' => 'local',
                'root' => storage_path('framework/testing/disks/scoped-parent'),
            ],
            'tenant' => [
                'driver' => 'scoped',
                'disk' => 'parent',
                'prefix' => 'tenant-prefix',
            ],
        ];

        $this->resetApplicationWithConfig([
            'filesystems.disks' => Integration::configureDisks($disks),
        ]);

        $disk = Storage::disk('tenant');
        $this->assertInstanceOf(DecoratedFilesystem::class, $disk);
        $this->assertNotInstanceOf(DecoratedFilesystem::class, $disk->getFilesystem());
        $this->assertFalse($disk->invalidatePool());

        $disk->put('foo.txt', 'tenant data');
        $transaction = $this->startTransaction();
        $this->assertTrue($disk->exists('foo.txt'));
        $this->assertTrue(Storage::disk('parent')->exists('tenant-prefix/foo.txt'));

        $spans = $transaction->getSpanRecorder()->getSpans();
        $this->assertSame('tenant', $spans[1]->getData()['disk']);
        $this->assertSame('scoped', $spans[1]->getData()['driver']);

        $disk->delete('foo.txt');
    }

    public function testForgottenTransformedDiskForwardsPoolInvalidation(): void
    {
        $disks = Integration::configureDisks([
            'pooled' => [
                'driver' => 'pooled-local',
                'root' => storage_path('framework/testing/disks/pooled'),
            ],
        ]);

        $this->resetApplicationWithConfig(['filesystems.disks' => $disks]);

        $manager = $this->app->make(FilesystemManager::class);
        $manager->extend('pooled-local', static function (Container $app, array $config): FilesystemAdapter {
            $adapter = new LocalFilesystemAdapter($config['root']);

            return new FilesystemAdapter(new Flysystem($adapter), $adapter, $config);
        }, poolable: true);

        $disk = $manager->disk('pooled');
        $this->assertInstanceOf(DecoratedFilesystem::class, $disk);
        $pooled = $disk->getFilesystem();
        $this->assertInstanceOf(FilesystemPoolProxy::class, $pooled);
        $this->assertFalse($disk->exists('missing.txt'));

        $pools = $this->app->make(PoolFactory::class);
        $this->assertTrue($pools->has($pooled->getPoolName()));

        $manager->forgetDisk('pooled');
        $manager->purge('pooled');

        $this->assertFalse($pools->has($pooled->getPoolName()));
    }

    public function testDecoratedCloudDisksKeepTheirPoolSettings(): void
    {
        $this->resetApplicationWithConfig([
            'filesystems.disks' => Integration::configureDisks([
                's3' => [
                    'driver' => 's3',
                    'region' => 'us-east-1',
                    'bucket' => 'bucket',
                    // A credential provider cannot define pool identity, so the disk declares its fingerprint
                    'credentials' => static fn (): PromiseInterface => Create::promiseFor(new Credentials('key', 'secret')),
                    'pool' => [
                        'name' => 'decorated-s3',
                        'fingerprint' => 'decorated-s3-credentials',
                        'max_objects' => 3,
                    ],
                ],
            ]),
        ]);

        $disk = Storage::disk('s3');

        $this->assertInstanceOf(DecoratedFilesystem::class, $disk);
        $pooled = $disk->getFilesystem();
        $this->assertInstanceOf(ClientPooledFilesystem::class, $pooled);
        $this->assertSame(FilesystemManager::class . ':named:decorated-s3', $pooled->getDefinition()->identity);
        $this->assertSame(PoolFingerprint::fromExplicit('decorated-s3-credentials'), $pooled->getDefinition()->fingerprint);
        $this->assertSame(3, $pooled->getDefinition()->options->maxObjects);
    }

    public function testCloudDecoratorInstrumentsMetadataAndTemporaryUrls(): void
    {
        $root = ParallelTesting::tempDir('SentryCloudDecorator');
        $files = new Filesystem;
        $files->deleteDirectory($root);
        $files->ensureDirectoryExists($root);

        try {
            $disks = Integration::configureDisks([
                'pooled' => [
                    'driver' => 'pooled-local',
                    'root' => $root,
                ],
            ]);
            $this->resetApplicationWithConfig(['filesystems.disks' => $disks]);

            $manager = $this->app->make(FilesystemManager::class);
            $manager->extend('pooled-local', static function (Container $app, array $config): FilesystemAdapter {
                $adapter = new LocalFilesystemAdapter($config['root']);

                return new FilesystemAdapter(new Flysystem($adapter), $adapter, $config);
            }, poolable: true);

            $disk = $manager->disk('pooled');
            $this->assertInstanceOf(SentryCloudFilesystem::class, $disk);
            $disk->put('report.txt', 'contents');
            $disk->buildTemporaryUrlsUsing(static fn (string $path): string => "https://files.test/{$path}");
            $disk->buildTemporaryUploadUrlsUsing(static fn (string $path): array => [
                'url' => "https://uploads.test/{$path}",
                'headers' => ['Content-Type' => 'text/plain'],
            ]);
            $expiration = new DateTimeImmutable('+5 minutes');
            $transaction = $this->startTransaction();

            $this->assertTrue($disk->providesTemporaryUrls());
            $this->assertTrue($disk->providesTemporaryUploadUrls());
            $this->assertIsString($disk->checksum('report.txt'));
            $this->assertIsString($disk->mimeType('report.txt'));
            $this->assertSame('https://files.test/report.txt', $disk->temporaryUrl('report.txt', $expiration));
            $this->assertSame(
                ['url' => 'https://uploads.test/report.txt', 'headers' => ['Content-Type' => 'text/plain']],
                $disk->temporaryUploadUrl('report.txt', $expiration),
            );

            $operations = array_map(
                static fn (Span $span): ?string => $span->getOp(),
                array_slice($transaction->getSpanRecorder()->getSpans(), 1),
            );
            $this->assertSame([
                'file.checksum',
                'file.mimeType',
                'file.temporaryUrl',
                'file.temporaryUploadUrl',
            ], $operations);
        } finally {
            $files->deleteDirectory($root);
        }
    }

    public function testFilesystemDecoratorPreservesScopedProxyImageCapture(): void
    {
        $root = ParallelTesting::tempDir('SentryScopedProxyImage');
        $files = new Filesystem;
        $files->deleteDirectory($root);
        $files->ensureDirectoryExists($root);

        try {
            $adapter = new LocalFilesystemAdapter($root);
            $base = new FilesystemAdapter(new Flysystem($adapter), $adapter);
            $base->put('tenant-a/photo.jpg', 'tenant-a-bytes');
            $base->put('tenant-b/photo.jpg', 'tenant-b-bytes');
            $prefix = 'tenant-a';
            $scoped = new ScopedFilesystemProxy($base, static function () use (&$prefix): string {
                return $prefix;
            });
            $decorated = new SentryFilesystem($scoped, ['disk' => 'tenant'], true, false);

            $image = $decorated->image('photo.jpg');
            $prefix = 'tenant-b';

            $this->assertSame('tenant-a-bytes', $image->toBytes());

            $prefix = '';
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageIs('The scoped filesystem prefix resolver returned an empty prefix. Enable root passthrough explicitly if operating on the disk root is intended.');

            $decorated->image('photo.jpg');
        } finally {
            $files->deleteDirectory($root);
        }
    }

    public function testDecoratedPooledCloudDiskWorksAsAReadThroughSide(): void
    {
        $root = ParallelTesting::tempDir('SentryReadThrough');
        $files = new Filesystem;
        $files->deleteDirectory($root);
        $files->ensureDirectoryExists($root);

        try {
            $disks = Integration::configureDisks([
                'primary' => ['driver' => 'pooled-local', 'root' => $root . '/primary'],
                'fallback' => ['driver' => 'local', 'root' => $root . '/fallback'],
            ]);
            $disks['combined'] = [
                'driver' => 'read-through',
                'primary' => 'primary',
                'fallback' => 'fallback',
            ];
            $this->resetApplicationWithConfig(['filesystems.disks' => $disks]);

            $manager = $this->app->make(FilesystemManager::class);
            $manager->extend('pooled-local', static function (Container $app, array $config): FilesystemAdapter {
                $adapter = new LocalFilesystemAdapter($config['root']);

                return new FilesystemAdapter(new Flysystem($adapter), $adapter, $config);
            }, poolable: true);

            $this->assertInstanceOf(SentryCloudFilesystem::class, $manager->disk('primary'));
            $manager->disk('fallback')->put('legacy.txt', 'from fallback');

            $this->assertSame('from fallback', $manager->disk('combined')->get('legacy.txt'));
            $this->assertSame('from fallback', $manager->disk('primary')->get('legacy.txt'));
        } finally {
            $files->deleteDirectory($root);
        }
    }

    public function testFilesystemAdapterDecoratorPreservesGoogleCloudNativeRangedOperator(): void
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
        $gcs = new GoogleCloudStorageAdapter(
            Double::for(FilesystemOperator::class)->strict(),
            Double::for(FlysystemGoogleCloudAdapter::class)->strict(),
            ['bucket' => 'bucket', 'root' => 'tenant'],
            $client,
        );
        $decorated = new SentryFilesystemAdapter($gcs, ['disk' => 'gcs'], true, false);
        $operator = $decorated->getOperator();

        $this->assertInstanceOf(FilesystemOperatorAdapter::class, $operator);
        $resource = $operator->readStreamRange('file.txt', 3, 5);
        $this->assertIsResource($resource);
        $this->assertSame('range-body', stream_get_contents($resource));
        fclose($resource);
    }

    public function testCreatesBreadcrumbsFor(): void
    {
        $this->resetApplicationWithConfig([
            'filesystems.disks' => Integration::configureDisks(config('filesystems.disks')),
        ]);

        Storage::put('foo', 'bar');
        $fooContent = Storage::get('foo');
        Storage::assertExists('foo', 'bar');
        Storage::delete('foo');
        Storage::delete(['foo', 'bar']);
        Storage::files();

        $breadcrumbs = $this->getCurrentSentryBreadcrumbs();

        $this->assertArrayHasKey(0, $breadcrumbs);
        $span = $breadcrumbs[0];
        $this->assertSame('file.put', $span->getCategory());
        $this->assertSame('foo (3 B)', $span->getMessage());
        $this->assertSame(['path' => 'foo', 'disk' => 'local', 'driver' => 'local'], $span->getMetadata());

        $this->assertArrayHasKey(1, $breadcrumbs);
        $span = $breadcrumbs[1];
        $this->assertSame('file.get', $span->getCategory());
        $this->assertSame('foo', $span->getMessage());
        $this->assertSame(['path' => 'foo', 'disk' => 'local', 'driver' => 'local'], $span->getMetadata());
        $this->assertSame('bar', $fooContent);

        $this->assertArrayHasKey(2, $breadcrumbs);
        $span = $breadcrumbs[2];
        $this->assertSame('file.assertExists', $span->getCategory());
        $this->assertSame('foo', $span->getMessage());
        $this->assertSame(['path' => 'foo', 'disk' => 'local', 'driver' => 'local'], $span->getMetadata());

        $this->assertArrayHasKey(3, $breadcrumbs);
        $span = $breadcrumbs[3];
        $this->assertSame('file.delete', $span->getCategory());
        $this->assertSame('foo', $span->getMessage());
        $this->assertSame(['path' => 'foo', 'disk' => 'local', 'driver' => 'local'], $span->getMetadata());

        $this->assertArrayHasKey(4, $breadcrumbs);
        $span = $breadcrumbs[4];
        $this->assertSame('file.delete', $span->getCategory());
        $this->assertSame('2 paths', $span->getMessage());
        $this->assertSame(['paths' => ['foo', 'bar'], 'disk' => 'local', 'driver' => 'local'], $span->getMetadata());

        $this->assertArrayHasKey(5, $breadcrumbs);
        $span = $breadcrumbs[5];
        $this->assertSame('file.files', $span->getCategory());
        $this->assertNull($span->getMessage());
        $this->assertSame(['directory' => null, 'recursive' => false, 'disk' => 'local', 'driver' => 'local'], $span->getMetadata());
    }

    public function testDoesntCreateBreadcrumbsWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'filesystems.disks' => Integration::configureDisks(config('filesystems.disks'), true, false),
        ]);

        Storage::exists('foo');

        $this->assertCount(0, $this->getCurrentSentryBreadcrumbs());
    }

    public function testDriverWorksWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.dsn' => null,
            'filesystems.disks' => Integration::configureDisks(config('filesystems.disks')),
        ]);

        $disk = Storage::disk('local');

        $this->assertNotInstanceOf(DecoratedFilesystem::class, $disk);
        $this->assertFalse($disk->exists('foo'));
    }

    public function testReturnsOriginalFilesystemWhenBothOutputsAreDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'filesystems.disks' => Integration::configureDisks(config('filesystems.disks'), false, false),
        ]);

        $disk = Storage::disk('local');

        $this->assertNotInstanceOf(DecoratedFilesystem::class, $disk);
        $this->assertFalse($disk->exists('foo'));
    }

    public function testGlobalFlagsDisableTelemetryWithoutDiskOverrides(): void
    {
        $breadcrumbs = config()->array('sentry.breadcrumbs');
        $breadcrumbs['storage'] = false;
        $diskConfig = config()->array('filesystems.disks.local');
        $diskConfig['sentry_disk_name'] = 'local';
        $diskConfig['sentry_original_driver'] = $diskConfig['driver'];
        $diskConfig['driver'] = 'sentry';
        $tracing = config()->array('sentry.tracing');
        $tracing['storage'] = false;

        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs' => $breadcrumbs,
            'sentry.tracing' => $tracing,
            'filesystems.disks.local' => $diskConfig,
        ]);

        $disk = Storage::disk('local');

        $this->assertNotInstanceOf(DecoratedFilesystem::class, $disk);
        $this->assertFalse($disk->exists('foo'));
    }

    public function testResolvingDiskDoesNotModifyConfig(): void
    {
        $this->resetApplicationWithConfig([
            'filesystems.disks' => Integration::configureDisks(config('filesystems.disks')),
        ]);

        $originalConfig = config('filesystems.disks.local');

        Storage::disk('local');

        $this->assertEquals($originalConfig, config('filesystems.disks.local'));
    }

    public function testCreatesSpansWithoutExplicitConfigOption(): void
    {
        $this->resetApplicationWithConfig([
            'filesystems.disks.local' => [
                'driver' => 'sentry',
                'sentry_disk_name' => 'local',
                'sentry_original_driver' => 'local',
                'root' => storage_path('framework/testing/disks/local'),
            ],
        ]);

        $transaction = $this->startTransaction();

        Storage::exists('foo');

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertSame('file.exists', $spans[1]->getOp());
    }

    public function testCreatesBreadcrumbsWithoutExplicitConfigOption(): void
    {
        $this->resetApplicationWithConfig([
            'filesystems.disks.local' => [
                'driver' => 'sentry',
                'sentry_disk_name' => 'local',
                'sentry_original_driver' => 'local',
                'root' => storage_path('framework/testing/disks/local'),
            ],
        ]);

        Storage::exists('foo');

        $breadcrumbs = $this->getCurrentSentryBreadcrumbs();

        $this->assertCount(1, $breadcrumbs);
        $this->assertSame('file.exists', $breadcrumbs[0]->getCategory());
    }

    public function testNamedDiskUsesResolvedLogicalNameWithoutStoredConfig(): void
    {
        $this->resetApplicationWithConfig([
            'filesystems.disks.local.driver' => 'sentry',
            'filesystems.disks.local.sentry_original_driver' => 'local',
        ]);

        $this->assertFalse(Storage::disk('local')->exists('missing'));
    }

    public function testThrowsIfDiskConfigurationDoesntSpecifyDiskName(): void
    {
        // Named disks receive their name from the filesystem manager, so only a disk built
        // from configuration alone still needs the `sentry_disk_name` key.
        $this->expectExceptionMessageIs('Missing `sentry_disk_name` config key for `sentry` filesystem driver.');

        Storage::build([
            'driver' => 'sentry',
            'sentry_original_driver' => 'local',
            'root' => storage_path('framework/testing/disks/anonymous'),
        ]);
    }

    public function testThrowsIfDiskConfigurationDoesntSpecifyOriginalDriver(): void
    {
        $this->resetApplicationWithConfig([
            'filesystems.disks.local.driver' => 'sentry',
            'filesystems.disks.local.sentry_disk_name' => 'local',
        ]);

        $this->expectExceptionMessageIs('Missing `sentry_original_driver` config key for `sentry` filesystem driver.');

        Storage::disk('local');
    }

    public function testThrowsIfDiskConfigurationCreatesCircularReference(): void
    {
        $this->resetApplicationWithConfig([
            'filesystems.disks.local.driver' => 'sentry',
            'filesystems.disks.local.sentry_disk_name' => 'local',
            'filesystems.disks.local.sentry_original_driver' => 'sentry',
        ]);

        $this->expectExceptionMessageIs('`sentry_original_driver` for Sentry storage integration cannot be the `sentry` driver.');

        Storage::disk('local');
    }
}
