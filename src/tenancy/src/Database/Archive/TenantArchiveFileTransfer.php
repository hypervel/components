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
use Hypervel\Tenancy\Exceptions\TenantArchiveFileReadException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\TenancyState;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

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
use function is_string;
use function reset;
use function rewind;
use function stream_get_meta_data;
use function strlen;
use function substr;

/** @internal */
class TenantArchiveFileTransfer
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
            if (! $failure instanceof TenantArchiveFileReadException) {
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

            throw $this->readFailure($file, null, 'could not be measured', $exception);
        }

        return new TenantArchiveFile($file->name, $file->disk, $file->path, $size, $file->checksum, $file->checksumAlgorithm);
    }

    /**
     * Capture a source file before publishing its descriptor.
     */
    public function capture(TenantArchiveFile $file, Filesystem $archive, string $path): TenantArchiveFile
    {
        if ($file->size === null) {
            $file = $this->resolveSize($file);
        }

        return $this->read($file, $this->filesystems->disk($file->disk), null, function (mixed $stream, string $checksum) use ($file, $archive, $path): TenantArchiveFile {
            // @phpstan-ignore argument.type (the size was resolved above)
            $this->upload($archive, $path, $stream, $file->size);

            return new TenantArchiveFile($file->name, $file->disk, $file->path, $file->size, $checksum, $file->checksumAlgorithm);
        });
    }

    /**
     * Finish the source range before borrowing the archive disk's client.
     *
     * @param iterable<string> $contents
     */
    public function captureStream(iterable $contents, Filesystem $archive, string $diskName, TenantArchivePath $archivePath, string $path): TenantArchiveFile
    {
        $stream = $this->openSpool();
        try {
            $hash = hash_init('xxh128');
            $size = 0;
            foreach ($contents as $chunk) {
                if (! is_string($chunk) || strlen($chunk) > PHP_INT_MAX - $size) {
                    throw new UnexpectedValueException('A tenant dataset must yield byte strings within the supported size.');
                }
                $size += strlen($chunk);
                hash_update($hash, $chunk);
                $this->writeChunk($stream, $chunk);
            }
            unset($chunk);

            if (! rewind($stream)) {
                throw new RuntimeException('Unable to rewind the tenant file spool.');
            }
            $file = new TenantArchiveFile('dataset', $diskName, $path, $size, hash_final($hash));
            $this->upload($archive, $archivePath->finalObject($path), $stream, $size);

            return $file;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Verify that the complete payload reached the archive.
     *
     * @param resource $stream
     */
    private function upload(Filesystem $archive, string $path, mixed $stream, int $size): void
    {
        ConnectionResolver::releaseIdleConnections();
        if (! $archive->writeStream($path, $stream) || $archive->size($path) !== $size) {
            throw new RuntimeException("Unable to store tenant archive file [{$path}] completely.");
        }
    }

    /**
     * Open a seekable spool that spills to disk.
     *
     * @return resource
     */
    private function openSpool(): mixed
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Unable to open the tenant file spool.');
        }

        return $stream;
    }

    /**
     * Write the whole chunk, including any remainder after a partial write.
     *
     * @param resource $stream
     */
    private function writeChunk(mixed $stream, string $chunk): void
    {
        $length = strlen($chunk);
        for ($offset = 0; $offset < $length; $offset += $written) {
            $written = fwrite($stream, substr($chunk, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Unable to write the tenant file spool.');
            }
        }
    }

    /**
     * Verify a complete file before handing its rewound stream to the consumer.
     *
     * @template TResult
     * @param Closure(resource, string): TResult $consume
     * @return TResult
     */
    public function read(TenantArchiveFile $file, Filesystem $disk, ?string $archivePath, Closure $consume): mixed
    {
        ConnectionResolver::releaseIdleConnections();
        $source = $spool = null;
        try {
            try {
                $source = $disk->readStream($archivePath ?? $file->path);
                if (! is_resource($source)) {
                    throw $this->readFailure($file, $archivePath, 'could not be read');
                }

                $metadata = stream_get_meta_data($source);
                $buffered = $metadata['seekable'] && in_array($metadata['stream_type'], ['TEMP', 'MEMORY'], true);
                if (! $buffered) {
                    $spool = $this->openSpool();
                }

                $hash = hash_init($file->checksumAlgorithm);
                $size = 0;
                while (! feof($source)) {
                    $chunk = fread($source, 65536);
                    if ($chunk === false || ($chunk === '' && ! feof($source))) {
                        throw $this->readFailure($file, $archivePath, 'could not be read completely');
                    }
                    $length = strlen($chunk);
                    if ($length > $file->size - $size) {
                        throw $this->readFailure($file, $archivePath, 'exceeds its declared size');
                    }

                    $size += $length;
                    hash_update($hash, $chunk);
                    if ($spool !== null) {
                        $this->writeChunk($spool, $chunk);
                    }
                }
            } catch (UnableToReadFile|UnableToCheckExistence $exception) {
                if (Coroutine::causedByCancellation($exception)) {
                    throw $exception;
                }

                throw $this->readFailure($file, $archivePath, 'could not be read', $exception);
            }

            $checksum = hash_final($hash);
            if ($size !== $file->size || ($file->checksum !== null && ! hash_equals($file->checksum, $checksum))) {
                throw $this->readFailure($file, $archivePath, 'does not match its declared size or checksum');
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

    /**
     * Distinguish a stale source reference from a broken archived copy.
     */
    private function readFailure(
        TenantArchiveFile $file,
        ?string $archivePath,
        string $reason,
        ?Throwable $previous = null,
    ): TenantArchiveFileReadException|TenantImportException {
        $source = "on disk [{$file->disk}] at [{$file->path}]";
        if ($archivePath === null) {
            return new TenantArchiveFileReadException("Attachment [{$file->name}] {$source} {$reason}.", previous: $previous);
        }

        return TenantImportException::invalidArchive(
            "archived attachment [{$file->name}] at [{$archivePath}], originally {$source}, {$reason}",
            $previous,
        );
    }
}
