<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Filesystem;

use Hypervel\Http\File;
use Hypervel\Http\Request;
use Hypervel\Http\UploadedFile;
use Hypervel\Image\Image;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

interface Filesystem
{
    /**
     * The public visibility setting.
     */
    public const string VISIBILITY_PUBLIC = 'public';

    /**
     * The private visibility setting.
     */
    public const string VISIBILITY_PRIVATE = 'private';

    /**
     * Get the full path to the file that exists at the given relative path.
     */
    public function path(string $path): string;

    /**
     * Determine if a file or directory exists.
     */
    public function exists(string $path): bool;

    /**
     * Determine if a file or directory is missing.
     */
    public function missing(string $path): bool;

    /**
     * Determine if a file exists.
     */
    public function fileExists(string $path): bool;

    /**
     * Determine if a file is missing.
     */
    public function fileMissing(string $path): bool;

    /**
     * Determine if a directory exists.
     */
    public function directoryExists(string $path): bool;

    /**
     * Determine if a directory is missing.
     */
    public function directoryMissing(string $path): bool;

    /**
     * Get the contents of a file.
     */
    public function get(string $path): ?string;

    /**
     * Get the contents of a file as decoded JSON.
     *
     * @return null|array<array-key, mixed>|bool|float|int|string
     */
    public function json(string $path, int $flags = 0): array|bool|float|int|string|null;

    /**
     * Create a streamed response for a given file.
     *
     * @param array<string, mixed> $headers
     */
    public function response(
        string $path,
        ?string $name = null,
        array $headers = [],
        string $disposition = 'inline',
    ): StreamedResponse;

    /**
     * Create a streamed response for serving a given file.
     *
     * @param array<string, mixed> $headers
     */
    public function serve(Request $request, string $path, ?string $name = null, array $headers = []): Response;

    /**
     * Create a streamed download response for a given file.
     *
     * @param array<string, mixed> $headers
     */
    public function download(string $path, ?string $name = null, array $headers = []): StreamedResponse;

    /**
     * Create an image instance from a file in storage.
     */
    public function image(string $path): Image;

    /**
     * Get a resource to read the file.
     *
     * @return null|resource the path resource or null on failure
     */
    public function readStream(string $path): mixed;

    /**
     * Get a resource to read the partial file.
     *
     * @return null|resource the path resource or null on failure
     * @throws RuntimeException
     */
    public function readStreamRange(string $path, ?int $start, ?int $end): mixed;

    /**
     * Write the contents of a file.
     *
     * @param File|resource|StreamInterface|string|UploadedFile $contents
     * @return ($contents is File|UploadedFile ? false|string : bool)
     */
    public function put(string $path, mixed $contents, mixed $options = []): bool|string;

    /**
     * Store the uploaded file on the disk.
     *
     * @param null|array<string, mixed>|File|string|UploadedFile $file
     */
    public function putFile(string|File|UploadedFile $path, array|string|File|UploadedFile|null $file = null, mixed $options = []): false|string;

    /**
     * Store the uploaded file on the disk with a given name.
     *
     * @param null|array<string, mixed>|string $name
     */
    public function putFileAs(string|File|UploadedFile $path, string|File|UploadedFile|null $file, array|string|null $name = null, mixed $options = []): false|string;

    /**
     * Write a new file using a stream.
     *
     * @param resource $resource
     * @param array<string, mixed> $options
     */
    public function writeStream(string $path, mixed $resource, array $options = []): bool;

    /**
     * Get the visibility for the given path.
     */
    public function getVisibility(string $path): string;

    /**
     * Set the visibility for the given path.
     */
    public function setVisibility(string $path, string $visibility): bool;

    /**
     * Prepend to a file.
     */
    public function prepend(string $path, string $data, string $separator = PHP_EOL): bool;

    /**
     * Append to a file.
     */
    public function append(string $path, string $data, string $separator = PHP_EOL): bool;

    /**
     * Delete the file at a given path.
     *
     * @param array<array-key, string>|string $paths
     */
    public function delete(array|string $paths): bool;

    /**
     * Copy a file to a new location.
     */
    public function copy(string $from, string $to): bool;

    /**
     * Move a file to a new location.
     */
    public function move(string $from, string $to): bool;

    /**
     * Copy a file to another disk.
     *
     * @param array<string, mixed>|string $options
     */
    public function copyToDisk(Filesystem|string|UnitEnum $disk, string $from, ?string $to = null, array|string $options = []): bool;

    /**
     * Move a file to another disk.
     *
     * @param array<string, mixed>|string $options
     */
    public function moveToDisk(Filesystem|string|UnitEnum $disk, string $from, ?string $to = null, array|string $options = []): bool;

    /**
     * Get the file size of a given file.
     */
    public function size(string $path): int;

    /**
     * Get the checksum for a file.
     *
     * @param array<string, mixed> $options
     */
    public function checksum(string $path, array $options = []): false|string;

    /**
     * Get the mime-type of a given file.
     */
    public function mimeType(string $path): false|string;

    /**
     * Get the file's last modification time.
     */
    public function lastModified(string $path): int;

    /**
     * Get an array of all files in a directory.
     *
     * @return array<string>
     */
    public function files(?string $directory = null, bool $recursive = false): array;

    /**
     * Get all of the files from the given directory (recursive).
     *
     * @return array<string>
     */
    public function allFiles(?string $directory = null): array;

    /**
     * Get all of the directories within a given directory.
     *
     * @return array<string>
     */
    public function directories(?string $directory = null, bool $recursive = false): array;

    /**
     * Get all (recursive) of the directories within a given directory.
     *
     * @return array<string>
     */
    public function allDirectories(?string $directory = null): array;

    /**
     * Create a directory.
     */
    public function makeDirectory(string $path): bool;

    /**
     * Recursively delete a directory.
     */
    public function deleteDirectory(string $directory): bool;
}
