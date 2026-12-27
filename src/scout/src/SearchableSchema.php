<?php

declare(strict_types=1);

namespace Hypervel\Scout;

use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\Grammars\Grammar;
use InvalidArgumentException;

use function hash;
use function in_array;
use function is_int;
use function mb_strcut;
use function preg_match;
use function strlen;
use function strtoupper;
use function substr;

class SearchableSchema
{
    /**
     * Register the "searchable" schema blueprint macros.
     */
    public static function register(): void
    {
        // The schema grammar rejects unsupported tsvector columns before compiling the extension command.
        Grammar::macro('compileScoutTrigramExtension', fn (): string => 'create extension if not exists pg_trgm');

        Blueprint::macro('searchable', function (array $columns, string $language = 'english', array $trigram = [], string $tsvector = 'search_vector'): void {
            $this->addColumn('tsvector', $tsvector)->storedAs(
                SearchableSchema::vectorExpression($columns, $language)
            );

            $this->index($tsvector, SearchableSchema::indexName($this->createIndexName('index', [$tsvector])), 'gin');

            if ($trigram === []) {
                return;
            }

            $this->addCommand('scoutTrigramExtension');

            foreach ($trigram as $column) {
                SearchableSchema::ensureValidIdentifier($column);

                $this->rawIndex("\"{$column}\" gin_trgm_ops", SearchableSchema::indexName($this->createIndexName('trigram', [$column])))->algorithm('gin');
            }
        });

        Blueprint::macro('dropSearchable', function (array $trigram = [], string $tsvector = 'search_vector'): void {
            // The grammar qualifies dropped indexes. Qualifying here would prefix the schema name.
            foreach ($trigram as $column) {
                $this->dropIndex(SearchableSchema::indexName($this->createIndexName('trigram', [$column])));
            }

            $this->dropColumn($tsvector);
        });
    }

    /**
     * Fit the given generated index name within PostgreSQL's 63-byte identifier limit.
     *
     * PostgreSQL truncates at 63 bytes. Shorten names without splitting characters or
     * losing the distinction between indexes with the same prefix.
     *
     * @internal
     */
    public static function indexName(string $name): string
    {
        if (strlen($name) <= 63) {
            return $name;
        }

        return mb_strcut($name, 0, 46, 'UTF-8') . '_' . substr(hash('xxh128', $name), 0, 16);
    }

    /**
     * Build the weighted tsvector expression for the given columns.
     *
     * @internal
     *
     * @param array<int|string, string> $columns column names, optionally keyed by column with an A-D weight value
     */
    public static function vectorExpression(array $columns, string $language): string
    {
        if ($columns === []) {
            throw new InvalidArgumentException('At least one searchable column is required.');
        }

        static::ensureValidLanguage($language);

        return collect($columns)->map(function (string $weight, int|string $column) use ($language): string {
            [$column, $weight] = is_int($column) ? [$weight, 'D'] : [$column, strtoupper($weight)];

            static::ensureValidIdentifier($column);

            if (! in_array($weight, ['A', 'B', 'C', 'D'], true)) {
                throw new InvalidArgumentException("Invalid full-text weight [{$weight}] for column [{$column}]. Use A, B, C, or D.");
            }

            return "setweight(to_tsvector('{$language}', coalesce(\"{$column}\"::text, '')), '{$weight}')";
        })->implode(' || ');
    }

    /**
     * Ensure the given text search config name is a plain, optionally schema-qualified, identifier.
     *
     * @internal
     */
    public static function ensureValidLanguage(string $language): void
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $language)) {
            throw new InvalidArgumentException("Invalid full-text search language [{$language}].");
        }
    }

    /**
     * Ensure the given column name is a plain identifier.
     *
     * @internal
     */
    public static function ensureValidIdentifier(string $column): void
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column)) {
            throw new InvalidArgumentException("Invalid searchable column [{$column}].");
        }
    }
}
