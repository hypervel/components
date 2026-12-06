<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Graph;

final readonly class TenantGlobalMorph
{
    /**
     * Create a global morph target.
     *
     * @param list<string> $compatibilityColumns
     * @param array{name: string, type: string, type_name: string, nullable: bool} $targetKeyMetadata
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool}> $targetCompatibilityColumns
     */
    public function __construct(
        public string $table,
        public string $morph,
        public string $alias,
        public string $targetTable,
        public string $targetKey,
        public array $compatibilityColumns,
        public array $targetKeyMetadata,
        public array $targetCompatibilityColumns,
    ) {
    }

    /**
     * Return the morph type column.
     */
    public function typeColumn(): string
    {
        return "{$this->morph}_type";
    }

    /**
     * Return the morph key column.
     */
    public function idColumn(): string
    {
        return "{$this->morph}_id";
    }

    /**
     * Return the diagnostic declaration label.
     */
    public function label(): string
    {
        return self::describe(
            $this->table,
            $this->morph,
            $this->alias,
        );
    }

    /**
     * Describe one global-morph declaration.
     */
    public static function describe(
        string $table,
        string $morph,
        string $alias,
    ): string {
        return "global morph [{$table}.{$morph}:{$alias}]";
    }
}
