<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Graph;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Contracts\ArchivesTenantFiles;
use Hypervel\Tenancy\Contracts\TenantTableTransformer;
use Hypervel\Tenancy\Enums\PurgeStrategy;

use function array_merge;
use function array_unique;
use function array_values;
use function is_a;
use function sort;

final readonly class TenantTableNode
{
    public ?string $archiveName;

    public bool $archivesFiles;

    /**
     * Create a tenant-owned table node.
     *
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool}> $columns The archived columns; generated columns are derived by the destination and left out
     * @param null|list<string> $portableKey
     * @param null|class-string<TenantTableTransformer> $transformer
     * @param null|class-string<Model> $purgeModel
     * @param list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_update: null|string, on_delete: null|string}> $foreignKeys
     * @param list<list<string>> $deferredReferences
     * @param list<TenantGlobalReference> $globalReferences
     * @param list<TenantGlobalMorph> $globalMorphs
     */
    public function __construct(
        public string $driver,
        public string $table,
        public array $columns,
        public bool $rlsExempt,
        public bool $exportExcluded,
        public ?array $portableKey,
        public ?string $transformer,
        public ?string $transformerVersion,
        public PurgeStrategy $purge,
        public ?string $purgeModel,
        public array $foreignKeys,
        public array $deferredReferences,
        public array $globalReferences,
        public array $globalMorphs,
        ?string $archiveName = null,
    ) {
        $this->archiveName = $archiveName ?? $transformer;
        $this->archivesFiles = $transformer !== null && is_a($transformer, ArchivesTenantFiles::class, true);
    }

    /**
     * Return the node with its cycle-breaking references.
     *
     * @param list<list<string>> $deferredReferences
     */
    public function withDeferredReferences(array $deferredReferences): self
    {
        return new self(
            driver: $this->driver,
            table: $this->table,
            columns: $this->columns,
            rlsExempt: $this->rlsExempt,
            exportExcluded: $this->exportExcluded,
            portableKey: $this->portableKey,
            transformer: $this->transformer,
            transformerVersion: $this->transformerVersion,
            purge: $this->purge,
            purgeModel: $this->purgeModel,
            foreignKeys: $this->foreignKeys,
            deferredReferences: $deferredReferences,
            globalReferences: $this->globalReferences,
            globalMorphs: $this->globalMorphs,
            archiveName: $this->archiveName,
        );
    }

    /**
     * Return the portable identity columns.
     *
     * @return list<string>
     */
    public function effectivePortableKey(): array
    {
        return $this->portableKey ?? ['id'];
    }

    /**
     * Return the sorted unique deferred-reference columns.
     *
     * @return list<string>
     */
    public function deferredColumns(): array
    {
        $columns = array_values(array_unique(array_merge(
            ...$this->deferredReferences,
        )));
        sort($columns);

        return $columns;
    }
}
