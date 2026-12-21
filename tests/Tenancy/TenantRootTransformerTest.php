<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Tenancy\Database\Archive\TenantRootTransformer;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tests\TestCase;

use function array_intersect;
use function array_keys;
use function str_repeat;

class TenantRootTransformerTest extends TestCase
{
    /**
     * Assert the root projection declares its archive version.
     */
    public function testDeclaresProjectionVersion(): void
    {
        $this->assertSame('4', (new TenantRootTransformer)->version());
    }

    /**
     * Assert export preserves every root field.
     */
    public function testExportPreservesApplicationColumns(): void
    {
        $row = $this->rootRow();

        $this->assertSame(
            $row,
            (new TenantRootTransformer)->export($row),
        );
    }

    /**
     * Assert import leaves lifecycle fields to the shell stages.
     */
    public function testImportOmitsDestinationOwnedFields(): void
    {
        $transformer = new TenantRootTransformer;
        $imported = $transformer->import($this->rootRow());

        $this->assertSame([
            'id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
            'name' => 'Acme',
            'slug' => 'acme',
            'settings' => '{"timezone":"UTC"}',
            'created_at' => '2026-07-24 10:00:00',
            'updated_at' => '2026-07-24 10:00:00',
            'application_plan' => 'enterprise',
        ], $imported);
        $this->assertSame([
            'status',
            'activated_at',
            'archived_at',
            'purge_eligible_at',
            'purge_started_at',
            'imported_manifest_hash',
            'import_finalization',
        ], $transformer->destinationOwnedFields($this->rootRow()));
        $this->assertSame(
            [],
            array_intersect(
                array_keys($imported),
                $transformer->destinationOwnedFields($this->rootRow()),
            ),
        );

        $destination = [
            ...$imported,
            'status' => 'provisioning',
            'activated_at' => null,
            'archived_at' => null,
            'purge_eligible_at' => null,
            'purge_started_at' => null,
            'imported_manifest_hash' => str_repeat('a', 32),
            'import_finalization' => null,
        ];

        $transformer->ensureDestinationStateIsValid(
            $this->rootRow(),
            $destination,
        );
    }

    /**
     * Assert destination-owned root fields are required.
     */
    public function testRejectsMissingDestinationOwnedField(): void
    {
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'missing importer-owned field [imported_manifest_hash]',
        );

        (new TenantRootTransformer)->ensureDestinationStateIsValid(
            $this->rootRow(),
            [
                ...(new TenantRootTransformer)->import($this->rootRow()),
                'status' => 'provisioning',
                'activated_at' => null,
                'archived_at' => null,
                'purge_eligible_at' => null,
                'purge_started_at' => null,
            ],
        );
    }

    /**
     * Return a representative archived root row.
     *
     * @return array<string, mixed>
     */
    protected function rootRow(): array
    {
        return [
            'id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
            'name' => 'Acme',
            'slug' => 'acme',
            'status' => 'archived',
            'settings' => '{"timezone":"UTC"}',
            'created_at' => '2026-07-24 10:00:00',
            'updated_at' => '2026-07-24 10:00:00',
            'activated_at' => '2026-07-24 09:00:00',
            'archived_at' => '2026-07-24 10:00:00',
            'purge_eligible_at' => '2026-08-23 10:00:00',
            'purge_started_at' => null,
            'imported_manifest_hash' => null,
            'import_finalization' => '{"skipped_rows":[]}',
            'application_plan' => 'enterprise',
        ];
    }
}
