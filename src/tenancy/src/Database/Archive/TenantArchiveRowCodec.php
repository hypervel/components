<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Hypervel\Database\BinaryParameter;
use Hypervel\Support\Number;
use Hypervel\Tenancy\Database\Graph\TenantGlobalMorph;
use Hypervel\Tenancy\Database\Graph\TenantGlobalReference;
use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use JsonException;
use RuntimeException;
use stdClass;

use function array_all;
use function array_key_exists;
use function array_keys;
use function base64_decode;
use function base64_encode;
use function bin2hex;
use function count;
use function ctype_digit;
use function explode;
use function floor;
use function get_object_vars;
use function implode;
use function in_array;
use function inet_pton;
use function intdiv;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_numeric;
use function is_resource;
use function is_string;
use function json_decode;
use function ksort;
use function ltrim;
use function pack;
use function preg_last_error_msg;
use function preg_match;
use function preg_replace_callback;
use function rtrim;
use function serialize;
use function sort;
use function str_ends_with;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strcmp;
use function stream_get_contents;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;
use function substr_count;
use function trim;

class TenantArchiveRowCodec
{
    protected const string BINARY_KEY = '__hypervel_binary';

    protected const int BINARY_VERSION = 1;

    /** 2^63, used as the signed 64-bit range boundary. */
    protected const float SIGNED_64_BIT_BOUND = 9223372036854775808.0;

    /** @var array<string, 'binary'|'boolean'|'decimal'|'float'|'integer'|'string'> */
    protected array $portableKinds = [];

    /** @var array<string, bool> */
    protected array $jsonColumns = [];

    /**
     * Return the portable schema descriptors used by the manifest fingerprint.
     *
     * @return list<array{name: string, kind: string, nullable: bool}>
     */
    public function schemaColumns(TenantTableNode $node): array
    {
        return $this->schemaColumnsFor(
            $node->driver,
            $node->columns,
            $node->table,
        );
    }

    /**
     * Return portable schema descriptors for one typed column subset.
     *
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool}> $columns
     * @return list<array{name: string, kind: string, nullable: bool}>
     */
    public function schemaColumnsFor(
        string $driver,
        array $columns,
        string $label,
    ): array {
        ksort($columns);
        $schema = [];

        foreach ($columns as $column) {
            $schema[] = [
                'name' => $column['name'],
                'kind' => $this->portableKindFor(
                    $driver,
                    $label,
                    $column,
                ),
                'nullable' => $column['nullable'],
            ];
        }

        return $schema;
    }

    /**
     * Return one global reference's portable target descriptors.
     *
     * @return array{
     *     identity: list<array{name: string, kind: string, nullable: bool}>,
     *     compatibility: list<array{name: string, kind: string, nullable: bool}>
     * }
     */
    public function globalReferenceDescriptors(
        TenantTableNode $node,
        TenantGlobalReference $reference,
    ): array {
        return [
            'identity' => $this->schemaColumnsFor(
                $node->driver,
                $reference->targetIdentityColumns,
                $reference->label(),
            ),
            'compatibility' => $this->schemaColumnsFor(
                $node->driver,
                $reference->targetCompatibilityColumns,
                $reference->label() . ' compatibility',
            ),
        ];
    }

    /**
     * Return one global morph's portable target descriptors.
     *
     * @return array{
     *     identity: array{name: string, kind: string, nullable: bool},
     *     compatibility: list<array{name: string, kind: string, nullable: bool}>
     * }
     */
    public function globalMorphDescriptors(
        TenantTableNode $node,
        TenantGlobalMorph $morph,
    ): array {
        $identity = $this->schemaColumnsFor(
            $node->driver,
            [$morph->targetKey => $morph->targetKeyMetadata],
            $morph->label(),
        );

        return [
            'identity' => $identity[0],
            'compatibility' => $this->schemaColumnsFor(
                $node->driver,
                $morph->targetCompatibilityColumns,
                $morph->label() . ' compatibility',
            ),
        ];
    }

    /**
     * Convert a database row to its canonical archive representation.
     *
     * @param array<string, mixed> $databaseRow
     * @return array<string, mixed>
     */
    public function export(
        TenantTableNode $node,
        array $databaseRow,
    ): array {
        return $this->exportColumns(
            $node->driver,
            $node->columns,
            $databaseRow,
            $node->table,
        );
    }

    /**
     * Convert a typed database row subset to its canonical archive representation.
     *
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool}> $columns
     * @param array<string, mixed> $databaseRow
     * @return array<string, mixed>
     */
    public function exportColumns(
        string $driver,
        array $columns,
        array $databaseRow,
        string $label,
    ): array {
        $this->validateCompleteRow(
            $columns,
            $databaseRow,
            $label,
            archive: false,
        );
        ksort($columns);
        $archiveRow = [];

        foreach ($columns as $name => $column) {
            $archiveRow[$name] = $this->exportValue(
                $driver,
                $label,
                $column,
                $databaseRow[$name],
            );
        }

        return $archiveRow;
    }

