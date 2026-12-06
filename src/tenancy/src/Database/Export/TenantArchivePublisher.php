<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Export;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Filesystem\ClientPooledFilesystem;
use Hypervel\Filesystem\FilesystemAdapter;
use Hypervel\Filesystem\FilesystemPoolProxy;
use Hypervel\Tenancy\Database\Archive\TenantArchiveManifest;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObject;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectHeader;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectReader;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectSet;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\Archive\TenantArchiveTailFinder;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Events\TenantExported;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use League\Flysystem\FilesystemOperator;
use RuntimeException;
use Throwable;

use function array_fill_keys;
use function array_keys;
use function in_array;
use function str_starts_with;
use function strlen;
use function strpos;
use function strrpos;
use function substr;

class TenantArchivePublisher
{
    private const array PACKAGE_ROOTS = [
        'tables',
        'global-references',
        'global-morphs',
    ];

    /**
     * Create the tenant archive publisher.
     */
    public function __construct(
        protected Repository $config,
        protected DataOperationPreflight $preflight,
        protected TenantArchiveObjectReader $reader,
        protected TenantArchiveTailFinder $tails,
        protected Dispatcher $events,
        protected ExceptionHandler $exceptions,
    ) {
    }

    /**
     * Refuse a prefix that already contains a committed archive.
     */
    public function ensurePathIsAvailable(
        Filesystem $disk,
        string $diskName,
        TenantArchivePath $path,
    ): void {
        $manifest = $this->readCommittedManifest(
            $disk,
            $diskName,
            $path,
        );

        if ($manifest !== null) {
            throw TenantDataOperationException::archivePathOccupied(
                $diskName,
                $path->prefix,
                $manifest->operationUuid,
            );
        }
    }

    /**
     * Return this operation's committed manifest, if it exists.
     */
    public function completedManifest(
        string $tenantKey,
        string $operationUuid,
        string $diskName,
        TenantArchivePath $path,
    ): ?TenantArchiveManifest {
        $disk = $this->preflight->exportDisk($diskName);
        $manifest = $this->readCommittedManifest(
            $disk,
            $diskName,
            $path,
        );

        if (
            $manifest === null
            || $manifest->tenantKey !== $tenantKey
            || $manifest->operationUuid !== $operationUuid
        ) {
            return null;
        }

        return $manifest;
    }

    /**
     * Publish one bounded set of final archive objects.
     */
    public function publish(
        FilesystemAdapter|ClientPooledFilesystem|FilesystemPoolProxy $disk,
        string $diskName,
        TenantArchivePath $path,
        TenantArchiveManifest $manifest,
    ): ExportDeliveryResult {
        $remainingObjects = $this->config->integer(
            'tenancy.data_operations.chunks_per_delivery',
        );

        foreach ($manifest->expectedGroups() as $group => $expected) {
            if (! $this->publishGroup(
                $disk,
                $diskName,
                $path,
                $manifest->operationUuid,
                $group,
                $expected['identity'],
                $expected['object_count'],
                $remainingObjects,
            )) {
                return new ExportDeliveryResult(false, $manifest);
            }
        }

        $this->ensureFinalPrefixIsComplete(
            $disk,
            $diskName,
            $path,
            $manifest,
        );
        $existing = $this->readCommittedManifest(
            $disk,
            $diskName,
            $path,
        );

        if ($existing !== null) {
            if ($existing->toJson() !== $manifest->toJson()) {
                throw TenantDataOperationException::archivePathOccupied(
                    $diskName,
                    $path->prefix,
                    $existing->operationUuid,
                );
            }

            return new ExportDeliveryResult(true, $existing);
        }

        if ($disk->put($path->manifest(), $manifest->toJson()) === false) {
            throw new RuntimeException(
                "Unable to publish tenant archive manifest [{$path->manifest()}] on disk [{$diskName}].",
            );
        }

        $published = $this->readCommittedManifest(
            $disk,
            $diskName,
            $path,
        );

        if (
            $published === null
            || $published->toJson() !== $manifest->toJson()
        ) {
            throw TenantDataOperationException::incompleteArchiveAtPath(
                $diskName,
                $path->prefix,
                'manifest',
                'the published manifest did not read back exactly',
            );
        }

        if ($this->events->hasListeners(TenantExported::class)) {
            try {
                $this->events->dispatch(new TenantExported($published));
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    throw $throwable;
                }

                $this->exceptions->report($throwable);
            }
        }

