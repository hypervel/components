<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

interface TenantTableTransformer
{
    /**
     * Return the archive projection version.
     *
     * Increment this value whenever the export shape, import reconstruction,
     * destination-owned fields, or accepted destination state changes.
     */
    public function version(): string;

    /**
     * Transform a canonical database row for export.
     *
     * Driver-specific value representations have already been normalized.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function export(array $row): array;

    /**
     * Transform an archive row for import, or return null to skip a row the destination does not keep.
     *
     * The returned row is converted to database values after this method.
     * Skipped rows are counted separately from inserted ones. A resumed
     * import treats a row skipped then as done, even when an earlier
     * delivery inserted it.
     *
     * @param array<string, mixed> $row
     * @return null|array<string, mixed>
     */
    public function import(array $row): ?array;

    /**
     * Return destination-owned fields excluded from equality for an archive row.
     *
     * @param array<string, mixed> $row the validated archive row before import transformation
     * @return list<string>
     */
    public function destinationOwnedFields(array $row): array;

    /**
     * Ensure rebuilt destination-owned state is valid.
     *
     * @param array<string, mixed> $archiveRow the validated archive row before import transformation
     * @param array<string, mixed> $destinationRow the complete canonical destination row
     */
    public function ensureDestinationStateIsValid(
        array $archiveRow,
        array $destinationRow,
    ): void;
}
