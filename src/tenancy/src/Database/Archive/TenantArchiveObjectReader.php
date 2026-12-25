<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Closure;
use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use JsonException;
use RuntimeException;

use function count;
use function feof;
use function fgets;
use function fread;
use function fseek;
use function fwrite;
use function hash_equals;
use function hash_final;
use function hash_init;
use function hash_update;
use function is_array;
use function is_int;
use function is_resource;
use function iterator_to_array;
use function json_decode;
use function max;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;
use function substr_count;

class TenantArchiveObjectReader
{
    /**
     * Read and verify one archive object through a local spool.
     *
     * @param Closure(TenantArchiveObjectHeader, resource): mixed $callback
     */
    public function read(
        Filesystem $disk,
        string $path,
        TenantArchiveObject $object,
        string $operationUuid,
        string $groupIdentity,
        Closure $callback,
        ?TenantArchiveObjectHeader $previous = null,
    ): mixed {
        $remote = $disk->readStream($path);

        if (! is_resource($remote)) {
            throw TenantImportException::invalidArchive(
                "archive object [{$path}] could not be read",
            );
        }

        $local = fopen('php://temp', 'w+b');

        if (! is_resource($local)) {
            fclose($remote);

            throw new RuntimeException(
                'Unable to create the tenant archive object spool.',
            );
        }

        try {
            try {
                $headerLine = $this->readExactly(
                    $remote,
                    TenantArchiveObjectHeader::BYTE_LENGTH,
                    $path,
                );
                $this->writeAll($local, $headerLine);

                $header = $this->decodeHeader(
                    object: $object,
                    operationUuid: $operationUuid,
                    groupIdentity: $groupIdentity,
                    header: $headerLine,
                );
                $this->ensureObjectIdentityMatches($header, $object, $previous);

                $hash = hash_init('xxh128');
                $rowCount = 0;
                $objectBytes = TenantArchiveObjectHeader::BYTE_LENGTH;
                $lastByte = null;

                while (! feof($remote)) {
                    $chunk = fread($remote, 8192);

                    if ($chunk === false) {
                        throw TenantImportException::invalidArchive(
                            "archive object [{$path}] could not be read completely",
                        );
                    }

                    if ($chunk === '') {
                        if (feof($remote)) {
                            break;
                        }

                        throw TenantImportException::invalidArchive(
                            "archive object [{$path}] stopped before end-of-file",
                        );
                    }

                    $this->writeAll($local, $chunk);
                    hash_update($hash, $chunk);
                    $objectBytes += strlen($chunk);
                    $rowCount += substr_count($chunk, "\n");
                    $lastByte = $chunk[strlen($chunk) - 1];
                }

                if ($lastByte !== "\n") {
                    throw TenantImportException::invalidArchive(
                        "archive object [{$path}] has an incomplete final row",
                    );
                }

                $header->ensureBodyMatches($rowCount, hash_final($hash), $objectBytes);
            } finally {
                fclose($remote);
            }

            if (fseek($local, TenantArchiveObjectHeader::BYTE_LENGTH) !== 0) {
                throw new RuntimeException(
                    'Unable to rewind the tenant archive object spool.',
                );
            }

            return $callback($header, $local);
        } finally {
            fclose($local);
        }
    }

    /**
     * Read and verify one archive-object header.
     */
    public function readHeader(
        Filesystem $disk,
        string $path,
        TenantArchiveObject $object,
        string $operationUuid,
        string $groupIdentity,
    ): TenantArchiveObjectHeader {
        $remote = $disk->readStream($path);

        if (! is_resource($remote)) {
            throw TenantImportException::invalidArchive(
                "archive object [{$path}] could not be read",
            );
        }

        try {
            $header = $this->decodeHeader(
                object: $object,
                operationUuid: $operationUuid,
                groupIdentity: $groupIdentity,
                header: $this->readExactly(
                    $remote,
                    TenantArchiveObjectHeader::BYTE_LENGTH,
                    $path,
                ),
            );
            $this->ensureObjectIdentityMatches($header, $object, null);

            return $header;
        } finally {
            fclose($remote);
        }
    }

    /**
     * Yield strict NDJSON rows from a verified archive-object body.
     *
     * @param resource $stream
     * @return iterable<array<string, mixed>>
     */
    public function rows(mixed $stream, string $path): iterable
    {
        while (($line = fgets($stream)) !== false) {
            if (
                $line === "\n"
                || ! str_ends_with($line, "\n")
                || str_ends_with($line, "\r\n")
            ) {
                throw TenantImportException::invalidArchive(
                    "archive object [{$path}] contains an invalid NDJSON row",
                );
            }

            $json = substr($line, 0, -1);

            try {
                $row = json_decode(
                    $json,
                    true,
                    512,
                    JSON_THROW_ON_ERROR,
                );
            } catch (JsonException) {
                throw TenantImportException::invalidArchive(
                    "archive object [{$path}] contains malformed NDJSON",
                );
            }

            if (
                ! str_starts_with($json, '{')
                || ! str_ends_with($json, '}')
                || ! is_array($row)
            ) {
                throw TenantImportException::invalidArchive(
                    "archive object [{$path}] rows must be JSON objects",
                );
            }

            yield $row;
        }

        if (! feof($stream)) {
            throw TenantImportException::invalidArchive(
                "archive object [{$path}] could not be decoded completely",
            );
        }
    }

