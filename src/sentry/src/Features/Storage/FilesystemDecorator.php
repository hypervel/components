<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Features\Storage;

use BadMethodCallException;
use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Filesystem\Factory as FilesystemFactory;
use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Contracts\ObjectPool\InvalidatesPool;
use Hypervel\Filesystem\Contracts\FlysystemFilesystem;
use Hypervel\Http\File;
use Hypervel\Http\Request;
use Hypervel\Http\UploadedFile;
use Hypervel\Image\Image;
use Hypervel\Sentry\Integration;
use Hypervel\Sentry\Util\Filesize;
use League\Flysystem\FilesystemOperator;
use Psr\Http\Message\StreamInterface;
use Sentry\Breadcrumb;
use Sentry\Tracing\SpanContext;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

use function array_merge;
use function compact;
use function count;
use function func_get_args;
use function Hypervel\Support\enum_value;
use function is_array;
use function is_string;
use function Sentry\trace;
use function sprintf;
use function strlen;

/**
 * Decorates the underlying filesystem by wrapping all calls to it with tracing.
 *
 * Parameters such as paths and directories are attached to the span as data. File
 * contents are omitted due to potential problems with payload size, and request options
 * because they can contain secrets such as storage encryption keys.
 */
trait FilesystemDecorator
{
    protected Filesystem $filesystem;

    /** @var array<string, mixed> */
    protected array $defaultData;

    protected bool $recordSpans;

    protected bool $recordBreadcrumbs;

    /**
     * Execute the method on the underlying filesystem and wrap it with tracing and log a breadcrumb.
     *
     * @param list<mixed> $args
     * @param array<string, mixed> $data
     */
    protected function withSentry(string $method, array $args, ?string $description, array $data): mixed
    {
        $op = "file.{$method}"; // See https://develop.sentry.dev/sdk/performance/span-operations/#web-server
        $data = array_merge($data, $this->defaultData);

        if ($this->recordBreadcrumbs) {
            Integration::addBreadcrumb(new Breadcrumb(
                Breadcrumb::LEVEL_INFO,
                Breadcrumb::TYPE_DEFAULT,
                $op,
                $description,
                $data
            ));
        }

        if ($this->recordSpans) {
            return trace(
                function () use ($method, $args): mixed {
                    return $this->filesystem->{$method}(...$args);
                },
                SpanContext::make()
                    ->setOp($op)
                    ->setData($data)
                    ->setOrigin('auto.filesystem')
                    ->setDescription($description)
            );
        }

        return $this->filesystem->{$method}(...$args);
    }

    /**
     * Get the full path to the file that exists at the given relative path.
     */
    public function path(string $path): string
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Determine if a file or directory exists.
     */
    public function exists(string $path): bool
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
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
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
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
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Determine if a directory is missing.
     */
    public function directoryMissing(string $path): bool
    {
        return ! $this->directoryExists($path);
    }

    /**
     * Get the contents of a file.
     */
    public function get(string $path): ?string
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Get the contents of a file as decoded JSON.
     */
    public function json(string $path, int $flags = 0): array|bool|float|int|string|null
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Create a streamed response for a given file.
     */
    public function response(
        string $path,
        ?string $name = null,
        array $headers = [],
        string $disposition = 'inline',
    ): StreamedResponse {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Create a streamed response for serving a given file.
     */
    public function serve(Request $request, string $path, ?string $name = null, array $headers = []): Response
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Create a streamed download response for a given file.
     */
    public function download(string $path, ?string $name = null, array $headers = []): StreamedResponse
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Create an image instance from a file in storage.
     */
    public function image(string $path): Image
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Get a resource to read the file.
     *
     * @return null|resource
     */
    public function readStream(string $path): mixed
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Get a resource to read part of the file.
     *
     * @return null|resource
     */
    public function readStreamRange(string $path, ?int $start, ?int $end): mixed
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path', 'start', 'end'));
    }

