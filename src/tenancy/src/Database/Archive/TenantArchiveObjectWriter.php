<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use RuntimeException;
use UnexpectedValueException;

use function array_is_list;
use function count;
use function fseek;
use function ftell;
use function fwrite;
use function hash_final;
use function hash_init;
use function hash_update;
use function is_array;
use function is_resource;
use function json_encode;
use function ksort;
use function max;
use function str_repeat;
use function strlen;
use function substr;

class TenantArchiveObjectWriter
{
    /**
     * Create a tenant archive object writer.
     */
    public function __construct(
        protected TenantArchiveObjectReader $reader,
    ) {
    }

    /**
     * Write and verify one deterministic archive object.
     *
     * @param iterable<array<string, mixed>|TenantArchiveRecord> $rows
     */
    public function write(
        Filesystem $disk,
        string $path,
        TenantArchiveObject $object,
        string $operationUuid,
        string $groupIdentity,
        iterable $rows,
        ?TenantArchiveObjectHeader $previous = null,
    ): TenantArchiveObjectHeader {
        $stream = fopen('php://temp', 'w+b');

        if (! is_resource($stream)) {
            throw new RuntimeException(
                'Unable to create the tenant archive object buffer.',
            );
        }

        try {
            $this->writeAll(
                $stream,
                str_repeat(' ', TenantArchiveObjectHeader::BYTE_LENGTH),
            );

            $hash = hash_init('xxh128');
            $rowCount = 0;
            $rowBytes = 0;
            $largestRowBytes = 0;
            $fileCount = 0;
            $fileBytes = 0;

            foreach ($rows as $row) {
                if ($row instanceof TenantArchiveRecord) {
                    $size = TenantArchiveRowCodec::rowBytes($row->row);
                    $bytes = $row->fileBytes();
                    if ($bytes > PHP_INT_MAX - $fileBytes) {
                        throw new UnexpectedValueException('Tenant archive file sizes exceed the supported integer range.');
                    }
                    $fileBytes += $bytes;
                    $fileCount += count($row->files);
                } elseif (is_array($row) && ! array_is_list($row)) {
                    ksort($row, SORT_STRING);
                    $size = TenantArchiveRowCodec::rowBytes($row);
                } else {
                    throw new UnexpectedValueException(
                        'Tenant archive rows must be associative arrays.',
                    );
                }

                $rowBytes += $size;
                $largestRowBytes = max($largestRowBytes, $size);

                $line = json_encode(
                    $row,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
                ) . "\n";

                $this->writeAll($stream, $line);
                hash_update($hash, $line);
                unset($line);
                ++$rowCount;
            }

            $objectBytes = ftell($stream);
            if ($objectBytes === false) {
                throw new RuntimeException('Unable to measure the tenant archive object buffer.');
            }

            $header = TenantArchiveObjectHeader::create(
                group: $object->group,
                operationUuid: $operationUuid,
                groupIdentity: $groupIdentity,
                sequence: $object->sequence,
                rowCount: $rowCount,
                bodyChecksum: hash_final($hash),
                objectBytes: $objectBytes,
                rowBytes: $rowBytes,
                largestRowBytes: $largestRowBytes,
                previous: $previous,
                fileBytes: $fileBytes,
                fileCount: $fileCount,
            );

            if (fseek($stream, 0) !== 0) {
                throw new RuntimeException(
                    'Unable to rewind the tenant archive object buffer.',
                );
            }

            $this->writeAll($stream, $header->encode());

            if (fseek($stream, 0) !== 0) {
                throw new RuntimeException(
                    'Unable to rewind the tenant archive object buffer.',
                );
            }

            if (! $disk->writeStream($path, $stream)) {
                throw new RuntimeException(
                    "Unable to write tenant archive object [{$path}].",
                );
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $verified = $this->reader->read(
            $disk,
            $path,
            $object,
            $operationUuid,
            $groupIdentity,
            static fn (
                TenantArchiveObjectHeader $verified,
            ): TenantArchiveObjectHeader => $verified,
            $previous,
        );

        if ($verified->encode() !== $header->encode()) {
            throw TenantImportException::invalidArchive(
                "archive object [{$path}] changed after it was written",
            );
        }

        return $verified;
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
                    'Unable to write the tenant archive object buffer.',
                );
            }

            $offset += $written;
        }
    }
}
