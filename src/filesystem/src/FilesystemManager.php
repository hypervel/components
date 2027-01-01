<?php

declare(strict_types=1);

namespace Hypervel\Filesystem;

use Aws\Credentials\CredentialProvider;
use Aws\Middleware;
use Aws\S3\S3Client;
use Closure;
use Google\Auth\HttpHandler\Guzzle7HttpHandler;
use Google\Auth\HttpHandler\HttpHandlerFactory;
use Google\Cloud\Storage\StorageClient as GcsClient;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Filesystem\Cloud;
use Hypervel\Contracts\Filesystem\Factory as FactoryContract;
use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Contracts\ObjectPool\Factory as PoolFactory;
use Hypervel\Contracts\ObjectPool\InvalidatesPool;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\CancellationError;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Filesystem\Contracts\FlysystemFilesystem;
use Hypervel\ObjectPool\Concerns\HasPoolProxy;
use Hypervel\ObjectPool\PoolDefinition;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Aws\SerializedCredentialProvider;
use Hypervel\Support\CoroutineCleanup;
use Hypervel\Support\RebindsCallbacksToSelf;
use Hypervel\Support\Str;
use InvalidArgumentException;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter as S3Adapter;
use League\Flysystem\AwsS3V3\PortableVisibilityConverter as AwsS3PortableVisibilityConverter;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\FilesystemAdapter as FlysystemAdapter;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Ftp\FtpConnectionOptions;
use League\Flysystem\GoogleCloudStorage\GoogleCloudStorageAdapter as GcsAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter as LocalAdapter;
use League\Flysystem\PathPrefixing\PathPrefixedAdapter;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;
use League\Flysystem\ReadOnly\ReadOnlyFilesystemAdapter;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use League\Flysystem\Visibility;
use Psr\Http\Message\RequestInterface;
use ReflectionException;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use UnitEnum;

use function array_column;
use function array_diff;
use function array_key_exists;
use function array_keys;
use function array_merge;
use function array_replace;
use function array_reverse;
use function array_search;
use function array_slice;
use function count;
use function Hypervel\Support\enum_value;
use function implode;
use function in_array;
use function is_array;
use function is_callable;
use function is_string;
use function ltrim;
use function rtrim;
use function spl_object_id;
use function str_contains;
use function str_replace;
use function trim;

/**
 * @method Filesystem|mixed when(null|Closure|mixed $value = null, null|callable $callback = null, null|callable $default = null)
 * @method Filesystem|mixed unless(null|Closure|mixed $value = null, null|callable $callback = null, null|callable $default = null)
 *
 * @mixin Filesystem
 * @mixin FilesystemAdapter
 */
class FilesystemManager implements FactoryContract
{
    use HasPoolProxy;
    use RebindsCallbacksToSelf;

    /**
     * The logical name used while resolving on-demand disks.
     */
    protected const string ON_DEMAND_DISK_NAME = 'ondemand';

    /**
     * The coroutine-local construction stack prefix for each manager.
     */
    protected const string READ_THROUGH_CONTEXT_KEY_PREFIX = '__filesystem.read-through.construction.';

    /**
     * Google Cloud Storage client constructor options supported by the installed SDK.
     */
    protected const array GCS_CLIENT_OPTIONS = [
        'apiEndpoint',
        'projectId',
        'authCache',
        'authCacheOptions',
        'authHttpHandler',
        'credentialsFetcher',
        'httpHandler',
        'keyFile',
        'keyFilePath',
        'requestTimeout',
        'retries',
        'retryStrategy',
        'restDelayFunction',
        'restCalcDelayFunction',
        'restRetryFunction',
        'restRetryListener',
        'scopes',
        'quotaProject',
    ];

    /** @var null|list<string> */
    protected static ?array $s3ArgumentNames = null;

    /**
     * The array of resolved filesystem drivers.
     *
     * @var array<array-key, Filesystem>
     */
    protected array $disks = [];

    /**
     * The registered custom driver creators.
     *
     * @var array<string, Closure>
     */
    protected array $customCreators = [];

    /**
     * The array of drivers which will be wrapped as pool proxies.
     *
     * @var list<string>
     */
    protected array $poolableDrivers = ['s3', 'gcs', 'ftp', 'sftp'];

    /**
     * Create a new filesystem manager instance.
     */
    public function __construct(
        protected Container $app
    ) {
    }

    /**
     * Get a filesystem instance.
     */
    public function drive(UnitEnum|string|null $name = null): Filesystem
    {
        return $this->disk($name);
    }

    /**
     * Get a filesystem instance.
     */
    public function disk(UnitEnum|string|null $name = null): Filesystem
    {
        $name = enum_value($name);
        $name = $name === null || $name === ''
            ? $this->getDefaultDriver()
            : (string) $name;

        return $this->disks[$name] = $this->get($name);
    }

