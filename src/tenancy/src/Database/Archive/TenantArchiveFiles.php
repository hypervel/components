<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Filesystem\Factory;
use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Parallel;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Tenancy\Exceptions\TenantArchiveSourceException;
use Hypervel\Tenancy\TenancyState;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use RuntimeException;

use function array_values;
use function feof;
use function fread;
use function fwrite;
use function hash_equals;
use function hash_final;
use function hash_init;
use function hash_update;
use function in_array;
use function is_resource;
use function reset;
use function rewind;
use function stream_get_meta_data;
use function strlen;
use function substr;

/** @internal */
class TenantArchiveFiles
{
    /**
     * Create the archive file transfer service.
     */
    public function __construct(protected Factory $filesystems, protected Repository $config)
    {
    }

    /**
     * Run transfers in tenant scope and return results in declaration order.
     *
     * @template TResult
     * @param list<Closure(): TResult> $operations
     * @return list<TResult>
     */
    public function transfer(array $operations): array
    {
        if ($operations === []) {
            return [];
        }

        $parallel = new Parallel($this->config->integer('tenancy.data_operations.file_concurrency'), [TenancyState::CONTEXT_KEY]);
        foreach ($operations as $operation) {
            $parallel->add($operation);
        }

        ConnectionResolver::releaseIdleConnections();
        $results = $parallel->wait(false);
        $failures = $parallel->getThrowables();
        foreach ($failures as $failure) {
            // A stale source must never hide an archive write failure or a canceled child.
            if (! $failure instanceof TenantArchiveSourceException) {
                throw $failure;
            }
        }
        if ($failures !== []) {
            throw reset($failures);
        }

        return array_values($results);
    }

    /**
     * Fetch only missing metadata, preserving the declaration order within each row.
     *
     * @param list<TenantArchiveRecord> $records
     * @return list<TenantArchiveRecord>
     */
    public function resolveSizes(array $records): array
    {
        $operations = [];
        foreach ($records as $record) {
            foreach ($record->files as $file) {
                if ($file->size === null) {
                    $operations[] = fn (): TenantArchiveFile => $this->resolveSize($file);
                }
            }
        }
        if ($operations === []) {
            return $records;
        }

        $sizes = $this->transfer($operations);
        $offset = 0;
        foreach ($records as $index => $record) {
            $files = $record->files;
            foreach ($files as $position => $file) {
                if ($file->size === null) {
                    $files[$position] = $sizes[$offset++];
                }
            }
            if ($files !== $record->files) {
                $records[$index] = new TenantArchiveRecord($record->row, $files);
            }
        }

        return $records;
    }

    /**
     * Resolve the missing size before selecting the next group of files.
     */
    private function resolveSize(TenantArchiveFile $file): TenantArchiveFile
    {
        $disk = $this->filesystems->disk($file->disk);
        ConnectionResolver::releaseIdleConnections();
        try {
            $size = $disk->size($file->path);
        } catch (UnableToRetrieveMetadata|UnableToCheckExistence $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            throw new TenantArchiveSourceException("Unable to measure tenant file [{$file->path}].", previous: $exception);
        }

        return new TenantArchiveFile($file->name, $file->disk, $file->path, $size, $file->checksum, $file->checksumAlgorithm);
    }

    /**
     * Capture a source file before publishing its descriptor.
     */
    public function capture(TenantArchiveFile $file, Filesystem $archive, string $path): TenantArchiveFile
    {
        return $this->read($file, $this->filesystems->disk($file->disk), $file->path, static function (mixed $stream, string $checksum) use ($file, $archive, $path): TenantArchiveFile {
            if (! $archive->writeStream($path, $stream) || $archive->size($path) !== $file->size) {
                throw new RuntimeException("Unable to store tenant archive file [{$path}] completely.");
            }

            return new TenantArchiveFile($file->name, $file->disk, $file->path, $file->size, $checksum, $file->checksumAlgorithm);
        });
    }

    /**
     * Verify a complete file before handing its rewound stream to the consumer.
     *
     * @template TResult
     * @param Closure(resource, string): TResult $consume
     * @return TResult
     */
    public function read(TenantArchiveFile $file, Filesystem $disk, string $path, Closure $consume): mixed
    {
        ConnectionResolver::releaseIdleConnections();
        $source = $spool = null;
        try {
            try {
                $source = $disk->readStream($path);
                if (! is_resource($source)) {
                    throw new TenantArchiveSourceException("Unable to read tenant file [{$path}].");
                }

                $metadata = stream_get_meta_data($source);
                $buffered = $metadata['seekable'] && in_array($metadata['stream_type'], ['TEMP', 'MEMORY'], true);
                if (! $buffered) {
                    $spool = fopen('php://temp', 'w+b');
                    if ($spool === false) {
                        throw new RuntimeException('Unable to open the tenant file spool.');
                    }
                }

                $hash = hash_init($file->checksumAlgorithm);
                $size = 0;
                while (! feof($source)) {
                    $chunk = fread($source, 65536);
                    if ($chunk === false || ($chunk === '' && ! feof($source))) {
                        throw new TenantArchiveSourceException("Incomplete read of tenant file [{$path}].");
                    }
                    $length = strlen($chunk);
                    if ($length > $file->size - $size) {
                        throw new TenantArchiveSourceException("Tenant file [{$path}] exceeds its declared size.");
                    }

                    $size += $length;
                    hash_update($hash, $chunk);
                    if ($spool !== null) {
                        for ($offset = 0; $offset < $length; $offset += $written) {
                            $written = fwrite($spool, substr($chunk, $offset));
                            if ($written === false || $written === 0) {
                                throw new RuntimeException('Unable to write the tenant file spool.');
                            }
                        }
                    }
                }
            } catch (UnableToReadFile|UnableToCheckExistence $exception) {
                if (Coroutine::causedByCancellation($exception)) {
                    throw $exception;
                }

                throw new TenantArchiveSourceException("Unable to read tenant file [{$path}].", previous: $exception);
            }

            $checksum = hash_final($hash);
            if ($size !== $file->size || ($file->checksum !== null && ! hash_equals($file->checksum, $checksum))) {
                throw new TenantArchiveSourceException("Tenant file [{$path}] does not match its declared size or checksum.");
            }

            // Even seekable source streams can own the only client in the destination pool.
            if ($spool !== null) {
                fclose($source);
            }

            $stream = $spool ?? $source;
            if (! rewind($stream)) {
                throw new RuntimeException('Unable to rewind the tenant file spool.');
            }

            return $consume($stream, $checksum);
        } finally {
            try {
                if (is_resource($source)) {
                    fclose($source);
                }
            } finally {
                if (is_resource($spool)) {
                    fclose($spool);
                }
            }
        }
    }
}
