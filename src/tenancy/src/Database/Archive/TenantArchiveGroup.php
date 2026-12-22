<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use function array_map;
use function implode;

final class TenantArchiveGroup
{
    /**
     * Return one tenant-table archive group.
     */
    public static function table(string $table): string
    {
        return 'tables/t-' . \rawurlencode($table);
    }

    /**
     * Return the descriptor group for one independent dataset.
     */
    public static function participant(string $key): string
    {
        return 'participants/p-' . \rawurlencode($key);
    }

    /**
     * Return one global-reference archive group.
     *
     * @param list<string> $columns
     * @param list<string> $foreignColumns
     */
    public static function globalReference(
        string $table,
        array $columns,
        string $foreignTable,
        array $foreignColumns,
    ): string {
        return 'global-references/from-'
            . \rawurlencode($table)
            . '/columns-'
            . self::columns($columns)
            . '/to-'
            . \rawurlencode($foreignTable)
            . '/columns-'
            . self::columns($foreignColumns);
    }

    /**
     * Return one global-morph archive group.
     */
    public static function globalMorph(
        string $table,
        string $morph,
        string $alias,
    ): string {
        return 'global-morphs/t-'
            . \rawurlencode($table)
            . '/m-'
            . \rawurlencode($morph)
            . '/a-'
            . \rawurlencode($alias);
    }

    /**
     * Encode an ordered archive column list.
     *
     * @param list<string> $columns
     */
    private static function columns(array $columns): string
    {
        return implode('+', array_map(rawurlencode(...), $columns));
    }
}