    /**
     * Convert a typed canonical column subset to SQL bindings.
     *
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool}> $columns
     * @param array<string, mixed> $archiveRow
     * @return array<string, mixed>
     */
    public function importColumnBindings(
        string $driver,
        array $columns,
        array $archiveRow,
        string $label,
    ): array {
        $this->validateCompleteRow(
            $columns,
            $archiveRow,
            $label,
            archive: true,
        );

        ksort($columns);
        $databaseRow = [];

        foreach ($columns as $name => $column) {
            $databaseRow[$name] = $this->importValue(
                $driver,
                $label,
                $column,
                $archiveRow[$name],
            );
        }

        return $databaseRow;
    }

    /**
     * Return the SQLite affinity when a comparison needs native text-to-number conversion.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     * @return null|'numeric'|'real'
     */
    public function sqliteComparisonAffinity(array $column, mixed $value, string $label): ?string
    {
        if (! is_string($value) || ! is_numeric($value)) {
            return null;
        }

        if ($this->isJsonColumn($column)) {
            $literal = trim($this->importJson($label, $column, $value));

            return $this->signedInt64($literal) === $literal ? null : 'numeric';
        }

        $kind = $this->portableKindFor('sqlite', $label, $column);
        if ($kind !== 'float' && $kind !== 'decimal') {
            return null;
        }

        $this->importNumber($label, $column, $value);

        return $kind === 'float' ? 'real' : ($this->signedInt64($value) === null ? 'numeric' : null);
    }

    /**
     * Compare equally projected canonical rows using destination semantics.
     *
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $actual
     */
    public function matches(
        TenantTableNode $node,
        array $expected,
        array $actual,
    ): bool {
        return $this->matchesColumns(
            $node->driver,
            $node->columns,
            $expected,
            $actual,
            $node->table,
        );
    }

    /**
     * Compare a typed canonical column subset using destination semantics.
     *
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool}> $columns
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $actual
     */
    public function matchesColumns(
        string $driver,
        array $columns,
        array $expected,
        array $actual,
        string $label,
    ): bool {
        $expectedColumns = array_keys($expected);
        $actualColumns = array_keys($actual);
        sort($expectedColumns);
        sort($actualColumns);

        if (
            $expectedColumns !== $actualColumns
            || ! array_all(
                $expectedColumns,
                static fn (int|string $column): bool => isset($columns[$column]),
            )
        ) {
            throw TenantImportException::invalidArchive(
                "row projections for [{$label}] must contain the same known columns",
            );
        }

        foreach ($expectedColumns as $name) {
            $column = $columns[$name];
            $expectedValue = $this->canonicalValue(
                $driver,
                $label,
                $column,
                $expected[$name],
            );
            $actualValue = $this->canonicalValue(
                $driver,
                $label,
                $column,
                $actual[$name],
            );

            if (! $this->valuesMatch(
                $driver,
                $label,
                $column,
                $expectedValue,
                $actualValue,
            )) {
                return false;
            }
        }

        return true;
    }

    /**
     * Keep a projection tied to the same tenant and replay key in both directions.
     *
     * @param array<string, mixed> $original
     * @param array<string, mixed> $projected
     */
    public function ensureIdentityIsPreserved(
        TenantTableNode $node,
        array $original,
        array $projected,
        string $direction,
    ): void {
        $keys = $node->effectivePortableKey();
        foreach ($keys as $column) {
            if (! isset($original[$column]) || ($projected[$column] ?? null) !== $original[$column]) {
                $columns = implode(', ', $keys);
                throw MisconfigurationException::because(
                    "table transformer [{$node->transformer}] for [{$node->table}] must preserve portable key [{$columns}] exactly during {$direction}.",
                );
            }
        }

        if (isset($original['tenant_id']) && ($projected['tenant_id'] ?? null) !== $original['tenant_id']) {
            throw MisconfigurationException::because(
                "table transformer [{$node->transformer}] for [{$node->table}] must preserve tenant_id during {$direction}.",
            );
        }
    }

    /**
     * Return one collision-free identity for a canonical stable-column subset.
     *
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool}> $columns
     * @param array<string, mixed> $canonicalRow
     */
    public function columnsIdentity(
        string $driver,
        array $columns,
        array $canonicalRow,
        string $label,
    ): string {
        ksort($columns);
        $identity = [];

        foreach ($columns as $column) {
            $name = $column['name'];

            if (! array_key_exists($name, $canonicalRow)) {
                $this->invalidValueFor(
                    $label,
                    $name,
                    "row is missing identity column [{$name}]",
                    archive: true,
                );
            }

            if ($this->isJsonColumn($column)) {
                throw MisconfigurationException::because(
                    "tenant archive identity column [{$label}.{$name}] uses JSON, whose structural equality cannot form a stable lookup identity. Use non-null string, integer, or boolean identity columns.",
                );
            }

            $kind = $this->portableKindFor(
                $driver,
                $label,
                $column,
            );

            if (! in_array($kind, ['string', 'integer', 'boolean'], true)) {
                throw MisconfigurationException::because(
                    "tenant archive identity column [{$label}.{$name}] uses unsupported portable kind [{$kind}]. Use non-null string, integer, or boolean identity columns.",
                );
            }

            $value = $this->canonicalValue(
                $driver,
                $label,
                $column,
                $canonicalRow[$name],
            );
            $semantic = is_string($value)
                ? $this->semanticString($driver, $column, $value)
                : null;

            $identity[] = [$name, $kind, $semantic ?? $value];
        }

        return serialize($identity);
    }

