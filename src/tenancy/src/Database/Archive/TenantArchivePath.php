<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Hypervel\Tenancy\Exceptions\TenantDataOperationException;

use function array_key_last;
use function explode;
use function implode;
use function preg_match;
use function rawurlencode;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;

final readonly class TenantArchivePath
{
    /**
     * Create a validated archive path.
     */
    private function __construct(public string $prefix)
    {
    }

    /**
     * Create an archive path from a caller-supplied prefix.
     */
    public static function from(string $path): self
    {
        $normalized = str_replace('\\', '/', $path);

        if (
            $normalized === ''
            || str_starts_with($normalized, '/')
            || preg_match('/^[a-z]:\//i', $normalized) === 1
            || str_contains($normalized, '://')
        ) {
            throw TenantDataOperationException::invalidArchivePath(
                $path,
            );
        }

        $segments = [];

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '') {
                continue;
            }

            if ($segment === '.' || $segment === '..') {
                throw TenantDataOperationException::invalidArchivePath(
                    $path,
                );
            }

            $segments[] = $segment;
        }

        if (
            $segments === []
            || $segments[array_key_last($segments)] === 'manifest.json'
        ) {
            throw TenantDataOperationException::invalidArchivePath(
                $path,
            );
        }

        return new self(implode('/', $segments));
    }

    /**
     * Return the committed manifest path.
     */
    public function manifest(): string
    {
        return "{$this->prefix}/manifest.json";
    }

    /**
     * Return the operation's temporary sibling prefix.
     */
    public function temporaryPrefix(string $operationUuid): string
    {
        return "{$this->prefix}.tenancy-tmp/{$operationUuid}";
    }

    /**
     * Address an attachment independently of the source disk and import operation.
     *
     * @param array<string, mixed> $portableKey
     */
    public function file(string $exportUuid, string $group, array $portableKey, string $name): string
    {
        return "{$this->prefix}/files/{$exportUuid}/" . TenantArchiveIdentity::file($group, $portableKey, $name);
    }

    /**
     * Return the dataset path relative to the archive prefix.
     */
    public static function dataset(string $exportUuid, string $key, int $sequence): string
    {
        return sprintf('datasets/%s/p-%s/%019d', $exportUuid, rawurlencode($key), $sequence);
    }

    /**
     * Return a final archive-object path.
     */
    public function finalObject(string $path): string
    {
        return "{$this->prefix}/{$path}";
    }

    /**
     * Return a temporary archive-object path.
     */
    public function temporaryObject(
        string $operationUuid,
        string $path,
    ): string {
        return "{$this->temporaryPrefix($operationUuid)}/{$path}";
    }
}
