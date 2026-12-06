<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Graph;

use function implode;

final readonly class TenantGlobalReference
{
    /**
     * Create a global reference.
     *
     * @param list<string> $columns
     * @param list<string> $foreignColumns
     * @param list<string> $compatibilityColumns
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool}> $targetIdentityColumns
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool}> $targetCompatibilityColumns
     */
    public function __construct(
        public string $table,
        public array $columns,
        public string $foreignTable,
        public array $foreignColumns,
        public array $compatibilityColumns,
        public array $targetIdentityColumns,
        public array $targetCompatibilityColumns,
    ) {
    }

    /**
     * Return the diagnostic declaration label.
     */
    public function label(): string
    {
        return self::describe(
            $this->table,
            $this->columns,
            $this->foreignTable,
            $this->foreignColumns,
        );
    }

    /**
     * Describe one global-reference declaration.
     *
     * @param list<string> $columns
     * @param list<string> $foreignColumns
     */
    public static function describe(
        string $table,
        array $columns,
        string $foreignTable,
        array $foreignColumns,
    ): string {
        return "global reference [{$table}("
            . implode(',', $columns)
            . ")->{$foreignTable}("
            . implode(',', $foreignColumns)
            . ')]';
    }
}
