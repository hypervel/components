<?php

declare(strict_types=1);

namespace Hypervel\Filesystem;

use BadMethodCallException;
use Closure;
use DateTimeInterface;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Stream;
use GuzzleHttp\Psr7\Utils;
use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Filesystem\Cloud as CloudFilesystemContract;
use Hypervel\Contracts\Filesystem\Filesystem as FilesystemContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Filesystem\Concerns\TransfersFiles;
use Hypervel\Filesystem\Contracts\FlysystemFilesystem;
use Hypervel\Http\File;
use Hypervel\Http\Request;
use Hypervel\Http\StreamWrapper;
use Hypervel\Http\UploadedFile;
use Hypervel\Image\Image;
use Hypervel\Image\ImageException;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Json;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use League\Flysystem\FilesystemAdapter as FlysystemAdapter;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Ftp\FtpAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter as LocalAdapter;
use League\Flysystem\PathNormalizer;
use League\Flysystem\PathPrefixer;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\StorageAttributes;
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
use League\Flysystem\Visibility;
use League\Flysystem\WhitespacePathNormalizer;
use PHPUnit\Framework\Assert as PHPUnit;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use ReflectionFunction;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

use function call_user_func;
use function clearstatcache;
use function count;
use function feof;
use function fread;
use function fseek;
use function ftell;
use function func_get_args;
use function func_num_args;
use function in_array;
use function is_array;
use function is_null;
use function is_resource;
use function is_string;
use function json_decode;
use function ltrim;
use function max;
use function method_exists;
use function min;
use function parse_url;
use function rawurlencode;
use function rewind;
use function rtrim;
use function str_contains;
use function str_replace;
use function stream_context_set_option;
use function stream_get_meta_data;
use function strlen;
use function trim;

/**
 * @method void createDirectory(string $location, array<string, mixed> $config = [])
 * @method void write(string $location, string $contents, array<string, mixed> $config = [])
 *
 * @mixin FilesystemOperator
 */
class FilesystemAdapter implements CloudFilesystemContract, FlysystemFilesystem
{
    use Conditionable;
    use TransfersFiles;
    use Macroable {
        __call as macroCall;
    }

    /**
     * The stream context option identifying a range over an independent buffer.
     *
     * @internal
     */
    public const string BUFFERED_STREAM_CONTEXT_OPTION = 'buffered';

    /**
     * The filesystem configuration.
     *
     * @var array<string, mixed>
     */
    protected array $config;

    /**
     * The Flysystem PathPrefixer instance.
     */
    protected PathPrefixer $prefixer;

    /**
     * The Flysystem path normalizer instance.
     */
    protected PathNormalizer $pathNormalizer;

    /**
     * The file server callback.
     */
    protected ?Closure $serveCallback = null;

    /**
     * The temporary URL builder callback.
     */
    protected ?Closure $temporaryUrlCallback = null;

    /**
     * The temporary upload URL builder callback.
     */
    protected ?Closure $temporaryUploadUrlCallback = null;

    /**
     * Create a new filesystem adapter instance.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(
        protected FilesystemOperator $driver,
        protected FlysystemAdapter $adapter,
        #[SensitiveParameter]
        array $config = []
    ) {
        $this->config = $config;
        $this->pathNormalizer = new WhitespacePathNormalizer;
        $separator = $config['directory_separator'] ?? DIRECTORY_SEPARATOR;

        $this->prefixer = new PathPrefixer($config['root'] ?? '', $separator);

        if (isset($config['prefix'])) {
            $this->prefixer = new PathPrefixer($this->prefixer->prefixPath($config['prefix']), $separator);
        }
    }

    /**
     * Assert that the given file or directory exists.
     *
     * @param array<int, string>|string $path
     * @return $this
     */
    public function assertExists(array|string $path, ?string $content = null): static
    {
        if ($path === []) {
            PHPUnit::fail('Provide at least one path.');
        }
        if (func_num_args() > 1 && $content === null) {
            PHPUnit::fail('Omit the content to check only for existence.');
        }

        clearstatcache();

        foreach ((array) $path as $item) {
            PHPUnit::assertTrue(
                $this->exists($item),
                "Unable to find a file or directory at path [{$item}]."
            );

            if ($content !== null) {
                PHPUnit::assertSame($content, $this->get($item), "Unexpected content at path [{$item}].");
            }
        }

        return $this;
    }

