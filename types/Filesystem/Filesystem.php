<?php

declare(strict_types=1);

namespace Hypervel\Types\Filesystem;

use Aws\S3\S3Client;
use DateTimeInterface;
use Hypervel\Contracts\Filesystem\Cloud;
use Hypervel\Contracts\Filesystem\Factory;
use Hypervel\Contracts\Filesystem\Filesystem as FilesystemContract;
use Hypervel\Filesystem\ClientPooledFilesystem;
use Hypervel\Filesystem\Contracts\FlysystemFilesystem;
use Hypervel\Filesystem\FilesystemAdapter;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;

use function PHPStan\Testing\assertType;

/**
 * Verify borrow-scoped callbacks accept the disk's specific client, adapter and driver types.
 */
function borrowedAccess(ClientPooledFilesystem $pooled, FilesystemAdapter $disk): void
{
    assertType('Aws\Result', $pooled->withClient(fn (S3Client $client) => $client->listBuckets()));
    $pooled->withClient(fn ($client) => assertType('mixed', $client));

    foreach ([$pooled, $disk] as $filesystem) {
        assertType('bool', $filesystem->withAdapter(fn ($adapter) => $adapter->fileExists('file.txt')));
        assertType(AwsS3V3Adapter::class, $filesystem->withAdapter(fn (AwsS3V3Adapter $adapter) => $adapter));
        assertType('bool', $filesystem->withDriver(fn ($driver) => $driver->fileExists('file.txt')));
        assertType('string', $filesystem->withDriver(fn (Filesystem $driver) => $driver->publicUrl('file.txt')));
    }
}

/**
 * Verify PHPDoc-defined shapes and generics on Filesystem contracts.
 */
function filesystemContracts(
    Factory $factory,
    FilesystemContract $filesystem,
    Cloud $cloud,
    FlysystemFilesystem $flysystem,
    DateTimeInterface $expiration,
): void {
    $factory->build(['driver' => 'local', 'root' => '/tmp']);

    assertType('array<mixed>|bool|float|int|string|null', $filesystem->json('data.json'));
    $filesystem->copyToDisk('s3', 'a.txt', 'b.txt', ['visibility' => 'public']);
    assertType('array<string>', $filesystem->files());
    assertType('array<string>', $filesystem->directories());

    assertType('array{url: string, headers: array<string, mixed>}', $cloud->temporaryUploadUrl('file.txt', $expiration));

    assertType('bool', $flysystem->withDriver(fn (FilesystemOperator $driver): bool => $driver->fileExists('file.txt')));
    assertType('array<string, mixed>', $flysystem->getConfig());
}