    /**
     * Write the contents of a file.
     *
     * @param File|resource|StreamInterface|string|UploadedFile $contents
     * @return ($contents is File|UploadedFile ? false|string : bool)
     */
    public function put(string $path, mixed $contents, mixed $options = []): bool|string
    {
        $description = is_string($contents) ? sprintf('%s (%s)', $path, Filesize::toHuman(strlen($contents))) : $path;

        return $this->withSentry(__FUNCTION__, func_get_args(), $description, compact('path'));
    }

    /**
     * Store the uploaded file on the disk.
     */
    public function putFile(
        string|File|UploadedFile $path,
        array|string|File|UploadedFile|null $file = null,
        mixed $options = []
    ): false|string {
        $description = is_string($path) ? $path : $path->getPathname();
        // The short form passes the options in place of the file.
        $data = is_array($file) ? compact('path') : compact('path', 'file');

        return $this->withSentry(__FUNCTION__, func_get_args(), $description, $data);
    }

    /**
     * Store the uploaded file on the disk with a given name.
     */
    public function putFileAs(
        string|File|UploadedFile $path,
        string|File|UploadedFile|null $file,
        array|string|null $name = null,
        mixed $options = []
    ): false|string {
        $description = is_string($path) ? $path : $path->getPathname();
        // The short form passes the options in place of the name.
        $data = is_array($name) ? compact('path', 'file') : compact('path', 'file', 'name');

        return $this->withSentry(__FUNCTION__, func_get_args(), $description, $data);
    }