    /**
     * Assert that the number of files in path equals the expected count.
     *
     * @return $this
     */
    public function assertCount(string $path, int $count, bool $recursive = false): static
    {
        clearstatcache();

        $actual = count($this->files($path, $recursive));

        PHPUnit::assertEquals(
            $count,
            $actual,
            "Expected [{$count}] files at [{$path}], but found [{$actual}]."
        );

        return $this;
    }

    /**
     * Assert that the given file or directory does not exist.
     *
     * @param array<int, string>|string $path
     * @return $this
     */
    public function assertMissing(array|string $path): static
    {
        if ($path === []) {
            PHPUnit::fail('Provide at least one path.');
        }

        clearstatcache();

        foreach ((array) $path as $item) {
            PHPUnit::assertFalse(
                $this->exists($item),
                "Found unexpected file or directory at path [{$item}]."
            );
        }

        return $this;
    }

    /**
     * Assert that the given directory is empty.
     *
     * @return $this
     */
    public function assertDirectoryEmpty(string $path): static
    {
        PHPUnit::assertEmpty(
            $this->allFiles($path),
            "Directory [{$path}] is not empty."
        );

        return $this;
    }

    /**
     * Assert that the disk contains no files.
     *
     * @return $this
     */
    public function assertEmpty(): static
    {
        PHPUnit::assertEmpty($this->allFiles(), 'Disk is not empty.');

        return $this;
    }

    /**
     * Determine if a file or directory exists.
     */
    public function exists(string $path): bool
    {
        return $this->driver->has($path);
    }

    /**
     * Determine if a file or directory is missing.
     */
    public function missing(string $path): bool
    {
        return ! $this->exists($path);
    }

    /**
     * Determine if a file exists.
     */
    public function fileExists(string $path): bool
    {
        return $this->driver->fileExists($path);
    }

    /**
     * Determine if a file is missing.
     */
    public function fileMissing(string $path): bool
    {
        return ! $this->fileExists($path);
    }

    /**
     * Determine if a directory exists.
     */
    public function directoryExists(string $path): bool
    {
        return $this->driver->directoryExists($path);
    }

    /**
     * Determine if a directory is missing.
     */
    public function directoryMissing(string $path): bool
    {
        return ! $this->directoryExists($path);
    }

    /**
     * Get the full path to the file that exists at the given relative path.
     */
    public function path(string $path): string
    {
        return $this->prefixer->prefixPath($this->pathNormalizer->normalizePath($path));
    }

    /**
     * Get the contents of a file.
     */
    public function get(string $path): ?string
    {
        try {
            return $this->driver->read($path);
        } catch (UnableToReadFile $e) {
            if ($this->shouldThrow($e)) {
                throw $e;
            }

            $this->report($e);
        }

        return null;
    }

    /**
     * Get the contents of a file as decoded JSON.
     */
    public function json(string $path, int $flags = 0): array|bool|float|int|string|null
    {
        $content = $this->get($path);

        return is_null($content) ? null : json_decode($content, true, Json::MAXIMUM_NESTING_DEPTH + 1, $flags);
    }

    /**
     * Create a streamed response for a given file.
     *
     * @throws UnableToRetrieveMetadata
     */
    public function response(
        string $path,
        ?string $name = null,
        array $headers = [],
        string $disposition = 'inline',
    ): StreamedResponse {
        return $this->buildFileResponse(
            Container::getInstance()->make(Request::class),
            $path,
            $name,
            $headers,
            $disposition,
        );
    }