    /**
     * Return one collision-free in-memory identity for a row's effective portable key.
     *
     * @param array<string, mixed> $canonicalRow
     */
    public function portableKeyIdentity(
        TenantTableNode $node,
        array $canonicalRow,
    ): string {
        $columns = [];

        foreach ($node->effectivePortableKey() as $name) {
            $columns[$name] = $node->columns[$name];
        }

        return $this->columnsIdentity(
            $node->driver,
            $columns,
            $canonicalRow,
            $node->table,
        );
    }

    /**
     * Validate a complete row against a typed column map.
     *
     * @param array<string, array{name: string, type: string, type_name: string, nullable: bool}> $columns
     * @param array<string, mixed> $row
     */
    protected function validateCompleteRow(
        array $columns,
        array $row,
        string $label,
        bool $archive,
    ): void {
        foreach ($columns as $column) {
            $name = $column['name'];

            if (! array_key_exists($name, $row)) {
                $this->invalidValueFor(
                    $label,
                    $name,
                    "row is missing column [{$name}]",
                    $archive,
                );
            }
        }

        foreach ($row as $name => $_value) {
            if (! isset($columns[$name])) {
                $unknown = (string) $name;

                $this->invalidValueFor(
                    $label,
                    $unknown,
                    "row contains unknown column [{$unknown}]",
                    $archive,
                );
            }
        }
    }

    /**
     * Convert one database value to its canonical representation.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    public function exportValue(
        string $driver,
        string $label,
        array $column,
        mixed $value,
    ): mixed {
        if ($value === null) {
            if (! $column['nullable']) {
                $this->invalidDatabaseValue(
                    $label,
                    $column['name'],
                    'database value is null for a non-nullable column',
                );
            }

            return null;
        }

        if ($driver === 'sqlite' && is_float($value) && floor($value) === $value
            && $value >= -self::SIGNED_64_BIT_BOUND && $value < self::SIGNED_64_BIT_BOUND
            && ($this->isJsonColumn($column) || $this->portableKindFor($driver, $label, $column) === 'decimal')) {
            // NUMERIC affinity may return the same integral value as either INTEGER or REAL.
            $value = (int) $value;
        }

        if ($this->isJsonColumn($column)) {
            return $this->exportJson(
                $driver,
                $label,
                $column,
                $value,
            );
        }

        return match ($this->portableKindFor(
            $driver,
            $label,
            $column,
        )) {
            'boolean' => $this->exportBoolean($label, $column, $value),
            'integer' => $this->exportInteger($label, $column, $value),
            'decimal', 'float' => $this->exportNumber(
                $label,
                $column,
                $value,
            ),
            'binary' => $this->exportBinary($label, $column, $value),
            'string' => $this->exportString($label, $column, $value),
        };
    }

    /**
     * Convert one canonical archive value to a database value.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function importValue(
        string $driver,
        string $label,
        array $column,
        mixed $value,
    ): mixed {
        if ($value === null) {
            if (! $column['nullable']) {
                $this->invalidValueFor(
                    $label,
                    $column['name'],
                    'archive value is null for a non-nullable column',
                    archive: true,
                );
            }

            return null;
        }

        if ($this->isJsonColumn($column)) {
            return $this->importJson($label, $column, $value);
        }

        $kind = $this->portableKindFor($driver, $label, $column);

        return match ($kind) {
            'boolean' => $this->importBoolean($label, $column, $value),
            'integer' => $this->importInteger($label, $column, $value),
            'decimal', 'float' => $this->importNumber(
                $label,
                $column,
                $value,
                expandInteger: $driver === 'sqlite' && $kind === 'decimal',
            ),
            'binary' => $this->importBinary(
                $driver,
                $label,
                $column,
                $value,
            ),
            'string' => $this->importString($label, $column, $value),
        };
    }

    /**
     * Validate one value as canonical without changing its representation.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function canonicalValue(
        string $driver,
        string $label,
        array $column,
        mixed $value,
    ): mixed {
        if ($value === null) {
            if (! $column['nullable']) {
                $this->invalidValueFor(
                    $label,
                    $column['name'],
                    'canonical value is null for a non-nullable column',
                    archive: true,
                );
            }

            return null;
        }

        if ($this->isJsonColumn($column)) {
            $this->importJson($label, $column, $value);

            return $value;
        }

        match ($this->portableKindFor($driver, $label, $column)) {
            'boolean' => $this->importBoolean($label, $column, $value),
            'integer' => $this->importInteger($label, $column, $value),
            'decimal', 'float' => $this->importNumber(
                $label,
                $column,
                $value,
            ),
            'binary' => $this->validateBinaryWrapper(
                $label,
                $column,
                $value,
            ),
            'string' => $this->importString($label, $column, $value),
        };

        return $value;
    }

    /**
     * Compare two canonical values.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function valuesMatch(
        string $driver,
        string $label,
        array $column,
        mixed $expected,
        mixed $actual,
    ): bool {
        if ($expected === null || $actual === null) {
            return $expected === $actual;
        }

        if ($this->isJsonColumn($column)) {
            return $this->jsonMatches(
                $driver,
                $label,
                $column,
                $expected,
                $actual,
            );
        }

        $kind = $this->portableKindFor($driver, $label, $column);

        if ($kind === 'integer' || $kind === 'decimal') {
            return $expected === $actual;
        }

        if ($kind === 'float') {
            return $this->floatingMatches(
                $driver,
                $label,
                $column,
                $expected,
                $actual,
            );
        }

        if (is_string($expected) && is_string($actual)) {
            $semanticExpected = $this->semanticString(
                $driver,
                $column,
                $expected,
            );
            $semanticActual = $this->semanticString(
                $driver,
                $column,
                $actual,
            );

            if (
                $semanticExpected !== null
                && $semanticActual !== null
            ) {
                return $semanticExpected === $semanticActual;
            }
        }

        return $expected === $actual;
    }

    /**
     * Return the portable kind for one driver-qualified schema column.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     * @return 'binary'|'boolean'|'decimal'|'float'|'integer'|'string'
     */
    protected function portableKindFor(
        string $driver,
        string $label,
        array $column,
    ): string {
        // The full declaration distinguishes tinyint(1) booleans from
        // ordinary tinyint integers that share the same type name.
        $key = $column['type'] . "\0" . $column['type_name'];

        return $this->portableKinds[$key] ??= $this->classifyPortableKind(
            $driver,
            $label,
            $column,
        );
    }

