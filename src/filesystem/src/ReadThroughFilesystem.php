<?php

declare(strict_types=1);

namespace Hypervel\Filesystem;

use DateTimeInterface;
use Hypervel\Contracts\Filesystem\Cloud;
use League\Flysystem\FilesystemAdapter as FlysystemAdapter;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\PathPrefixer;
use League\Flysystem\UnableToReadFile;
use SensitiveParameter;

class ReadThroughFilesystem extends FilesystemAdapter
{
    protected PathPrefixer $readThroughPrefixer;

    /**
     * Create a new read-through filesystem instance.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(
        FilesystemOperator $driver,
        FlysystemAdapter $adapter,
        #[SensitiveParameter]
        array $config,
        protected Cloud $primary,
        protected Cloud $fallback,
        string $prefix = '',
        protected ?ReadThroughFilesystemAdapter $readThroughAdapter = null,
    ) {
        parent::__construct($driver, $adapter, $config);

        $this->readThroughPrefixer = new PathPrefixer($prefix);
    }

    /**
     * Get the primary filesystem path, including both disks' prefixes.
     */
    public function path(string $path): string
    {
        return $this->primary->path($this->prefixReadThroughPath($path));
    }

    /**
     * Get the URL for the file at the given path.
     */
    public function url(string $path): string
    {
        $prefixedPath = $this->prefixReadThroughPath($path);

        return $this->readerFor($prefixedPath)->url($prefixedPath);
    }

    /**
     * Get a temporary URL for the file at the given path.
     */
    public function temporaryUrl(string $path, DateTimeInterface $expiration, array $options = []): string
    {
        if (isset($this->temporaryUrlCallback)) {
            return ($this->temporaryUrlCallback)($path, $expiration, $options);
        }

        $prefixedPath = $this->prefixReadThroughPath($path);

        return $this->readerFor($prefixedPath)->temporaryUrl($prefixedPath, $expiration, $options);
    }

    /**
     * Determine if temporary upload URLs can be generated.
     */
    public function providesTemporaryUploadUrls(): bool
    {
        return isset($this->temporaryUploadUrlCallback) || $this->primary->providesTemporaryUploadUrls();
    }

    /**
     * Get a temporary upload URL for the file at the given path.
     */
    public function temporaryUploadUrl(string $path, DateTimeInterface $expiration, array $options = []): array
    {
        return isset($this->temporaryUploadUrlCallback)
            ? ($this->temporaryUploadUrlCallback)($path, $expiration, $options)
            : $this->primary->temporaryUploadUrl($this->prefixReadThroughPath($path), $expiration, $options);
    }

    /**
     * Determine if temporary URLs can be generated.
     */
    public function providesTemporaryUrls(): bool
    {
        return isset($this->temporaryUrlCallback)
            || $this->primary->providesTemporaryUrls()
            || $this->fallback->providesTemporaryUrls();
    }

    /**
     * Read a byte range using native cloud requests when promotion is unnecessary.
     *
     * @return null|resource
     */
    public function readStreamRange(string $path, ?int $start, ?int $end): mixed
    {
        [$start, $end] = $this->normalizeStreamRange($start, $end);

        if ($start === null && $end === null) {
            return $this->readStream($path);
        }

        $prefixedPath = $this->prefixReadThroughPath($path);

        try {
            $stream = $this->readThroughAdapter?->readStreamRange(
                $prefixedPath,
                $start,
                $end,
            );
        } catch (UnableToReadFile $exception) {
            if ($this->throwsExceptions()) {
                throw $exception;
            }

            $this->report($exception);

            return null;
        }

        return $stream ?? parent::readStreamRange($path, $start, $end);
    }

    /**
     * Get the filesystem that contains the given prefixed path.
     */
    protected function readerFor(string $prefixedPath): Cloud
    {
        return $this->primary->fileExists($prefixedPath)
            ? $this->primary
            : $this->fallback;
    }

    /**
     * Normalize and prefix a path for the underlying read-through sides.
     */
    protected function prefixReadThroughPath(string $path): string
    {
        return $this->readThroughPrefixer->prefixPath($this->pathNormalizer->normalizePath($path));
    }
}