    /**
     * Create a streamed response for serving a given file.
     *
     * @throws UnableToRetrieveMetadata
     */
    public function serve(Request $request, string $path, ?string $name = null, array $headers = []): Response
    {
        return isset($this->serveCallback)
            ? call_user_func($this->serveCallback, $request, $path, $headers)
            : $this->buildFileResponse($request, $path, $name, $headers, 'inline');
    }

    /**
     * Create a streamed download response for a given file.
     *
     * @throws UnableToRetrieveMetadata
     */
    public function download(string $path, ?string $name = null, array $headers = []): StreamedResponse
    {
        return $this->response($path, $name, $headers, 'attachment');
    }

    /**
     * Create an image instance from a file in storage.
     */
    public function image(string $path): Image
    {
        return new Image(
            fn (): string => $this->get($path)
                ?? throw new ImageException("Unable to read image from path [{$path}]."),
        );
    }

    /**
     * Build a file response using the supplied request context.
     *
     * @param array<string, mixed> $headers
     */
    protected function buildFileResponse(
        Request $request,
        string $path,
        ?string $name,
        array $headers,
        string $disposition,
    ): StreamedResponse {
        $container = Container::getInstance();

        return $container->make(FileResponseBuilder::class)->build(
            $request,
            $path,
            $name,
            $headers,
            $disposition,
            fn (): false|string => $this->mimeType($path),
            fn (): int => $this->size($path),
            fn (?int $start, ?int $end): mixed => $start === null && $end === null
                ? $this->readStream($path)
                : $this->readStreamRange($path, $start, $end),
        );
    }

    /**
     * Write the contents of a file.
     *
     * @param File|resource|StreamInterface|string|UploadedFile $contents
     * @return ($contents is File|UploadedFile ? false|string : bool)
     */
    public function put(string $path, mixed $contents, mixed $options = []): bool|string
    {
        $options = is_string($options)
            ? ['visibility' => $options]
            : (array) $options;

        // If the given contents is actually a file or uploaded file instance than we will
        // automatically store the file using a stream. This provides a convenient path
        // for the developer to store streams without managing them manually in code.
        if ($contents instanceof File
            || $contents instanceof UploadedFile) {
            return $this->putFile($path, $contents, $options);
        }

        try {
            if ($contents instanceof StreamInterface) {
                $stream = StreamWrapper::detach($contents);

                try {
                    $this->driver->writeStream($path, $stream, $options);
                } finally {
                    // Close only the bridge we created. Detached native handles belong to the caller.
                    if ($contents::class !== Stream::class && is_resource($stream)) {
                        fclose($stream);
                    }
                }

                return true;
            }

            is_resource($contents)
                ? $this->driver->writeStream($path, $contents, $options)
                // @phpstan-ignore argument.type (a closed stream is no longer a resource and the writer rejects it)
                : $this->driver->write($path, $contents, $options);
        } catch (UnableToWriteFile|UnableToSetVisibility $e) {
            if ($this->shouldThrow($e)) {
                throw $e;
            }

            $this->report($e);

            return false;
        }

        return true;
    }

    /**
     * Store the uploaded file on the disk.
     */
    public function putFile(string|File|UploadedFile $path, array|string|File|UploadedFile|null $file = null, mixed $options = []): false|string
    {
        if (is_null($file) || is_array($file)) {
            [$path, $file, $options] = ['', $path, $file ?? []];
        }

        $file = is_string($file) ? new File($file) : $file;

        return $this->putFileAs($path, $file, $file->hashName(), $options);
    }