    /**
     * Write a new file using a stream.
     *
     * @param resource $resource
     */
    public function writeStream(string $path, mixed $resource, array $options = []): bool
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Get the visibility for the given path.
     */
    public function getVisibility(string $path): string
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Set the visibility for the given path.
     */
    public function setVisibility(string $path, string $visibility): bool
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path', 'visibility'));
    }

    /**
     * Prepend to a file.
     */
    public function prepend(string $path, string $data, string $separator = PHP_EOL): bool
    {
        $description = sprintf('%s (%s)', $path, Filesize::toHuman(strlen($data)));

        return $this->withSentry(__FUNCTION__, func_get_args(), $description, compact('path'));
    }

    /**
     * Append to a file.
     */
    public function append(string $path, string $data, string $separator = PHP_EOL): bool
    {
        $description = sprintf('%s (%s)', $path, Filesize::toHuman(strlen($data)));

        return $this->withSentry(__FUNCTION__, func_get_args(), $description, compact('path'));
    }

    /**
     * Delete the file at a given path.
     */
    public function delete(array|string $paths): bool
    {
        [$description, $data] = $this->getDescriptionAndDataForPathOrPaths($paths);

        return $this->withSentry(__FUNCTION__, func_get_args(), $description, $data);
    }

    /**
     * Copy a file to a new location.
     */
    public function copy(string $from, string $to): bool
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), sprintf('from "%s" to "%s"', $from, $to), compact('from', 'to'));
    }

    /**
     * Move a file to a new location.
     */
    public function move(string $from, string $to): bool
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), sprintf('from "%s" to "%s"', $from, $to), compact('from', 'to'));
    }

    /**
     * Copy a file to another disk.
     */
    public function copyToDisk(Filesystem|string|UnitEnum $disk, string $from, ?string $to = null, array|string $options = []): bool
    {
        return $this->transferToDisk(__FUNCTION__, $disk, $from, $to, $options);
    }

    /**
     * Move a file to another disk.
     */
    public function moveToDisk(Filesystem|string|UnitEnum $disk, string $from, ?string $to = null, array|string $options = []): bool
    {
        return $this->transferToDisk(__FUNCTION__, $disk, $from, $to, $options);
    }

    /**
     * Trace a transfer while preserving the wrapped disk's identity check.
     *
     * @param array<string, mixed>|string $options
     */
    protected function transferToDisk(string $method, Filesystem|string|UnitEnum $disk, string $from, ?string $to, array|string $options): bool
    {
        $destination = $disk instanceof Filesystem
            ? $disk
            : Container::getInstance()->make(FilesystemFactory::class)->disk($disk);
        $data = ['from' => $from, 'to' => $to ?? $from];

        if (! $disk instanceof Filesystem) {
            $data['destination_disk'] = enum_value($disk);
        }

        return $this->withSentry(
            $method,
            [$destination === $this ? $this->filesystem : $destination, $from, $to, $options],
            sprintf('from "%s" to "%s"', $from, $to ?? $from),
            $data,
        );
    }

    /**
     * Get the file size of a given file.
     */
    public function size(string $path): int
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Get the checksum for a file.
     */
    public function checksum(string $path, array $options = []): false|string
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Get the mime-type of a given file.
     */
    public function mimeType(string $path): false|string
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Get the file's last modification time.
     */
    public function lastModified(string $path): int
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Get an array of all files in a directory.
     */
    public function files(?string $directory = null, bool $recursive = false): array
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $directory, compact('directory', 'recursive'));
    }

    /**
     * Get all of the files from the given directory recursively.
     */
    public function allFiles(?string $directory = null): array
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $directory, compact('directory'));
    }

    /**
     * Get all of the directories within a given directory.
     */
    public function directories(?string $directory = null, bool $recursive = false): array
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $directory, compact('directory', 'recursive'));
    }

    /**
     * Get all of the directories recursively.
     */
    public function allDirectories(?string $directory = null): array
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $directory, compact('directory'));
    }

    /**
     * Create a directory.
     */
    public function makeDirectory(string $path): bool
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Recursively delete a directory.
     */
    public function deleteDirectory(string $directory): bool
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $directory, compact('directory'));
    }

    /**
     * Determine if the wrapped filesystem is backed by a Flysystem driver.
     */
    public function supportsFlysystem(): bool
    {
        return $this->filesystem instanceof FlysystemFilesystem
            && $this->filesystem->supportsFlysystem();
    }

    /**
     * Run a callback with access to the wrapped Flysystem driver.
     */
    public function withDriver(Closure $callback): mixed
    {
        if (! $this->filesystem instanceof FlysystemFilesystem) {
            throw new BadMethodCallException(
                'The decorated filesystem [' . $this->filesystem::class . '] does not support [withDriver] access.',
            );
        }

        return $this->filesystem->withDriver($callback);
    }

    /**
     * Get a Flysystem operator for the wrapped filesystem.
     */
    public function getOperator(): FilesystemOperator
    {
        if (! $this->filesystem instanceof FlysystemFilesystem) {
            throw new BadMethodCallException(
                'The decorated filesystem [' . $this->filesystem::class . '] does not support [getOperator] access.',
            );
        }

        return $this->filesystem->getOperator();
    }

    /**
     * Get the wrapped disk configuration.
     */
    public function getConfig(): array
    {
        if ($this->filesystem instanceof FlysystemFilesystem) {
            return $this->filesystem->getConfig();
        }

        return $this->__call(__FUNCTION__, []);
    }

    /**
     * Get the wrapped filesystem.
     */
    public function getFilesystem(): Filesystem
    {
        return $this->filesystem;
    }

    /**
     * Invalidate the wrapped filesystem's pool when supported.
     */
    public function invalidatePool(): bool
    {
        return $this->filesystem instanceof InvalidatesPool
            && $this->filesystem->invalidatePool();
    }

    /**
     * Get the description and data for one or more paths.
     *
     * @param array<array-key, string>|string $pathOrPaths
     * @return array{0: string, 1: array<string, mixed>}
     */
    protected function getDescriptionAndDataForPathOrPaths(array|string $pathOrPaths): array
    {
        if (is_array($pathOrPaths)) {
            $description = sprintf('%s paths', count($pathOrPaths));
            $data = ['paths' => $pathOrPaths];
        } else {
            $description = $pathOrPaths;
            $data = ['path' => $pathOrPaths];
        }

        return [$description, $data];
    }

    /**
     * Dynamically proxy calls to the wrapped filesystem.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        return $this->filesystem->{$name}(...$arguments);
    }
}
