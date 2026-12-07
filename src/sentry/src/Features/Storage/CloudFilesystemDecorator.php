<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Features\Storage;

use DateTimeInterface;
use Hypervel\Contracts\Filesystem\Cloud;

use function compact;
use function func_get_args;

trait CloudFilesystemDecorator
{
    use FilesystemDecorator;

    /**
     * Get the URL for the file at the given path.
     */
    public function url(string $path): string
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));
    }

    /**
     * Determine if temporary URLs can be generated.
     */
    public function providesTemporaryUrls(): bool
    {
        return $this->cloudFilesystem()->providesTemporaryUrls();
    }

    /**
     * Determine if temporary upload URLs can be generated.
     */
    public function providesTemporaryUploadUrls(): bool
    {
        return $this->cloudFilesystem()->providesTemporaryUploadUrls();
    }

    /**
     * Get a temporary URL for the file at the given path.
     */
    public function temporaryUrl(string $path, DateTimeInterface $expiration, array $options = []): string
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path', 'expiration'));
    }

    /**
     * Get a temporary upload URL for the file at the given path.
     */
    public function temporaryUploadUrl(string $path, DateTimeInterface $expiration, array $options = []): array
    {
        return $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path', 'expiration'));
    }

    /**
     * Get the wrapped cloud filesystem.
     */
    private function cloudFilesystem(): Cloud
    {
        /** @var Cloud $filesystem */
        $filesystem = $this->filesystem;

        return $filesystem;
    }
}
