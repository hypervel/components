<?php

declare(strict_types=1);

namespace Hypervel\Tests\Filesystem;

use Aws\CommandInterface;
use Aws\Credentials\Credentials;
use Aws\Exception\CredentialsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use DateTimeImmutable;
use DateTimeInterface;
use Google\Cloud\Storage\Bucket;
use Google\Cloud\Storage\StorageClient as GcsClient;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Filesystem\Cloud;
use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Contracts\ObjectPool\Factory as PoolFactory;
use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Filesystem\AwsS3V3Adapter;
use Hypervel\Filesystem\ClientPooledFilesystem;
use Hypervel\Filesystem\FilesystemAdapter;
use Hypervel\Filesystem\FilesystemManager;
use Hypervel\Filesystem\FilesystemPoolProxy;
use Hypervel\Filesystem\GoogleCloudStorageAdapter;
use Hypervel\Filesystem\ReadThroughFilesystemAdapter;
use Hypervel\Foundation\Application;
use Hypervel\ObjectPool\PoolFingerprint;
use Hypervel\ObjectPool\PoolManager;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Concerns\InteractsWithExceptionTraces;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter as FlysystemS3Adapter;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\GoogleCloudStorage\GoogleCloudStorageAdapter as FlysystemGcsAdapter;
use League\Flysystem\GoogleCloudStorage\UniformBucketLevelAccessVisibility;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\PathPrefixing\PathPrefixedAdapter;
use League\Flysystem\PathTraversalDetected;
use League\Flysystem\ReadOnly\ReadOnlyFilesystemAdapter;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;
use UnitEnum;

use function array_column;
use function array_diff_key;
use function array_fill_keys;
use function array_keys;
use function array_replace;
use function array_unique;
use function Aws\serialize;
use function basename;
use function dirname;
use function file_put_contents;
use function function_exists;
use function fwrite;
use function get_resources;
use function getenv;
use function gmdate;
use function is_dir;
use function is_resource;
use function json_encode;
use function putenv;
use function rewind;
use function spl_object_id;
use function stream_get_contents;
use function strlen;
use function time;

enum FilesystemTestStringBackedDisk: string
{
    case Local = 'local';
}

enum FilesystemTestIntBackedDisk: int
{
    case Local = 1;
    case Zero = 0;
}

enum FilesystemTestUnitDisk
{
    case local;
}

class FilesystemManagerTest extends TestCase
{
    use InteractsWithExceptionTraces;
    use VerifiesDoubles;

    private string $tempDir;

