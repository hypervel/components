<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Fixtures;

use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Http\File;
use Hypervel\Http\Request;
use Hypervel\Http\UploadedFile;
use Hypervel\Image\Image;
use Hypervel\Image\ImageException;
use Hypervel\Support\Json;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_values;
use function hash;
use function json_decode;
use function str_starts_with;
use function strlen;
use function trim;

class ArrayFilesystem implements Filesystem
{
    public array $files = [];

    public bool $deleteResult = true;

    public bool|string $putResult = true;

    public function path(string $path): string
    {
        return $path;
    }

    public function exists(string $path): bool
    {
        return $this->fileExists($path) || $this->directoryExists($path);
    }

    public function missing(string $path): bool
    {
        return ! $this->exists($path);
    }

    /**
     * Determine if a file exists.
     */
    public function fileExists(string $path): bool
    {
        return array_key_exists($path, $this->files);
    }

    public function fileMissing(string $path): bool
    {
        return ! $this->fileExists($path);
    }

    /**
     * Determine if a directory exists.
     */
    public function directoryExists(string $path): bool
    {
        return $this->files($path) !== [];
    }

    public function directoryMissing(string $path): bool
    {
        return ! $this->directoryExists($path);
    }

    public function get(string $path): ?string
    {
        return $this->files[$path] ?? null;
    }

    public function json(string $path, int $flags = 0): array|bool|float|int|string|null
    {
        $content = $this->get($path);

        return $content === null ? null : json_decode($content, true, Json::MAXIMUM_NESTING_DEPTH + 1, $flags);
    }

    public function response(
        string $path,
        ?string $name = null,
        array $headers = [],
        string $disposition = 'inline',
    ): StreamedResponse {
        return new StreamedResponse;
    }

    public function serve(Request $request, string $path, ?string $name = null, array $headers = []): Response
    {
        return new Response;
    }

    public function download(string $path, ?string $name = null, array $headers = []): StreamedResponse
    {
        return new StreamedResponse;
    }

    public function image(string $path): Image
    {
        return new Image(
            fn (): string => $this->get($path)
                ?? throw new ImageException("Unable to read image from path [{$path}]."),
        );
    }

    public function readStream(string $path): mixed
    {
        return null;
    }

    public function readStreamRange(string $path, ?int $start, ?int $end): mixed
    {
        return null;
    }

    public function put(string $path, mixed $contents, mixed $options = []): bool|string
    {
        if ($this->putResult === false) {
            return false;
        }

        $this->files[$path] = $contents;

        return $this->putResult;
    }

    public function putFile(
        string|File|UploadedFile $path,
        array|string|File|UploadedFile|null $file = null,
        mixed $options = [],
    ): false|string {
        return false;
    }

    public function putFileAs(
        string|File|UploadedFile $path,
        string|File|UploadedFile|null $file,
        array|string|null $name = null,
        mixed $options = [],
    ): false|string {
        return false;
    }

    public function writeStream(string $path, mixed $resource, array $options = []): bool
    {
        return false;
    }

    public function getVisibility(string $path): string
    {
        return Filesystem::VISIBILITY_PRIVATE;
    }

    public function setVisibility(string $path, string $visibility): bool
    {
        return true;
    }

    public function prepend(string $path, string $data, string $separator = PHP_EOL): bool
    {
        return false;
    }

    public function append(string $path, string $data, string $separator = PHP_EOL): bool
    {
        return false;
    }

    public function delete(array|string $paths): bool
    {
        if (! $this->deleteResult) {
            return false;
        }

        foreach ((array) $paths as $path) {
            unset($this->files[$path]);
        }

        return true;
    }

    public function copy(string $from, string $to): bool
    {
        return false;
    }

    public function move(string $from, string $to): bool
    {
        return false;
    }

    public function copyToDisk(Filesystem|string|UnitEnum $disk, string $from, ?string $to = null, array|string $options = []): bool
    {
        return false;
    }

    public function moveToDisk(Filesystem|string|UnitEnum $disk, string $from, ?string $to = null, array|string $options = []): bool
    {
        return false;
    }

    public function size(string $path): int
    {
        return strlen($this->files[$path] ?? '');
    }

    public function checksum(string $path, array $options = []): false|string
    {
        $content = $this->get($path);

        return $content === null ? false : hash($options['checksum_algo'] ?? 'xxh128', $content);
    }

    public function mimeType(string $path): false|string
    {
        return false;
    }

    public function lastModified(string $path): int
    {
        return 0;
    }

    public function files(?string $directory = null, bool $recursive = false): array
    {
        $directory = trim((string) $directory, '/');

        return array_values(array_filter(array_keys($this->files), function (string $path) use ($directory): bool {
            return $directory === '' || str_starts_with($path, $directory . '/');
        }));
    }

    public function allFiles(?string $directory = null): array
    {
        return $this->files($directory, true);
    }

    public function directories(?string $directory = null, bool $recursive = false): array
    {
        return [];
    }

    public function allDirectories(?string $directory = null): array
    {
        return [];
    }

    public function makeDirectory(string $path): bool
    {
        return true;
    }

    public function deleteDirectory(string $directory): bool
    {
        foreach ($this->allFiles($directory) as $path) {
            unset($this->files[$path]);
        }

        return true;
    }
}