    /**
     * Store the uploaded file on the disk with a given name.
     */
    public function putFileAs(string|File|UploadedFile $path, string|File|UploadedFile|null $file, array|string|null $name = null, mixed $options = []): false|string
    {
        if (is_null($name) || is_array($name)) {
            [$path, $file, $name, $options] = ['', $path, $file, $name ?? []];
        }

        $path = trim($path . '/' . $name, '/');
        // @phpstan-ignore method.nonObject (a file is given with its name)
        $source = is_string($file) ? $file : $file->getRealPath();
        $stream = $source === false ? false : @fopen($source, 'r');

        if ($stream === false) {
            $exception = UnableToWriteFile::atLocation($path, 'Unable to open the source file.');

            if ($this->throwsExceptions()) {
                throw $exception;
            }

            $this->report($exception);

            return false;
        }

        // Next, we will format the path of the file and store the file using a stream since
        // they provide better performance than alternatives. Once we write the file this
        // stream will get closed automatically by us so the developer doesn't have to.
        try {
            $result = $this->put($path, $stream, $options);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $result ? $path : false;
    }

    /**
     * Get the visibility for the given path.
     */
    public function getVisibility(string $path): string
    {
        if ($this->driver->visibility($path) === Visibility::PUBLIC) {
            return FilesystemContract::VISIBILITY_PUBLIC;
        }

        return FilesystemContract::VISIBILITY_PRIVATE;
    }

    /**
     * Set the visibility for the given path.
     */
    public function setVisibility(string $path, string $visibility): bool
    {
        try {
            $this->driver->setVisibility($path, $this->parseVisibility($visibility));
        } catch (UnableToSetVisibility $e) {
            if ($this->shouldThrow($e)) {
                throw $e;
            }

            $this->report($e);

            return false;
        }

        return true;
    }

    /**
     * Prepend to a file.
     */
    public function prepend(string $path, string $data, string $separator = PHP_EOL): bool
    {
        if ($this->fileExists($path)) {
            $contents = $this->get($path);

            if ($contents === null) {
                return false;
            }

            return $this->put($path, $data . $separator . $contents);
        }

        return $this->put($path, $data);
    }

    /**
     * Append to a file.
     */
    public function append(string $path, string $data, string $separator = PHP_EOL): bool
    {
        if ($this->fileExists($path)) {
            $contents = $this->get($path);

            if ($contents === null) {
                return false;
            }

            return $this->put($path, $contents . $separator . $data);
        }

        return $this->put($path, $data);
    }

    /**
     * Delete the file at a given path.
     */
    public function delete(array|string $paths): bool
    {
        $paths = is_array($paths) ? $paths : func_get_args();

        $success = true;

        foreach ($paths as $path) {
            try {
                $this->driver->delete($path);
            } catch (UnableToDeleteFile $e) {
                if ($this->shouldThrow($e)) {
                    throw $e;
                }

                $this->report($e);

                $success = false;
            }
        }

        return $success;
    }

    /**
     * Copy a file to a new location.
     */
    public function copy(string $from, string $to): bool
    {
        try {
            $this->driver->copy($from, $to);
        } catch (UnableToCopyFile $e) {
            if ($this->shouldThrow($e)) {
                throw $e;
            }

            $this->report($e);

            return false;
        }

        return true;
    }

    /**
     * Move a file to a new location.
     */
    public function move(string $from, string $to): bool
    {
        try {
            $this->driver->move($from, $to);
        } catch (UnableToMoveFile $e) {
            if ($this->shouldThrow($e)) {
                throw $e;
            }

            $this->report($e);

            return false;
        }

        return true;
    }

    /**
     * Get the file size of a given file.
     */
    public function size(string $path): int
    {
        return $this->driver->fileSize($path);
    }

    /**
     * Get the checksum for a file.
     *
     * @throws UnableToProvideChecksum
     */
    public function checksum(string $path, array $options = []): false|string
    {
        try {
            return $this->driver->checksum($path, $options);
        } catch (UnableToProvideChecksum $e) {
            if ($this->shouldThrow($e)) {
                throw $e;
            }

            $this->report($e);

            return false;
        }
    }

    /**
     * Get the mime-type of a given file.
     *
     * @throws UnableToRetrieveMetadata
     */
    public function mimeType(string $path): false|string
    {
        try {
            return $this->driver->mimeType($path);
        } catch (UnableToRetrieveMetadata $e) {
            if ($this->shouldThrow($e)) {
                throw $e;
            }

            $this->report($e);
        }

        return false;
    }

    /**
     * Get the file's last modification time.
     */
    public function lastModified(string $path): int
    {
        return $this->driver->lastModified($path);
    }

    /**
     * Get a resource to read the file.
     *
     * @return null|resource the path resource or null on failure
     */
    public function readStream(string $path): mixed
    {
        try {
            return $this->driver->readStream($path);
        } catch (UnableToReadFile $e) {
            if ($this->shouldThrow($e)) {
                throw $e;
            }

            $this->report($e);
        }

        return null;
    }

    /**
     * Get a resource to read the partial file.
     *
     * @return null|resource the path resource or null on failure
     */
    public function readStreamRange(string $path, ?int $start, ?int $end): mixed
    {
        [$start, $end] = $this->normalizeStreamRange($start, $end);

        if ($start === null && $end === null) {
            return $this->readStream($path);
        }

        $suffixLength = $start === null ? $end : null;

        if ($start === null) {
            $start = max(0, $this->size($path) - $end);
        }

        $length = $end === null
            ? null
            : ($suffixLength ?? $end - $start + 1);

        $stream = $this->readStream($path);

        if (! is_resource($stream)) {
            return $stream;
        }

        try {
            if ($start > 0) {
                $metadata = stream_get_meta_data($stream);

                if ($metadata['seekable'] && fseek($stream, $start) !== 0 && ! rewind($stream)) {
                    throw new RuntimeException('Unable to position the stream at the requested range.');
                }

                if (! $metadata['seekable'] || ftell($stream) !== $start) {
                    $remaining = $start;

                    while ($remaining > 0) {
                        $content = fread($stream, min(8192, $remaining));

                        if ($content === false || ($content === '' && feof($stream))) {
                            throw new RuntimeException('Unable to position the stream at the requested range.');
                        }

                        if ($content === '') {
                            throw new RuntimeException(
                                'The stream returned no data while positioning at the requested range.',
                            );
                        }

                        $remaining -= strlen($content);
                    }
                }
            }

            if ($length === null) {
                return $stream;
            }

            $psrStream = Utils::streamFor($stream);
            $limitedStream = new LimitStream($psrStream, $length, $psrStream->tell());
            $range = StreamWrapper::detach($limitedStream);

            if (in_array(stream_get_meta_data($stream)['stream_type'], ['TEMP', 'MEMORY'], true)) {
                // Only mark this new wrapper; a driver's stream may share the default context.
                stream_context_set_option($range, 'hypervel', self::BUFFERED_STREAM_CONTEXT_OPTION, true);
            }

            return $range;
        } catch (Throwable $exception) {
            try {
                if (Coroutine::causedByCancellation($exception)) {
                    throw $exception;
                }
            } finally {
                // Closing a stream may fail too; keep any cancellation in its exception chain.
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $failure = UnableToReadFile::fromLocation($path, $exception->getMessage(), $exception);

            if ($this->throwsExceptions()) {
                throw $failure;
            }

            $this->report($failure);

            return null;
        }
    }

    /**
     * Normalize and validate byte-range stream arguments.
     *
     * @return array{0: ?int, 1: ?int}
     */
    protected function normalizeStreamRange(?int $start, ?int $end): array
    {
        if (($start !== null && $start < 0)
            || ($end !== null && $end < 0)
            || ($start === null && $end === 0)
            || ($start !== null && $end !== null && $start > $end)
        ) {
            throw new InvalidArgumentException(
                'A stream range must be a non-negative bounded range (start, end), '
                . 'an open-ended range (start, null), a positive suffix length (null, end), '
                . 'or no range (null, null).',
            );
        }

        return [$start, $end];
    }

    /**
     * Write a new file using a stream.
     *
     * @param resource $resource
     */
    public function writeStream(string $path, mixed $resource, array $options = []): bool
    {
        try {
            $this->driver->writeStream($path, $resource, $options);
        } catch (UnableToWriteFile|UnableToSetVisibility $e) {
            if ($this->shouldThrow($e)) {
                throw $e;
            }

            $this->report($e);

            return false;
        }

        return true;
    }

    /**
     * Get the URL for the file at the given path.
     *
     * @throws RuntimeException
     */
    public function url(string $path): string
    {
        $path = $this->pathNormalizer->normalizePath($path);

        if (isset($this->config['prefix'])) {
            $path = rtrim($this->config['prefix'], '/') . '/' . $path;
        }

        $adapter = $this->adapter;

        if (method_exists($adapter, 'getUrl')) {
            return $adapter->getUrl($path);
        }
        if (method_exists($this->driver, 'getUrl')) {
            return $this->driver->getUrl($path);
        }
        if ($adapter instanceof FtpAdapter || $adapter instanceof SftpAdapter) {
            return $this->getFtpUrl($path);
        }
        if ($adapter instanceof LocalAdapter) {
            return $this->getLocalUrl($path);
        }
        throw new RuntimeException('This driver does not support retrieving URLs.');
    }

    /**
     * Get the URL for the file at the given path.
     */
    protected function getFtpUrl(string $path): string
    {
        return isset($this->config['url'])
            ? $this->concatPathToUrl($this->config['url'], $path)
            : $this->encodeUrlPath($path);
    }

    /**
     * Get the URL for the file at the given path.
     */
    protected function getLocalUrl(string $path): string
    {
        // If an explicit base URL has been set on the disk configuration then we will use
        // it as the base URL instead of the default path. This allows the developer to
        // have full control over the base path for this filesystem's generated URLs.
        if (isset($this->config['url'])) {
            return $this->concatPathToUrl($this->config['url'], $path);
        }

        $path = '/storage/' . ltrim($this->encodeUrlPath($path), '/');

        // If the path contains "storage/public", it probably means the developer is using
        // the default disk to generate the path instead of the "public" disk like they
        // are really supposed to use. We will remove the public from this path here.
        if (str_contains($path, '/storage/public/')) {
            return Str::replaceFirst('/public/', '/', $path);
        }

        return $path;
    }

    /**
     * Determine if temporary URLs can be generated.
     */
    public function providesTemporaryUrls(): bool
    {
        return method_exists($this->adapter, 'getTemporaryUrl') || isset($this->temporaryUrlCallback);
    }

    /**
     * Determine if temporary upload URLs can be generated.
     */
    public function providesTemporaryUploadUrls(): bool
    {
        return method_exists($this->adapter, 'temporaryUploadUrl') || isset($this->temporaryUploadUrlCallback);
    }

    /**
     * Get a temporary URL for the file at the given path.
     *
     * @throws RuntimeException
     */
    public function temporaryUrl(string $path, DateTimeInterface $expiration, array $options = []): string
    {
        if (method_exists($this->adapter, 'getTemporaryUrl')) {
            return $this->adapter->getTemporaryUrl($path, $expiration, $options);
        }

        if ($this->temporaryUrlCallback) {
            return ($this->temporaryUrlCallback)(
                $path,
                $expiration,
                $options
            );
        }

        throw new RuntimeException('This driver does not support creating temporary URLs.');
    }

    /**
     * Get a temporary upload URL for the file at the given path.
     *
     * @throws RuntimeException
     */
    public function temporaryUploadUrl(string $path, DateTimeInterface $expiration, array $options = []): array
    {
        if (method_exists($this->adapter, 'temporaryUploadUrl')) {
            return $this->adapter->temporaryUploadUrl($path, $expiration, $options);
        }

        if ($this->temporaryUploadUrlCallback) {
            return ($this->temporaryUploadUrlCallback)(
                $path,
                $expiration,
                $options
            );
        }

        throw new RuntimeException('This driver does not support creating temporary upload URLs.');
    }

    /**
     * Encode a path for use in a URL.
     */
    protected function encodeUrlPath(string $path): string
    {
        return str_replace('%2F', '/', rawurlencode($path));
    }

    /**
     * Encode and concatenate a path to a URL.
     */
    protected function concatPathToUrl(string $url, string $path): string
    {
        return rtrim($url, '/') . '/' . ltrim($this->encodeUrlPath($path), '/');
    }

    /**
     * Replace the scheme, host and port of the given UriInterface with values from the given URL.
     */
    protected function replaceBaseUrl(UriInterface $uri, string $url): UriInterface
    {
        $parsed = parse_url($url);

        return $uri
            // @phpstan-ignore offsetAccess.nonOffsetAccessible (the configured base URL is absolute)
            ->withScheme($parsed['scheme'])
            // @phpstan-ignore offsetAccess.nonOffsetAccessible (the configured base URL is absolute)
            ->withHost($parsed['host'])
            ->withPort($parsed['port'] ?? null);
    }

    /**
     * Get an array of all files in a directory.
     */
    public function files(?string $directory = null, bool $recursive = false): array
    {
        return $this->driver->listContents($directory ?? '', $recursive)
            ->filter(function (StorageAttributes $attributes) {
                return $attributes->isFile();
            })
            ->sortByPath()
            ->map(function (StorageAttributes $attributes) {
                return $attributes->path();
            })
            ->toArray();
    }

    /**
     * Get all of the files from the given directory (recursive).
     */
    public function allFiles(?string $directory = null): array
    {
        return $this->files($directory, true);
    }

    /**
     * Get all of the directories within a given directory.
     */
    public function directories(?string $directory = null, bool $recursive = false): array
    {
        return $this->driver->listContents($directory ?? '', $recursive)
            ->filter(function (StorageAttributes $attributes) {
                return $attributes->isDir();
            })
            ->map(function (StorageAttributes $attributes) {
                return $attributes->path();
            })
            ->toArray();
    }

    /**
     * Get all the directories within a given directory (recursive).
     */
    public function allDirectories(?string $directory = null): array
    {
        return $this->directories($directory, true);
    }

    /**
     * Create a directory.
     */
    public function makeDirectory(string $path): bool
    {
        try {
            $this->driver->createDirectory($path);
        } catch (UnableToCreateDirectory|UnableToSetVisibility $e) {
            if ($this->shouldThrow($e)) {
                throw $e;
            }

            $this->report($e);

            return false;
        }

        return true;
    }

    /**
     * Recursively delete a directory.
     */
    public function deleteDirectory(string $directory): bool
    {
        try {
            $this->driver->deleteDirectory($directory);
        } catch (UnableToDeleteDirectory $e) {
            if ($this->shouldThrow($e)) {
                throw $e;
            }

            $this->report($e);

            return false;
        }

        return true;
    }

    /**
     * Determine if the filesystem is backed by a Flysystem driver.
     */
    public function supportsFlysystem(): bool
    {
        return true;
    }

    /**
     * Get the Flysystem driver.
     */
    public function getDriver(): FilesystemOperator
    {
        return $this->driver;
    }

    /**
     * Get a Flysystem operator for the filesystem.
     */
    public function getOperator(): FilesystemOperator
    {
        return $this->driver;
    }

    /**
     * Get the Flysystem adapter.
     */
    public function getAdapter(): FlysystemAdapter
    {
        return $this->adapter;
    }

    /**
     * Run a callback with the Flysystem driver, as pooled disks do with a borrowed one.
     *
     * @template TDriver of FilesystemOperator
     * @template T
     *
     * @param Closure(TDriver): T $callback
     * @return T
     */
    public function withDriver(Closure $callback): mixed
    {
        // @phpstan-ignore argument.type (the caller's callback names the driver the disk was built with)
        return $callback($this->driver);
    }

    /**
     * Run a callback with the Flysystem adapter, as pooled disks do with a borrowed one.
     *
     * @template TAdapter of FlysystemAdapter
     * @template T
     *
     * @param Closure(TAdapter): T $callback
     * @return T
     */
    public function withAdapter(Closure $callback): mixed
    {
        // @phpstan-ignore argument.type (the caller's callback names the adapter the disk was built with)
        return $callback($this->adapter);
    }

    /**
     * Get the configuration values.
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * Parse the given visibility value.
     *
     * @return ($visibility is null ? null : string)
     *
     * @throws InvalidArgumentException
     */
    protected function parseVisibility(?string $visibility): ?string
    {
        if (is_null($visibility)) {
            return null;
        }

        return match ($visibility) {
            FilesystemContract::VISIBILITY_PUBLIC => Visibility::PUBLIC,
            FilesystemContract::VISIBILITY_PRIVATE => Visibility::PRIVATE,
            default => throw new InvalidArgumentException("Unknown visibility: {$visibility}."),
        };
    }

    /**
     * Define a custom callback that generates file download responses.
     *
     * The callback persists on the cached disk adapter for the worker lifetime
     * and runs on every subsequent serve() call for that disk.
     */
    #[BootOnly(whenShared: true)]
    public function serveUsing(?Closure $callback): void
    {
        $this->serveCallback = $callback;
    }

    /**
     * Define a custom temporary URL builder callback.
     *
     * The callback persists on the cached disk adapter for the worker lifetime
     * and runs on every subsequent temporary URL generation for that disk.
     */
    #[BootOnly(whenShared: true)]
    public function buildTemporaryUrlsUsing(?Closure $callback): void
    {
        $this->temporaryUrlCallback = $this->prepareTemporaryUrlCallback($callback);
    }

    /**
     * Define a custom temporary upload URL builder callback.
     *
     * The callback persists on the cached disk adapter for the worker
     * lifetime and runs on every subsequent temporary upload URL
     * generation for that disk.
     */
    #[BootOnly(whenShared: true)]
    public function buildTemporaryUploadUrlsUsing(?Closure $callback): void
    {
        $this->temporaryUploadUrlCallback = $this->prepareTemporaryUrlCallback($callback);
    }

    /**
     * Prepare a temporary URL callback for direct invocation.
     */
    protected function prepareTemporaryUrlCallback(?Closure $callback): ?Closure
    {
        if ($callback === null) {
            return null;
        }

        $reflection = new ReflectionFunction($callback);

        if ($reflection->isStatic() || ! $reflection->isAnonymous()) {
            return $callback;
        }

        return $callback->bindTo($this, static::class)
            ?? throw new RuntimeException('Unable to bind the temporary URL callback to the filesystem adapter.');
    }

    /**
     * Determine if Flysystem exceptions should be thrown.
     */
    protected function throwsExceptions(): bool
    {
        return (bool) ($this->config['throw'] ?? false);
    }

    /**
     * Determine whether failure policy or coroutine cancellation requires propagation.
     */
    protected function shouldThrow(Throwable $exception): bool
    {
        return $this->throwsExceptions() || Coroutine::causedByCancellation($exception);
    }

    /**
     * Report the exception.
     *
     * @throws Throwable
     */
    protected function report(Throwable $exception): void
    {
        if ($this->shouldReport() && Container::getInstance()->bound(ExceptionHandler::class)) {
            Container::getInstance()->make(ExceptionHandler::class)->report($exception);
        }
    }

    /**
     * Determine if Flysystem exceptions should be reported.
     */
    protected function shouldReport(): bool
    {
        return (bool) ($this->config['report'] ?? false);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }

    /**
     * Pass dynamic methods call onto Flysystem.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws BadMethodCallException
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        return $this->driver->{$method}(...$parameters);
    }
}