    /**
     * Classify one driver-qualified schema column by its portable kind.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     * @return 'binary'|'boolean'|'decimal'|'float'|'integer'|'string'
     */
    protected function classifyPortableKind(
        string $driver,
        string $label,
        array $column,
    ): string {
        $type = strtolower(trim($column['type']));
        $typeName = strtolower(trim($column['type_name']));

        if (preg_match('/^tinyint\s*\(\s*1\s*\)/', $type) === 1) {
            return 'boolean';
        }

        if (in_array($typeName, ['bool', 'boolean'], true)) {
            return 'boolean';
        }

        if (in_array($typeName, [
            'tinyint',
            'smallint',
            'mediumint',
            'int',
            'integer',
            'bigint',
            'int2',
            'int4',
            'int8',
            'smallserial',
            'serial',
            'bigserial',
            'year',
        ], true)) {
            return 'integer';
        }

        if (in_array($typeName, ['decimal', 'numeric'], true)) {
            return 'decimal';
        }

        if (in_array($typeName, [
            'float',
            'float4',
            'float8',
            'real',
            'double',
            'double precision',
        ], true)) {
            return 'float';
        }

        if (in_array($typeName, [
            'binary',
            'varbinary',
            'blob',
            'tinyblob',
            'mediumblob',
            'longblob',
            'bytea',
        ], true)) {
            return 'binary';
        }

        if (in_array($typeName, [
            'char',
            'character',
            'bpchar',
            'varchar',
            'character varying',
            'nvarchar',
            'nchar',
            'text',
            'tinytext',
            'mediumtext',
            'longtext',
            'citext',
            'json',
            'jsonb',
            'uuid',
            'inet',
            'cidr',
            'macaddr',
            'date',
            'datetime',
            'timestamp',
            'timestamp without time zone',
            'timestamp with time zone',
            'timestamptz',
            'time',
            'time without time zone',
            'time with time zone',
            'timetz',
        ], true)) {
            return 'string';
        }

        throw MisconfigurationException::because(
            "tenant archive column [{$label}.{$column['name']}] on [{$driver}] uses unsupported SQL type [{$column['type']}]. Use a supported portable column type or exclude its owning table from export before retrying the data operation.",
        );
    }