    /**
     * Build an on-demand disk.
     */
    public function build(#[SensitiveParameter] array|string $config, ?string $name = null): Filesystem
    {
        if ($name === null && isset($this->disks[self::ON_DEMAND_DISK_NAME])) {
            return $this->disks[self::ON_DEMAND_DISK_NAME];
        }

        $config = is_array($config) ? $config : [
            'driver' => 'local',
            'root' => $config,
        ];

        return $this->resolveWithLogicalName(
            $name ?? self::ON_DEMAND_DISK_NAME,
            $config,
            $name,
        );
    }

    /**
     * Attempt to get the disk from the local cache.
     */
    protected function get(string $name): Filesystem
    {
        return $this->disks[$name] ?? $this->resolve($name);
    }

    /**
     * Resolve the given disk.
     *
     * @param null|array<string, mixed> $config
     *
     * @throws InvalidArgumentException
     */
    protected function resolve(string $name, #[SensitiveParameter] ?array $config = null): Filesystem
    {
        return $this->resolveWithLogicalName($name, $config, $name);
    }

    /**
     * Resolve the given disk while preserving its logical construction name.
     *
     * Anonymous builds carry a null logical name through custom creators
     * and pool identity, independently of their internal construction name.
     *
     * @param null|array<string, mixed> $config
     */
    private function resolveWithLogicalName(string $name, #[SensitiveParameter] ?array $config, ?string $logicalName): Filesystem
    {
        $config ??= $this->getConfig($name);

        if (empty($config['driver'])) {
            throw new InvalidArgumentException("Disk [{$name}] does not have a configured driver.");
        }

        if ($config['driver'] === 'scoped') {
            return $this->createScopedDriver($config, $logicalName);
        }

        return $this->resolveConstructionDescriptor(
            $name,
            $logicalName,
            $this->prepareConstructionDescriptor($config, $logicalName),
        );
    }

    /**
     * Resolve a prepared disk construction descriptor.
     *
     * @param array{
     *     config: array<string, mixed>,
     *     shouldServeSignedUrls: bool,
     *     servingRouteDisk: ?string,
     *     servingRoutePrefix: string
     * } $descriptor
     */
    private function resolveConstructionDescriptor(
        string $name,
        ?string $logicalName,
        #[SensitiveParameter]
        array $descriptor,
    ): Filesystem {
        $config = $descriptor['config'];

        if (empty($config['driver'])) {
            throw new InvalidArgumentException("Disk [{$name}] does not have a configured driver.");
        }

        $driver = $config['driver'];
        $hasPool = in_array($driver, $this->poolableDrivers, true);
        $constructionConfig = Arr::except($config, ['pool']);
        $resolver = fn (Filesystem $filesystem): Filesystem => $this->configureServingRoute(
            $filesystem,
            $descriptor['shouldServeSignedUrls'],
            $descriptor['servingRouteDisk'],
            $descriptor['servingRoutePrefix'],
        );

        if (isset($this->customCreators[$driver])) {
            return $hasPool
                ? $this->createDriverPooledDisk(
                    $driver,
                    $config,
                    $logicalName,
                    $descriptor['servingRouteDisk'],
                    $descriptor['servingRoutePrefix'],
                    fn () => $resolver($this->callCustomCreator($constructionConfig, $logicalName)),
                )
                // The manager only consumes the pool options of poolable drivers.
                : $resolver($this->callCustomCreator($config, $logicalName));
        }

        if ($driver === 's3' || $driver === 'gcs') {
            return $this->createClientPooledDisk($driver, $config);
        }

        $create = match ($driver) {
            'local' => fn () => $this->createLocalDriver($constructionConfig, $name),
            'read-through' => fn () => $this->createReadThroughDriver($constructionConfig, $name),
            'ftp' => fn () => $this->createFtpDriver($constructionConfig),
            'sftp' => fn () => $this->createSftpDriver($constructionConfig),
            default => throw new InvalidArgumentException("Driver [{$driver}] is not supported. Use the exact driver name or register it with Storage::extend()."),
        };

        if ($hasPool) {
            return $this->createDriverPooledDisk(
                $driver,
                $config,
                $logicalName,
                $descriptor['servingRouteDisk'],
                $descriptor['servingRoutePrefix'],
                fn () => $resolver($create()),
            );
        }

        return $resolver($create());
    }

    /**
     * Call a custom driver creator.
     *
     * @param array<string, mixed> $config
     */
    protected function callCustomCreator(#[SensitiveParameter] array $config, ?string $name = null): Filesystem
    {
        $filesystem = $this->customCreators[$config['driver']]($this->app, $config, $name);

        if (! $filesystem instanceof Filesystem) {
            throw new InvalidArgumentException(
                "Custom filesystem driver [{$config['driver']}] must return an instance of [" . Filesystem::class . '].'
            );
        }

        return $filesystem;
    }

    /**
     * Create a whole-driver pooled disk for a resource the framework cannot split.
     *
     * @param array<string, mixed> $config
     */
    protected function createDriverPooledDisk(
        string $driver,
        #[SensitiveParameter]
        array $config,
        ?string $name,
        ?string $servingRouteDisk,
        string $servingRoutePrefix,
        Closure $createCallback,
    ): FilesystemPoolProxy {
        return new FilesystemPoolProxy(
            $this->diskPoolDefinition($driver, $config, $name, $servingRouteDisk, $servingRoutePrefix),
            $createCallback,
            $this->poolFactory(),
            Arr::except($config, ['pool']),
            $this->getReleaseCallback($driver),
        );
    }

    /**
     * Create a client-pooled disk for a built-in cloud driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createClientPooledDisk(string $driver, #[SensitiveParameter] array $config): ClientPooledFilesystem
    {
        $constructionConfig = Arr::except($config, ['pool']);

        if ($driver === 's3') {
            $clientConfig = $this->s3ClientConfig($config);

            return new ClientPooledFilesystem(
                $this->poolDefinition($driver, $config['pool'] ?? [], $clientConfig),
                fn (): S3Client => $this->createS3Client($clientConfig),
                fn (S3Client $client): AwsS3V3Adapter => $this->buildS3Disk($client, $constructionConfig),
                $this->poolFactory(),
                $constructionConfig,
                $this->getReleaseCallback($driver),
            );
        }

        if ($driver === 'gcs') {
            $clientConfig = $this->gcsClientConfig($config);

            return new ClientPooledFilesystem(
                $this->poolDefinition($driver, $config['pool'] ?? [], $clientConfig),
                fn (): GcsClient => $this->createGcsClient($clientConfig),
                fn (GcsClient $client): GoogleCloudStorageAdapter => $this->buildGcsDisk($client, $constructionConfig),
                $this->poolFactory(),
                $constructionConfig,
                $this->getReleaseCallback($driver),
            );
        }

        throw new InvalidArgumentException("Driver [{$driver}] does not support client-level pooling.");
    }

    /**
     * Derive the immutable pool definition for a disk configuration.
     *
     * @param array<string, mixed> $config
     */
    protected function diskPoolDefinition(
        string $driver,
        #[SensitiveParameter]
        array $config,
        ?string $name,
        ?string $servingRouteDisk,
        string $servingRoutePrefix,
    ): PoolDefinition {
        $fingerprintSource = [
            'config' => Arr::except($config, ['pool']),
            'name' => $name,
            'serving_route' => [
                'disk' => $servingRouteDisk,
                'prefix' => $servingRoutePrefix,
            ],
        ];

        return $this->poolDefinition($driver, $config['pool'] ?? [], $fingerprintSource);
    }

    /**
     * Create an instance of the local driver.
     *
     * @param array<string, mixed> $config
     * @return LocalFilesystemAdapter
     */
    public function createLocalDriver(#[SensitiveParameter] array $config, string $name = 'local'): Filesystem
    {
        $visibility = PortableVisibilityConverter::fromArray(
            $config['permissions'] ?? [],
            $config['directory_visibility'] ?? $config['visibility'] ?? Visibility::PRIVATE
        );

        $links = ($config['links'] ?? null) === 'skip'
            ? LocalAdapter::SKIP_LINKS
            : LocalAdapter::DISALLOW_LINKS;

        $adapter = new LocalAdapter(
            $config['root'],
            $visibility,
            $config['lock'] ?? LOCK_EX,
            $links,
            lazyRootCreation: $config['lazy_root_creation'] ?? false,
        );

        return (new LocalFilesystemAdapter(
            $this->createFlysystem($adapter, $config),
            $adapter,
            $config
        ))->diskName(
            $name
        )->shouldServeSignedUrls(
            $config['serve'] ?? false,
            fn () => $this->app->make('url'),
        );
    }

    /**
     * Create an instance of the ftp driver.
     *
     * @param array<string, mixed> $config
     * @return FilesystemAdapter
     */
    public function createFtpDriver(#[SensitiveParameter] array $config): Filesystem
    {
        $config['root'] ??= '';

        $adapter = new FtpAdapter(
            FtpConnectionOptions::fromArray($config),
            detectMimeTypeUsingPath: (bool) ($config['detect_mime_type_using_path'] ?? false),
        );
        CoroutineCleanup::register($adapter, static function (FtpAdapter $adapter): void {
            $adapter->disconnect();
        });

        return new FilesystemAdapter($this->createFlysystem($adapter, $config), $adapter, $config);
    }

    /**
     * Create an instance of the sftp driver.
     *
     * @param array<string, mixed> $config
     * @return FilesystemAdapter
     */
    public function createSftpDriver(#[SensitiveParameter] array $config): Filesystem
    {
        $provider = SftpConnectionProvider::fromArray($config);

        $root = $config['root'] ?? '';

        $visibility = PortableVisibilityConverter::fromArray(
            $config['permissions'] ?? []
        );

        $adapter = new SftpAdapter(
            $provider,
            $root,
            $visibility,
            detectMimeTypeUsingPath: (bool) ($config['detect_mime_type_using_path'] ?? false),
        );

        return new FilesystemAdapter($this->createFlysystem($adapter, $config), $adapter, $config);
    }

    /**
     * Create an instance of the Amazon S3 driver.
     *
     * @param array<string, mixed> $config
     * @return AwsS3V3Adapter
     */
    public function createS3Driver(#[SensitiveParameter] array $config): Cloud
    {
        return $this->buildS3Disk(
            $this->createS3Client($this->s3ClientConfig($config)),
            $config,
        );
    }

    /**
     * Determine if a disk configuration retains file visibility when copying.
     *
     * Cloudflare R2 does not support object ACLs, so its disks do not retain visibility unless configured to.
     *
     * @param array<string, mixed> $config
     */
    protected function retainsVisibility(#[SensitiveParameter] array $config): bool
    {
        return (bool) ($config['retain_visibility'] ?? ! str_contains($config['endpoint'] ?? '', 'r2.cloudflarestorage.com'));
    }

    /**
     * Create an instance of the read-through driver.
     *
     * @param array<string, mixed> $config
     * @return ReadThroughFilesystem
     */
    public function createReadThroughDriver(#[SensitiveParameter] array $config, string $name = 'read-through'): Filesystem
    {
        if (! isset($config['primary']) || $config['primary'] === '' || $config['primary'] === []) {
            throw new InvalidArgumentException('Read-through disk is missing "primary" configuration option.');
        }
        if (! isset($config['fallback']) || $config['fallback'] === '' || $config['fallback'] === []) {
            throw new InvalidArgumentException('Read-through disk is missing "fallback" configuration option.');
        }
        if ($config['primary'] === $config['fallback']) {
            throw new InvalidArgumentException('Read-through disk requires distinct "primary" and "fallback" disks.');
        }

        // Scoped inline sides can re-enter construction without resolving a named disk.
        $contextKey = self::READ_THROUGH_CONTEXT_KEY_PREFIX . spl_object_id($this);
        $stack = CoroutineContext::get($contextKey, []);
        $label = $name === self::ON_DEMAND_DISK_NAME ? '(on-demand)' : $name;

        foreach ($stack as $entry) {
            if ($entry['config'] !== $config) {
                continue;
            }

            if (count($stack) === 1) {
                throw new InvalidArgumentException("Read-through disk [{$label}] cannot reference itself.");
            }

            $cycle = [...array_column($stack, 'name'), $label];

            throw new InvalidArgumentException('Circular read-through disk definition detected: ' . implode(' -> ', $cycle) . '.');
        }

        CoroutineContext::set($contextKey, [...$stack, ['config' => $config, 'name' => $label]]);

        try {
            $primary = is_array($config['primary'])
                ? $this->resolveWithLogicalName(self::ON_DEMAND_DISK_NAME, $config['primary'], null)
                : $this->disk($config['primary']);
            $fallback = is_array($config['fallback'])
                ? $this->resolveWithLogicalName(self::ON_DEMAND_DISK_NAME, $config['fallback'], null)
                : $this->disk($config['fallback']);

            if (! $primary instanceof Cloud || ! $fallback instanceof Cloud) {
                throw new InvalidArgumentException('Read-through disks must implement the cloud filesystem contract.');
            }

            if (! $primary instanceof FlysystemFilesystem || ! $primary->supportsFlysystem()
                || ! $fallback instanceof FlysystemFilesystem || ! $fallback->supportsFlysystem()
            ) {
                throw new InvalidArgumentException('Read-through disks must be Flysystem-backed.');
            }

            if (! isset($config['retain_visibility'])
                && (! $this->retainsVisibility($primary->getConfig()) || ! $this->retainsVisibility($fallback->getConfig()))) {
                $config['retain_visibility'] = false;
            }

            $adapter = new ReadThroughFilesystemAdapter(
                $primary->getOperator(),
                $fallback->getOperator(),
                $config['throw_on_promotion_failure'] ?? false,
                $config['copy'] ?? true,
                $this->retainsVisibility($config),
            );

            return new ReadThroughFilesystem(
                $this->createFlysystem($adapter, $config),
                $primary instanceof FilesystemAdapter ? $primary->getAdapter() : $adapter,
                array_replace($primary->getConfig(), $config),
                $primary,
                $fallback,
                $config['prefix'] ?? '',
                $adapter,
            );
        } finally {
            if ($stack === []) {
                CoroutineContext::forget($contextKey);
            } else {
                CoroutineContext::set($contextKey, $stack);
            }
        }
    }

    /**
     * Derive the S3 client construction config from a disk config.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    protected function s3ClientConfig(#[SensitiveParameter] array $config): array
    {
        $s3Config = $this->formatS3Config($config);
        $arguments = static::s3ArgumentNames();

        return array_merge(
            Arr::only($s3Config, $arguments),
            $this->clientConfigBlock($s3Config, $arguments),
        );
    }

    /**
     * Get the S3 client constructor argument names.
     *
     * The SDK argument set is immutable for the worker's installed version.
     *
     * @return list<string>
     */
    protected static function s3ArgumentNames(): array
    {
        return static::$s3ArgumentNames ??= array_keys(S3Client::getArguments());
    }

    /**
     * Create an S3 client from normalized client config.
     *
     * @param array<string, mixed> $clientConfig
     *
     * @throws InvalidArgumentException
     */
    protected function createS3Client(#[SensitiveParameter] array $clientConfig): S3Client
    {
        $credentials = $clientConfig['credentials'] ?? null;
        $provider = $this->s3CredentialProvider($credentials);

        if (is_callable($provider)) {
            $provider = new SerializedCredentialProvider($provider);
        } elseif (is_string($provider)) {
            $options = is_array($credentials) ? Arr::except($credentials, ['provider']) : [];

            $provider = CredentialProvider::memoize(match ($provider) {
                'ecs' => CredentialProvider::ecsCredentials($options),
                'instance' => CredentialProvider::instanceProfile($options),
                default => throw new InvalidArgumentException(
                    "Invalid credential provider [{$provider}]."
                ),
            });
        }

        if ($provider) {
            $clientConfig['credentials'] = $provider;
        }

        $client = new S3Client($clientConfig);
        $client->getHandlerList()->prependInit(
            Middleware::tap(ConnectionResolver::releaseIdleConnections(...)),
            'release_idle_database_connections',
        );

        return $client;
    }

    /**
     * Build an S3 disk adapter stack around a client.
     *
     * @param array<string, mixed> $config
     */
    protected function buildS3Disk(S3Client $client, #[SensitiveParameter] array $config): AwsS3V3Adapter
    {
        $s3Config = $this->formatS3Config($config);

        $root = (string) ($s3Config['root'] ?? '');

        $visibility = new AwsS3PortableVisibilityConverter(
            $config['visibility'] ?? Visibility::PUBLIC
        );

        $streamReads = $s3Config['stream_reads'];

        $adapter = new S3Adapter($client, $s3Config['bucket'], $root, $visibility, null, $config['options'] ?? [], $streamReads);

        return new AwsS3V3Adapter(
            $this->createFlysystem($adapter, $config),
            $adapter,
            $s3Config,
            $client
        );
    }

    /**
     * Format the given S3 configuration with the default options.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    protected function formatS3Config(#[SensitiveParameter] array $config): array
    {
        $config += [
            'stream_reads' => true,
            'version' => 'latest',
        ];

        $provider = $this->s3CredentialProvider($config['credentials'] ?? null);

        // Named providers stay as data for pool identity; createS3Client() resolves them per client.
        if ($provider && (! is_string($provider) || is_callable($provider))) {
            $config['credentials'] = $provider;
        } elseif (! $provider && ! empty($config['key']) && ! empty($config['secret'])) {
            $config['credentials'] = Arr::only($config, ['key', 'secret']);

            if (! empty($config['token'])) {
                $config['credentials']['token'] = $config['token'];
            }
        }

        return Arr::except($config, ['token']);
    }

    /**
     * Get the provider described by an S3 credentials value.
     */
    protected function s3CredentialProvider(#[SensitiveParameter] mixed $credentials): mixed
    {
        return is_callable($credentials)
            ? $credentials
            : (is_array($credentials) ? ($credentials['provider'] ?? null) : $credentials);
    }

    /**
     * Create an instance of the Google Cloud Storage driver.
     *
     * @param array<string, mixed> $config
     * @return GoogleCloudStorageAdapter
     */
    public function createGcsDriver(#[SensitiveParameter] array $config): Cloud
    {
        return $this->buildGcsDisk(
            $this->createGcsClient($this->gcsClientConfig($config)),
            $config,
        );
    }

    /**
     * Derive the Google Cloud Storage client construction config from a disk config.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    protected function gcsClientConfig(#[SensitiveParameter] array $config): array
    {
        $gcsConfig = $this->formatGcsConfig($config);

        return array_merge(
            Arr::only($gcsConfig, ['keyFilePath', 'keyFile', 'projectId', 'apiEndpoint']),
            $this->clientConfigBlock($gcsConfig, self::GCS_CLIENT_OPTIONS),
        );
    }

    /**
     * Create a Google Cloud Storage client from normalized client config.
     *
     * @param array<string, mixed> $clientConfig
     */
    protected function createGcsClient(#[SensitiveParameter] array $clientConfig): GcsClient
    {
        $handler = $clientConfig['httpHandler'] ?? HttpHandlerFactory::build();

        // The SDK takes its async handler from a Guzzle handler object, which the wrapped handler
        // no longer is. Without this it would build a second client that is never used.
        if ($handler instanceof Guzzle7HttpHandler) {
            // @phpstan-ignore method.deprecatedClass (Guzzle7HttpHandler has no async() of its own; it inherits this one)
            $clientConfig['asyncHttpHandler'] ??= $handler->async(...);
        }

        $clientConfig['httpHandler'] = $this->wrapGcsHttpHandler($handler);

        if (isset($clientConfig['authHttpHandler'])) {
            $clientConfig['authHttpHandler'] = $this->wrapGcsHttpHandler($clientConfig['authHttpHandler']);
        }

        return new GcsClient($clientConfig);
    }

    /**
     * Wrap a Google Cloud Storage HTTP handler so the SDK cannot retry or replace a cancellation.
     *
     * The SDK retries every failure with code 0, which a cancellation has (RetryTrait::$httpRetryCodes),
     * and its resumable and streamable uploaders throw a new exception without the cause
     * (googleapis/google-cloud-php#9874, deliberate). Neither catches an Error.
     *
     * @TODO: Remove once the SDK no longer retries a canceled request and its uploaders keep the cause.
     */
    protected function wrapGcsHttpHandler(callable $handler): Closure
    {
        return static function (RequestInterface $request, #[SensitiveParameter] array $options = []) use ($handler): mixed {
            try {
                return $handler($request, $options);
            } catch (Throwable $exception) {
                throw Coroutine::causedByCancellation($exception) ? new CancellationError($exception) : $exception;
            }
        };
    }

    /**
     * Build a Google Cloud Storage disk adapter stack around a client.
     *
     * @param array<string, mixed> $config
     */
    protected function buildGcsDisk(GcsClient $client, #[SensitiveParameter] array $config): GoogleCloudStorageAdapter
    {
        $gcsConfig = $this->formatGcsConfig($config);

        $visibilityHandlerClass = Arr::get($gcsConfig, 'visibilityHandler');
        $defaultVisibility = in_array(
            $visibility = Arr::get($gcsConfig, 'visibility'),
            [
                Visibility::PRIVATE,
                Visibility::PUBLIC,
            ],
            true
        ) ? $visibility : Visibility::PRIVATE;

        $adapter = new GcsAdapter(
            $client->bucket(Arr::get($gcsConfig, 'bucket')),
            Arr::get($gcsConfig, 'root'),
            // @phpstan-ignore argument.type (the adapter rejects any other configured class)
            Arr::get($gcsConfig, 'visibilityHandler') ? new $visibilityHandlerClass : null,
            $defaultVisibility,
            null,
            $gcsConfig['stream_reads'],
        );

        return new GoogleCloudStorageAdapter(
            $this->createFlysystem($adapter, $gcsConfig),
            $adapter,
            $gcsConfig,
            $client
        );
    }

    /**
     * Format the given GCS configuration with the default options.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    protected function formatGcsConfig(#[SensitiveParameter] array $config): array
    {
        $config += ['stream_reads' => true];

        // Google's SDK expects camelCase keys, but we can use snake_case in the config.
        foreach ($config as $key => $value) {
            $config[Str::camel($key)] = $value;
        }

        if (! Arr::has($config, 'root')) {
            $config['root'] = Arr::get($config, 'pathPrefix') ?? '';
        }

        return $config;
    }

    /**
     * Validate and return an explicit SDK client-option block.
     *
     * @param array<string, mixed> $config
     * @param array<int, string> $supportedKeys
     * @return array<string, mixed>
     */
    protected function clientConfigBlock(#[SensitiveParameter] array $config, array $supportedKeys): array
    {
        $block = array_key_exists('client', $config) ? $config['client'] : [];

        if (! is_array($block)) {
            throw new InvalidArgumentException('The disk "client" configuration option must be an array.');
        }

        $unknown = array_diff(array_keys($block), $supportedKeys);

        if ($unknown !== []) {
            throw new InvalidArgumentException(
                'Unknown client option(s) [' . implode(', ', $unknown)
                . '] in the disk "client" configuration.'
            );
        }

        return $block;
    }

    /**
     * Create a scoped driver.
     *
     * @param array<string, mixed> $config
     *
     * @throws InvalidArgumentException
     */
    public function createScopedDriver(#[SensitiveParameter] array $config, ?string $name = null): Filesystem
    {
        // The logical disk name and the serving-route owner can name different disks.
        // build() would re-derive ownership from the collapsed configuration, so the
        // outer disk would claim its served ancestor's route and lose the scoped path.
        return $this->resolveConstructionDescriptor(
            $name ?? self::ON_DEMAND_DISK_NAME,
            $name,
            $this->prepareConstructionDescriptor($config, $name),
        );
    }

    /**
     * Prepare effective construction and serving-route configuration.
     *
     * @param array<string, mixed> $config
     * @return array{
     *     config: array<string, mixed>,
     *     shouldServeSignedUrls: bool,
     *     servingRouteDisk: ?string,
     *     servingRoutePrefix: string
     * }
     */
    private function prepareConstructionDescriptor(
        #[SensitiveParameter]
        array $config,
        ?string $logicalName,
    ): array {
        $diskStack = [];
        $scopedPrefixes = [];
        $scopedOverrides = [];
        $servingRoute = [
            'requested' => false,
            'disk' => null,
            'prefix' => '',
        ];

        while (($config['driver'] ?? null) === 'scoped') {
            if (empty($config['disk'])) {
                throw new InvalidArgumentException('Scoped disk is missing "disk" configuration option.');
            }
            if (empty($config['prefix'])) {
                throw new InvalidArgumentException('Scoped disk is missing "prefix" configuration option.');
            }

            if (! is_string($config['disk']) && ! is_array($config['disk'])) {
                throw new InvalidArgumentException(
                    'Scoped disk "disk" configuration option must be a disk name or configuration array.',
                );
            }

            if (! is_string($config['prefix'])) {
                throw new InvalidArgumentException('Scoped disk "prefix" configuration option must be a string.');
            }

            $servesFiles = ($config['serve'] ?? false) === true;
            $servingRoute['requested'] = $servingRoute['requested'] || $servesFiles;

            if ($servingRoute['disk'] === null) {
                if ($servesFiles && $logicalName !== null) {
                    $servingRoute['disk'] = $logicalName;
                } else {
                    $servingRoute['prefix'] = $this->joinServingRoutePrefix(
                        $config['prefix'],
                        $servingRoute['prefix'],
                    );
                }
            }

            $scopedPrefixes[] = $config['prefix'];

            foreach (['visibility', 'throw', 'report', 'read-only', 'pool'] as $option) {
                if (! isset($scopedOverrides[$option]) && isset($config[$option])) {
                    $scopedOverrides[$option] = $config[$option];
                }
            }

            if (is_string($config['disk'])) {
                $disk = $config['disk'];

                if (($cycleStart = array_search($disk, $diskStack, true)) !== false) {
                    $cycle = [...array_slice($diskStack, $cycleStart), $disk];

                    throw new InvalidArgumentException(
                        'Circular scoped disk definition detected: ' . implode(' -> ', $cycle) . '.',
                    );
                }

                $diskStack[] = $disk;
                $config = $this->getConfig($disk);

                if (empty($config['driver'])) {
                    throw new InvalidArgumentException("Disk [{$disk}] does not have a configured driver.");
                }

                $logicalName = $disk;
            } else {
                $config = $config['disk'];
                $logicalName = null;
            }
        }

        $servesFiles = ($config['serve'] ?? false) === true;
        $servingRoute['requested'] = $servingRoute['requested'] || $servesFiles;

        if ($servingRoute['disk'] === null && $servesFiles && $logicalName !== null) {
            $servingRoute['disk'] = $logicalName;
        }

        $separator = $config['directory_separator'] ?? DIRECTORY_SEPARATOR;

        foreach (array_reverse($scopedPrefixes) as $scopedPrefix) {
            if (empty($config['prefix'])) {
                $config['prefix'] = $scopedPrefix;
            } else {
                $parentPrefix = rtrim($config['prefix'], $separator);
                $scopedPrefix = ltrim($scopedPrefix, $separator);
                $config['prefix'] = "{$parentPrefix}{$separator}{$scopedPrefix}";
            }
        }

        foreach ($scopedOverrides as $option => $value) {
            $config[$option] = $value;
        }

        if ($servingRoute['requested']) {
            $config['serve'] = true;
        }

        return [
            'config' => $config,
            'shouldServeSignedUrls' => $servingRoute['requested'],
            'servingRouteDisk' => $servingRoute['disk'],
            'servingRoutePrefix' => $servingRoute['disk'] === null ? '' : $servingRoute['prefix'],
        ];
    }

    /**
     * Join scoped prefixes for a serving-route path.
     */
    private function joinServingRoutePrefix(string $prefix, string $suffix): string
    {
        $prefix = trim(str_replace('\\', '/', $prefix), '/');
        $suffix = trim(str_replace('\\', '/', $suffix), '/');

        return $suffix === '' ? $prefix : "{$prefix}/{$suffix}";
    }

    /**
     * Apply serving-route metadata to a local adapter.
     */
    private function configureServingRoute(
        Filesystem $filesystem,
        bool $shouldServeSignedUrls,
        ?string $servingRouteDisk,
        string $servingRoutePrefix,
    ): Filesystem {
        if ($filesystem instanceof LocalFilesystemAdapter) {
            $filesystem
                ->shouldServeSignedUrls($shouldServeSignedUrls, fn () => $this->app->make('url'))
                ->servingRoute($servingRouteDisk, $servingRoutePrefix);
        }

        return $filesystem;
    }

    /**
     * Create a Flysystem instance with the given adapter.
     *
     * @param array<string, mixed> $config
     */
    protected function createFlysystem(FlysystemAdapter $adapter, #[SensitiveParameter] array $config): FilesystemOperator
    {
        if ($config['read-only'] ?? false) {
            $adapter = new ReadOnlyFilesystemAdapter($adapter);
        }

        if (! empty($config['prefix'])) {
            $adapter = new PathPrefixedAdapter($adapter, $config['prefix']);
        }

        if (! $this->retainsVisibility($config)) {
            $config['retain_visibility'] = false;
        }

        return new Flysystem($adapter, Arr::only($config, [
            'directory_visibility',
            'disable_asserts',
            'retain_visibility',
            'temporary_url',
            'url',
            'visibility',
        ]));
    }

    /**
     * Get the disks that have already been resolved.
     *
     * @return array<array-key, Filesystem>
     */
    public function getDisks(): array
    {
        return $this->disks;
    }

    /**
     * Set the given disk instance.
     *
     * Mutates the singleton's disk cache; concurrent coroutines may
     * already hold a reference to the prior disk and next resolution
     * will return the replacement. Any shared pool remains available
     * until its idle TTL expires or purge() invalidates it.
     *
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function set(UnitEnum|string $name, mixed $disk): static
    {
        $this->disks[enum_value($name)] = $disk;

        return $this;
    }

    /**
     * Get the filesystem connection configuration.
     *
     * @return array<string, mixed>
     */
    protected function getConfig(string $name): array
    {
        $config = $this->app->make('config')->array('filesystems.disks', [])[$name] ?? [];

        if (! is_array($config)) {
            throw new InvalidArgumentException("Configuration for disk [{$name}] must be an array or null.");
        }

        if ($name === self::ON_DEMAND_DISK_NAME && $config !== []) {
            throw new InvalidArgumentException('The disk name [ondemand] is reserved for on-demand disk fakes. Rename the configured disk.');
        }

        return $config;
    }

    /**
     * Get the shared object-pool factory.
     */
    protected function poolFactory(): PoolFactory
    {
        return $this->app->make(PoolFactory::class);
    }

    /**
     * Get the default driver name.
     */
    public function getDefaultDriver(): string
    {
        return $this->app->make('config')->string('filesystems.default');
    }

    /**
     * Unset the given disk instances.
     *
     * Mutates the singleton's disk cache; concurrent coroutines may already
     * hold a reference to the disk and next resolution will rebuild a
     * wrapper. Shared pools remain available until their idle TTL expires or
     * purge() deliberately invalidates them.
     *
     * @param array<string|UnitEnum>|string|UnitEnum $disk
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetDisk(UnitEnum|array|string $disk): static
    {
        foreach (Arr::wrap($disk) as $diskName) {
            unset($this->disks[enum_value($diskName)]);
        }

        return $this;
    }

    /**
     * Disconnect the given disk, remove it from local cache, and close its pool.
     *
     * Use this to recover broken pooled resources. Closing deliberately
     * invalidates a shared pool; other converged disks acquire a fresh pool on
     * their next operation.
     */
    public function purge(UnitEnum|string|null $name = null): void
    {
        $name = (string) (enum_value($name) ?? $this->getDefaultDriver());

        $disk = $this->disks[$name] ?? null;
        unset($this->disks[$name]);

        if ($disk === null) {
            $config = $this->getConfig($name);

            if (! empty($config['driver'])) {
                $disk = $this->resolve($name, $config);
            }
        }

        if ($disk instanceof InvalidatesPool) {
            $disk->invalidatePool();
        }
    }

    /**
     * Register a custom driver creator Closure.
     *
     * Anonymous closures run in this manager's class scope; non-static closures
     * also receive the manager as $this.
     *
     * The callback persists in the singleton's customCreators array (and the
     * poolable list if $poolable is true) for the worker lifetime and applies
     * to every subsequent disk resolution.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function extend(string $driver, Closure $callback, bool $poolable = false): static
    {
        if ($poolable) {
            $this->addPoolableDriver($driver);
        }

        try {
            $callback = $this->bindCallbackToSelf($callback)
                ?? throw new RuntimeException('Unable to bind custom driver callback');
        } catch (ReflectionException $e) {
            throw new RuntimeException('Unable to bind custom driver callback', previous: $e);
        }

        $this->customCreators[$driver] = $callback;

        return $this;
    }

    /**
     * Set the application instance used by the manager.
     *
     * Swaps the singleton's container reference; per-request use races across
     * coroutines and breaks every concurrent filesystem operation.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function setApplication(Container $app): static
    {
        $this->app = $app;

        return $this;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$s3ArgumentNames = null;
    }

    /**
     * Dynamically call the default driver instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->disk()->{$method}(...$parameters);
    }
}