    /**
     * Validate all file descriptors against the object before its rows are applied.
     *
     * @param resource $stream
     * @return iterable<TenantArchiveRecord>
     */
    public function records(mixed $stream, string $path, TenantArchiveObjectHeader $header): iterable
    {
        $bytes = $header->fileBytes;
        $count = $header->fileCount;
        foreach ($this->rows($stream, $path) as $line) {
            $record = TenantArchiveRecord::fromArray($line);
            $bytes -= $record->fileBytes();
            $count -= count($record->files);
            if ($bytes < 0 || $count < 0) {
                throw TenantImportException::invalidArchive("archive object [{$path}] exceeds its declared file totals");
            }

            yield $record;
        }

        if ($bytes !== 0 || $count !== 0) {
            throw TenantImportException::invalidArchive("archive object [{$path}] does not match its declared file totals");
        }
    }

    /**
     * Decode the single descriptor at a dataset position, including on export resume.
     *
     * @param resource $stream
     */
    public function datasetRecord(mixed $stream, string $path, TenantArchiveObjectHeader $header): TenantArchiveRecord
    {
        if ($header->rowCount !== 1 || $header->fileCount !== 1
            || $header->cumulativeRowCount !== $header->sequence || $header->cumulativeFileCount !== $header->sequence) {
            throw TenantImportException::invalidArchive("expected one file and one row at each dataset position in [{$path}]");
        }

        [$record] = iterator_to_array($this->records($stream, $path, $header), false);
        $row = $record->row;
        $largest = $row['largest_file_bytes'] ?? null;
        if (count($row) !== 3 || ! TenantArchiveDatasetChunk::isMap($row['cursor'] ?? null) || $row['cursor'] === []
            || ! TenantArchiveDatasetChunk::isMap($row['metadata'] ?? null) || ! is_int($largest)
            || $largest < $header->fileBytes || $largest > $header->cumulativeFileBytes
            || ($header->sequence === 1 && $largest !== $header->fileBytes)) {
            throw TenantImportException::invalidArchive("invalid dataset descriptor in [{$path}]");
        }

        return $record;
    }

    /**
     * Decode a header against its expected archive identity.
     */
    protected function decodeHeader(
        TenantArchiveObject $object,
        string $operationUuid,
        string $groupIdentity,
        string $header,
    ): TenantArchiveObjectHeader {
        return TenantArchiveObjectHeader::decode(
            $object->group,
            $operationUuid,
            $groupIdentity,
            $header,
        );
    }

    /**
     * Ensure the header agrees with its object path and predecessor.
     */
    protected function ensureObjectIdentityMatches(
        TenantArchiveObjectHeader $header,
        TenantArchiveObject $object,
        ?TenantArchiveObjectHeader $previous,
    ): void {
        if (
            $header->sequence !== $object->sequence
            || (
                $previous !== null
                && (
                    $previous->group !== $header->group
                    || ! hash_equals(
                        $previous->operationUuid,
                        $header->operationUuid,
                    )
                    || ! hash_equals(
                        $previous->groupIdentity,
                        $header->groupIdentity,
                    )
                    || $previous->sequence === PHP_INT_MAX
                    || $previous->sequence + 1 !== $header->sequence
                    || $header->largestRowBytes < $previous->largestRowBytes
                    || $header->largestRowBytes > max($previous->largestRowBytes, $header->rowBytes)
                    || $header->cumulativeFileCount - $header->fileCount !== $previous->cumulativeFileCount
                    || $header->cumulativeFileBytes - $header->fileBytes !== $previous->cumulativeFileBytes
                    || $previous->cumulativeRowCount
                        > PHP_INT_MAX - $header->rowCount
                    || $previous->cumulativeRowCount + $header->rowCount
                        !== $header->cumulativeRowCount
                )
            )
        ) {
            throw TenantImportException::invalidArchive(
                "archive object [{$object->path}] does not continue its declared sequence",
            );
        }
    }

    /**
     * Read exactly the requested number of bytes.
     *
     * @param resource $stream
     */
    protected function readExactly(
        mixed $stream,
        int $length,
        string $path,
    ): string {
        $contents = '';

        while (strlen($contents) < $length && ! feof($stream)) {
            // @phpstan-ignore argument.type (the loop only runs while bytes remain)
            $chunk = fread($stream, $length - strlen($contents));

            if ($chunk === false) {
                throw TenantImportException::invalidArchive(
                    "archive object [{$path}] could not be read completely",
                );
            }

            $contents .= $chunk;
        }

        if (strlen($contents) !== $length) {
            throw TenantImportException::invalidArchive(
                "archive object [{$path}] has an incomplete header",
            );
        }

        return $contents;
    }

    /**
     * Write every byte to a local stream.
     *
     * @param resource $stream
     */
    protected function writeAll(mixed $stream, string $contents): void
    {
        $offset = 0;
        $length = strlen($contents);

        while ($offset < $length) {
            $written = fwrite($stream, substr($contents, $offset));

            if ($written === false || $written === 0) {
                throw new RuntimeException(
                    'Unable to write the tenant archive object spool.',
                );
            }

            $offset += $written;
        }
    }
}
