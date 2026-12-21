<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Hypervel\Support\Str;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use JsonException;
use LogicException;

use function array_keys;
use function hash_equals;
use function hash_final;
use function hash_init;
use function hash_update;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function ltrim;
use function max;
use function pack;
use function preg_match;
use function sprintf;
use function str_ends_with;
use function str_repeat;
use function strcmp;
use function strlen;
use function substr;

final readonly class TenantArchiveObjectHeader
{
    public const int FORMAT_VERSION = TenantArchiveManifest::FORMAT_VERSION;

    public const int BYTE_LENGTH = 610;

    private const int INTEGER_WIDTH = 19;

    private const array FIELDS = [
        'format',
        'operation_uuid',
        'group_identity',
        'sequence',
        'row_count',
        'body_xxh128',
        'cumulative_row_count',
        'object_bytes',
        'row_bytes',
        'largest_row_bytes',
        'file_bytes',
        'cumulative_file_bytes',
        'file_count',
        'cumulative_file_count',
        'header_xxh128',
    ];

    /**
     * Create a validated archive-object header.
     */
    private function __construct(
        public string $group,
        public string $operationUuid,
        public string $groupIdentity,
        public int $sequence,
        public int $rowCount,
        public string $bodyChecksum,
        public int $cumulativeRowCount,
        public int $objectBytes,
        public int $rowBytes,
        public int $largestRowBytes,
        public int $fileBytes,
        public int $cumulativeFileBytes,
        public int $fileCount,
        public int $cumulativeFileCount,
        public string $headerChecksum,
    ) {
    }

    /**
     * Create the next archive-object header.
     */
    public static function create(
        string $group,
        string $operationUuid,
        string $groupIdentity,
        int $sequence,
        int $rowCount,
        string $bodyChecksum,
        int $objectBytes,
        int $rowBytes,
        int $largestRowBytes,
        ?self $previous = null,
        int $fileBytes = 0,
        int $fileCount = 0,
    ): self {
        TenantArchiveObject::ensureGroupIsValid($group);
        self::ensureOperationUuidIsValid($operationUuid);
        self::ensureChecksumIsValid($groupIdentity, 'group identity');
        self::ensureChecksumIsValid($bodyChecksum, 'body checksum');

        if (
            $sequence < 1
            || $rowCount < 1
            || $objectBytes <= self::BYTE_LENGTH
            || $largestRowBytes < 0
            || $largestRowBytes > $rowBytes
            || $fileBytes < 0 || $fileCount < 0
            || ($fileCount === 0 && $fileBytes !== 0)
            || $fileBytes > PHP_INT_MAX - $rowBytes
            || ($sequence === 1) !== ($previous === null)
            || (
                $previous !== null
                && (
                    $previous->group !== $group
                    || ! hash_equals(
                        $previous->operationUuid,
                        $operationUuid,
                    )
                    || ! hash_equals(
                        $previous->groupIdentity,
                        $groupIdentity,
                    )
                    || $previous->sequence === PHP_INT_MAX
                    || $previous->sequence + 1 !== $sequence
                    || $previous->cumulativeRowCount > PHP_INT_MAX - $rowCount
                    || $previous->cumulativeFileBytes > PHP_INT_MAX - $fileBytes
                    || $previous->cumulativeFileCount > PHP_INT_MAX - $fileCount
                )
            )
        ) {
            throw TenantImportException::invalidArchive(
                "archive object header facts are invalid for [{$group}]",
            );
        }

        $cumulativeRowCount = ($previous->cumulativeRowCount ?? 0) + $rowCount;
        $cumulativeFileBytes = ($previous->cumulativeFileBytes ?? 0) + $fileBytes;
        $cumulativeFileCount = ($previous->cumulativeFileCount ?? 0) + $fileCount;
        $largestRowBytes = max($largestRowBytes, $previous->largestRowBytes ?? 0);
        $headerChecksum = self::headerChecksum(
            $operationUuid,
            $groupIdentity,
            $sequence,
            $rowCount,
            $bodyChecksum,
            $cumulativeRowCount,
            $objectBytes,
            $rowBytes,
            $largestRowBytes,
            $fileBytes,
            $cumulativeFileBytes,
            $fileCount,
            $cumulativeFileCount,
        );

        return new self(
            group: $group,
            operationUuid: $operationUuid,
            groupIdentity: $groupIdentity,
            sequence: $sequence,
            rowCount: $rowCount,
            bodyChecksum: $bodyChecksum,
            cumulativeRowCount: $cumulativeRowCount,
            objectBytes: $objectBytes,
            rowBytes: $rowBytes,
            largestRowBytes: $largestRowBytes,
            fileBytes: $fileBytes,
            cumulativeFileBytes: $cumulativeFileBytes,
            fileCount: $fileCount,
            cumulativeFileCount: $cumulativeFileCount,
            headerChecksum: $headerChecksum,
        );
    }

    /**
     * Decode and validate a fixed-width archive-object header.
     */
    public static function decode(
        string $group,
        string $operationUuid,
        string $groupIdentity,
        string $header,
    ): self {
        TenantArchiveObject::ensureGroupIsValid($group);
        self::ensureOperationUuidIsValid($operationUuid);
        self::ensureChecksumIsValid($groupIdentity, 'group identity');

        if (
            strlen($header) !== self::BYTE_LENGTH
            || ! str_ends_with($header, "\n")
        ) {
            throw TenantImportException::invalidArchive(
                "archive object header for [{$group}] has an invalid length",
            );
        }

        try {
            $facts = json_decode(
                substr($header, 0, -1),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $exception) {
            throw TenantImportException::invalidArchive(
                "archive object header for [{$group}] is not valid JSON",
            );
        }

        if (
            ! is_array($facts)
            || array_keys($facts) !== self::FIELDS
            || $facts['format'] !== (string) self::FORMAT_VERSION
            || ! is_string($facts['operation_uuid'])
            || ! is_string($facts['group_identity'])
            || ! is_string($facts['sequence'])
            || ! is_string($facts['row_count'])
            || ! is_string($facts['body_xxh128'])
            || ! is_string($facts['cumulative_row_count'])
            || ! is_string($facts['object_bytes'])
            || ! is_string($facts['row_bytes'])
            || ! is_string($facts['largest_row_bytes'])
            || ! is_string($facts['file_bytes'])
            || ! is_string($facts['cumulative_file_bytes'])
            || ! is_string($facts['file_count'])
            || ! is_string($facts['cumulative_file_count'])
            || ! is_string($facts['header_xxh128'])
        ) {
            throw TenantImportException::invalidArchive(
                "archive object header for [{$group}] has an invalid shape",
            );
        }

        $sequence = self::parseInteger($facts['sequence'], 'sequence');
        $rowCount = self::parseInteger($facts['row_count'], 'row count');
        $cumulativeRowCount = self::parseInteger(
            $facts['cumulative_row_count'],
            'cumulative row count',
        );

        $objectBytes = self::parseInteger($facts['object_bytes'], 'object bytes');
        $rowBytes = self::parseInteger($facts['row_bytes'], 'row bytes', allowZero: true);
        $largestRowBytes = self::parseInteger($facts['largest_row_bytes'], 'largest row bytes', allowZero: true);
        $fileBytes = self::parseInteger($facts['file_bytes'], 'file bytes', allowZero: true);
        $cumulativeFileBytes = self::parseInteger($facts['cumulative_file_bytes'], 'cumulative file bytes', allowZero: true);
        $fileCount = self::parseInteger($facts['file_count'], 'file count', allowZero: true);
        $cumulativeFileCount = self::parseInteger($facts['cumulative_file_count'], 'cumulative file count', allowZero: true);

        self::ensureOperationUuidIsValid($facts['operation_uuid']);
        self::ensureChecksumIsValid($facts['group_identity'], 'group identity');
        self::ensureChecksumIsValid($facts['body_xxh128'], 'body checksum');
        self::ensureChecksumIsValid($facts['header_xxh128'], 'header checksum');

        if (
            $cumulativeRowCount < $rowCount
            || $fileBytes > PHP_INT_MAX - $rowBytes
            || ($fileCount === 0 && $fileBytes !== 0)
            || $cumulativeFileBytes < $fileBytes || $cumulativeFileCount < $fileCount
            || ($cumulativeFileCount === $fileCount && $cumulativeFileBytes !== $fileBytes)
            || $objectBytes <= self::BYTE_LENGTH
            || ($sequence === 1 && $largestRowBytes > $rowBytes)
            || ! hash_equals(
                $operationUuid,
                $facts['operation_uuid'],
            )
            || ! hash_equals(
                $groupIdentity,
                $facts['group_identity'],
            )
            || (
                $sequence === 1
                && ($cumulativeRowCount !== $rowCount || $cumulativeFileBytes !== $fileBytes || $cumulativeFileCount !== $fileCount)
            )
            || ! hash_equals(
                self::headerChecksum(
                    $facts['operation_uuid'],
                    $facts['group_identity'],
                    $sequence,
                    $rowCount,
                    $facts['body_xxh128'],
                    $cumulativeRowCount,
                    $objectBytes,
                    $rowBytes,
                    $largestRowBytes,
                    $fileBytes,
                    $cumulativeFileBytes,
                    $fileCount,
                    $cumulativeFileCount,
                ),
                $facts['header_xxh128'],
            )
        ) {
            throw TenantImportException::invalidArchive(
                "archive object header for [{$group}] failed verification",
            );
        }

        return new self(
            group: $group,
            operationUuid: $facts['operation_uuid'],
            groupIdentity: $groupIdentity,
            sequence: $sequence,
            rowCount: $rowCount,
            bodyChecksum: $facts['body_xxh128'],
            cumulativeRowCount: $cumulativeRowCount,
            objectBytes: $objectBytes,
            rowBytes: $rowBytes,
            largestRowBytes: $largestRowBytes,
            fileBytes: $fileBytes,
            cumulativeFileBytes: $cumulativeFileBytes,
            fileCount: $fileCount,
            cumulativeFileCount: $cumulativeFileCount,
            headerChecksum: $facts['header_xxh128'],
        );
    }

    /**
     * Return the fixed-width JSON header line.
     */
    public function encode(): string
    {
        $header = json_encode([
            'format' => (string) self::FORMAT_VERSION,
            'operation_uuid' => $this->operationUuid,
            'group_identity' => $this->groupIdentity,
            'sequence' => self::formatInteger($this->sequence),
            'row_count' => self::formatInteger($this->rowCount),
            'body_xxh128' => $this->bodyChecksum,
            'cumulative_row_count' => self::formatInteger(
                $this->cumulativeRowCount,
            ),
            'object_bytes' => self::formatInteger($this->objectBytes),
            'row_bytes' => self::formatInteger($this->rowBytes),
            'largest_row_bytes' => self::formatInteger($this->largestRowBytes),
            'file_bytes' => self::formatInteger($this->fileBytes),
            'cumulative_file_bytes' => self::formatInteger($this->cumulativeFileBytes),
            'file_count' => self::formatInteger($this->fileCount),
            'cumulative_file_count' => self::formatInteger($this->cumulativeFileCount),
            'header_xxh128' => $this->headerChecksum,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";

        if (strlen($header) !== self::BYTE_LENGTH) {
            throw new LogicException(
                'The archive object header no longer has its fixed width.',
            );
        }

        return $header;
    }

    /**
     * Ensure the streamed body matches this header.
     */
    public function ensureBodyMatches(int $rowCount, string $checksum, int $objectBytes): void
    {
        if (
            $rowCount !== $this->rowCount
            || $objectBytes !== $this->objectBytes
            || ! hash_equals($this->bodyChecksum, $checksum)
        ) {
            throw TenantImportException::invalidArchive(
                "archive object body for [{$this->group}] failed verification",
            );
        }
    }

    /**
     * Return the checksum for one fixed archive-object header.
     */
    private static function headerChecksum(
        string $operationUuid,
        string $groupIdentity,
        int $sequence,
        int $rowCount,
        string $bodyChecksum,
        int $cumulativeRowCount,
        int $objectBytes,
        int $rowBytes,
        int $largestRowBytes,
        int $fileBytes,
        int $cumulativeFileBytes,
        int $fileCount,
        int $cumulativeFileCount,
    ): string {
        return self::hashParts(
            'tenant-archive-object-header',
            (string) self::FORMAT_VERSION,
            $operationUuid,
            $groupIdentity,
            (string) $sequence,
            (string) $rowCount,
            $bodyChecksum,
            (string) $cumulativeRowCount,
            (string) $objectBytes,
            (string) $rowBytes,
            (string) $largestRowBytes,
            (string) $fileBytes,
            (string) $cumulativeFileBytes,
            (string) $fileCount,
            (string) $cumulativeFileCount,
        );
    }

    /**
     * Hash one length-delimited archive-format fact.
     */
    private static function hashParts(string ...$parts): string
    {
        $context = hash_init('xxh128');

        foreach ($parts as $part) {
            hash_update($context, pack('N', strlen($part)));
            hash_update($context, $part);
        }

        return hash_final($context);
    }

    /**
     * Format an integer at the protocol-defined width.
     */
    private static function formatInteger(int $value): string
    {
        return sprintf('%0' . self::INTEGER_WIDTH . 'd', $value);
    }

    /**
     * Parse a fixed-width protocol integer.
     */
    private static function parseInteger(
        string $value,
        string $description,
        bool $allowZero = false,
    ): int {
        if (
            preg_match('/^[0-9]{19}$/D', $value) !== 1
            || (! $allowZero && $value === str_repeat('0', self::INTEGER_WIDTH))
        ) {
            throw TenantImportException::invalidArchive(
                "archive object header {$description} is invalid",
            );
        }

        $maximum = (string) PHP_INT_MAX;
        $normalized = ltrim($value, '0');

        if (
            strlen($normalized) > strlen($maximum)
            || (
                strlen($normalized) === strlen($maximum)
                && strcmp($normalized, $maximum) > 0
            )
        ) {
            throw TenantImportException::invalidArchive(
                "archive object header {$description} exceeds the supported integer range",
            );
        }

        return (int) $normalized;
    }

    /**
     * Ensure an operation UUID has the fixed protocol width.
     */
    private static function ensureOperationUuidIsValid(string $operationUuid): void
    {
        if (! Str::isUuid($operationUuid)) {
            throw TenantImportException::invalidArchive(
                'archive object header operation UUID is invalid',
            );
        }
    }

    /**
     * Ensure a checksum is lowercase xxh128.
     */
    private static function ensureChecksumIsValid(
        string $checksum,
        string $description,
    ): void {
        if (preg_match('/^[a-f0-9]{32}$/D', $checksum) !== 1) {
            throw TenantImportException::invalidArchive(
                "archive object header {$description} is invalid",
            );
        }
    }
}