    /**
     * Convert one database boolean to an exact boolean.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function exportBoolean(
        string $label,
        array $column,
        mixed $value,
    ): bool {
        return match (true) {
            is_bool($value) => $value,
            $value === 0, $value === '0' => false,
            $value === 1, $value === '1' => true,
            default => $this->invalidDatabaseValue(
                $label,
                $column['name'],
                'database boolean must be true, false, 1, or 0',
            ),
        };
    }

    /**
     * Validate one canonical boolean.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function importBoolean(
        string $label,
        array $column,
        mixed $value,
    ): bool {
        if (! is_bool($value)) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                'archive boolean must be an exact boolean',
                archive: true,
            );
        }

        return $value;
    }

    /**
     * Convert one database integer to a canonical string.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function exportInteger(
        string $label,
        array $column,
        mixed $value,
    ): string {
        if (is_int($value)) {
            return (string) $value;
        }

        if (
            is_float($value)
            && is_finite($value)
            && floor($value) === $value
            && $value >= -self::SIGNED_64_BIT_BOUND
            && $value < self::SIGNED_64_BIT_BOUND
        ) {
            return (string) (int) $value;
        }

        if (! is_string($value)) {
            $this->invalidDatabaseValue(
                $label,
                $column['name'],
                'database integer must be an integer or integer string',
            );
        }

        return $this->canonicalIntegerFor(
            $label,
            $column,
            $value,
            archive: false,
        );
    }

    /**
     * Validate one canonical integer.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function importInteger(
        string $label,
        array $column,
        mixed $value,
    ): string {
        if (! is_string($value)) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                'archive integer must be a canonical decimal string',
                archive: true,
            );
        }

        $canonical = $this->canonicalIntegerFor(
            $label,
            $column,
            $value,
            archive: true,
        );

        if ($canonical !== $value) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                'archive integer is not in canonical form',
                archive: true,
            );
        }

        return $value;
    }

    /**
     * Convert one database number to a canonical decimal string.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function exportNumber(
        string $label,
        array $column,
        mixed $value,
    ): string {
        if (is_int($value)) {
            $value = (string) $value;
        } elseif (is_float($value)) {
            if (! is_finite($value)) {
                $this->invalidDatabaseValue(
                    $label,
                    $column['name'],
                    'database number must be finite',
                );
            }

            $value = Number::toString($value);
        }

        if (! is_string($value)) {
            $this->invalidDatabaseValue(
                $label,
                $column['name'],
                'database number must be numeric',
            );
        }

        return $this->canonicalNumberFor(
            $label,
            $column,
            $value,
            archive: false,
        );
    }

    /**
     * Validate one canonical decimal string.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function importNumber(
        string $label,
        array $column,
        mixed $value,
        bool $expandInteger = false,
    ): string {
        if (! is_string($value)) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                'archive number must be a canonical decimal string',
                archive: true,
            );
        }

        $canonical = $this->canonicalNumberFor(
            $label,
            $column,
            $value,
            archive: true,
        );

        if ($canonical !== $value) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                'archive number is not in canonical form',
                archive: true,
            );
        }

        // SQLite parses exponent notation through binary64 even for an exact int64.
        return $expandInteger ? ($this->signedInt64($value) ?? $value) : $value;
    }

    /**
     * Convert one database string to an archive string.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function exportString(
        string $label,
        array $column,
        mixed $value,
    ): string {
        if (! is_string($value)) {
            $this->invalidDatabaseValue(
                $label,
                $column['name'],
                'database string value must be a string',
            );
        }

        return $value;
    }

    /**
     * Validate one archive string.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function importString(
        string $label,
        array $column,
        mixed $value,
    ): string {
        if (! is_string($value)) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                'archive string value must be a string',
                archive: true,
            );
        }

        return $value;
    }

    /**
     * Convert one database binary value to its versioned wrapper.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     * @return array{__hypervel_binary: array{version: int, base64: string}}
     */
    protected function exportBinary(
        string $label,
        array $column,
        mixed $value,
    ): array {
        if (is_resource($value)) {
            try {
                $contents = stream_get_contents($value);

                if ($contents === false) {
                    $this->invalidDatabaseValue(
                        $label,
                        $column['name'],
                        'database binary stream could not be read',
                    );
                }
            } finally {
                fclose($value);
            }
        } elseif (is_string($value)) {
            $contents = $value;
        } else {
            $this->invalidDatabaseValue(
                $label,
                $column['name'],
                'database binary value must be a string or stream',
            );
        }

        return $this->encodeBinary($contents);
    }

    /**
     * Measure the projected values before JSON escaping and base64 expansion.
     *
     * @param array<array-key, mixed> $row
     */
    public static function rowBytes(array $row): int
    {
        $bytes = 0;
        foreach ($row as $value) {
            if (is_string($value)) {
                $bytes += strlen($value);
            } elseif (is_array($value)) {
                if (self::isBinaryWrapper($value) && strlen($value[self::BINARY_KEY]['base64']) % 4 === 0) {
                    $encoded = $value[self::BINARY_KEY]['base64'];
                    $padding = str_ends_with($encoded, '==') ? 2 : (int) str_ends_with($encoded, '=');
                    $bytes += intdiv(strlen($encoded) * 3, 4) - $padding;
                } else {
                    $bytes += self::rowBytes($value);
                }
            } elseif ($value !== null) {
                $bytes += is_bool($value) ? 1 : 32;
            }
        }

        return $bytes;
    }

    /**
     * Determine whether a projected value uses the archive binary representation.
     *
     * @phpstan-assert-if-true array{__hypervel_binary: array{version: int, base64: string}} $value
     */
    private static function isBinaryWrapper(mixed $value): bool
    {
        return is_array($value)
            && count($value) === 1
            && is_array($value[self::BINARY_KEY] ?? null)
            && count($value[self::BINARY_KEY]) === 2
            && ($value[self::BINARY_KEY]['version'] ?? null) === self::BINARY_VERSION
            && is_string($value[self::BINARY_KEY]['base64'] ?? null);
    }

