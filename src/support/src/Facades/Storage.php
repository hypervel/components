<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Filesystem\LocalFilesystemAdapter;
use Hypervel\Support\Attributes\TestsOnly;
use UnitEnum;

use function array_merge;
use function Hypervel\Support\enum_value;

/**
 * @method static \Hypervel\Filesystem\FilesystemManager addPoolableDriver(string $driver)
 * @method static \Hypervel\Contracts\Filesystem\Filesystem build(array<string, mixed>|string $config, string|null $name = null)
 * @method static \Hypervel\Filesystem\FilesystemAdapter createFtpDriver(array<string, mixed> $config)
 * @method static \Hypervel\Filesystem\GoogleCloudStorageAdapter createGcsDriver(array<string, mixed> $config)
 * @method static \Hypervel\Filesystem\LocalFilesystemAdapter createLocalDriver(array<string, mixed> $config, string $name = 'local')
 * @method static \Hypervel\Filesystem\ReadThroughFilesystem createReadThroughDriver(array<string, mixed> $config, string $name = 'read-through')
 * @method static \Hypervel\Filesystem\AwsS3V3Adapter createS3Driver(array<string, mixed> $config)
 * @method static \Hypervel\Contracts\Filesystem\Filesystem createScopedDriver(array<string, mixed> $config, string|null $name = null)
 * @method static \Hypervel\Filesystem\FilesystemAdapter createSftpDriver(array<string, mixed> $config)
 * @method static \Hypervel\Contracts\Filesystem\Filesystem disk(UnitEnum|string|null $name = null)
 * @method static \Hypervel\Contracts\Filesystem\Filesystem drive(UnitEnum|string|null $name = null)
 * @method static \Hypervel\Filesystem\FilesystemManager extend(string $driver, \Closure $callback, bool $poolable = false)
 * @method static void flushState()
 * @method static \Hypervel\Filesystem\FilesystemManager forgetDisk(array<string|UnitEnum>|string|UnitEnum $disk)
 * @method static string getDefaultDriver()
 * @method static array<array-key, \Hypervel\Contracts\Filesystem\Filesystem> getDisks()
 * @method static array<int, string> getPoolableDrivers()
 * @method static \Closure|null getReleaseCallback(string $driver)
 * @method static void purge(UnitEnum|string|null $name = null)
 * @method static \Hypervel\Filesystem\FilesystemManager removePoolableDriver(string $driver)
 * @method static \Hypervel\Filesystem\FilesystemManager set(UnitEnum|string $name, mixed $disk)
 * @method static \Hypervel\Filesystem\FilesystemManager setApplication(\Hypervel\Contracts\Container\Container $app)
 * @method static \Hypervel\Filesystem\FilesystemManager setPoolableDrivers(array<array-key, string> $poolableDrivers)
 * @method static \Hypervel\Filesystem\FilesystemManager setReleaseCallback(string $driver, \Closure $callback)
 * @method static mixed unless(mixed $value = null, null|callable $callback = null, null|callable $default = null)
 * @method static mixed when(mixed $value = null, null|callable $callback = null, null|callable $default = null)
 * @method static array<string> allDirectories(string|null $directory = null)
 * @method static array<string> allFiles(string|null $directory = null)
 * @method static bool append(string $path, string $data, string $separator = "\n")
 * @method static string|false checksum(string $path, array<string, mixed> $options = [])
 * @method static bool copy(string $from, string $to)
 * @method static bool copyToDisk(\Hypervel\Contracts\Filesystem\Filesystem|UnitEnum|string $disk, string $from, string|null $to = null, array<string, mixed>|string $options = [])
 * @method static bool delete(array<array-key, string>|string $paths)
 * @method static bool deleteDirectory(string $directory)
 * @method static array<string> directories(string|null $directory = null, bool $recursive = false)
 * @method static bool directoryExists(string $path)
 * @method static bool directoryMissing(string $path)
 * @method static \Symfony\Component\HttpFoundation\StreamedResponse download(string $path, string|null $name = null, array<string, mixed> $headers = [])
 * @method static bool exists(string $path)
 * @method static bool fileExists(string $path)
 * @method static bool fileMissing(string $path)
 * @method static array<string> files(string|null $directory = null, bool $recursive = false)
 * @method static string|null get(string $path)
 * @method static string getVisibility(string $path)
 * @method static \Hypervel\Image\Image image(string $path)
 * @method static null|array<array-key, mixed>|bool|float|int|string json(string $path, int $flags = 0)
 * @method static int lastModified(string $path)
 * @method static bool makeDirectory(string $path)
 * @method static string|false mimeType(string $path)
 * @method static bool missing(string $path)
 * @method static bool move(string $from, string $to)
 * @method static bool moveToDisk(\Hypervel\Contracts\Filesystem\Filesystem|UnitEnum|string $disk, string $from, string|null $to = null, array<string, mixed>|string $options = [])
 * @method static string path(string $path)
 * @method static bool prepend(string $path, string $data, string $separator = "\n")
 * @method static ($contents is \Hypervel\Http\File|\Hypervel\Http\UploadedFile ? false|string : bool) put(string $path, \Hypervel\Http\File|resource|\Psr\Http\Message\StreamInterface|string|\Hypervel\Http\UploadedFile $contents, mixed $options = [])
 * @method static string|false putFile(\Hypervel\Http\File|\Hypervel\Http\UploadedFile|string $path, null|array<string, mixed>|\Hypervel\Http\File|string|\Hypervel\Http\UploadedFile $file = null, mixed $options = [])
 * @method static string|false putFileAs(\Hypervel\Http\File|\Hypervel\Http\UploadedFile|string $path, \Hypervel\Http\File|\Hypervel\Http\UploadedFile|string|null $file, null|array<string, mixed>|string $name = null, mixed $options = [])
 * @method static null|resource readStream(string $path)
 * @method static null|resource readStreamRange(string $path, int|null $start, int|null $end)
 * @method static \Symfony\Component\HttpFoundation\StreamedResponse response(string $path, string|null $name = null, array<string, mixed> $headers = [], string $disposition = 'inline')
 * @method static \Symfony\Component\HttpFoundation\Response serve(\Hypervel\Http\Request $request, string $path, string|null $name = null, array<string, mixed> $headers = [])
 * @method static bool setVisibility(string $path, string $visibility)
 * @method static int size(string $path)
 * @method static bool writeStream(string $path, resource $resource, array<string, mixed> $options = [])
 * @method static \Hypervel\Filesystem\FilesystemAdapter assertCount(string $path, int $count, bool $recursive = false)
 * @method static \Hypervel\Filesystem\FilesystemAdapter assertDirectoryEmpty(string $path)
 * @method static \Hypervel\Filesystem\FilesystemAdapter assertEmpty()
 * @method static \Hypervel\Filesystem\FilesystemAdapter assertExists(array<int, string>|string $path, string|null $content = null)
 * @method static \Hypervel\Filesystem\FilesystemAdapter assertMissing(array<int, string>|string $path)
 * @method static void buildTemporaryUploadUrlsUsing(\Closure|null $callback)
 * @method static void buildTemporaryUrlsUsing(\Closure|null $callback)
 * @method static void createDirectory(string $location, array<string, mixed> $config = [])
 * @method static array<string, mixed> getConfig()
 * @method static bool providesTemporaryUploadUrls()
 * @method static bool providesTemporaryUrls()
 * @method static void serveUsing(\Closure|null $callback)
 * @method static bool supportsFlysystem()
 * @method static array{url: string, headers: array<string, mixed>} temporaryUploadUrl(string $path, \DateTimeInterface $expiration, array<string, mixed> $options = [])
 * @method static string temporaryUrl(string $path, \DateTimeInterface $expiration, array<string, mixed> $options = [])
 * @method static string url(string $path)
 * @method static T withAdapter<TAdapter of \League\Flysystem\FilesystemAdapter, T>((\Closure(TAdapter): T) $callback)
 * @method static T withDriver<TDriver of \League\Flysystem\FilesystemOperator, T>((\Closure(TDriver): T) $callback)
 * @method static void write(string $location, string $contents, array<string, mixed> $config = [])
 * @method static int fileSize(string $path)
 * @method static bool has(string $location)
 * @method static string read(string $location)
 * @method static string visibility(string $path)
 *
 * @see \Hypervel\Filesystem\FilesystemManager
 */
