<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Hypervel\Tenancy\Exceptions\TenantImportException;
use InvalidArgumentException;
use JsonSerializable;

use function array_is_list;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function ksort;

/** @internal */
final readonly class TenantArchiveRecord implements JsonSerializable
{
    /**
     * Pair a canonical archive row with its declared files.
     *
     * @param array<string, mixed> $row
     * @param list<TenantArchiveFile> $files
     */
    public function __construct(public array $row, public array $files)
    {
        if (array_is_list($row) || ! array_is_list($files)) {
            throw new InvalidArgumentException('A tenant archive record needs an associative row and a list of files.');
        }

        $names = [];
        foreach ($files as $file) {
            if (! $file instanceof TenantArchiveFile || isset($names[$file->name])) {
                throw new InvalidArgumentException('Declare each tenant archive file with a unique name within its row.');
            }
            $names[$file->name] = true;
        }
    }

    /**
     * Reconstruct a record only for tables with a file transformer.
     *
     * @param array<string, mixed> $record
     */
    public static function fromArray(array $record): self
    {
        if (count($record) !== 2 || ! is_array($record['row'] ?? null)
            || ! is_array($record['files'] ?? null) || ! array_is_list($record['files'])) {
            throw TenantImportException::invalidArchive('expected a row and its list of files');
        }

        $files = [];
        try {
            foreach ($record['files'] as $file) {
                if (! is_array($file) || count($file) !== 6
                    || ! is_string($file['name'] ?? null) || ! is_string($file['disk'] ?? null)
                    || ! is_string($file['path'] ?? null) || ! is_int($file['size'] ?? null)
                    || ! is_string($file['checksum'] ?? null) || ! is_string($file['checksum_algorithm'] ?? null)) {
                    throw TenantImportException::invalidArchive('invalid file descriptor');
                }

                $files[] = new TenantArchiveFile(
                    $file['name'],
                    $file['disk'],
                    $file['path'],
                    $file['size'],
                    $file['checksum'],
                    $file['checksum_algorithm'],
                );
            }

            return new self($record['row'], $files);
        } catch (InvalidArgumentException $exception) {
            throw TenantImportException::invalidArchive($exception->getMessage());
        }
    }

    /**
     * Accumulate file sizes without allowing a malformed archive to overflow an integer.
     */
    public function fileBytes(): int
    {
        $total = 0;
        foreach ($this->files as $file) {
            $size = $file->size ?? throw new InvalidArgumentException('Resolve file sizes before grouping tenant rows.');
            if ($size > PHP_INT_MAX - $total) {
                throw TenantImportException::invalidArchive('file sizes exceed the supported integer range');
            }

            $total += $size;
        }

        return $total;
    }

    /**
     * Encode a captured record in deterministic field order.
     *
     * @return array{row: array<string, mixed>, files: list<array<string, int|string>>}
     */
    public function jsonSerialize(): array
    {
        $row = $this->row;
        ksort($row, SORT_STRING);
        $files = [];
        foreach ($this->files as $file) {
            if ($file->size === null || $file->checksum === null) {
                throw new InvalidArgumentException('Capture the file size and checksum before writing a tenant archive record.');
            }

            $files[] = [
                'name' => $file->name,
                'disk' => $file->disk,
                'path' => $file->path,
                'size' => $file->size,
                'checksum' => $file->checksum,
                'checksum_algorithm' => $file->checksumAlgorithm,
            ];
        }

        return ['row' => $row, 'files' => $files];
    }
}