        return new ExportDeliveryResult(true, $published);
    }

    /**
     * Read and validate a committed manifest at the final prefix.
     */
    public function readCommittedManifest(
        Filesystem $disk,
        string $diskName,
        TenantArchivePath $path,
    ): ?TenantArchiveManifest {
        if (! $disk->exists($path->manifest())) {
            return null;
        }

        try {
            $json = $disk->get($path->manifest());

            if ($json === null) {
                throw TenantImportException::invalidArchive(
                    'manifest.json could not be read',
                );
            }

            return TenantArchiveManifest::fromJson($json);
        } catch (Throwable $throwable) {
            if (Coroutine::causedByCancellation($throwable)) {
                throw $throwable;
            }

            throw TenantDataOperationException::invalidArchiveManifestAtPath(
                $diskName,
                $path->prefix,
                $throwable,
            );
        }
    }

    /**
     * Remove this operation's temporary archive prefix best-effort.
     */
    public function cleanup(
        string $operationUuid,
        string $diskName,
        TenantArchivePath $path,
    ): void {
        try {
            $disk = $this->preflight->exportDisk($diskName);

            if (! $disk->deleteDirectory(
                $path->temporaryPrefix($operationUuid),
            )) {
                throw new RuntimeException(
                    "Unable to remove temporary tenant archive prefix [{$path->temporaryPrefix($operationUuid)}] on disk [{$diskName}].",
                );
            }
        } catch (Throwable $throwable) {
            if (Coroutine::causedByCancellation($throwable)) {
                throw $throwable;
            }

            $this->exceptions->report($throwable);
        }
    }

    /**
     * Publish or reuse one group's final objects.
     */
    protected function publishGroup(
        Filesystem $disk,
        string $diskName,
        TenantArchivePath $path,
        string $operationUuid,
        string $group,
        string $groupIdentity,
        int $expectedObjects,
        int &$remainingObjects,
    ): bool {
        $tail = $this->tails->find($disk, $path->prefix, $group);

        if ($tail > $expectedObjects) {
            throw TenantDataOperationException::incompleteArchiveAtPath(
                $diskName,
                $path->prefix,
                $group,
                "found trailing sequence [{$tail}] beyond expected object count [{$expectedObjects}]",
            );
        }

        $previous = null;
        $sequence = 1;

        if ($tail > 0) {
            $object = TenantArchiveObject::create($group, $tail);
            $finalPath = $path->finalObject($object->path);

            try {
                $previous = $this->verifyObject(
                    $disk,
                    $finalPath,
                    $object,
                    $operationUuid,
                    $groupIdentity,
                    null,
                );
            } catch (TenantImportException) {
                try {
                    $this->reader->readHeader(
                        $disk,
                        $finalPath,
                        $object,
                        $operationUuid,
                        $groupIdentity,
                    );
                } catch (TenantImportException $exception) {
                    throw TenantDataOperationException::incompleteArchiveAtPath(
                        $diskName,
                        $path->prefix,
                        $group,
                        "object [{$tail}] has a foreign, malformed, or incomplete header",
                        $exception,
                    );
                }

                $previous = $this->copyTemporaryObject(
                    $disk,
                    $diskName,
                    $path,
                    $operationUuid,
                    $group,
                    $groupIdentity,
                    $object,
                    null,
                );

                if (--$remainingObjects === 0) {
                    return false;
                }
            }

            $sequence = $tail + 1;
        }

        for (; $sequence <= $expectedObjects; ++$sequence) {
            $object = TenantArchiveObject::create($group, $sequence);
            $finalPath = $path->finalObject($object->path);

            if ($disk->exists($finalPath)) {
                try {
                    $previous = $this->verifyObject(
                        $disk,
                        $finalPath,
                        $object,
                        $operationUuid,
                        $groupIdentity,
                        $previous,
                    );

                    continue;
                } catch (TenantImportException) {
                    try {
                        $this->reader->readHeader(
                            $disk,
                            $finalPath,
                            $object,
                            $operationUuid,
                            $groupIdentity,
                        );
                    } catch (TenantImportException $exception) {
                        throw TenantDataOperationException::incompleteArchiveAtPath(
                            $diskName,
                            $path->prefix,
                            $group,
                            "object [{$sequence}] has a foreign, malformed, or incomplete header",
                            $exception,
                        );
                    }
                }
            }

            $previous = $this->copyTemporaryObject(
                $disk,
                $diskName,
                $path,
                $operationUuid,
                $group,
                $groupIdentity,
                $object,
                $previous,
            );

            if (--$remainingObjects === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Copy and verify one temporary object at its final path.
     */
    protected function copyTemporaryObject(
        Filesystem $disk,
        string $diskName,
        TenantArchivePath $path,
        string $operationUuid,
        string $group,
        string $groupIdentity,
        TenantArchiveObject $object,
        ?TenantArchiveObjectHeader $previous,
    ): TenantArchiveObjectHeader {
        $temporaryPath = $path->temporaryObject(
            $operationUuid,
            $object->path,
        );
        $temporary = $this->verifyObject(
            $disk,
            $temporaryPath,
            $object,
            $operationUuid,
            $groupIdentity,
            $previous,
        );
        $finalPath = $path->finalObject($object->path);

        if (! $disk->copy($temporaryPath, $finalPath)) {
            throw new RuntimeException(
                "Unable to copy tenant archive object [{$temporaryPath}] to [{$finalPath}].",
            );
        }

        $final = $this->verifyObject(
            $disk,
            $finalPath,
            $object,
            $operationUuid,
            $groupIdentity,
            $previous,
        );

        if ($final->encode() !== $temporary->encode()) {
            throw TenantDataOperationException::incompleteArchiveAtPath(
                $diskName,
                $path->prefix,
                $group,
                "object [{$object->sequence}] changed while it was copied",
            );
        }

        return $final;
    }

    /**
     * Verify one archive object without retaining its body.
     */
    protected function verifyObject(
        Filesystem $disk,
        string $path,
        TenantArchiveObject $object,
        string $operationUuid,
        string $groupIdentity,
        ?TenantArchiveObjectHeader $previous,
    ): TenantArchiveObjectHeader {
        return $this->reader->read(
            $disk,
            $path,
            $object,
            $operationUuid,
            $groupIdentity,
            static fn (
                TenantArchiveObjectHeader $header,
            ): TenantArchiveObjectHeader => $header,
            $previous,
        );
    }

    /**
     * Ensure the final prefix contains every expected object exactly once.
     *
     * The listing is consumed inside the driver callback, since a pooled
     * disk's borrow ends when the callback returns.
     */
    protected function ensureFinalPrefixIsComplete(
        FilesystemAdapter|ClientPooledFilesystem|FilesystemPoolProxy $disk,
        string $diskName,
        TenantArchivePath $path,
        TenantArchiveManifest $manifest,
    ): void {
        $expected = $manifest->expectedGroups();
        $sets = $disk->withDriver(fn (FilesystemOperator $driver): array => TenantArchiveObjectSet::inspectGroups(
            array_keys($expected),
            $this->finalObjectPaths(
                $driver,
                $diskName,
                $path,
                array_fill_keys(array_keys($expected), true),
            ),
        ));

        foreach ($expected as $group => $facts) {
            try {
                $sets[$group]->ensureSequenceIsComplete(
                    $group,
                    $facts['object_count'],
                );
            } catch (TenantImportException) {
                throw TenantDataOperationException::incompleteArchiveAtPath(
                    $diskName,
                    $path->prefix,
                    $group,
                    "expected [{$facts['object_count']}] contiguous objects but found [{$sets[$group]->objectCount}] with maximum sequence [{$sets[$group]->maximumSequence}]",
                );
            }
        }
    }

    /**
     * Yield package-owned paths from one final-prefix listing.
     *
     * @param array<string, true> $expected
     * @return iterable<string>
     */
    protected function finalObjectPaths(
        FilesystemOperator $driver,
        string $diskName,
        TenantArchivePath $path,
        array $expected,
    ): iterable {
        $prefix = "{$path->prefix}/";

        foreach (
            $driver->listContents($path->prefix, true) as $attributes
        ) {
            if (
                ! $attributes->isFile()
                || ! str_starts_with($attributes->path(), $prefix)
            ) {
                continue;
            }

            $relative = substr($attributes->path(), strlen($prefix));
            $separator = strpos($relative, '/');
            $root = $separator === false
                ? $relative
                : substr($relative, 0, $separator);

            if (! in_array($root, self::PACKAGE_ROOTS, true)) {
                continue;
            }

            $lastSeparator = strrpos($relative, '/');
            $group = $lastSeparator === false
                ? $relative
                : substr($relative, 0, $lastSeparator);

            if (! isset($expected[$group])) {
                throw TenantDataOperationException::incompleteArchiveAtPath(
                    $diskName,
                    $path->prefix,
                    $group,
                    'the final prefix contains an unexpected package-owned group',
                );
            }

            yield $relative;
        }
    }
}
