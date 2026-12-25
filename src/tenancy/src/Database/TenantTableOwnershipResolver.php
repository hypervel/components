<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database;

use Hypervel\Database\DatabaseManager;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;

use function in_array;
use function preg_split;
use function stripos;

class TenantTableOwnershipResolver
{
    /**
     * Confirmed ownership classifications keyed by connection and declared table.
     *
     * @var array<string, bool>
     */
    protected array $tables = [];

    /**
     * Confirmed connection co-location answers keyed by connection name.
     *
     * @var array<string, bool>
     */
    protected array $compatibleConnections = [];

    /**
     * Resolved current schema names keyed by connection name.
     *
     * @var array<string, ?string>
     */
    protected array $currentSchemas = [];

    /**
     * Create the SQL table ownership resolver.
     */
    public function __construct(
        protected DatabaseManager $database,
        protected TenantTablePolicyRegistrar $policies,
        protected TenantConnectionCompatibility $connectionCompatibility,
    ) {
    }

    /**
     * Determine whether the target table on the given connection is tenant-owned.
     */
    public function isTenantOwned(?string $connection, string $table): bool
    {
        $effectiveConnection = ($connection === null || $connection === '')
            ? $this->database->getDefaultConnection()
            : $connection;

        if ($effectiveConnection === null) {
            return false;
        }

        $target = stripos($table, ' as ') !== false
            // @phpstan-ignore offsetAccess.nonOffsetAccessible (preg_split with this fixed pattern returns a list)
            ? preg_split('/\s+as\s+/i', $table, 2)[0]
            : $table;
        $cacheKey = "{$effectiveConnection}\0{$target}";

        if (isset($this->tables[$cacheKey])) {
            return $this->tables[$cacheKey];
        }

        if (! ($this->compatibleConnections[$effectiveConnection]
            ??= $this->connectionCompatibility->sharesDatabase($effectiveConnection))) {
            return false;
        }

        $schema = $this->database->connection($effectiveConnection)->getSchemaBuilder();
        [$explicitSchema, $logicalTable] = $schema->parseSchemaAndTable($target);

        if ($explicitSchema !== null
            && $explicitSchema !== ($this->currentSchemas[$effectiveConnection] ??= $schema->getCurrentSchemaName())) {
            return false;
        }

        if ($this->policies->declaresGlobal($logicalTable)) {
            return $this->tables[$cacheKey] = false;
        }

        $columns = $schema->getColumnListing($logicalTable);

        if ($columns === []) {
            return false;
        }

        return $this->tables[$cacheKey] = in_array('tenant_id', $columns, true);
    }
}
