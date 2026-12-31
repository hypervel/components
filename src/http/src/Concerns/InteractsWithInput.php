<?php

declare(strict_types=1);

namespace Hypervel\Http\Concerns;

use Closure;
use Hypervel\Http\UploadedFile;
use Hypervel\Image\Image;
use Hypervel\Support\Arr;
use Hypervel\Support\Fluent;
use Hypervel\Support\Traits\Dumpable;
use Hypervel\Support\Traits\InteractsWithData;
use SplFileInfo;
use Stringable;
use Symfony\Component\HttpFoundation\File\UploadedFile as SymfonyUploadedFile;
use Symfony\Component\HttpFoundation\InputBag;

use function array_filter;
use function array_keys;
use function array_map;
use function array_merge;
use function array_push;
use function func_get_args;
use function is_array;
use function is_null;
use function strripos;
use function strstr;
use function substr;

trait InteractsWithInput
{
    use Dumpable;
    use InteractsWithData;

    /**
     * Retrieve a server variable from the request.
     *
     * @return ($key is null ? array<string, mixed> : mixed)
     */
    public function server(?string $key = null, mixed $default = null): mixed
    {
        return $this->retrieveItem('server', $key, $default);
    }

    /**
     * Determine if a header is set on the request.
     */
    public function hasHeader(string $key): bool
    {
        return ! is_null($this->header($key));
    }

    /**
     * Retrieve a header from the request.
     *
     * A header stored with a null value returns null even when a default is given.
     *
     * @return ($key is null ? array<array-key, list<null|string>> : null|string)
     */
    public function header(?string $key = null, ?string $default = null): string|array|null
    {
        return $this->retrieveItem('headers', $key, $default);
    }

    /**
     * Get the bearer token from the request headers.
     */
    public function bearerToken(): ?string
    {
        $header = $this->header('Authorization') ?? '';

        $position = strripos($header, 'Bearer ');

        if ($position !== false) {
            $header = substr($header, $position + 7);

            return ($token = strstr($header, ',', true)) !== false ? $token : $header;
        }

        return null;
    }

    /**
     * Get the keys for all of the input and files.
     *
     * @return list<int|string>
     */
    public function keys(): array
    {
        return array_merge(array_keys($this->input()), $this->files->keys());
    }

    /**
     * Get all of the input and files for the request.
     *
     * @return array<array-key, mixed>
     */
    public function all(mixed $keys = null): array
    {
        $input = $this->input();

        $input = $this->mergeFilesWithInput($input, $this->allFiles());

        if ($keys === null) {
            return $input;
        }

        $results = [];

        foreach (is_array($keys) ? $keys : func_get_args() as $key) {
            Arr::set($results, $key, Arr::get($input, $key));
        }

        // @phpstan-ignore return.type (A null key copies the entire input array, so the result stays an array.)
        return $results;
    }

    /**
     * Recursively merge files into input, keeping non-empty scalar input values
     * unless replaced by nested files while allowing blank values to be replaced.
     *
     * @param array<array-key, mixed> $input
     * @param array<array-key, mixed> $files
     * @return array<array-key, mixed>
     */
    protected function mergeFilesWithInput(array $input, array $files): array
    {
        foreach ($files as $key => $value) {
            if (isset($input[$key])) {
                $inputValue = $input[$key];

                if (blank($inputValue)) {
                    $input[$key] = $value;
                } elseif (is_array($inputValue) && is_array($value)) {
                    // Recursively merge nested arrays
                    $input[$key] = $this->mergeFilesWithInput($inputValue, $value);
                } elseif (is_array($value) && $this->containsUploadedFile($value)) {
                    // Nested files must still be validated
                    $input[$key] = $value;
                }
            } else {
                $input[$key] = $value;
            }
        }

        return $input;
    }