    /** @var list<PoolManager> */
    private array $poolManagers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = ParallelTesting::tempDir('FilesystemManager');
        $filesystem = new Flysystem(new LocalFilesystemAdapter(dirname($this->tempDir)));
        $filesystem->deleteDirectory(basename($this->tempDir));
    }

    protected function tearDownInCoroutine(): void
    {
        foreach ($this->poolManagers as $poolManager) {
            $poolManager->purgeAll();
        }
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $filesystem = new Flysystem(
                new LocalFilesystemAdapter(dirname($this->tempDir))
            );
            $filesystem->deleteDirectory(basename($this->tempDir));
        }

        parent::tearDown();
    }

    public function testEcsS3DiskUsesExplicitEndpointAndIgnoresStaticCredentials(): void
    {
        $environment = [
            'AWS_ACCESS_KEY_ID' => 'ambient-r2-key',
            'AWS_SECRET_ACCESS_KEY' => 'ambient-r2-secret',
            'AWS_ENDPOINT_URL' => 'https://r2.example.com',
            'AWS_ENDPOINT_URL_S3' => 'https://r2.example.com',
            'AWS_CONTAINER_CREDENTIALS_RELATIVE_URI' => '',
            'AWS_CONTAINER_CREDENTIALS_FULL_URI' => 'http://192.0.2.1/credentials',
        ];
        $previous = [];

        foreach ($environment as $key => $value) {
            $previous[$key] = getenv($key);
            putenv($key . '=' . $value);
        }

        try {
            $disk = (new FilesystemManager($this->getContainer()))->build([
                'driver' => 's3',
                'credentials' => 'ecs',
                'region' => 'us-east-2',
                'bucket' => 'arn:aws:s3:us-east-2:123456789012:accesspoint/environment-bucket',
                'key' => 'disk-r2-key',
                'secret' => 'disk-r2-secret',
                'endpoint' => 'https://s3-accesspoint.us-east-2.amazonaws.com',
            ]);

            // An invalid container host fails before HTTP, rather than falling back to R2 keys.
            $this->expectException(CredentialsException::class);
            $this->expectExceptionMessage('unsupported host');

            $disk->withClient(function (S3Client $client): void {
                $this->assertSame('us-east-2', $client->getRegion());
                $this->assertSame('https://s3-accesspoint.us-east-2.amazonaws.com', (string) $client->getEndpoint());
                $client->getCredentials()->wait();
            });
        } finally {
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

    public function testS3DisksRouteAccessPointsAndR2ToTheirOwnEndpoints(): void
    {
        $previous = getenv('AWS_ENDPOINT_URL');
        putenv('AWS_ENDPOINT_URL=https://ambient.example.com');
        $manager = new FilesystemManager($this->getContainer());

        try {
            $aws = $manager->build([
                'driver' => 's3',
                'region' => 'us-east-2',
                'endpoint' => 'https://s3-accesspoint.us-east-2.amazonaws.com',
                'bucket' => 'arn:aws:s3:us-east-2:123456789012:accesspoint/environment-bucket',
                'credentials' => false,
            ]);
            $r2 = $manager->build([
                'driver' => 's3',
                'region' => 'auto',
                'endpoint' => 'https://account.r2.cloudflarestorage.com',
                'bucket' => 'archive',
                'key' => 'r2-key',
                'secret' => 'r2-secret',
            ]);

            // Serialize requests without sending them to either provider.
            foreach (['GetObject', 'PutObject', 'DeleteObject'] as $operation) {
                $awsUri = $aws->withClient(static fn (S3Client $client): string => (string) serialize($client->getCommand($operation, [
                    'Bucket' => $aws->getConfig()['bucket'], 'Key' => 'hello.txt',
                ]))->getUri());
                $r2Uri = $r2->withClient(static fn (S3Client $client): string => (string) serialize($client->getCommand($operation, [
                    'Bucket' => $r2->getConfig()['bucket'], 'Key' => 'hello.txt',
                ]))->getUri());

                $this->assertSame('https://environment-bucket-123456789012.s3-accesspoint.us-east-2.amazonaws.com/hello.txt', $awsUri);
                $this->assertSame('https://archive.account.r2.cloudflarestorage.com/hello.txt', $r2Uri);
            }
        } finally {
            putenv($previous === false ? 'AWS_ENDPOINT_URL' : 'AWS_ENDPOINT_URL=' . $previous);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testS3CredentialProviderOptionsAndMemoization(bool $clientOverride): void
    {
        $previous = getenv('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI');
        putenv('AWS_CONTAINER_CREDENTIALS_RELATIVE_URI=/credentials');
        $requests = 0;

        try {
            $config = [
                ...$this->s3DiskConfig('documents'),
                'credentials' => [
                    'provider' => 'ecs',
                    'timeout' => 7,
                    'client' => function (RequestInterface $request, array $options) use (&$requests): PromiseInterface {
                        ++$requests;
                        $this->assertEquals(7, $options['timeout']);

                        return Create::promiseFor(new Response(200, [], json_encode([
                            'AccessKeyId' => 'container-key',
                            'SecretAccessKey' => 'container-secret',
                            'Token' => 'container-token',
                            'Expiration' => gmdate('c', time() + 3600),
                        ])));
                    },
                ],
                'endpoint' => 'https://custom-s3.example.com',
                'pool' => ['fingerprint' => 'ecs-test-client'],
            ];

            if ($clientOverride) {
                $config['client']['credentials'] = $config['credentials'];
                $config['credentials'] = 'instance';
            }

            $disk = (new FilesystemManager($this->getContainer()))->build($config);

            $disk->withClient(function (S3Client $client) use (&$requests): void {
                $this->assertSame('container-key', $client->getCredentials()->wait()->getAccessKeyId());
                $this->assertSame('container-token', $client->getCredentials()->wait()->getSecurityToken());
                $this->assertSame(1, $requests);
                $this->assertSame('https://custom-s3.example.com', (string) $client->getEndpoint());
            });
        } finally {
            putenv($previous === false ? 'AWS_CONTAINER_CREDENTIALS_RELATIVE_URI' : 'AWS_CONTAINER_CREDENTIALS_RELATIVE_URI=' . $previous);
        }
    }

    public function testS3InstanceCredentialProvider(): void
    {
        $previous = getenv('AWS_EC2_METADATA_DISABLED');
        putenv('AWS_EC2_METADATA_DISABLED=true');

        try {
            $disk = (new FilesystemManager($this->getContainer()))->build([
                ...$this->s3DiskConfig('documents'),
                'credentials' => 'instance',
            ]);

            $this->expectException(CredentialsException::class);
            $this->expectExceptionMessage('EC2 metadata service access disabled');

            $disk->withClient(static fn (S3Client $client): mixed => $client->getCredentials()->wait());
        } finally {
            putenv($previous === false ? 'AWS_EC2_METADATA_DISABLED' : 'AWS_EC2_METADATA_DISABLED=' . $previous);
        }
    }

    public function testS3RejectsUnknownCredentialProviders(): void
    {
        $disk = (new FilesystemManager($this->getContainer()))->build([
            ...$this->s3DiskConfig('documents'),
            'credentials' => 'unknown',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid credential provider [unknown].');

        $disk->withClient(static fn (S3Client $client): mixed => $client->getCredentials()->wait());
    }

    public function testS3PreservesExistingCredentialConfigurations(): void
    {
        foreach ([false, ['key' => 'key', 'secret' => 'secret'], fn (): null => null] as $credentials) {
            $this->assertSame($credentials, $this->s3Config(['credentials' => $credentials])['credentials']);
        }

        $this->assertArrayNotHasKey('credentials', $this->s3Config([]));
        $this->assertSame(['key' => 'key', 'secret' => 'secret', 'token' => 'token'], $this->s3Config([
            'key' => 'key', 'secret' => 'secret', 'token' => 'token',
        ])['credentials']);
    }

    /**
     * Format S3 configuration without constructing a client.
     */
    protected function s3Config(array $config): array
    {
        return (new InspectableFilesystemManager($this->getContainer()))->formatS3ConfigForTest($config);
    }

    public function testExceptionThrownOnUnsupportedDriver(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Disk [local] does not have a configured driver.'));

        $container = $this->getContainer([
            'disks' => [
                'local' => [],
            ],
        ]);
        $filesystem = new FilesystemManager($container);

        $filesystem->disk('local');
    }

    public function testDriverNamesCannotBypassPoolingThroughCaseChanges(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Driver [FTP] is not supported.');

        (new FilesystemManager($this->getContainer()))->build(['driver' => 'FTP', 'host' => 'example.test']);
    }

    public function testCanBuildOnDemandDisk(): void
    {
        $filesystem = new FilesystemManager($this->getContainer());

        $this->assertInstanceOf(Filesystem::class, $filesystem->build($this->tempDir . '/custom'));

        $this->assertInstanceOf(Filesystem::class, $filesystem->build([
            'driver' => 'local',
            'root' => $this->tempDir . '/configured',
            'url' => 'my-custom-url',
            'visibility' => 'public',
        ]));
    }

    public function testCanSetDiskUsingEnum(): void
    {
        $filesystem = new FilesystemManager($this->getContainer());
        $filesystem->set(FilesystemManagerTestDisk::Local, $disk = Double::for(Filesystem::class)->strict());

        $this->assertSame($disk, $filesystem->disk('local'));
    }

    public function testCanForgetDiskUsingEnum(): void
    {
        $filesystem = $this->filesystemManagerWithLocalDisks();
        $filesystem->set('local', $local = Double::for(Filesystem::class)->strict());
        $filesystem->set('backup', $backup = Double::for(Filesystem::class)->strict());

        $filesystem->forgetDisk(FilesystemManagerTestDisk::Local);

        $this->assertNotSame($local, $filesystem->disk('local'));
        $this->assertSame($backup, $filesystem->disk('backup'));

        $filesystem->forgetDisk([FilesystemManagerTestDisk::Backup]);

        $this->assertNotSame($backup, $filesystem->disk('backup'));
    }

    #[TestWith([FilesystemManagerTestDisk::Local, 'local'])]
    #[TestWith([FilesystemTestUnitDisk::local, 'local'])]
    #[TestWith([FilesystemTestIntBackedDisk::Local, '1'])]
    #[TestWith([FilesystemTestIntBackedDisk::Zero, '0'])]
    public function testCanPurgeDiskUsingEnum(UnitEnum $name, string $key): void
    {
        $filesystem = $this->filesystemManagerWithLocalDisks();
        $filesystem->set($key, $local = Double::for(Filesystem::class)->strict());

        $filesystem->purge($name);

        $this->assertNotSame($local, $filesystem->disk($key));

        // An uncached integer-backed name must also reach the string-only config lookup.
        $filesystem->forgetDisk($key);
        $filesystem->purge($name);
    }

    public function testCanBuildLocalDisksThatLazilyCreateTheirRootDirectory(): void
    {
        $filesystem = new FilesystemManager($this->getContainer());
        $root = $this->tempDir . '/lazy-root';

        $disk = $filesystem->build([
            'driver' => 'local',
            'root' => $root,
            'lazy_root_creation' => true,
        ]);

        $this->assertDirectoryDoesNotExist($root);

        $disk->put('filename.txt', 'file content');

        $this->assertDirectoryExists($root);
        $this->assertSame('file content', $disk->get('filename.txt'));
    }

    public function testCanBuildLocalDisksThatEagerlyCreateTheirRootDirectory(): void
    {
        $filesystem = new FilesystemManager($this->getContainer());
        $root = $this->tempDir . '/eager-root';

        $filesystem->build([
            'driver' => 'local',
            'root' => $root,
        ]);

        $this->assertDirectoryExists($root);
    }

    public function testConfiguredOndemandDiskNameIsReserved(): void
    {
        $filesystem = new FilesystemManager($this->getContainer([
            'disks' => [
                'ondemand' => ['driver' => 'local', 'root' => $this->tempDir],
            ],
        ]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The disk name [ondemand] is reserved for on-demand disk fakes. Rename the configured disk.');

        $filesystem->disk('ondemand');
    }

    #[TestWith(['sftp'])]
    #[TestWith(['ftp'])]
    public function testCanBuildRemoteDisksThatDetectMimeTypesUsingThePath(string $driver): void
    {
        if ($driver === 'ftp' && ! function_exists('ftp_connect')) {
            $this->markTestSkipped('Swoole FTP support is not enabled.');
        }

        $filesystem = new FilesystemManager($this->getContainer());

        $disk = $filesystem->build([
            'driver' => $driver,
            'host' => 'localhost',
            'username' => 'hypervel',
            'password' => 'secret',
            'detect_mime_type_using_path' => true,
        ]);

        $this->assertSame('text/csv', $disk->mimeType('export.csv'));
    }

    public function testCanBuildReadOnlyDisks(): void
    {
        $filesystem = new FilesystemManager($this->getContainer());

        $disk = $filesystem->build([
            'driver' => 'local',
            'read-only' => true,
            'root' => $this->tempDir . '/read-only',
            'url' => 'my-custom-url',
            'visibility' => 'public',
        ]);

        file_put_contents($this->tempDir . '/read-only/path.txt', 'contents');

        // read operations work
        $this->assertSame('contents', $disk->get('path.txt'));
        $this->assertEquals(['path.txt'], $disk->files());

        // write operations fail
        $this->assertFalse($disk->put('path.txt', 'contents'));
        $this->assertFalse($disk->delete('path.txt'));
        $this->assertFalse($disk->deleteDirectory('directory'));
        $this->assertFalse($disk->prepend('path.txt', 'data'));
        $this->assertFalse($disk->append('path.txt', 'data'));
        $handle = fopen('php://memory', 'rw');
        fwrite($handle, 'content');
        $this->assertFalse($disk->writeStream('path.txt', $handle));
        fclose($handle);
    }

    public function testCanBuildScopedDisks(): void
    {
        try {
            $container = $this->getContainer([
                'disks' => [
                    'local' => [
                        'driver' => 'local',
                        'root' => $this->tempDir . '/scoped',
                    ],
                ],
            ]);
            $filesystem = new FilesystemManager($container);

            $local = $filesystem->disk('local');
            $scoped = $filesystem->build([
                'driver' => 'scoped',
                'disk' => 'local',
                'prefix' => 'path-prefix',
            ]);

            $scoped->put('dirname/filename.txt', 'file content');
            $this->assertSame('file content', $local->get('path-prefix/dirname/filename.txt'));
            $local->deleteDirectory('path-prefix');
        } finally {
            rmdir($this->tempDir . '/scoped');
        }
    }

    public function testScopedLocalDiskUsesItsNearestServedRouteForSignedUrls(): void
    {
        $container = $this->getContainer([
            'disks' => [
                'local' => [
                    'driver' => 'local',
                    'root' => $this->tempDir . '/signed-scoped',
                    'serve' => true,
                ],
                'uploads' => [
                    'driver' => 'scoped',
                    'disk' => 'local',
                    'prefix' => 'tenant',
                ],
            ],
        ]);
        $expiration = new DateTimeImmutable('+5 minutes');
        $url = Double::for(UrlGenerator::class)->strict();
        $url->expects('temporarySignedRoute')
            ->with('storage.local', Argument::same($expiration), ['path' => 'tenant/file.txt'], false)
            ->returns('/signed/file.txt');
        $url->expects('to')
            ->with('/signed/file.txt')
            ->returns('https://example.test/signed/file.txt');
        $container->instance('url', $url);

        $filesystem = new FilesystemManager($container);

        $this->assertSame(
            'https://example.test/signed/file.txt',
            $filesystem->disk('uploads')->temporaryUrl('./file.txt', $expiration),
        );

        $this->expectException(PathTraversalDetected::class);

        $filesystem->disk('uploads')->temporaryUrl('../other/secret.txt', $expiration);
    }

    public function testNestedScopedLocalDiskUsesOriginalRoutePrefixes(): void
    {
        $container = $this->getContainer([
            'disks' => [
                'local' => [
                    'driver' => 'local',
                    'root' => $this->tempDir . '/nested-signed-scoped',
                    'prefix' => 'root',
                    'serve' => true,
                ],
                'tenant' => [
                    'driver' => 'scoped',
                    'disk' => 'local',
                    'prefix' => 'tenant',
                ],
                'documents' => [
                    'driver' => 'scoped',
                    'disk' => 'tenant',
                    'prefix' => 'documents',
                ],
            ],
        ]);
        $expiration = new DateTimeImmutable('+5 minutes');
        $url = Double::for(UrlGenerator::class)->strict();
        $url->expects('temporarySignedRoute')
            ->with('storage.local', Argument::same($expiration), ['path' => 'tenant/documents/file.txt'], false)
            ->returns('/signed/file.txt');
        $url->expects('to')
            ->with('/signed/file.txt')
            ->returns('https://example.test/signed/file.txt');
        $container->instance('url', $url);
        $filesystem = new FilesystemManager($container);
        $disk = $filesystem->disk('documents');

        $this->assertSame('root/tenant/documents', $disk->getConfig()['prefix']);
        $this->assertSame(
            'https://example.test/signed/file.txt',
            $disk->temporaryUrl('file.txt', $expiration),
        );
    }

    public function testNestedScopedDiskComposesStoragePrefixesWithTheBaseSeparatorOnce(): void
    {
        $container = $this->getContainer([
            'disks' => [
                'local' => [
                    'driver' => 'local',
                    'root' => $this->tempDir . '/nested-scoped-separator',
                    'prefix' => 'root',
                    'directory_separator' => '\\',
                ],
                'tenant' => [
                    'driver' => 'scoped',
                    'disk' => 'local',
                    'prefix' => 'tenant',
                ],
                'documents' => [
                    'driver' => 'scoped',
                    'disk' => 'tenant',
                    'prefix' => 'documents',
                ],
            ],
        ]);

        $disk = (new FilesystemManager($container))->disk('documents');

        $this->assertSame('root\tenant\documents', $disk->getConfig()['prefix']);
    }

    public function testAnonymousScopedDiskCanUseANamedServedAncestorRoute(): void
    {
        $container = $this->getContainer([
            'disks' => [
                'local' => [
                    'driver' => 'local',
                    'root' => $this->tempDir . '/anonymous-signed-scoped',
                    'serve' => true,
                ],
            ],
        ]);
        $expiration = new DateTimeImmutable('+5 minutes');
        $url = Double::for(UrlGenerator::class)->strict();
        $url->expects('temporarySignedRoute')
            ->with('storage.local', Argument::same($expiration), ['path' => 'tenant/file.txt'], false)
            ->returns('/signed/file.txt');
        $url->expects('to')
            ->with('/signed/file.txt')
            ->returns('https://example.test/signed/file.txt');
        $container->instance('url', $url);
        $filesystem = new FilesystemManager($container);
        $disk = $filesystem->build([
            'driver' => 'scoped',
            'disk' => 'local',
            'prefix' => 'tenant',
        ]);

        $this->assertSame(
            'https://example.test/signed/file.txt',
            $disk->temporaryUrl('file.txt', $expiration),
        );
    }

    public function testScopedDiskPreservesViewBehaviorAndPoolOverrides(): void
    {
        $container = $this->getContainer([
            'disks' => [
                'local' => [
                    'driver' => 'local',
                    'root' => $this->tempDir . '/scoped-overrides',
                    'visibility' => 'public',
                    'throw' => true,
                    'report' => false,
                ],
                'archive' => [
                    'driver' => 'scoped',
                    'disk' => 'local',
                    'prefix' => 'archive',
                    'visibility' => 'private',
                    'throw' => false,
                    'report' => true,
                    'read-only' => true,
                    'pool' => [
                        'fingerprint' => 'archive-view',
                        'max_objects' => 3,
                    ],
                ],
            ],
        ]);
        Container::setInstance($container);
        $exceptionHandler = Double::for(ExceptionHandler::class)->strict();
        $exceptionHandler->expects('report')->with(Argument::type(UnableToWriteFile::class));
        $container->instance(ExceptionHandler::class, $exceptionHandler);
        $filesystem = (new FilesystemManager($container))->addPoolableDriver('local');
        $disk = $filesystem->disk('archive');

        $this->assertInstanceOf(FilesystemPoolProxy::class, $disk);
        $this->assertSame('private', $disk->getConfig()['visibility']);
        $this->assertFalse($disk->getConfig()['throw']);
        $this->assertTrue($disk->getConfig()['report']);
        $this->assertTrue($disk->getConfig()['read-only']);
        $this->assertSame(PoolFingerprint::fromExplicit('archive-view'), $disk->getDefinition()->fingerprint);
        $this->assertSame(3, $disk->getDefinition()->options->maxObjects);
        $this->assertFalse($disk->put('file.txt', 'contents'));
    }

    public function testDisksDoNotExposePoolConstructionMetadata(): void
    {
        $manager = (new FilesystemManager($this->getContainer()))->addPoolableDriver('local');
        $direct = (new FilesystemManager($this->getContainer()))->build([
            'driver' => 'local',
            'root' => $this->tempDir . '/unpooled-local',
            'pool' => ['max_objects' => 2],
        ]);
        $wholeDriverPooled = $manager->build([
            'driver' => 'local',
            'root' => $this->tempDir . '/pooled-local',
            'pool' => ['max_objects' => 2],
        ]);
        $clientPooled = $manager->build([
            ...$this->s3DiskConfig('pooled-cloud'),
            'pool' => ['max_objects' => 2],
        ]);

        $this->assertInstanceOf(FilesystemPoolProxy::class, $wholeDriverPooled);
        $this->assertInstanceOf(ClientPooledFilesystem::class, $clientPooled);
        $this->assertArrayNotHasKey('pool', $direct->getConfig());
        $this->assertArrayNotHasKey('pool', $wholeDriverPooled->getConfig());
        $this->assertArrayNotHasKey('pool', $clientPooled->getConfig());
    }

    public function testServedOuterScopedDiskUsesItsOwnRouteWithoutAPathPrefix(): void
    {
        $container = $this->getContainer([
            'disks' => [
                'local' => [
                    'driver' => 'local',
                    'root' => $this->tempDir . '/served-outer-scoped',
                    'serve' => true,
                ],
                'uploads' => [
                    'driver' => 'scoped',
                    'disk' => 'local',
                    'prefix' => 'tenant',
                    'serve' => true,
                ],
            ],
        ]);
        $expiration = new DateTimeImmutable('+5 minutes');
        $url = Double::for(UrlGenerator::class)->strict();
        $url->expects('temporarySignedRoute')
            ->with('storage.uploads', Argument::same($expiration), ['path' => 'file.txt'], false)
            ->returns('/signed/file.txt');
        $url->expects('to')
            ->with('/signed/file.txt')
            ->returns('https://example.test/signed/file.txt');
        $container->instance('url', $url);

        $filesystem = new FilesystemManager($container);

        $this->assertSame(
            'https://example.test/signed/file.txt',
            $filesystem->disk('uploads')->temporaryUrl('file.txt', $expiration),
        );
    }

    public function testAnonymousServedLocalDiskCannotClaimAConfiguredRoute(): void
    {
        $filesystem = new FilesystemManager($this->getContainer());
        $disk = $filesystem->build([
            'driver' => 'local',
            'root' => $this->tempDir . '/anonymous-served',
            'serve' => true,
        ]);

        $this->assertFalse($disk->providesTemporaryUrls());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('This disk does not have a registered file-serving route.');

        $disk->temporaryUrl('file.txt', new DateTimeImmutable('+5 minutes'));
    }

    public function testNamedOnDemandLocalDiskUsesTheMatchingConfiguredRoute(): void
    {
        $config = [
            'driver' => 'local',
            'root' => $this->tempDir . '/named-on-demand-served',
            'serve' => true,
        ];
        $container = $this->getContainer(['disks' => ['public' => $config]]);
        $expiration = new DateTimeImmutable('+5 minutes');
        $url = Double::for(UrlGenerator::class)->strict();
        $url->expects('temporarySignedRoute')
            ->with('storage.public', Argument::same($expiration), ['path' => 'file.txt'], false)
            ->returns('/signed/file.txt');
        $url->expects('to')
            ->with('/signed/file.txt')
            ->returns('https://example.test/signed/file.txt');
        $container->instance('url', $url);

        $disk = (new FilesystemManager($container))->build($config, 'public');

        $this->assertSame(
            'https://example.test/signed/file.txt',
            $disk->temporaryUrl('file.txt', $expiration),
        );
    }

    public function testCanBuildScopedDiskFromScopedDisk(): void
    {
        try {
            $container = $this->getContainer([
                'disks' => [
                    'local' => [
                        'driver' => 'local',
                        'root' => $this->tempDir . '/nested-scoped',
                    ],
                    'scoped-from-root' => [
                        'driver' => 'scoped',
                        'disk' => 'local',
                        'prefix' => 'scoped-from-root-prefix',
                    ],
                ],
            ]);
            $filesystem = new FilesystemManager($container);

            $root = $filesystem->disk('local');
            $nestedScoped = $filesystem->build([
                'driver' => 'scoped',
                'disk' => 'scoped-from-root',
                'prefix' => 'nested-scoped-prefix',
            ]);

            $nestedScoped->put('dirname/filename.txt', 'file content');
            $this->assertSame('file content', $root->get('scoped-from-root-prefix/nested-scoped-prefix/dirname/filename.txt'));
            $root->deleteDirectory('scoped-from-root-prefix');
        } finally {
            rmdir($this->tempDir . '/nested-scoped');
        }
    }

    public function testCanBuildScopedDisksWithVisibility(): void
    {
        try {
            $container = $this->getContainer([
                'disks' => [
                    'local' => [
                        'driver' => 'local',
                        'root' => $this->tempDir . '/visibility-scoped',
                        'visibility' => 'public',
                    ],
                ],
            ]);
            $filesystem = new FilesystemManager($container);

            $scoped = $filesystem->build([
                'driver' => 'scoped',
                'disk' => 'local',
                'prefix' => 'path-prefix',
                'visibility' => 'private',
            ]);

            $scoped->put('dirname/filename.txt', 'file content');

            $this->assertSame('private', $scoped->getVisibility('dirname/filename.txt'));
        } finally {
            unlink($this->tempDir . '/visibility-scoped/path-prefix/dirname/filename.txt');
            rmdir($this->tempDir . '/visibility-scoped/path-prefix/dirname');
            rmdir($this->tempDir . '/visibility-scoped/path-prefix');
            rmdir($this->tempDir . '/visibility-scoped');
        }
    }

    public function testCanBuildScopedDisksWithThrow(): void
    {
        try {
            $container = $this->getContainer([
                'disks' => [
                    'local' => [
                        'driver' => 'local',
                        'root' => $this->tempDir . '/throw-scoped',
                        'throw' => false,
                    ],
                ],
            ]);
            $filesystem = new FilesystemManager($container);

            $scoped = $filesystem->build([
                'driver' => 'scoped',
                'disk' => 'local',
                'prefix' => 'path-prefix',
                'throw' => true,
            ]);

            $this->expectException(UnableToReadFile::class);
            $scoped->get('dirname/filename.txt');
        } finally {
            rmdir($this->tempDir . '/throw-scoped');
        }
    }

    public function testCanBuildInlineScopedDisks(): void
    {
        try {
            $filesystem = new FilesystemManager($this->getContainer());

            $scoped = $filesystem->build([
                'driver' => 'scoped',
                'disk' => [
                    'driver' => 'local',
                    'root' => $this->tempDir . '/inline-scoped',
                ],
                'prefix' => 'path-prefix',
            ]);

            $scoped->put('dirname/filename.txt', 'file content');
            $this->assertDirectoryExists($this->tempDir . '/inline-scoped/path-prefix');
            $this->assertSame('file content', file_get_contents($this->tempDir . '/inline-scoped/path-prefix/dirname/filename.txt'));
        } finally {
            unlink($this->tempDir . '/inline-scoped/path-prefix/dirname/filename.txt');
            rmdir($this->tempDir . '/inline-scoped/path-prefix/dirname');
            rmdir($this->tempDir . '/inline-scoped/path-prefix');
            rmdir($this->tempDir . '/inline-scoped');
        }
    }

    public function testCanBuildReadThroughDisks(): void
    {
        $filesystem = $this->readThroughFilesystemManager();
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $readThrough = $filesystem->disk('read-through');

        $fallback->put('fallback.txt', 'fallback contents');
        $fallback->put('hidden-from-listing.txt', 'contents');
        $primary->put('primary.txt', 'primary contents');
        $primary->put('preferred.txt', 'primary version');
        $fallback->put('preferred.txt', 'fallback version');

        $this->assertTrue($readThrough->exists('fallback.txt'));
        $this->assertSame(strlen('fallback contents'), $readThrough->size('fallback.txt'));
        $this->assertTrue($primary->missing('fallback.txt'));
        $this->assertSame(['preferred.txt', 'primary.txt'], $readThrough->files());

        $this->assertSame('fallback contents', $readThrough->get('fallback.txt'));
        $this->assertSame('fallback contents', $primary->get('fallback.txt'));
        $this->assertSame('primary version', $readThrough->get('preferred.txt'));

        $readThrough->put('written.txt', 'written contents');

        $this->assertSame('written contents', $primary->get('written.txt'));
        $this->assertTrue($fallback->missing('written.txt'));
    }

    public function testReadThroughDisksPromoteStreams(): void
    {
        $filesystem = $this->readThroughFilesystemManager();
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $readThrough = $filesystem->disk('read-through');

        $fallback->put('stream.txt', 'stream contents');
        $stream = $readThrough->readStream('stream.txt');

        try {
            $this->assertSame('stream contents', stream_get_contents($stream));
            $this->assertSame('stream contents', $primary->get('stream.txt'));
        } finally {
            fclose($stream);
        }
    }

    public function testReadThroughDisksDoNotCopyWhenDisabled(): void
    {
        $filesystem = $this->readThroughFilesystemManager(['copy' => false]);
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $readThrough = $filesystem->disk('read-through');

        $fallback->put('fallback.txt', 'fallback contents');

        $this->assertSame('fallback contents', $readThrough->get('fallback.txt'));
        $this->assertTrue($primary->missing('fallback.txt'));

        $fallback->put('stream.txt', 'stream contents');
        $stream = $readThrough->readStream('stream.txt');

        try {
            $this->assertSame('stream contents', stream_get_contents($stream));
            $this->assertTrue($primary->missing('stream.txt'));
        } finally {
            fclose($stream);
        }
    }

    public function testReadThroughDisksDeleteFilesFromBothDisks(): void
    {
        $filesystem = $this->readThroughFilesystemManager();
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $readThrough = $filesystem->disk('read-through');

        $fallback->put('file.txt', 'contents');
        $readThrough->get('file.txt');

        $this->assertTrue($readThrough->delete('file.txt'));
        $this->assertTrue($primary->missing('file.txt'));
        $this->assertTrue($fallback->missing('file.txt'));
        $this->assertTrue($readThrough->missing('file.txt'));
    }

    public function testReadThroughDisksDeleteDirectoriesFromBothDisks(): void
    {
        $filesystem = $this->readThroughFilesystemManager();
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $readThrough = $filesystem->disk('read-through');

        $primary->put('directory/primary.txt', 'primary contents');
        $fallback->put('directory/fallback.txt', 'fallback contents');

        $this->assertTrue($readThrough->deleteDirectory('directory'));
        $this->assertTrue($primary->directoryMissing('directory'));
        $this->assertTrue($fallback->directoryMissing('directory'));
        $this->assertTrue($readThrough->directoryMissing('directory'));
    }

    public function testReadThroughDisksDoNotResurrectMovedFiles(): void
    {
        $filesystem = $this->readThroughFilesystemManager();
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $readThrough = $filesystem->disk('read-through');

        $fallback->put('source.txt', 'contents');
        $readThrough->get('source.txt');

        $this->assertTrue($readThrough->move('source.txt', 'destination.txt'));
        $this->assertSame('contents', $primary->get('destination.txt'));
        $this->assertTrue($primary->missing('source.txt'));
        $this->assertTrue($fallback->missing('source.txt'));
        $this->assertTrue($readThrough->missing('source.txt'));
    }

    public function testReadThroughDisksMoveFilesThatOnlyExistOnTheFallbackDisk(): void
    {
        $filesystem = $this->readThroughFilesystemManager();
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $readThrough = $filesystem->disk('read-through');

        $fallback->put('source.txt', 'contents');

        $this->assertTrue($readThrough->move('source.txt', 'destination.txt'));
        $this->assertSame('contents', $primary->get('destination.txt'));
        $this->assertTrue($fallback->missing('source.txt'));
        $this->assertTrue($readThrough->missing('source.txt'));
    }

    public function testReadThroughDisksCopyFilesThatOnlyExistOnTheFallbackDisk(): void
    {
        $filesystem = $this->readThroughFilesystemManager();
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $readThrough = $filesystem->disk('read-through');

        $fallback->put('source.txt', 'contents');

        $this->assertTrue($readThrough->copy('source.txt', 'destination.txt'));
        $this->assertSame('contents', $primary->get('destination.txt'));
        $this->assertSame('contents', $fallback->get('source.txt'));
        $this->assertSame('contents', $readThrough->get('source.txt'));
    }

    public function testReadThroughDisksCopyFromTheFallbackDiskWithoutPromotingTheSourceWhenDisabled(): void
    {
        $filesystem = $this->readThroughFilesystemManager(['copy' => false]);
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $readThrough = $filesystem->disk('read-through');

        $fallback->put('source.txt', 'contents');

        $this->assertTrue($readThrough->copy('source.txt', 'destination.txt'));
        $this->assertSame('contents', $primary->get('destination.txt'));
        $this->assertTrue($primary->missing('source.txt'));
        $this->assertSame('contents', $fallback->get('source.txt'));

        $this->assertTrue($readThrough->move('source.txt', 'moved.txt'));
        $this->assertSame('contents', $primary->get('moved.txt'));
        $this->assertTrue($primary->missing('source.txt'));
        $this->assertTrue($fallback->missing('source.txt'));
    }

    public function testReadThroughDisksFailToMoveOrCopyMissingFiles(): void
    {
        $readThrough = $this->readThroughFilesystemManager()->disk('read-through');

        $this->assertFalse($readThrough->move('missing.txt', 'destination.txt'));
        $this->assertFalse($readThrough->copy('missing.txt', 'destination.txt'));
    }

    public function testReadThroughDisksFailToMoveOrCopyWhenThePrimaryDiskIsUnwritable(): void
    {
        $filesystem = $this->readThroughFilesystemManager([
            'primary' => [
                'driver' => 'local',
                'root' => $this->tempDir . '/read-only-primary',
                'read-only' => true,
            ],
        ]);
        $fallback = $filesystem->disk('fallback');
        $readThrough = $filesystem->disk('read-through');
        $fallback->put('source.txt', 'contents');

        $this->assertFalse($readThrough->move('source.txt', 'destination.txt'));
        $this->assertFalse($readThrough->copy('source.txt', 'destination.txt'));
        $this->assertSame('contents', $fallback->get('source.txt'));
    }

    public function testReadThroughDiskPromotionFailuresAreBestEffortByDefault(): void
    {
        $filesystem = $this->readThroughFilesystemManager([
            'primary' => [
                'driver' => 'local',
                'root' => $this->tempDir . '/read-only-primary',
                'read-only' => true,
            ],
        ]);
        $filesystem->disk('fallback')->put('fallback.txt', 'fallback contents');

        $this->assertSame('fallback contents', $filesystem->disk('read-through')->get('fallback.txt'));

        $stream = $filesystem->disk('read-through')->readStream('fallback.txt');

        try {
            $this->assertSame('fallback contents', stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
    }

    #[TestWith([false], 'direct cancellation')]
    #[TestWith([true], 'wrapped cancellation')]
    public function testReadThroughPromotionCancellationClosesOwnedStreams(bool $wrapped): void
    {
        $initialStreamIds = array_keys(get_resources('stream'));
        $source = fopen('php://temp', 'w+b');
        fwrite($source, 'contents');
        rewind($source);
        $temporary = null;
        $cancellation = new CanceledException('promotion canceled');
        $failure = $wrapped ? UnableToWriteFile::atLocation('file.txt', previous: $cancellation) : $cancellation;
        $primary = Double::for(FilesystemOperator::class)->strict();
        $primary->expects('fileExists')->times(2)->with('file.txt')->returns(false);
        $primary->expects('writeStream')->resolves(
            static function (string $path, mixed $stream) use (&$temporary, $failure): never {
                $temporary = $stream;

                throw $failure;
            },
        );
        $fallback = Double::for(FilesystemOperator::class)->strict();
        $fallback->expects('readStream')->with('file.txt')->returns($source);
        $fallback->expects('visibility')->with('file.txt')->returns('private');
        $adapter = new ReadThroughFilesystemAdapter($primary, $fallback);

        $caught = null;

        try {
            try {
                $adapter->readStream('file.txt');
            } catch (Throwable $exception) {
                $caught = $exception;
            }

            $this->assertSame($failure, $caught);
            $this->assertFalse(is_resource($source));
            $this->assertNotNull($temporary);
            $this->assertFalse(is_resource($temporary));
            $this->assertCount(
                0,
                array_diff_key(get_resources('stream'), array_fill_keys($initialStreamIds, true)),
            );
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }

            if (is_resource($temporary)) {
                fclose($temporary);
            }
        }
    }

    public function testReadThroughPromotionPreservesWrappedCancellationForStringReads(): void
    {
        $failure = UnableToWriteFile::atLocation('file.txt', previous: new CanceledException);
        $primary = Double::for(FilesystemOperator::class)->strict();
        $primary->expects('fileExists')->times(2)->with('file.txt')->returns(false);
        $primary->expects('write')->with('file.txt', 'contents', ['visibility' => 'private'])->throws($failure);
        $fallback = Double::for(FilesystemOperator::class)->strict();
        $fallback->expects('read')->with('file.txt')->returns('contents');
        $fallback->expects('visibility')->with('file.txt')->returns('private');
        $adapter = new ReadThroughFilesystemAdapter($primary, $fallback);
        $caught = null;

        try {
            $adapter->read('file.txt');
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($failure, $caught);
    }

    public function testReadThroughPromotionPreservesCancellationWhileRetrievingVisibility(): void
    {
        $failure = UnableToRetrieveMetadata::visibility('file.txt', previous: new CanceledException);
        $primary = Double::for(FilesystemOperator::class)->strict();
        $primary->expects('fileExists')->with('file.txt')->returns(false);
        $fallback = Double::for(FilesystemOperator::class)->strict();
        $fallback->expects('read')->with('file.txt')->returns('contents');
        $fallback->expects('visibility')->with('file.txt')->throws($failure);
        $caught = null;

        try {
            (new ReadThroughFilesystemAdapter($primary, $fallback))->read('file.txt');
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($failure, $caught);
    }

    #[DataProvider('closingPromotionResults')]
    public function testReadThroughPromotionRetainsItsStreamWhenThePrimaryClosesItsInput(bool $fails): void
    {
        $filesystem = $this->readThroughFilesystemManager();
        $fallback = $filesystem->disk('fallback');
        $fallback->put('file.txt', 'fallback contents');
        $primary = Double::for(FilesystemOperator::class)->strict();
        $primary->expects('fileExists')->times(2)->with('file.txt')->returns(false);
        $primary->expects('writeStream')->resolves(
            function (string $path, mixed $stream) use ($fails): void {
                $this->assertSame('file.txt', $path);
                $this->assertSame('fallback contents', stream_get_contents($stream));
                fclose($stream);

                if ($fails) {
                    throw UnableToWriteFile::atLocation($path);
                }
            },
        );
        $adapter = new ReadThroughFilesystemAdapter($primary, $fallback->getDriver());
        $stream = $adapter->readStream('file.txt');

        try {
            $this->assertIsResource($stream);
            $this->assertSame('fallback contents', stream_get_contents($stream));
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Provide upload outcomes that close the supplied stream.
     */
    public static function closingPromotionResults(): array
    {
        return ['success' => [false], 'failure' => [true]];
    }

    #[DataProvider('fallbackTransferMethods')]
    public function testReadThroughFallbackTransfersAllowThePrimaryToCloseItsInput(string $method): void
    {
        $filesystem = $this->readThroughFilesystemManager();
        $fallback = $filesystem->disk('fallback');
        $fallback->put('source.txt', 'contents');
        $primary = Double::for(FilesystemOperator::class)->strict();
        $primary->expects('fileExists')->with('source.txt')->returns(false);
        $primary->expects('writeStream')->resolves(
            function (string $path, mixed $stream, array $config): void {
                $this->assertSame('destination.txt', $path);
                $this->assertSame('contents', stream_get_contents($stream));
                fclose($stream);
            },
        );
        $adapter = new ReadThroughFilesystemAdapter($primary, $fallback->getDriver());
        $driver = new Flysystem($adapter);

        $driver->{$method}('source.txt', 'destination.txt');

        $this->assertSame($method === 'copy', $fallback->exists('source.txt'));
    }

    /**
     * Provide transfers from a fallback disk.
     */
    public static function fallbackTransferMethods(): array
    {
        return [['copy'], ['move']];
    }

    public function testReadThroughDiskCanThrowOnPromotionFailures(): void
    {
        $filesystem = $this->readThroughFilesystemManager([
            'primary' => [
                'driver' => 'local',
                'root' => $this->tempDir . '/read-only-primary',
                'read-only' => true,
            ],
            'throw' => true,
            'throw_on_promotion_failure' => true,
        ]);
        $filesystem->disk('fallback')->put('fallback.txt', 'fallback contents');

        $this->expectException(UnableToReadFile::class);

        $filesystem->disk('read-through')->get('fallback.txt');
    }

    public function testReadThroughDisksSetVisibilityOnTheDiskContainingTheFile(): void
    {
        $filesystem = $this->readThroughFilesystemManager();
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $readThrough = $filesystem->disk('read-through');
        $fallback->put('fallback.txt', 'fallback contents');
        $primary->put('primary.txt', 'primary contents');

        $this->assertTrue($readThrough->setVisibility('fallback.txt', 'private'));
        $this->assertSame('private', $fallback->getVisibility('fallback.txt'));
        $this->assertSame('private', $readThrough->getVisibility('fallback.txt'));
        $this->assertTrue($primary->missing('fallback.txt'));
        $this->assertTrue($readThrough->setVisibility('primary.txt', 'private'));
        $this->assertSame('private', $primary->getVisibility('primary.txt'));
    }

    public function testReadThroughDisksRetainFallbackVisibilityWhenPromotingFiles(): void
    {
        $filesystem = $this->readThroughFilesystemManager([], ['visibility' => 'public']);
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $readThrough = $filesystem->disk('read-through');

        $fallback->put('private.txt', 'private contents', 'private');
        $fallback->put('private-stream.txt', 'private contents', 'private');
        $fallback->put('public.txt', 'public contents', 'public');

        $this->assertSame('private contents', $readThrough->get('private.txt'));
        $this->assertSame('private', $primary->getVisibility('private.txt'));

        $stream = $readThrough->readStream('private-stream.txt');
        $this->assertSame('private contents', stream_get_contents($stream));
        fclose($stream);
        $this->assertSame('private', $primary->getVisibility('private-stream.txt'));

        $this->assertSame('public contents', $readThrough->get('public.txt'));
        $this->assertSame('public', $primary->getVisibility('public.txt'));
    }

    public function testReadThroughDisksRetainFallbackVisibilityWhenCopyingOrMovingFiles(): void
    {
        $filesystem = $this->readThroughFilesystemManager([], ['visibility' => 'public']);
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $readThrough = $filesystem->disk('read-through');

        $fallback->put('copy.txt', 'contents', 'private');
        $fallback->put('move.txt', 'contents', 'private');

        $this->assertTrue($readThrough->copy('copy.txt', 'copied.txt'));
        $this->assertSame('private', $primary->getVisibility('copied.txt'));

        $this->assertTrue($readThrough->move('move.txt', 'moved.txt'));
        $this->assertSame('private', $primary->getVisibility('moved.txt'));
    }

    public function testReadThroughDisksHonorVisibilityOptionsWhenCopyingFallbackFiles(): void
    {
        $filesystem = $this->readThroughFilesystemManager([], ['visibility' => 'public']);
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $driver = $filesystem->disk('read-through')->getDriver();

        $fallback->put('source.txt', 'contents', 'private');

        $driver->copy('source.txt', 'explicit.txt', ['visibility' => 'public']);
        $this->assertSame('public', $primary->getVisibility('explicit.txt'));

        $driver->copy('source.txt', 'not-retained.txt', ['retain_visibility' => false]);
        $this->assertSame('public', $primary->getVisibility('not-retained.txt'));
    }

    public function testReadThroughDisksDoNotRetainFallbackVisibilityWhenDisabled(): void
    {
        $filesystem = $this->readThroughFilesystemManager(['retain_visibility' => false], ['visibility' => 'public']);
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $readThrough = $filesystem->disk('read-through');

        $fallback->put('promoted.txt', 'contents', 'private');
        $fallback->put('copy.txt', 'contents', 'private');

        $this->assertSame('contents', $readThrough->get('promoted.txt'));
        $this->assertSame('public', $primary->getVisibility('promoted.txt'));

        $this->assertTrue($readThrough->copy('copy.txt', 'copied.txt'));
        $this->assertSame('public', $primary->getVisibility('copied.txt'));
    }

    #[TestWith([[], ['retain_visibility' => false], [], 'public'])]
    #[TestWith([[], [], ['retain_visibility' => false], 'public'])]
    #[TestWith([[], [], ['endpoint' => 'https://account.r2.cloudflarestorage.com'], 'public'])]
    #[TestWith([['retain_visibility' => true], [], ['retain_visibility' => false], 'private'])]
    public function testReadThroughDisksInheritDisabledVisibilityRetentionFromTheirDisks(
        array $readThroughConfig,
        array $primaryConfig,
        array $fallbackConfig,
        string $expectedVisibility,
    ): void {
        $filesystem = $this->readThroughFilesystemManager(
            $readThroughConfig,
            ['visibility' => 'public', ...$primaryConfig],
            $fallbackConfig,
        );
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $readThrough = $filesystem->disk('read-through');

        $fallback->put('promoted.txt', 'contents', 'private');

        $this->assertSame('contents', $readThrough->get('promoted.txt'));
        $this->assertSame($expectedVisibility, $primary->getVisibility('promoted.txt'));
    }

    public function testReadThroughDisksFailToCopyOrMoveFallbackFilesWhenVisibilityCannotBeRetrieved(): void
    {
        $primary = new Flysystem(new LocalFilesystemAdapter($this->tempDir . '/primary'));
        $fallbackRoot = $this->tempDir . '/fallback';
        $fallback = new Flysystem(new class($fallbackRoot) extends LocalFilesystemAdapter {
            public function visibility(string $path): FileAttributes
            {
                throw UnableToRetrieveMetadata::visibility($path);
            }
        });
        $readThrough = new Flysystem(new ReadThroughFilesystemAdapter($primary, $fallback));

        $fallback->write('source.txt', 'contents');

        try {
            $readThrough->copy('source.txt', 'copied.txt');
            $this->fail('Expected the copy to fail.');
        } catch (UnableToCopyFile) {
            $this->assertFalse($primary->fileExists('copied.txt'));
        }

        try {
            $readThrough->move('source.txt', 'moved.txt');
            $this->fail('Expected the move to fail.');
        } catch (UnableToMoveFile) {
            $this->assertFalse($primary->fileExists('moved.txt'));
            $this->assertTrue($fallback->fileExists('source.txt'));
        }

        (new Flysystem(new ReadThroughFilesystemAdapter($primary, $fallback, retainVisibility: false)))->copy('source.txt', 'copied.txt');
        $this->assertSame('contents', $primary->read('copied.txt'));

        $this->assertSame('contents', $readThrough->read('source.txt'));
        $this->assertTrue($primary->fileExists('source.txt'));
    }

    public function testReadThroughDisksPromoteAndCopyFilesWithoutAPortableVisibility(): void
    {
        $primary = new Flysystem(new LocalFilesystemAdapter($this->tempDir . '/primary'));
        $fallback = new Flysystem(new class($this->tempDir . '/fallback') extends LocalFilesystemAdapter {
            public function visibility(string $path): FileAttributes
            {
                return new FileAttributes($path, visibility: UniformBucketLevelAccessVisibility::NO_PREDEFINED_VISIBILITY);
            }
        });
        $readThrough = new Flysystem(new ReadThroughFilesystemAdapter($primary, $fallback, throwOnPromotionFailure: true));

        $fallback->write('source.txt', 'contents');

        $readThrough->copy('source.txt', 'copied.txt');
        $this->assertSame('contents', $primary->read('copied.txt'));

        $this->assertSame('contents', $readThrough->read('source.txt'));
        $this->assertSame('contents', $primary->read('source.txt'));
    }

    public function testReadThroughDisksDelegateUrlsToTheDiskContainingTheFile(): void
    {
        $filesystem = $this->readThroughFilesystemManager([], [
            'url' => 'https://primary.test',
        ], [
            'url' => 'https://fallback.test',
        ]);
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $readThrough = $filesystem->disk('read-through');
        $expiration = CarbonImmutable::create(2026, 8, 11);

        $primary->put('primary.txt', 'primary contents');
        $fallback->put('fallback.txt', 'fallback contents');
        $primary->buildTemporaryUrlsUsing(fn (string $path, DateTimeInterface $expiration, array $options): string => 'primary/' . $path . '/' . $options['version']);
        $fallback->buildTemporaryUrlsUsing(fn (string $path, DateTimeInterface $expiration, array $options): string => 'fallback/' . $path . '/' . $options['version']);
        $primary->buildTemporaryUploadUrlsUsing(fn (string $path, DateTimeInterface $expiration, array $options): array => [
            'url' => 'upload/' . $path . '/' . $options['version'],
            'headers' => ['X-Test' => 'header'],
        ]);

        $this->assertSame('https://primary.test/primary.txt', $readThrough->url('primary.txt'));
        $this->assertSame('https://fallback.test/fallback.txt', $readThrough->url('fallback.txt'));
        $this->assertTrue($readThrough->providesTemporaryUrls());
        $this->assertSame('primary/primary.txt/1', $readThrough->temporaryUrl('primary.txt', $expiration, ['version' => 1]));
        $this->assertSame('fallback/fallback.txt/1', $readThrough->temporaryUrl('fallback.txt', $expiration, ['version' => 1]));
        $this->assertTrue($readThrough->providesTemporaryUploadUrls());
        $this->assertSame([
            'url' => 'upload/file.txt/1',
            'headers' => ['X-Test' => 'header'],
        ], $readThrough->temporaryUploadUrl('file.txt', $expiration, ['version' => 1]));
    }

    public function testReadThroughDisksPreserveOuterAndSidePrefixes(): void
    {
        $filesystem = $this->readThroughFilesystemManager(['prefix' => 'outer', 'copy' => false], [
            'prefix' => 'primary-prefix',
            'url' => 'https://primary.test',
        ], [
            'prefix' => 'fallback-prefix',
            'url' => 'https://fallback.test',
        ]);
        $primary = $filesystem->disk('primary');
        $fallback = $filesystem->disk('fallback');
        $primary->put('outer/primary.txt', 'primary contents');
        $fallback->put('outer/fallback.txt', 'fallback contents');
        $primary->buildTemporaryUrlsUsing(fn (string $path): string => 'primary/' . $path);
        $fallback->buildTemporaryUrlsUsing(fn (string $path): string => 'fallback/' . $path);
        $primary->buildTemporaryUploadUrlsUsing(fn (string $path): array => ['url' => 'upload/' . $path]);
        $readThrough = $filesystem->disk('read-through');
        $expiration = new DateTimeImmutable('+1 hour');

        $this->assertSame('primary contents', $readThrough->get('primary.txt'));
        $this->assertSame('fallback contents', $readThrough->get('fallback.txt'));
        $this->assertSame('https://primary.test/primary-prefix/outer/primary.txt', $readThrough->url('primary.txt'));
        $this->assertSame('https://fallback.test/fallback-prefix/outer/fallback.txt', $readThrough->url('fallback.txt'));
        $this->assertSame($primary->path('outer/primary.txt'), $readThrough->path('primary.txt'));
        $this->assertSame('primary/outer/primary.txt', $readThrough->temporaryUrl('primary.txt', $expiration));
        $this->assertSame('fallback/outer/fallback.txt', $readThrough->temporaryUrl('fallback.txt', $expiration));
        $this->assertSame(['url' => 'upload/outer/new.txt'], $readThrough->temporaryUploadUrl('new.txt', $expiration));

        $this->expectException(PathTraversalDetected::class);

        $readThrough->url('../secret.txt');
    }

    public function testReadThroughDisksUseTheirOwnUrlCallbacksBeforeRawAdapterHooks(): void
    {
        $filesystem = $this->readThroughFilesystemManager(['prefix' => 'outer'], ['driver' => 'custom-url']);
        $root = $this->tempDir . '/primary';
        $filesystem->extend('custom-url', static function () use ($root): FilesystemAdapter {
            $adapter = new class($root) extends LocalFilesystemAdapter {
                /**
                 * Provide a raw adapter URL that must not override the composite callback.
                 */
                public function getTemporaryUrl(string $path, DateTimeInterface $expiration, array $options): string
                {
                    return 'raw-adapter-url';
                }
            };

            return new FilesystemAdapter(new Flysystem($adapter), $adapter, ['root' => $root]);
        });
        $readThrough = $filesystem->disk('read-through');
        $readThrough->buildTemporaryUrlsUsing(fn (string $path): string => 'composite/' . $path);

        $this->assertSame('composite/file.txt', $readThrough->temporaryUrl('file.txt', new DateTimeImmutable('+1 hour')));
    }

    #[DataProvider('readThroughCycles')]
    public function testReadThroughDisksRejectCircularConfiguration(array $disks, string $message): void
    {
        $disks['legacy'] = ['driver' => 'local', 'root' => $this->tempDir . '/legacy'];
        $filesystem = new FilesystemManager($this->getContainer(['disks' => $disks]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($message);

        $filesystem->disk('assets');
    }

    /**
     * Provide circular read-through configurations.
     */
    public static function readThroughCycles(): array
    {
        return [
            'self' => [[
                'assets' => ['driver' => 'read-through', 'primary' => 'assets', 'fallback' => 'legacy'],
            ], 'Read-through disk [assets] cannot reference itself.'],
            'two disks' => [[
                'assets' => ['driver' => 'read-through', 'primary' => 'other', 'fallback' => 'legacy'],
                'other' => ['driver' => 'read-through', 'primary' => 'assets', 'fallback' => 'legacy'],
            ], 'Circular read-through disk definition detected: assets -> other -> assets.'],
            'inline scoped side' => [[
                'assets' => [
                    'driver' => 'read-through',
                    'primary' => ['driver' => 'scoped', 'disk' => 'assets', 'prefix' => 'cache'],
                    'fallback' => 'legacy',
                ],
            ], 'Circular read-through disk definition detected: assets -> (on-demand) -> (on-demand).'],
        ];
    }

    public function testReadThroughConstructionCanRetryAfterASideFails(): void
    {
        $filesystem = $this->readThroughFilesystemManager([], ['driver' => 'retry']);
        $attempts = 0;
        $root = $this->tempDir . '/primary';
        $filesystem->extend('retry', static function () use (&$attempts, $root): FilesystemAdapter {
            if (++$attempts === 1) {
                throw new RuntimeException('side unavailable');
            }

            $adapter = new LocalFilesystemAdapter($root);

            return new FilesystemAdapter(new Flysystem($adapter), $adapter);
        });

        try {
            $filesystem->disk('read-through');
            $this->fail('Expected the first side construction to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('side unavailable', $exception->getMessage());
        }

        $this->assertTrue($filesystem->disk('read-through')->put('file.txt', 'contents'));
        $this->assertSame('contents', $filesystem->disk('primary')->get('file.txt'));
    }

    #[TestWith([false], 'unpooled custom cloud disk')]
    #[TestWith([true], 'pooled custom cloud disk')]
    public function testReadThroughDisksRejectNonFlysystemCloudSides(bool $poolable): void
    {
        $filesystem = $this->readThroughFilesystemManager([], ['driver' => 'custom-cloud']);
        $filesystem->extend(
            'custom-cloud',
            static fn (): Cloud => Double::for(Cloud::class)->strict(),
            poolable: $poolable,
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Read-through disks must be Flysystem-backed.');

        $filesystem->disk('read-through');
    }

    public function testCustomDriverClosureBoundObjectIsFilesystemManager(): void
    {
        $container = $this->getContainer([
            'disks' => [
                __CLASS__ => [
                    'driver' => __CLASS__,
                ],
            ],
        ]);
        $manager = new FilesystemManager($container);
        $boundObject = null;
        $root = $this->tempDir;
        $manager->extend(__CLASS__, function () use (&$boundObject, $root): Filesystem {
            $boundObject = $this;
            $adapter = new LocalFilesystemAdapter($root);

            return new FilesystemAdapter(new Flysystem($adapter), $adapter);
        });

        $this->assertInstanceOf(Filesystem::class, $manager->disk(__CLASS__));
        $this->assertSame($manager, $boundObject);
    }

    public function testCustomDriverStaticClosure(): void
    {
        $manager = new FilesystemManager($this->getContainer([
            'disks' => [
                __CLASS__ => [
                    'driver' => __CLASS__,
                ],
            ],
        ]));
        $adapter = new LocalFilesystemAdapter($this->tempDir);
        $driver = new FilesystemAdapter(new Flysystem($adapter), $adapter);

        $manager->extend(__CLASS__, static fn (): Filesystem => $driver);
        $this->assertSame($driver, $manager->disk(__CLASS__));
    }

    public function testInvokableObjectDriverClosure(): void
    {
        $manager = new FilesystemManager($this->getContainer([
            'disks' => [
                __CLASS__ => [
                    'driver' => __CLASS__,
                ],
            ],
        ]));
        $adapter = new LocalFilesystemAdapter($this->tempDir);
        $driver = new FilesystemAdapter(new Flysystem($adapter), $adapter);
        $creator = new CustomFilesystemDriver($driver);

        $manager->extend(__CLASS__, $creator(...));
        $this->assertSame($driver, $manager->disk(__CLASS__));
    }

    public function testCustomDriversMustReturnFilesystemImplementations(): void
    {
        $manager = new FilesystemManager($this->getContainer([
            'disks' => [
                'invalid' => ['driver' => 'invalid'],
            ],
        ]));
        $manager->extend('invalid', fn (): stdClass => new stdClass);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains(
            'Custom filesystem driver [invalid] must return an instance of [' . Filesystem::class . '].'
        );

        $manager->disk('invalid');
    }

    public function testPoolableDriver(): void
    {
        $container = $this->getContainer([
            'disks' => [
                'local' => [
                    'driver' => 'local',
                    'root' => $this->tempDir,
                ],
            ],
        ]);
        $filesystem = (new FilesystemManager($container))
            ->addPoolableDriver('local');

        Container::setInstance($container);

        $this->assertInstanceOf(FilesystemPoolProxy::class, $filesystem->disk('local'));
    }

    #[TestWith(['ftp'])]
    #[TestWith(['sftp'])]
    public function testConnectionHoldingDisksArePooledWhole(string $driver): void
    {
        // Each adapter keeps one connection, which concurrent coroutines must not share.
        $filesystem = new FilesystemManager($this->getContainer([
            'disks' => [
                'remote' => [
                    'driver' => $driver,
                    'host' => 'files.example.com',
                    'username' => 'hypervel',
                ],
            ],
        ]));

        $this->assertInstanceOf(FilesystemPoolProxy::class, $filesystem->disk('remote'));
    }

    public function testS3DisksWithTheSameClientConfigShareOneClientPoolAcrossBuckets(): void
    {
        $container = $this->getContainer([
            'disks' => [
                'documents' => $this->s3DiskConfig('documents'),
                'archives' => $this->s3DiskConfig('archives'),
            ],
        ]);
        Container::setInstance($container);
        $manager = new FilesystemManager($container);
        $documents = $manager->disk('documents');
        $archives = $manager->disk('archives');

        $this->assertInstanceOf(ClientPooledFilesystem::class, $documents);
        $this->assertInstanceOf(ClientPooledFilesystem::class, $archives);
        $this->assertSame($documents->getPoolName(), $archives->getPoolName());

        $documentsClient = $documents->withClient(static fn (object $client): object => $client);
        $archivesClient = $archives->withClient(static fn (object $client): object => $client);

        $this->assertSame($documentsClient, $archivesClient);
        $this->assertCount(1, $container->make(PoolFactory::class)->getPools());
    }

    public function testNamedS3ProvidersKeepStableAndDistinctClientPools(): void
    {
        $container = $this->getContainer();
        $manager = new FilesystemManager($container);
        $poolNames = [];

        foreach (['ecs', 'instance', ['provider' => 'ecs', 'timeout' => 2], ['provider' => 'ecs', 'timeout' => 3]] as $credentials) {
            $config = [...$this->s3DiskConfig('documents'), 'credentials' => $credentials];
            $first = $manager->build($config);
            $second = $manager->build([...$config, 'bucket' => 'archives']);

            $this->assertSame($first->getPoolName(), $second->getPoolName());
            $this->assertSame(
                $first->withClient(static fn (S3Client $client): int => spl_object_id($client)),
                $second->withClient(static fn (S3Client $client): int => spl_object_id($client)),
            );
            $poolNames[] = $first->getPoolName();
        }

        $this->assertCount(4, array_unique($poolNames));
        $this->assertCount(4, $container->make(PoolFactory::class)->getPools());
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testS3ArrayCallableCredentialsTakePrecedenceOverLegacyKeys(bool $nested, bool $clientOverride): void
    {
        $provider = new class {
            /**
             * Return credentials from the explicitly configured provider.
             */
            public function resolve(): PromiseInterface
            {
                return Create::promiseFor(new Credentials('provider-key', 'provider-secret'));
            }
        };
        $credentials = [$provider, 'resolve'];
        $config = [
            ...$this->s3DiskConfig('documents', 'legacy-key'),
            'credentials' => $nested ? ['provider' => $credentials] : $credentials,
            'pool' => ['fingerprint' => 'array-provider'],
        ];

        if ($clientOverride) {
            $config['client']['credentials'] = $config['credentials'];
            unset($config['credentials']);
        }

        $disk = (new FilesystemManager($this->getContainer()))->build($config);

        $this->assertSame('provider-key', $disk->withClient(
            static fn (S3Client $client): string => $client->getCredentials()->wait()->getAccessKeyId(),
        ));
    }

    public function testS3DisksWithDifferentCredentialsUseDifferentClientPools(): void
    {
        $container = $this->getContainer([
            'disks' => [
                'first' => $this->s3DiskConfig('documents', 'first-key'),
                'second' => $this->s3DiskConfig('documents', 'second-key'),
            ],
        ]);
        Container::setInstance($container);
        $manager = new FilesystemManager($container);
        $first = $manager->disk('first');
        $second = $manager->disk('second');

        $this->assertNotSame($first->getPoolName(), $second->getPoolName());
        $this->assertNotSame(
            $first->withClient(static fn (object $client): object => $client),
            $second->withClient(static fn (object $client): object => $client),
        );
        $this->assertCount(2, $container->make(PoolFactory::class)->getPools());
    }

    public function testRepeatedOnDemandS3BuildsConvergeWithoutNameCollisions(): void
    {
        $container = $this->getContainer();
        Container::setInstance($container);
        $manager = new FilesystemManager($container);
        $config = $this->s3DiskConfig('documents');
        $first = $manager->build($config);
        $second = $manager->build($config);

        $this->assertInstanceOf(ClientPooledFilesystem::class, $first);
        $this->assertInstanceOf(ClientPooledFilesystem::class, $second);
        $this->assertSame($first->getPoolName(), $second->getPoolName());
        $this->assertSame(
            $first->withClient(static fn (object $client): object => $client),
            $second->withClient(static fn (object $client): object => $client),
        );
    }

    public function testExplicitPoolNamesAndFingerprintsDeclareConstructionEquivalence(): void
    {
        $namedFirst = $this->s3DiskConfig('first-bucket', 'first-key');
        $namedFirst['pool'] = ['name' => 'shared-account', 'fingerprint' => 'account-v1'];
        $namedSecond = $this->s3DiskConfig('second-bucket', 'second-key');
        $namedSecond['pool'] = ['name' => 'shared-account', 'fingerprint' => 'account-v1'];
        $fingerprintedFirst = $this->s3DiskConfig('third-bucket', 'third-key');
        $fingerprintedFirst['pool'] = ['fingerprint' => 'declared-equivalent'];
        $fingerprintedSecond = $this->s3DiskConfig('fourth-bucket', 'fourth-key');
        $fingerprintedSecond['pool'] = ['fingerprint' => 'declared-equivalent'];
        $container = $this->getContainer([
            'disks' => [
                'named-first' => $namedFirst,
                'named-second' => $namedSecond,
                'fingerprinted-first' => $fingerprintedFirst,
                'fingerprinted-second' => $fingerprintedSecond,
            ],
        ]);
        Container::setInstance($container);
        $manager = new FilesystemManager($container);
        $firstNamed = $manager->disk('named-first');
        $secondNamed = $manager->disk('named-second');
        $firstFingerprinted = $manager->disk('fingerprinted-first');
        $secondFingerprinted = $manager->disk('fingerprinted-second');

        $this->assertSame(FilesystemManager::class . ':named:shared-account', $firstNamed->getPoolName());
        $this->assertSame($firstNamed->getPoolName(), $secondNamed->getPoolName());
        $this->assertSame($firstFingerprinted->getPoolName(), $secondFingerprinted->getPoolName());
        $this->assertNotSame($firstNamed->getPoolName(), $firstFingerprinted->getPoolName());
        $this->assertSame(
            $firstNamed->withClient(static fn (object $client): object => $client),
            $secondNamed->withClient(static fn (object $client): object => $client),
        );
        $this->assertSame(
            $firstFingerprinted->withClient(static fn (object $client): object => $client),
            $secondFingerprinted->withClient(static fn (object $client): object => $client),
        );
    }

    public function testObjectClientOptionsRequireAnExplicitFingerprint(): void
    {
        $config = [
            'driver' => 'gcs',
            'bucket' => 'documents',
            'client' => ['credentialsFetcher' => new stdClass],
        ];
        $container = $this->getContainer([
            'disks' => ['documents' => $config],
        ]);
        $manager = new FilesystemManager($container);

        try {
            $manager->disk('documents');
            $this->fail('Expected the object-valued client config to require an explicit fingerprint.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('credentialsFetcher', $exception->getMessage());
            $this->assertStringContainsString('fingerprint', $exception->getMessage());
        }

        $config['pool'] = ['fingerprint' => 'credentials-provider-v1'];
        $container = $this->getContainer([
            'disks' => ['documents' => $config],
        ]);

        $this->assertInstanceOf(
            ClientPooledFilesystem::class,
            (new FilesystemManager($container))->disk('documents'),
        );
    }

    public function testConvergedDisksRejectConflictingPoolOptions(): void
    {
        $firstConfig = $this->s3DiskConfig('documents');
        $firstConfig['pool'] = ['max_objects' => 1];
        $secondConfig = $this->s3DiskConfig('archives');
        $secondConfig['pool'] = ['max_objects' => 2];
        $container = $this->getContainer([
            'disks' => [
                'first' => $firstConfig,
                'second' => $secondConfig,
            ],
        ]);
        Container::setInstance($container);
        $manager = new FilesystemManager($container);
        $first = $manager->disk('first');
        $second = $manager->disk('second');
        $first->withClient(static fn (object $client): object => $client);

        try {
            $second->withClient(static fn (object $client): object => $client);
            $this->fail('Expected conflicting pool options to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('different options', $exception->getMessage());
            $this->assertStringContainsString('max_objects', $exception->getMessage());
        }
    }

    public function testScopedClientPoolOptionsMustMatchTheBaseDisk(): void
    {
        $baseConfig = $this->s3DiskConfig('documents');
        $baseConfig['pool'] = ['max_objects' => 1];
        $container = $this->getContainer([
            'disks' => [
                'cloud' => $baseConfig,
                'archive' => [
                    'driver' => 'scoped',
                    'disk' => 'cloud',
                    'prefix' => 'archive',
                    'pool' => ['max_objects' => 2],
                ],
            ],
        ]);
        Container::setInstance($container);
        $manager = new FilesystemManager($container);
        $manager->disk('cloud')->withClient(static fn (object $client): object => $client);

        try {
            $manager->disk('archive')->withClient(static fn (object $client): object => $client);
            $this->fail('Expected conflicting scoped client pool options to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('different options', $exception->getMessage());
            $this->assertStringContainsString('max_objects', $exception->getMessage());
        }
    }

    public function testForgetDiskDropsOnlyTheWrapperAndPreservesTheSharedPool(): void
    {
        $container = $this->getContainer([
            'disks' => ['documents' => $this->s3DiskConfig('documents')],
        ]);
        Container::setInstance($container);
        $manager = new FilesystemManager($container);
        $first = $manager->disk('documents');
        $firstClient = $first->withClient(static fn (object $client): object => $client);
        $identity = $first->getPoolName();

        $manager->forgetDisk('documents');
        $second = $manager->disk('documents');

        $this->assertNotSame($first, $second);
        $this->assertTrue($container->make(PoolFactory::class)->has($identity));
        $this->assertSame(
            $firstClient,
            $second->withClient(static fn (object $client): object => $client),
        );
    }

    public function testPurgeClosesCachedAndNeverCachedClientPools(): void
    {
        $container = $this->getContainer([
            'disks' => [
                'documents' => $this->s3DiskConfig('documents'),
                'archives' => $this->s3DiskConfig('archives'),
            ],
        ]);
        Container::setInstance($container);
        $manager = new FilesystemManager($container);
        $documents = $manager->disk('documents');
        $documents->withClient(static fn (object $client): object => $client);
        $identity = $documents->getPoolName();

        $manager->purge('documents');

        $this->assertFalse($container->make(PoolFactory::class)->has($identity));

        $manager->build($this->s3DiskConfig('archives'))
            ->withClient(static fn (object $client): object => $client);
        $this->assertTrue($container->make(PoolFactory::class)->has($identity));

        $manager->purge('archives');

        $this->assertFalse($container->make(PoolFactory::class)->has($identity));
    }

    public function testPurgeRejectsAnUnsupportedConfiguredDriver(): void
    {
        $manager = new FilesystemManager($this->getContainer([
            'disks' => [
                'missing' => ['driver' => 'missing'],
            ],
        ]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Driver [missing] is not supported.');

        $manager->purge('missing');
    }

    public function testDiskConfigIsHiddenFromExceptionTraces(): void
    {
        $config = ['driver' => 'missing', 'secret' => 'secret-access-key'];
        $manager = new FilesystemManager($this->getContainer(['disks' => ['missing' => $config]]));

        $this->assertTraceArgumentsHide('secret-access-key', fn () => $manager->disk('missing'));
        $this->assertTraceArgumentsHide('secret-access-key', fn () => $manager->build($config));
    }

    public function testNeverCachedScopedPurgeClosesAClientPoolCreatedThroughEveryEquivalentPath(): void
    {
        foreach (['parent disk', 'another scoped disk', 'on-demand build'] as $source) {
            $container = $this->getContainer([
                'disks' => [
                    'cloud' => $this->s3DiskConfig('documents'),
                    'target' => [
                        'driver' => 'scoped',
                        'disk' => 'cloud',
                        'prefix' => 'target',
                    ],
                    'other' => [
                        'driver' => 'scoped',
                        'disk' => 'cloud',
                        'prefix' => 'other',
                    ],
                ],
            ]);
            Container::setInstance($container);
            $manager = new FilesystemManager($container);
            $disk = match ($source) {
                'parent disk' => $manager->disk('cloud'),
                'another scoped disk' => $manager->disk('other'),
                'on-demand build' => $manager->build($this->s3DiskConfig('archives')),
            };
            $disk->withClient(static fn (object $client): object => $client);
            $identity = $disk->getPoolName();

            $this->assertTrue($container->make(PoolFactory::class)->has($identity), $source);

            $manager->purge('target');

            $this->assertFalse($container->make(PoolFactory::class)->has($identity), $source);
        }
    }

    public function testForgottenScopedPurgeUsesTheConfiguredNameForWholeDriverPools(): void
    {
        $scopedConfig = [
            'driver' => 'scoped',
            'disk' => 'local',
            'prefix' => 'tenant',
        ];
        $container = $this->getContainer([
            'disks' => [
                'local' => [
                    'driver' => 'local',
                    'root' => $this->tempDir . '/scoped-pool-name',
                ],
                'target' => $scopedConfig,
            ],
        ]);
        Container::setInstance($container);
        $manager = (new FilesystemManager($container))->addPoolableDriver('local');
        $disk = $manager->disk('target');

        $this->assertFalse($disk->exists('missing.txt'));
        $identity = $disk->getPoolName();
        $this->assertTrue($container->make(PoolFactory::class)->has($identity));

        $manager->forgetDisk('target');
        $manager->purge('target');

        $this->assertFalse($container->make(PoolFactory::class)->has($identity));
    }

    public function testPurgingNamedScopedDiskLeavesAnonymousWholeDriverPoolAlone(): void
    {
        $scopedConfig = [
            'driver' => 'scoped',
            'disk' => 'local',
            'prefix' => 'tenant',
        ];
        $container = $this->getContainer([
            'disks' => [
                'local' => [
                    'driver' => 'local',
                    'root' => $this->tempDir . '/scoped-pool-isolation',
                ],
                'target' => $scopedConfig,
            ],
        ]);
        Container::setInstance($container);
        $manager = (new FilesystemManager($container))->addPoolableDriver('local');
        $named = $manager->disk('target');
        $anonymous = $manager->build($scopedConfig);

        $this->assertFalse($named->exists('named-missing.txt'));
        $this->assertFalse($anonymous->exists('anonymous-missing.txt'));
        $namedIdentity = $named->getPoolName();
        $anonymousIdentity = $anonymous->getPoolName();
        $this->assertNotSame($namedIdentity, $anonymousIdentity);

        $manager->forgetDisk('target');
        $manager->purge('target');

        $pools = $container->make(PoolFactory::class);
        $this->assertFalse($pools->has($namedIdentity));
        $this->assertTrue($pools->has($anonymousIdentity));
    }

    public function testNestedScopedDisksComposePrefixesAndPurgeTheSameClientPool(): void
    {
        $outerConfig = [
            'driver' => 'scoped',
            'disk' => 'inner',
            'prefix' => 'outer',
        ];
        $container = $this->getContainer([
            'disks' => [
                'cloud' => $this->s3DiskConfig('documents'),
                'inner' => [
                    'driver' => 'scoped',
                    'disk' => 'cloud',
                    'prefix' => 'inner',
                ],
                'outer' => $outerConfig,
            ],
        ]);
        Container::setInstance($container);
        $manager = new FilesystemManager($container);
        $disk = $manager->build($outerConfig);

        $this->assertSame('inner' . DIRECTORY_SEPARATOR . 'outer', $disk->getConfig()['prefix']);
        $disk->withClient(static fn (object $client): object => $client);
        $identity = $disk->getPoolName();
        $this->assertTrue($container->make(PoolFactory::class)->has($identity));

        $manager->purge('outer');

        $this->assertFalse($container->make(PoolFactory::class)->has($identity));
    }

    public function testCachedScopedPurgeClosesItsClientPool(): void
    {
        $container = $this->getContainer([
            'disks' => [
                'cloud' => $this->s3DiskConfig('documents'),
                'scoped' => [
                    'driver' => 'scoped',
                    'disk' => 'cloud',
                    'prefix' => 'tenant',
                ],
            ],
        ]);
        Container::setInstance($container);
        $manager = new FilesystemManager($container);
        $disk = $manager->disk('scoped');
        $disk->withClient(static fn (object $client): object => $client);
        $identity = $disk->getPoolName();

        $manager->purge('scoped');

        $this->assertFalse($container->make(PoolFactory::class)->has($identity));
    }

    public function testCircularNamedScopedDiskDefinitionsAreRejected(): void
    {
        $container = $this->getContainer([
            'disks' => [
                'first' => [
                    'driver' => 'scoped',
                    'disk' => 'second',
                    'prefix' => 'first',
                ],
                'second' => [
                    'driver' => 'scoped',
                    'disk' => 'first',
                    'prefix' => 'second',
                ],
            ],
        ]);
        $manager = new FilesystemManager($container);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Circular scoped disk definition detected: second -> first -> second.');

        $manager->disk('first');
    }

    public function testScopedDiskConfigurationIsValidatedBeforeExpansion(): void
    {
        $cases = [
            'missing disk' => [
                [
                    'driver' => 'scoped',
                    'prefix' => 'tenant',
                ],
                'Scoped disk is missing "disk" configuration option.',
            ],
            'missing prefix' => [
                [
                    'driver' => 'scoped',
                    'disk' => 'local',
                ],
                'Scoped disk is missing "prefix" configuration option.',
            ],
            'disk' => [
                [
                    'driver' => 'scoped',
                    'disk' => 123,
                    'prefix' => 'tenant',
                ],
                'Scoped disk "disk" configuration option must be a disk name or configuration array.',
            ],
            'prefix' => [
                [
                    'driver' => 'scoped',
                    'disk' => [
                        'driver' => 'local',
                        'root' => $this->tempDir,
                    ],
                    'prefix' => 123,
                ],
                'Scoped disk "prefix" configuration option must be a string.',
            ],
            'missing named parent' => [
                [
                    'driver' => 'scoped',
                    'disk' => 'missing-parent',
                    'prefix' => 'tenant',
                ],
                'Disk [missing-parent] does not have a configured driver.',
            ],
        ];

        foreach ($cases as $name => [$config, $message]) {
            try {
                (new FilesystemManager($this->getContainer()))->build($config);
                $this->fail("Expected the scoped [{$name}] type to be rejected.");
            } catch (InvalidArgumentException $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        }
    }

    public function testScopedInlineBaseWithoutADriverNamesTheRequestingDisk(): void
    {
        $config = [
            'driver' => 'scoped',
            'disk' => ['root' => $this->tempDir],
            'prefix' => 'tenant',
        ];
        $cases = [
            'Disk [ondemand] does not have a configured driver.' => fn () => (new FilesystemManager($this->getContainer()))->build($config),
            'Disk [named-child] does not have a configured driver.' => fn () => (new FilesystemManager($this->getContainer([
                'disks' => ['named-child' => $config],
            ])))->disk('named-child'),
        ];

        foreach ($cases as $expectedMessage => $operation) {
            $failure = null;

            try {
                $operation();
            } catch (InvalidArgumentException $exception) {
                $failure = $exception;
            }

            $this->assertInstanceOf(InvalidArgumentException::class, $failure);
            $this->assertSame($expectedMessage, $failure->getMessage());
        }
    }

    public function testCustomCreatorsReceiveTheExactLogicalName(): void
    {
        $config = [
            'driver' => 'custom',
            'root' => $this->tempDir . '/custom-names',
        ];
        $container = $this->getContainer();
        $received = [];
        $manager = new FilesystemManager($container);
        $manager->extend('custom', function (Container $app, array $config, ?string $name) use (&$received): FilesystemAdapter {
            $received[] = $name;
            $adapter = new LocalFilesystemAdapter($config['root']);

            return new FilesystemAdapter(new Flysystem($adapter), $adapter, $config);
        });

        $manager->build($config);
        $manager->build($config, 'uploads');
        $manager->build($config, 'ondemand');

        $this->assertSame([null, 'uploads', 'ondemand'], $received);
    }

    public function testProtectedCustomCreatorRemainsCallableWithOneArgument(): void
    {
        $receivedName = 'unset';
        $manager = new InspectableFilesystemManager($this->getContainer());
        $manager->extend('custom', function (Container $app, array $config, ?string $name) use (&$receivedName): FilesystemAdapter {
            $receivedName = $name;
            $adapter = new LocalFilesystemAdapter($config['root']);

            return new FilesystemAdapter(new Flysystem($adapter), $adapter, $config);
        });

        $manager->callCustomCreatorForTest([
            'driver' => 'custom',
            'root' => $this->tempDir . '/custom-one-argument',
        ]);

        $this->assertNull($receivedName);
    }

    public function testCustomPoolableDriversIncludeLogicalNamesAndExcludePoolMetadata(): void
    {
        $root = $this->tempDir . '/custom-pooled';
        $config = [
            'driver' => 'custom-pooled',
            'root' => $root,
            'marker' => 'same',
            'pool' => ['max_objects' => 2],
        ];
        $container = $this->getContainer([
            'disks' => [
                'first' => $config,
                'second' => $config,
            ],
        ]);
        Container::setInstance($container);
        $received = [];
        $manager = new FilesystemManager($container);
        $manager->extend('custom-pooled', function (Container $app, array $config, ?string $name) use (&$received): FilesystemAdapter {
            $received[] = [$config, $name];
            $adapter = new LocalFilesystemAdapter($config['root']);

            return new FilesystemAdapter(new Flysystem($adapter), $adapter, $config);
        }, poolable: true);
        $first = $manager->disk('first');
        $second = $manager->disk('second');
        $anonymous = $manager->build($config);
        $namedOndemand = $manager->build($config, 'ondemand');

        $this->assertInstanceOf(FilesystemPoolProxy::class, $first);
        $this->assertNotSame($first->getPoolName(), $second->getPoolName());
        $this->assertNotSame($anonymous->getPoolName(), $namedOndemand->getPoolName());
        $this->assertFalse($first->exists('missing.txt'));
        $this->assertFalse($second->exists('missing.txt'));
        $this->assertFalse($anonymous->exists('missing.txt'));
        $this->assertFalse($namedOndemand->exists('missing.txt'));
        $this->assertSame(['first', 'second', null, 'ondemand'], array_column($received, 1));

        foreach ($received as [$receivedConfig]) {
            $this->assertArrayNotHasKey('pool', $receivedConfig);
            $this->assertSame('same', $receivedConfig['marker']);
        }
    }

    public function testCustomDriversThatAreNotPoolableReceiveTheirPoolOptions(): void
    {
        $container = $this->getContainer([
            'disks' => [
                'custom' => [
                    'driver' => 'custom',
                    'root' => $this->tempDir . '/custom-unpooled',
                    'pool' => ['max_objects' => 2],
                ],
                'scoped-custom' => [
                    'driver' => 'scoped',
                    'disk' => 'custom',
                    'prefix' => 'scoped',
                    'pool' => ['max_objects' => 3],
                ],
            ],
        ]);
        Container::setInstance($container);
        $received = [];
        $manager = new FilesystemManager($container);
        $manager->extend('custom', function (Container $app, array $config) use (&$received): FilesystemAdapter {
            $received[] = $config['pool'] ?? null;
            $adapter = new LocalFilesystemAdapter($config['root']);

            return new FilesystemAdapter(new Flysystem($adapter), $adapter, $config);
        });

        $this->assertNotInstanceOf(FilesystemPoolProxy::class, $manager->disk('custom'));
        $manager->disk('scoped-custom');

        // A scoped disk's own pool options replace its base disk's, as for every scoped option.
        $this->assertSame([['max_objects' => 2], ['max_objects' => 3]], $received);
    }

    public function testPoolableBuiltInDriversIncludeTheLogicalNameInConstructionIdentity(): void
    {
        $config = [
            'driver' => 'local',
            'root' => $this->tempDir . '/shared-root',
            'serve' => true,
        ];
        $container = $this->getContainer([
            'disks' => [
                'first' => $config,
                'second' => $config,
            ],
        ]);
        $manager = (new FilesystemManager($container))->addPoolableDriver('local');

        $first = $manager->disk('first');
        $second = $manager->disk('second');
        $namedOndemand = $manager->build($config, 'ondemand');
        $anonymous = $manager->build($config);

        $this->assertInstanceOf(FilesystemPoolProxy::class, $first);
        $this->assertInstanceOf(FilesystemPoolProxy::class, $second);
        $this->assertNotSame($first->getPoolName(), $second->getPoolName());
        $this->assertNotSame($namedOndemand->getPoolName(), $anonymous->getPoolName());
    }

    public function testWholeDriverPoolsIncludeRouteOwnershipNotImpliedByEffectiveConfiguration(): void
    {
        $base = [
            'driver' => 'local',
            'root' => $this->tempDir . '/scoped-serving-pools',
            'serve' => true,
            'url' => '/served-files',
        ];
        $container = $this->getContainer([
            'disks' => [
                'served' => $base,
            ],
        ]);
        $manager = (new FilesystemManager($container))->addPoolableDriver('local');
        $inlineParent = $manager->build([
            'driver' => 'scoped',
            'disk' => $base,
            'prefix' => 'tenant',
        ], 'tenant-files');
        $namedParent = $manager->build([
            'driver' => 'scoped',
            'disk' => 'served',
            'prefix' => 'tenant',
        ], 'tenant-files');

        $this->assertInstanceOf(FilesystemPoolProxy::class, $inlineParent);
        $this->assertInstanceOf(FilesystemPoolProxy::class, $namedParent);
        $this->assertSame($inlineParent->getConfig(), $namedParent->getConfig());
        $this->assertNotSame($inlineParent->getPoolName(), $namedParent->getPoolName());
    }

    public function testWholeDriverPoolsDistinguishAnonymousServingIntent(): void
    {
        $config = [
            'driver' => 'local',
            'root' => $this->tempDir . '/anonymous-serving-pools',
        ];
        $manager = (new FilesystemManager($this->getContainer()))->addPoolableDriver('local');
        $unserved = $manager->build($config);
        $served = $manager->build([...$config, 'serve' => true]);

        $this->assertInstanceOf(FilesystemPoolProxy::class, $unserved);
        $this->assertInstanceOf(FilesystemPoolProxy::class, $served);
        $this->assertNotSame($unserved->getPoolName(), $served->getPoolName());
    }

    public function testCustomS3AndGcsCreatorsUseWholeDriverPoolIdentity(): void
    {
        $root = $this->tempDir . '/custom-cloud';
        $container = $this->getContainer([
            'disks' => [
                's3-first' => [
                    'driver' => 's3',
                    'root' => $root,
                    'bucket' => 'first',
                    'region' => 'us-east-1',
                ],
                's3-second' => [
                    'driver' => 's3',
                    'root' => $root,
                    'bucket' => 'second',
                    'region' => 'us-east-1',
                ],
                'gcs-first' => [
                    'driver' => 'gcs',
                    'root' => 'first',
                    'bucket' => 'shared',
                    'project_id' => 'project',
                ],
                'gcs-second' => [
                    'driver' => 'gcs',
                    'root' => 'second',
                    'bucket' => 'shared',
                    'project_id' => 'project',
                ],
            ],
        ]);
        $manager = new FilesystemManager($container);
        $creator = static function (Container $app, array $config): FilesystemAdapter {
            $adapter = new LocalFilesystemAdapter($config['root']);

            return new FilesystemAdapter(new Flysystem($adapter), $adapter, $config);
        };
        $manager->extend('s3', $creator, poolable: true);
        $manager->extend('gcs', $creator, poolable: true);

        $this->assertNotSame(
            $manager->disk('s3-first')->getPoolName(),
            $manager->disk('s3-second')->getPoolName(),
        );
        $this->assertNotSame(
            $manager->disk('gcs-first')->getPoolName(),
            $manager->disk('gcs-second')->getPoolName(),
        );
    }

    public function testExplicitFingerprintOverridesWholeDriverConstructionIdentity(): void
    {
        $first = [
            'driver' => 'custom',
            'root' => $this->tempDir . '/explicit-first',
            'pool' => ['fingerprint' => 'shared-construction'],
        ];
        $second = [
            'driver' => 'custom',
            'root' => $this->tempDir . '/explicit-second',
            'pool' => ['fingerprint' => 'shared-construction'],
        ];
        $container = $this->getContainer([
            'disks' => ['first' => $first, 'second' => $second],
        ]);
        $manager = new FilesystemManager($container);
        $manager->extend('custom', static function (Container $app, array $config): FilesystemAdapter {
            $adapter = new LocalFilesystemAdapter($config['root']);

            return new FilesystemAdapter(new Flysystem($adapter), $adapter, $config);
        }, poolable: true);

        $this->assertSame(
            $manager->disk('first')->getPoolName(),
            $manager->disk('second')->getPoolName(),
        );
    }

    public function testScopedS3BuildsShareTheParentClientPoolWithoutCollisions(): void
    {
        $container = $this->getContainer([
            'disks' => ['cloud' => $this->s3DiskConfig('documents')],
        ]);
        Container::setInstance($container);
        $manager = new FilesystemManager($container);
        $first = $manager->build([
            'driver' => 'scoped',
            'disk' => 'cloud',
            'prefix' => 'first',
        ]);
        $second = $manager->build([
            'driver' => 'scoped',
            'disk' => 'cloud',
            'prefix' => 'second',
        ]);

        $this->assertInstanceOf(ClientPooledFilesystem::class, $first);
        $this->assertInstanceOf(ClientPooledFilesystem::class, $second);
        $this->assertSame($first->getPoolName(), $second->getPoolName());
        $this->assertSame(
            $first->withClient(static fn (object $client): object => $client),
            $second->withClient(static fn (object $client): object => $client),
        );
    }

    public function testS3ClientConfigSelectsOnlySdkArgumentsAndExplicitBlockWins(): void
    {
        $filesystem = new InspectableFilesystemManager($this->getContainer());

        $config = $filesystem->s3ClientConfigForTest([
            'bucket' => 'documents',
            'root' => 'tenant',
            'region' => 'us-east-1',
            'key' => 'key',
            'secret' => 'secret',
            'token' => 'token',
            'stream_reads' => true,
            'client' => [
                'region' => 'us-west-2',
                'endpoint' => 'https://s3.example.test',
            ],
        ]);

        $this->assertSame('latest', $config['version']);
        $this->assertSame('us-west-2', $config['region']);
        $this->assertSame('https://s3.example.test', $config['endpoint']);
        $this->assertSame(['key' => 'key', 'secret' => 'secret', 'token' => 'token'], $config['credentials']);
        $this->assertArrayNotHasKey('bucket', $config);
        $this->assertArrayNotHasKey('root', $config);
        $this->assertArrayNotHasKey('stream_reads', $config);
        $this->assertArrayNotHasKey('client', $config);
        $this->assertArrayNotHasKey('key', $config);
        $this->assertArrayNotHasKey('secret', $config);
    }

    public function testS3DiskDefaultsStreamingReadsAndAllowsOptOut(): void
    {
        $filesystem = new InspectableFilesystemManager($this->getContainer());
        $client = new S3Client([
            'credentials' => false,
            'region' => 'us-east-1',
            'version' => 'latest',
        ]);

        $default = $filesystem->buildS3DiskForTest($client, ['bucket' => 'documents']);
        $disabled = $filesystem->buildS3DiskForTest($client, [
            'bucket' => 'documents',
            'stream_reads' => false,
        ]);

        $this->assertInstanceOf(FlysystemS3Adapter::class, $default->getAdapter());
        $this->assertTrue((new ReflectionProperty(FlysystemS3Adapter::class, 'streamReads'))->getValue($default->getAdapter()));
        $this->assertFalse((new ReflectionProperty(FlysystemS3Adapter::class, 'streamReads'))->getValue($disabled->getAdapter()));
    }

    #[TestWith(['s3', null, 'private'])]
    #[TestWith(['s3', 'public', 'public-read'])]
    #[TestWith(['gcs', null, 'projectPrivate'])]
    #[TestWith(['gcs', 'public', 'publicRead'])]
    public function testShippedCloudDisksWritePrivatelyUnlessPublicVisibilityIsRequested(
        string $driver,
        ?string $visibility,
        string $expectedAcl,
    ): void {
        // The shipped configuration resolves storage_path() through the application.
        new Application($this->tempDir);
        $config = (require __DIR__ . '/../../src/foundation/config/filesystems.php')['disks'][$driver];
        $config['bucket'] = 'documents';

        if ($visibility !== null) {
            $config['visibility'] = $visibility;
        }

        $filesystem = new InspectableFilesystemManager($this->getContainer());

        if ($driver === 's3') {
            $client = new S3Client([
                'credentials' => false,
                'region' => 'us-east-1',
                'version' => 'latest',
                'handler' => new MockHandler([
                    function (CommandInterface $command) use ($expectedAcl): Result {
                        $this->assertSame('PutObject', $command->getName());
                        $this->assertSame($expectedAcl, $command['ACL']);

                        return new Result;
                    },
                ]),
            ]);
            $disk = $filesystem->buildS3DiskForTest($client, $config);
        } else {
            $bucket = Double::for(Bucket::class)->strict();
            $bucket->expects('upload')->with(
                'contents',
                Argument::satisfies(fn (array $options): bool => $options['predefinedAcl'] === $expectedAcl),
            );
            $client = Double::for(GcsClient::class)->strict();
            $client->expects('bucket')->with('documents')->returns($bucket);
            $disk = $filesystem->buildGcsDiskForTest($client, $config);
        }

        $this->assertTrue($disk->put('file.txt', 'contents'));
    }

    public function testGcsClientConfigSupportsFlatKeysAndTheFullExplicitSdkSurface(): void
    {
        $filesystem = new InspectableFilesystemManager($this->getContainer());

        $config = $filesystem->gcsClientConfigForTest([
            'bucket' => 'documents',
            'root' => 'tenant',
            'project_id' => 'flat-project',
            'key_file' => ['client_email' => 'test@example.test'],
            'api_endpoint' => 'https://flat.example.test',
            'client' => [
                'projectId' => 'explicit-project',
                'requestTimeout' => 10,
                'retries' => 2,
                'scopes' => ['scope-a'],
                'quotaProject' => 'billing-project',
            ],
        ]);

        $this->assertSame('explicit-project', $config['projectId']);
        $this->assertSame(['client_email' => 'test@example.test'], $config['keyFile']);
        $this->assertSame('https://flat.example.test', $config['apiEndpoint']);
        $this->assertSame(10, $config['requestTimeout']);
        $this->assertSame(2, $config['retries']);
        $this->assertSame(['scope-a'], $config['scopes']);
        $this->assertSame('billing-project', $config['quotaProject']);
        $this->assertArrayNotHasKey('bucket', $config);
        $this->assertArrayNotHasKey('root', $config);
        $this->assertArrayNotHasKey('client', $config);
    }

    public function testGcsDiskUsesTheSharedFlysystemStackConfiguration(): void
    {
        $bucket = Double::for(Bucket::class)->strict();
        $client = Double::for(GcsClient::class)->strict();
        $client->expects('bucket')->with('documents')->returns($bucket);
        $filesystem = new InspectableFilesystemManager($this->getContainer());
        $disk = $filesystem->buildGcsDiskForTest($client, [
            'bucket' => 'documents',
            'root' => 'account-root',
            'prefix' => 'tenant',
            'read-only' => true,
            'visibility' => 'public',
            'directory_visibility' => 'private',
            'url' => 'https://storage.example.test',
            'throw' => true,
        ]);

        $driver = $disk->getDriver();
        $driverAdapter = (new ReflectionProperty(Flysystem::class, 'adapter'))->getValue($driver);

        $this->assertInstanceOf(PathPrefixedAdapter::class, $driverAdapter);
        $this->assertSame(
            'tenant/file.txt',
            (new ReflectionProperty(PathPrefixedAdapter::class, 'prefix'))
                ->getValue($driverAdapter)
                ->prefixPath('file.txt'),
        );
        $this->assertInstanceOf(
            ReadOnlyFilesystemAdapter::class,
            (new ReflectionProperty(PathPrefixedAdapter::class, 'adapter'))->getValue($driverAdapter),
        );

        $driverConfig = (new ReflectionProperty(Flysystem::class, 'config'))->getValue($driver)->toArray();
        $this->assertSame('public', $driverConfig['visibility']);
        $this->assertSame('private', $driverConfig['directory_visibility']);
        $this->assertSame('https://storage.example.test', $driverConfig['url']);
        $this->assertArrayNotHasKey('bucket', $driverConfig);
        $this->assertArrayNotHasKey('root', $driverConfig);
        $this->assertArrayNotHasKey('prefix', $driverConfig);
        $this->assertArrayNotHasKey('read-only', $driverConfig);
        $this->assertArrayNotHasKey('throw', $driverConfig);
    }

    public function testGcsDiskDefaultsStreamingReadsAndAllowsOptOut(): void
    {
        $bucket = Double::for(Bucket::class)->strict();
        $client = Double::for(GcsClient::class)->strict();
        $client->expects('bucket')->times(2)->with('documents')->returns($bucket);
        $filesystem = new InspectableFilesystemManager($this->getContainer());

        $default = $filesystem->buildGcsDiskForTest($client, ['bucket' => 'documents']);
        $disabled = $filesystem->buildGcsDiskForTest($client, [
            'bucket' => 'documents',
            'stream_reads' => false,
        ]);

        $this->assertInstanceOf(FlysystemGcsAdapter::class, $default->getAdapter());
        $this->assertTrue((new ReflectionProperty(FlysystemGcsAdapter::class, 'streamReads'))->getValue($default->getAdapter()));
        $this->assertFalse((new ReflectionProperty(FlysystemGcsAdapter::class, 'streamReads'))->getValue($disabled->getAdapter()));
    }

    public function testUnknownExplicitClientOptionsAreRejected(): void
    {
        $filesystem = new InspectableFilesystemManager($this->getContainer());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Unknown client option(s) [typo] in the disk "client" configuration.');

        $filesystem->gcsClientConfigForTest(['client' => ['typo' => true]]);
    }

    public function testClientOptionBlockMustBeAnArray(): void
    {
        $filesystem = new InspectableFilesystemManager($this->getContainer());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('The disk "client" configuration option must be an array.');

        $filesystem->s3ClientConfigForTest(['client' => null]);
    }

    public function testS3ArgumentCacheCanBeFlushedBetweenTests(): void
    {
        $filesystem = new InspectableFilesystemManager($this->getContainer());
        $this->assertContains('version', $filesystem->s3ArgumentNamesForTest());

        FilesystemManager::flushState();

        $property = new ReflectionProperty(FilesystemManager::class, 's3ArgumentNames');
        $this->assertNull($property->getValue());
    }

    public function testDiskAcceptsStringBackedEnum(): void
    {
        $container = $this->getContainer([
            'disks' => [
                'local' => [
                    'driver' => 'local',
                    'root' => $this->tempDir,
                ],
            ],
        ]);
        $filesystem = new FilesystemManager($container);

        $disk = $filesystem->disk(FilesystemTestStringBackedDisk::Local);

        $this->assertInstanceOf(Filesystem::class, $disk);
    }

    public function testDiskAcceptsUnitEnum(): void
    {
        $container = $this->getContainer([
            'disks' => [
                'local' => [
                    'driver' => 'local',
                    'root' => $this->tempDir,
                ],
            ],
        ]);
        $filesystem = new FilesystemManager($container);

        $disk = $filesystem->disk(FilesystemTestUnitDisk::local);

        $this->assertInstanceOf(Filesystem::class, $disk);
    }

    public function testDiskWithIntBackedEnumResolvesAsString(): void
    {
        $container = $this->getContainer([
            'disks' => [
                '1' => [
                    'driver' => 'local',
                    'root' => $this->tempDir,
                ],
            ],
        ]);
        $filesystem = new FilesystemManager($container);

        // Int-backed enum value is cast to string for disk resolution
        $disk = $filesystem->disk(FilesystemTestIntBackedDisk::Local);

        $this->assertInstanceOf(Filesystem::class, $disk);
    }

    public function testDriveAcceptsStringBackedEnum(): void
    {
        $container = $this->getContainer([
            'disks' => [
                'local' => [
                    'driver' => 'local',
                    'root' => $this->tempDir,
                ],
            ],
        ]);
        $filesystem = new FilesystemManager($container);

        $disk = $filesystem->drive(FilesystemTestStringBackedDisk::Local);

        $this->assertInstanceOf(Filesystem::class, $disk);
    }

    /**
     * Create an S3 disk configuration with static credentials.
     */
    private function s3DiskConfig(string $bucket, string $key = 'test-key'): array
    {
        return [
            'driver' => 's3',
            'bucket' => $bucket,
            'region' => 'us-east-1',
            'key' => $key,
            'secret' => 'test-secret',
        ];
    }

    /**
     * Create a read-through manager with isolated local disks.
     */
    protected function readThroughFilesystemManager(
        array $readThroughConfig = [],
        array $primaryConfig = [],
        array $fallbackConfig = [],
    ): FilesystemManager {
        return new FilesystemManager($this->getContainer([
            'disks' => [
                'primary' => array_replace([
                    'driver' => 'local',
                    'root' => $this->tempDir . '/primary',
                ], $primaryConfig),
                'fallback' => array_replace([
                    'driver' => 'local',
                    'root' => $this->tempDir . '/fallback',
                ], $fallbackConfig),
                'read-through' => array_replace([
                    'driver' => 'read-through',
                    'primary' => 'primary',
                    'fallback' => 'fallback',
                ], $readThroughConfig),
            ],
        ]));
    }

    /**
     * Create a filesystem manager with isolated local disks.
     */
    protected function filesystemManagerWithLocalDisks(): FilesystemManager
    {
        return new FilesystemManager($this->getContainer([
            'disks' => [
                'local' => ['driver' => 'local', 'root' => $this->tempDir . '/local'],
                'backup' => ['driver' => 'local', 'root' => $this->tempDir . '/backup'],
                '1' => ['driver' => 'local', 'root' => $this->tempDir . '/integer'],
                '0' => ['driver' => 'local', 'root' => $this->tempDir . '/zero'],
            ],
        ]));
    }

    protected function getContainer(array $config = []): Container
    {
        $config = new Repository(['filesystems' => $config]);

        $container = new Container;
        $container->instance('config', $config);
        $container->instance(ContainerContract::class, $container);
        $container->instance(PoolFactory::class, $poolManager = new PoolManager);
        $this->poolManagers[] = $poolManager;

        return $container;
    }
}

class CustomFilesystemDriver
{
    /**
     * Create a custom filesystem driver factory.
     */
    public function __construct(private Filesystem $driver)
    {
    }

    /**
     * Return the custom filesystem driver.
     */
    public function __invoke(): Filesystem
    {
        return $this->driver;
    }
}

class InspectableFilesystemManager extends FilesystemManager
{
    /**
     * Expose S3 configuration formatting for credential assertions.
     */
    public function formatS3ConfigForTest(array $config): array
    {
        return $this->formatS3Config($config);
    }

    public function callCustomCreatorForTest(array $config): Filesystem
    {
        return $this->callCustomCreator($config);
    }

    public function s3ClientConfigForTest(array $config): array
    {
        return $this->s3ClientConfig($config);
    }

    public function gcsClientConfigForTest(array $config): array
    {
        return $this->gcsClientConfig($config);
    }

    public function buildS3DiskForTest(S3Client $client, array $config): AwsS3V3Adapter
    {
        return $this->buildS3Disk($client, $config);
    }

    public function buildGcsDiskForTest(GcsClient $client, array $config): GoogleCloudStorageAdapter
    {
        return $this->buildGcsDisk($client, $config);
    }

    public function s3ArgumentNamesForTest(): array
    {
        return static::s3ArgumentNames();
    }
}

enum FilesystemManagerTestDisk: string
{
    case Local = 'local';
    case Backup = 'backup';
}
