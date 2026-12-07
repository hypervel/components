<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Filesystem;

use DateTimeInterface;

interface Cloud extends Filesystem
{
    /**
     * Get the URL for the file at the given path.
     */
    public function url(string $path): string;

    /**
     * Determine if temporary URLs can be generated.
     */
    public function providesTemporaryUrls(): bool;

    /**
     * Determine if temporary upload URLs can be generated.
     */
    public function providesTemporaryUploadUrls(): bool;

    /**
     * Get a temporary URL for the file at the given path.
     *
     * @param array<string, mixed> $options
     */
    public function temporaryUrl(string $path, DateTimeInterface $expiration, array $options = []): string;

    /**
     * Get a temporary upload URL for the file at the given path.
     *
     * @param array<string, mixed> $options
     * @return array{url: string, headers: array<string, mixed>}
     */
    public function temporaryUploadUrl(string $path, DateTimeInterface $expiration, array $options = []): array;
}