class Storage extends Facade
{
    /**
     * Replace the given disk with a local testing disk.
     *
     * Swaps a cached filesystem disk on the shared filesystem manager for
     * the worker lifetime.
     *
     * @param array<string, mixed> $config
     */
    #[TestsOnly]
    public static function fake(UnitEnum|string|null $disk = null, array $config = []): LocalFilesystemAdapter
    {
        if ($disk instanceof UnitEnum) {
            $disk = (string) enum_value($disk);
        }
        /** @var ContainerContract $app */
        $app = static::$app;

        $disk = $disk === null || $disk === ''
            ? $app->make('config')->string('filesystems.default')
            : $disk;
        $root = self::getRootPath($disk);

        if ($token = ParallelTesting::token()) {
            $root = "{$root}_test_{$token}";
        }

        (new Filesystem)->cleanDirectory($root);

        static::set($disk, $fake = static::createLocalDriver(
            self::buildDiskConfiguration($disk, $config, root: $root)
        ));

        /** @var LocalFilesystemAdapter $fake */
        return tap($fake, function ($fake) {
            $fake->buildTemporaryUrlsUsing(function ($path, $expiration) {
                return URL::to($path . '?expiration=' . $expiration->getTimestamp());
            });

            $fake->buildTemporaryUploadUrlsUsing(function ($path, $expiration) {
                return ['url' => URL::to($path . '?expiration=' . $expiration->getTimestamp()), 'headers' => []];
            });
        });
    }

