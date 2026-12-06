<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Hypervel\Tenancy\Contracts\TenantTableTransformer;
use Hypervel\Tenancy\Exceptions\TenantImportException;

use function array_key_exists;

class TenantRootTransformer implements TenantTableTransformer
{
    /**
     * Fields written only by the import shell and finalization stages.
     *
     * @var list<string>
     */
    protected const array DESTINATION_OWNED_FIELDS = [
        'status',
        'activated_at',
        'archived_at',
        'purge_eligible_at',
        'purge_started_at',
        'imported_manifest_hash',
    ];

    /**
     * Return the archive projection version.
     */
    public function version(): string
    {
        return '3';
    }

    /**
     * Transform a tenant root row for export.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function export(array $row): array
    {
        return $row;
    }

    /**
     * Transform a tenant root row for import.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function import(array $row): array
    {
        foreach (self::DESTINATION_OWNED_FIELDS as $field) {
            unset($row[$field]);
        }

        return $row;
    }

    /**
     * Return destination-owned fields excluded from root equality.
     *
     * @param array<string, mixed> $row
     * @return list<string>
     */
    public function destinationOwnedFields(array $row): array
    {
        return self::DESTINATION_OWNED_FIELDS;
    }

    /**
     * Ensure every importer-owned root field is present.
     *
     * @param array<string, mixed> $archiveRow
     * @param array<string, mixed> $destinationRow
     */
    public function ensureDestinationStateIsValid(
        array $archiveRow,
        array $destinationRow,
    ): void {
        foreach (self::DESTINATION_OWNED_FIELDS as $field) {
            if (! array_key_exists($field, $destinationRow)) {
                throw TenantImportException::invalidArchive(
                    "destination tenant root is missing importer-owned field [{$field}]",
                );
            }
        }
    }
}