    /**
     * Determine if a nested files array contains at least one uploaded file.
     *
     * @param array<array-key, mixed> $files
     */
    protected function containsUploadedFile(array $files): bool
    {
        foreach ($files as $file) {
            if ($file instanceof SymfonyUploadedFile) {
                return true;
            }

            if (is_array($file) && $this->containsUploadedFile($file)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the keys of non-empty input values that collide with uploaded files.
     *
     * Because only one of the colliding values is validated, the values that
     * are returned by "input()" or "file()" may not have been validated.
     *
     * @return list<string>
     */
    public function inputFileCollisions(): array
    {
        $files = $this->allFiles();

        return $files === [] ? [] : $this->findInputFileCollisions($this->input(), $files);
    }

    /**
     * Recursively find non-empty input values that collide with uploaded files.
     *
     * @param array<array-key, mixed> $input
     * @param array<array-key, mixed> $files
     * @return list<string>
     */
    protected function findInputFileCollisions(array $input, array $files, string $prefix = ''): array
    {
        $collisions = [];

        foreach ($files as $key => $file) {
            $value = $input[$key] ?? null;

            if (blank($value)) {
                continue;
            }

            if (is_array($value) && is_array($file)) {
                array_push($collisions, ...$this->findInputFileCollisions($value, $file, $prefix . $key . '.'));
            } elseif ($file instanceof SymfonyUploadedFile || (is_array($file) && $this->containsUploadedFile($file))) {
                $collisions[] = $prefix . $key;
            }
        }

        return $collisions;
    }

    /**
     * Retrieve an input item from the request.
     *
     * @return ($key is null ? array<array-key, mixed> : mixed)
     */
    public function input(?string $key = null, mixed $default = null): mixed
    {
        return data_get(
            $this->getInputSource()->all() + $this->query->all(),
            $key,
            $default
        );
    }

    /**
     * Retrieve input from the request as a Fluent object instance.
     *
     * @param null|array<int, string>|string $key
     * @param array<array-key, mixed> $default
     * @return Fluent<array-key, mixed>
     */
    public function fluent(array|string|null $key = null, array $default = []): Fluent
    {
        $value = is_array($key) ? $this->only($key) : $this->input($key);

        return new Fluent($value ?? $default);
    }

    /**
     * Retrieve a query string item from the request.
     *
     * @template TDefault
     *
     * @param TDefault $default
     * @return ($key is null ? array<array-key, mixed> : array<mixed>|bool|float|int|string|Stringable|TDefault)
     */
    public function query(?string $key = null, mixed $default = null): mixed
    {
        return $this->retrieveItem('query', $key, $default);
    }

    /**
     * Retrieve a request payload item from the request.
     *
     * @template TDefault
     *
     * @param TDefault $default
     * @return ($key is null ? array<array-key, mixed> : array<mixed>|bool|float|int|string|Stringable|TDefault)
     */
    public function post(?string $key = null, mixed $default = null): mixed
    {
        return $this->retrieveItem('request', $key, $default);
    }

    /**
     * Determine if a cookie is set on the request.
     */
    public function hasCookie(string $key): bool
    {
        return ! is_null($this->cookie($key));
    }

    /**
     * Retrieve a cookie from the request.
     *
     * @template TDefault
     *
     * @param TDefault $default
     * @return ($key is null ? array<array-key, mixed> : array<mixed>|bool|float|int|string|Stringable|TDefault)
     */
    public function cookie(?string $key = null, mixed $default = null): mixed
    {
        return $this->retrieveItem('cookies', $key, $default);
    }

    /**
     * Get an array of all of the files on the request.
     *
     * Nested inputs give nested arrays, and an input submitted without a file is null.
     *
     * @return array<array-key, null|array<mixed>|UploadedFile>
     */
    public function allFiles(): array
    {
        $files = $this->files->all();

        // Middleware can replace files directly on the public file bag.
        if ($this->convertedFiles === null || $this->convertedFilesSource !== $files) {
            $this->convertedFiles = $this->convertUploadedFiles($files);
            $this->convertedFilesSource = $files;
        }

        return $this->convertedFiles;
    }

    /**
     * Convert the given array of Symfony UploadedFiles to custom Hypervel UploadedFiles.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, null|array<mixed>|SymfonyUploadedFile> $files
     * @return array<TKey, null|array<mixed>|UploadedFile>
     */
    protected function convertUploadedFiles(array $files): array
    {
        if ($files === []) {
            return [];
        }

        return array_map(function ($file) {
            if (is_null($file) || (is_array($file) && empty(array_filter($file)))) {
                return $file;
            }

            return is_array($file)
                ? $this->convertUploadedFiles($file)
                : UploadedFile::createFromBase($file);
        }, $files);
    }

    /**
     * Determine if the uploaded data contains a file.
     */
    public function hasFile(string $key): bool
    {
        if (! is_array($files = $this->file($key))) {
            $files = [$files];
        }

        // Keep this loop to avoid an extra callback per item.
        foreach ($files as $file) {
            if ($this->isValidFile($file)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check that the given file is a valid file instance.
     */
    protected function isValidFile(mixed $file): bool
    {
        return $file instanceof SplFileInfo && $file->getPath() !== '';
    }

    /**
     * Retrieve a file from the request.
     *
     * @template TDefault
     *
     * @param (Closure(): TDefault)|TDefault $default
     * @return ($key is null ? array<array-key, null|array<mixed>|UploadedFile> : null|array<mixed>|TDefault|UploadedFile)
     */
    public function file(?string $key = null, mixed $default = null): mixed
    {
        return data_get($this->allFiles(), $key, $default);
    }

    /**
     * Retrieve a file from the request as an image instance.
     */
    public function image(string $key): ?Image
    {
        $file = $this->file($key);

        if (! $file instanceof UploadedFile) {
            return null;
        }

        return new Image(fn (): string => $file->getContent(), $file);
    }

    /**
     * Retrieve data from the instance.
     */
    protected function data(?string $key = null, mixed $default = null): mixed
    {
        return $this->input($key, $default);
    }

    /**
     * Retrieve a parameter item from a given source.
     */
    protected function retrieveItem(string $source, ?string $key, mixed $default): mixed
    {
        if (is_null($key)) {
            return $this->{$source}->all();
        }

        if ($this->{$source} instanceof InputBag) {
            return $this->{$source}->all()[$key] ?? $default;
        }

        return $this->{$source}->get($key, $default);
    }

    /**
     * Dump the items.
     *
     * @return $this
     */
    public function dump(mixed $keys = []): static
    {
        $keys = is_array($keys) ? $keys : func_get_args();

        dump($keys !== [] ? $this->only($keys) : $this->all());

        return $this;
    }
}