    /**
     * Replace the given disk with a persistent local testing disk.
     *
     * Swaps a cached filesystem disk on the shared filesystem manager for
     * the worker lifetime.
     *
     * @param array<string, mixed> $config
     */
    #[TestsOnly]
    public static function persistentFake(UnitEnum|string|null $disk = null, array $config = []): LocalFilesystemAdapter
    {
        if ($disk instanceof UnitEnum) {
            $disk = (string) enum_value($disk);
        }
        /** @var ContainerContract $app */
        $app = static::$app;

        $disk = $disk === null || $disk === ''
            ? $app->make('config')->string('filesystems.default')
            : $disk;

        static::set($disk, $fake = static::createLocalDriver(
            self::buildDiskConfiguration($disk, $config, root: self::getRootPath($disk))
        ));

        /** @var LocalFilesystemAdapter $fake */
        return $fake;
    }

    /**
     * Get the root path of the given disk.
     */
    protected static function getRootPath(string $disk): string
    {
        return storage_path('framework/testing/disks/' . $disk);
    }

    /**
     * Assemble the configuration of the given disk.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    protected static function buildDiskConfiguration(string $disk, array $config, string $root): array
    {
        /** @var ContainerContract $app */
        $app = static::$app;
        $originalConfig = $app->make('config')->nullableArray("filesystems.disks.{$disk}", null) ?? [];

        return array_merge(
            ['throw' => $originalConfig['throw'] ?? false],
            $config,
            ['root' => $root]
        );
    }

    /**
     * Get methods that should be excluded from the generated facade docblock.
     *
     * The Storage facade documents methods supported by standard disks plus
     * borrow-scoped adapter accessors. Disk-specific raw accessors and adapter
     * internals remain available on compatible resolved disks.
     *
     * @return array<int, string>
     */
    protected static function ignoredFacadeDocumenterMethods(): array
    {
        return [
            'flushMacros',
            'getAdapter',
            'getClient',
            'getDriver',
            'getOperator',
            'hasMacro',
            'listContents',
            'macro',
            'macroCall',
            'mixin',
        ];
    }

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'filesystem';
    }
}