    /**
     * Return the archive representation of exact bytes.
     *
     * Transformers use it for bytes they add to an exported row, such as a
     * body kept outside the database.
     *
     * @return array{__hypervel_binary: array{version: int, base64: string}}
     */
    public function encodeBinary(string $contents): array
    {
        return [
            self::BINARY_KEY => [
                'version' => self::BINARY_VERSION,
                'base64' => base64_encode($contents),
            ],
        ];
    }

    /**
     * Convert one versioned binary wrapper to database input.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function importBinary(
        string $driver,
        string $label,
        array $column,
        mixed $value,
    ): BinaryParameter|string {
        $decoded = $this->validateBinaryWrapper($label, $column, $value);

        if ($driver === 'sqlite') {
            return new BinaryParameter($decoded);
        }

        // PostgreSQL parses raw strings as escape-format bytea: NUL truncates
        // and backslash sequences can fail. Hex input is unambiguous.
        return $driver === 'pgsql'
            ? '\x' . bin2hex($decoded)
            : $decoded;
    }

    /**
     * Validate and decode one versioned binary wrapper.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function validateBinaryWrapper(
        string $label,
        array $column,
        mixed $value,
    ): string {
        if (! self::isBinaryWrapper($value)) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                'archive binary value has an invalid wrapper',
                archive: true,
            );
        }

        $encoded = $value[self::BINARY_KEY]['base64'];
        $decoded = base64_decode($encoded, strict: true);

        if ($decoded === false || base64_encode($decoded) !== $encoded) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                'archive binary value is not canonical base64',
                archive: true,
            );
        }

        return $decoded;
    }

    /**
     * Convert one database JSON value to valid JSON text.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function exportJson(
        string $driver,
        string $label,
        array $column,
        mixed $value,
    ): string {
        if ($driver === 'sqlite') {
            if (is_int($value)) {
                return (string) $value;
            }

            if (is_float($value)) {
                return $this->exportNumber($label, $column, $value);
            }
        }

        if (! is_string($value)) {
            $this->invalidDatabaseValue(
                $label,
                $column['name'],
                'database JSON value must be JSON text',
            );
        }

        $this->validateJsonFor(
            $label,
            $column,
            $value,
            archive: false,
        );

        return $value;
    }

    /**
     * Validate one archive JSON value.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function importJson(
        string $label,
        array $column,
        mixed $value,
    ): string {
        if (! is_string($value)) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                'archive JSON value must be JSON text',
                archive: true,
            );
        }

        $this->validateJsonFor(
            $label,
            $column,
            $value,
            archive: true,
        );

        return $value;
    }

    /**
     * Validate labeled JSON text without changing it.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function validateJsonFor(
        string $label,
        array $column,
        string $value,
        bool $archive,
    ): void {
        try {
            json_decode($value, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                "JSON value is invalid ({$exception->getMessage()})",
                $archive,
            );
        }
    }

    /**
     * Compare two native JSON values structurally.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function jsonMatches(
        string $driver,
        string $label,
        array $column,
        mixed $expected,
        mixed $actual,
    ): bool {
        if (! is_string($expected) || ! is_string($actual)) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                'canonical JSON values must be strings',
                archive: true,
            );
        }

        if ($expected === $actual) {
            return true;
        }

        return $this->jsonValuesMatch(
            $this->decodeJsonForComparison($driver, $label, $column, $expected),
            $this->decodeJsonForComparison($driver, $label, $column, $actual),
        );
    }

    /**
     * Keep JSON numbers exact while PHP decodes the object and array structure.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function decodeJsonForComparison(string $driver, string $label, array $column, string $json): mixed
    {
        // Tag strings as well as numbers so a quoted identifier can never equal a number.
        $tagged = preg_replace_callback(
            '~"(?:[^"\\\]++|\\\.)*+"|-?[0-9]++(?:\.[0-9]++)?(?:[eE][+-]?[0-9]++)?~',
            function (array $matches) use ($driver, $label, $column): string {
                $token = $matches[0];
                if ($token[0] === '"') {
                    return '"s' . substr($token, 1);
                }

                if ($driver === 'mysql' && ! $this->isMySqlJsonInteger($token)) {
                    $value = (float) $token;
                    if (! is_finite($value)) {
                        $this->invalidValueFor($label, $column['name'], 'JSON number exceeds the MySQL double range', archive: true);
                    }
                    $token = Number::toString($value);
                }

                return '"n' . $this->canonicalNumberFor($label, $column, $token, archive: true) . '"';
            },
            $json,
        );

        if ($tagged === null) {
            throw new RuntimeException(preg_last_error_msg());
        }

        return json_decode($tagged, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Determine whether MySQL stores the JSON literal as a signed or unsigned integer.
     */
    protected function isMySqlJsonInteger(string $token): bool
    {
        $negative = $token[0] === '-';
        $digits = $negative ? substr($token, 1) : $token;
        $limit = $negative ? '9223372036854775808' : '18446744073709551615';

        return ctype_digit($digits)
            && (strlen($digits) < strlen($limit)
                || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) <= 0));
    }

    /**
     * Compare two decoded JSON values.
     */
    protected function jsonValuesMatch(
        mixed $expected,
        mixed $actual,
    ): bool {
        if ($expected instanceof stdClass || $actual instanceof stdClass) {
            if (
                ! $expected instanceof stdClass
                || ! $actual instanceof stdClass
            ) {
                return false;
            }

            $expectedProperties = get_object_vars($expected);
            $actualProperties = get_object_vars($actual);
            ksort($expectedProperties);
            ksort($actualProperties);

            if (
                array_keys($expectedProperties)
                    !== array_keys($actualProperties)
            ) {
                return false;
            }

            foreach ($expectedProperties as $name => $value) {
                if (! $this->jsonValuesMatch(
                    $value,
                    $actualProperties[$name],
                )) {
                    return false;
                }
            }

            return true;
        }

        if (is_array($expected) || is_array($actual)) {
            if (
                ! is_array($expected)
                || ! is_array($actual)
                || count($expected) !== count($actual)
            ) {
                return false;
            }

            foreach ($expected as $index => $value) {
                if (! $this->jsonValuesMatch($value, $actual[$index])) {
                    return false;
                }
            }

            return true;
        }

        return $expected === $actual;
    }

    /**
     * Compare two values using destination float precision.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function floatingMatches(
        string $driver,
        string $label,
        array $column,
        mixed $expected,
        mixed $actual,
    ): bool {
        if (! is_string($expected) || ! is_string($actual)) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                'canonical floating values must be strings',
                archive: true,
            );
        }

        $typeName = strtolower(trim($column['type_name']));
        $binary32 = (
            in_array($driver, ['mysql', 'mariadb'], true)
            && $typeName === 'float'
        ) || (
            $driver === 'pgsql'
            && $typeName === 'float4'
        );

        return $this->floatKey(
            $label,
            $column,
            $expected,
            $binary32,
        ) === $this->floatKey(
            $label,
            $column,
            $actual,
            $binary32,
        );
    }

    /**
     * Return one deterministic floating-storage comparison key.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function floatKey(
        string $label,
        array $column,
        string $value,
        bool $binary32,
    ): string {
        $float = (float) $value;

        if (! is_finite($float)) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                'canonical relational number must be finite',
                archive: true,
            );
        }

        return pack($binary32 ? 'G' : 'E', $float);
    }

    /**
     * Return a signed-int64 canonical value when exactly representable.
     */
    protected function signedInt64(string $value): ?string
    {
        if (
            preg_match(
                '/^(?<sign>-?)(?<digits>\d+)(?:e(?<power>-?\d+))?$/D',
                $value,
                $matches,
            ) !== 1
        ) {
            return null;
        }

        $power = isset($matches['power'])
            ? (int) $matches['power']
            : 0;

        if ($power < 0) {
            return null;
        }

        $digits = $matches['digits'];

        if (strlen($digits) + $power > 19) {
            return null;
        }

        $integer = $digits . str_repeat('0', $power);
        $limit = $matches['sign'] === '-'
            ? '9223372036854775808'
            : '9223372036854775807';

        if (
            strlen($integer) > strlen($limit)
            || (
                strlen($integer) === strlen($limit)
                && strcmp($integer, $limit) > 0
            )
        ) {
            return null;
        }

        return $matches['sign'] === '-' ? "-{$integer}" : $integer;
    }

    /**
     * Return a canonical integer string for one labeled column set.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function canonicalIntegerFor(
        string $label,
        array $column,
        string $value,
        bool $archive,
    ): string {
        if (preg_match('/^(?<sign>[+-]?)(?<digits>\d+)$/D', $value, $matches) !== 1) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                'integer value has an invalid decimal representation',
                $archive,
            );
        }

        $digits = ltrim($matches['digits'], '0');

        if ($digits === '') {
            return '0';
        }

        return $matches['sign'] === '-' ? "-{$digits}" : $digits;
    }

    /**
     * Return a canonical decimal string for one labeled column set.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function canonicalNumberFor(
        string $label,
        array $column,
        string $value,
        bool $archive,
    ): string {
        if (
            preg_match(
                '/^(?<sign>[+-]?)(?<integer>\d+)(?:\.(?<fraction>\d*))?(?:[eE](?<exponent>[+-]?\d+))?$/D',
                $value,
                $matches,
                PREG_UNMATCHED_AS_NULL,
            ) !== 1
        ) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                'number has an invalid decimal representation',
                $archive,
            );
        }

        $fraction = $matches['fraction'] ?? '';
        $digits = ltrim($matches['integer'] . $fraction, '0');

        if ($digits === '') {
            return '0';
        }

        $trailingZeroes = strlen($digits) - strlen(rtrim($digits, '0'));
        $digits = rtrim($digits, '0');
        $exponent = $this->decimalExponentFor(
            $label,
            $column,
            $matches['exponent'],
            $archive,
        );
        $offset = $trailingZeroes - strlen($fraction);

        if (
            ($offset > 0 && $exponent > PHP_INT_MAX - $offset)
            || ($offset < 0 && $exponent < PHP_INT_MIN - $offset)
        ) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                'number exponent exceeds the PHP integer range',
                $archive,
            );
        }

        $power = $exponent + $offset;
        $canonical = ($matches['sign'] === '-' ? '-' : '') . $digits;

        return $power === 0 ? $canonical : "{$canonical}e{$power}";
    }

    /**
     * Parse one labeled decimal exponent within the runtime's integer range.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function decimalExponentFor(
        string $label,
        array $column,
        ?string $value,
        bool $archive,
    ): int {
        if ($value === null) {
            return 0;
        }

        $negative = str_starts_with($value, '-');
        $digits = ltrim($value, '+-0');

        if ($digits === '') {
            return 0;
        }

        $limit = (string) PHP_INT_MAX;

        if (
            strlen($digits) > strlen($limit)
            || (
                strlen($digits) === strlen($limit)
                && strcmp($digits, $limit) > 0
            )
        ) {
            $this->invalidValueFor(
                $label,
                $column['name'],
                'number exponent exceeds the PHP integer range',
                $archive,
            );
        }

        $exponent = (int) $digits;

        return $negative ? -$exponent : $exponent;
    }

    /**
     * Return whether the raw schema retains native JSON identity.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function isJsonColumn(array $column): bool
    {
        $typeName = $column['type_name'];

        return $this->jsonColumns[$typeName] ??= in_array(
            strtolower(trim($typeName)),
            ['json', 'jsonb'],
            true,
        );
    }

    /**
     * Normalize a native semantic string for comparison.
     *
     * @param array{name: string, type: string, type_name: string, nullable: bool} $column
     */
    protected function semanticString(
        string $driver,
        array $column,
        string $value,
    ): ?string {
        // SQLite preserves arbitrary declared type names but compares their
        // stored text exactly, so normalize only genuinely native types.
        return match (strtolower(trim($column['type_name']))) {
            'uuid' => in_array($driver, ['mariadb', 'pgsql'], true)
                ? $this->normalizeUuid($value)
                : null,
            'macaddr' => $driver === 'pgsql'
                ? $this->normalizeMac($value)
                : null,
            'inet', 'cidr' => $driver === 'pgsql'
                ? $this->normalizeInet($value)
                : null,
            default => null,
        };
    }

    /**
     * Normalize one UUID string.
     */
    protected function normalizeUuid(string $value): ?string
    {
        if (str_starts_with($value, '{') || str_ends_with($value, '}')) {
            if (
                ! str_starts_with($value, '{')
                || ! str_ends_with($value, '}')
            ) {
                return null;
            }

            $value = substr($value, 1, -1);
        }

        $value = strtolower(str_replace('-', '', $value));

        return preg_match('/^[a-f0-9]{32}$/D', $value) === 1
            ? $value
            : null;
    }

    /**
     * Normalize one MAC address string.
     */
    protected function normalizeMac(string $value): ?string
    {
        $value = strtolower(str_replace([':', '-', '.'], '', $value));

        return preg_match('/^[a-f0-9]{12}$/D', $value) === 1
            ? $value
            : null;
    }

    /**
     * Normalize one INET or CIDR string.
     */
    protected function normalizeInet(string $value): ?string
    {
        if (substr_count($value, '/') > 1) {
            return null;
        }

        $separator = strrpos($value, '/');
        $address = $separator === false
            ? $value
            : substr($value, 0, $separator);
        $prefix = $separator === false
            ? null
            : substr($value, $separator + 1);
        $packed = inet_pton($address);

        if ($packed === false) {
            $address = $this->normalizeDecimalIpv4($address);

            if ($address === null) {
                return null;
            }

            $packed = inet_pton($address);
        }

        if ($packed === false) {
            return null;
        }

        $width = strlen($packed) === 4 ? 32 : 128;

        if ($prefix === null) {
            $prefix = (string) $width;
        } elseif (
            preg_match('/^\d+$/D', $prefix) !== 1
            || (string) (int) $prefix !== $prefix
            || (int) $prefix > $width
        ) {
            return null;
        }

        return bin2hex($packed) . "/{$prefix}";
    }

    /**
     * Normalize a four-octet IPv4 spelling with decimal leading zeroes.
     */
    protected function normalizeDecimalIpv4(string $value): ?string
    {
        $octets = explode('.', $value);

        if (count($octets) !== 4) {
            return null;
        }

        foreach ($octets as &$octet) {
            if (
                preg_match('/^\d{1,3}$/D', $octet) !== 1
                || (int) $octet > 255
            ) {
                return null;
            }

            $octet = (string) (int) $octet;
        }

        unset($octet);

        return implode('.', $octets);
    }

    /**
     * Throw a typed row-value exception for one labeled column set.
     */
    protected function invalidValueFor(
        string $label,
        string $column,
        string $reason,
        bool $archive,
    ): never {
        if ($archive) {
            throw TenantImportException::invalidArchive(
                "column [{$label}.{$column}] {$reason}",
            );
        }

        $this->invalidDatabaseValue($label, $column, $reason);
    }

    /**
     * Throw a typed database row-value exception with remediation.
     */
    protected function invalidDatabaseValue(
        string $label,
        string $column,
        string $reason,
    ): never {
        throw MisconfigurationException::because(
            "tenant data row column [{$label}.{$column}] {$reason}. Correct the source schema or data, then retry the operation.",
        );
    }
}
