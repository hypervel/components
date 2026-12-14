<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Rls;

use Closure;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Schema\Builder;
use Hypervel\Support\Arr;
use Hypervel\Tenancy\Database\Graph\TenantTableGraph;
use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;

use function array_column;
use function array_diff_key;
use function array_map;
use function array_merge;
use function array_values;
use function get_object_vars;
use function implode;
use function in_array;
use function is_array;
use function is_object;
use function ksort;
use function preg_replace;
use function str_replace;
use function trim;

class RlsManager
{
    protected const POLICY_NAME = 'tenancy_isolation';

    protected const ENDPOINT_TRANSPORT_OPTIONS = [
        'host', 'port', 'connect_via_port', 'password', 'pool', 'connect_timeout',
        'sslmode', 'sslcert', 'sslkey', 'sslrootcert',
        'keepalives', 'keepalives_idle', 'keepalives_interval', 'keepalives_count',
    ];

    protected const POSTGRES_MAINTAIN_VERSION = 170000;

    /**
     * Create the PostgreSQL RLS manager.
     */
    public function __construct(
        protected DatabaseManager $database,
        protected ConfigRepository $config,
        protected TenantTableGraph $graph,
    ) {
    }

    /**
     * Ensure a package's connection is configured to receive the tenant's RLS session.
     */
    public function ensureAppliesToConnection(?string $connection, string $package): void
    {
        if ($this->config->boolean('tenancy.rls.enabled')
            && $connection !== null
            && $connection !== $this->config->string('database.default')
            && ! in_array($connection, $this->config->array('tenancy.rls.additional_connections'), true)) {
            throw MisconfigurationException::because(
                "the {$package} database connection [{$connection}] must be listed in [tenancy.rls.additional_connections], so row-level security applies the current tenant on it.",
            );
        }
    }

    /**
     * Reconcile PostgreSQL RLS ownership, policies, and grants.
     *
     * @return list<string>
     */
    public function reconcile(): array
    {
        if (! $this->config->boolean('tenancy.rls.enabled')) {
            throw MisconfigurationException::because(
                'PostgreSQL RLS is disabled. Set tenancy.rls.enabled to true before running tenancy:rls.',
            );
        }

        $runtime = $this->database->connection(
            $this->config->string('tenancy.rls.connection'),
        );
        $management = $this->database->connection(
            $this->config->string(
                'tenancy.rls.management_connection',
            ),
        );

        if (
            $runtime->getDriverName() !== 'pgsql'
            || $management->getDriverName() !== 'pgsql'
        ) {
            throw MisconfigurationException::because(
                'PostgreSQL RLS requires PostgreSQL runtime and management connections.',
            );
        }

        $serverVersion = $this->requireSupportedVersion($management);
        $this->validateRuntimeEndpoints($this->config->string('tenancy.rls.connection'));
        $ownerRole = $this->config->string(
            'tenancy.rls.owner_role',
        );
        $nodes = $this->graph->tables();
        $schema = $this->runtimeSchema($runtime);

        $runtimeIdentity = $this->connectionIdentity($runtime);
        $managementIdentity = $this->connectionIdentity($management);
        $this->validateConnectionIdentities(
            $runtimeIdentity,
            $managementIdentity,
        );
        $this->validateRolesAndSchema(
            $management,
            $runtimeIdentity['role'],
            $managementIdentity['role'],
            $ownerRole,
            $schema,
        );
        $this->validateAdditionalRuntimeConnections(
            $runtimeIdentity,
            $schema,
            $runtime->getTablePrefix(),
        );

        $tables = $this->tableFacts(
            $management,
            $nodes,
            $schema,
            $runtime->getTablePrefix(),
        );
        $this->validateOwnership(
            $tables,
            $ownerRole,
            $managementIdentity['role'],
        );

        $tenantVariable = $this->quoteLiteral(
            $management,
            $this->config->string(
                'tenancy.rls.tenant_variable',
            ),
        );
        $bypassVariable = $this->quoteLiteral(
            $management,
            $this->config->string(
                'tenancy.rls.bypass_variable',
            ),
        );
        $expectedExpression = "CASE WHEN (current_setting({$bypassVariable}::text, true))::boolean THEN true ELSE (tenant_id = (current_setting({$tenantVariable}::text))::uuid) END";
        $warnings = [];
        $callerRole = $this->callerRole($management);

        foreach ($tables as $table) {
            $warnings = [
                ...$warnings,
                ...$management->transaction(
                    fn (): array => $this->reconcileTable(
                        $management,
                        $table,
                        $runtimeIdentity['role'],
                        $managementIdentity['role'],
                        $ownerRole,
                        $expectedExpression,
                        $serverVersion,
                        $callerRole,
                    ),
                ),
            ];
        }

        return $warnings;
    }

    /**
     * Run table partition DDL in one transaction on the management connection, as the owner role.
     *
     * The owner role owns the partitioned tables, so only it may create and
     * drop their partitions, and the management role may hold it without
     * inheriting it. A partition is readable directly, without its parent's
     * policy, so before commit the runtime role and PUBLIC lose every
     * privilege on each partition the callback created, and the transaction
     * fails while the runtime role still reaches one through another role.
     * The role ends with the transaction, so it never stays on a pooled
     * connection, and inside a caller's transaction the caller's role is
     * set back afterwards.
     *
     * @template TResult
     *
     * @param Closure(Builder): TResult $callback
     * @return TResult
     */
    public function runPartitionDdl(Closure $callback): mixed
    {
        $management = $this->database->connection(
            $this->config->string('tenancy.rls.management_connection'),
        );
        $serverVersion = $this->requireSupportedVersion($management);
        $runtime = $this->database->connection($this->config->string('tenancy.rls.connection'));
        $schema = $this->runtimeSchema($runtime);
        $owner = $this->config->string('tenancy.rls.owner_role');
        $callerRole = $this->callerRole($management);

        return $management->transaction(function () use ($management, $callback, $callerRole, $schema, $owner, $serverVersion): mixed {
            $management->statement(
                'set local role '
                . $this->quoteIdentifier($owner),
            );
            $existing = $this->schemaPartitions($management, $schema, $owner);
            $result = $callback($management->getSchemaBuilder());
            $created = array_diff_key($this->schemaPartitions($management, $schema, $owner), $existing);

            if ($created !== []) {
                $this->protectPartitions($management, array_values($created), $serverVersion);
            }

            $this->restoreCallerRole($management, $callerRole);

            return $result;
        });
    }

    /**
     * Check the PostgreSQL version before using membership-level SET privileges.
     */
    protected function requireSupportedVersion(ConnectionInterface $management): int
    {
        $version = (int) $management->scalar("select current_setting('server_version_num')::integer", useReadPdo: false);
        if ($version < 160000) {
            throw MisconfigurationException::because('Tenancy row-level security requires PostgreSQL 16 or later.');
        }

        return $version;
    }

    /**
     * Return the schema containing the managed root tables.
     */
    protected function runtimeSchema(ConnectionInterface $runtime): string
    {
        $schema = $runtime
            ->getSchemaBuilder()
            ->getCurrentSchemaName();

        if ($schema === null || $schema === '') {
            throw MisconfigurationException::because(
                'the active PostgreSQL schema could not be resolved from the runtime connection.',
            );
        }

        return $schema;
    }

    /**
     * Capture the caller's role when the transaction will only release a savepoint.
     */
    protected function callerRole(ConnectionInterface $management): ?string
    {
        return $management->transactionLevel() > 0
            ? (string) $management->scalar("select current_setting('role')", useReadPdo: false)
            : null;
    }

    /**
     * Restore the caller's role before releasing a successful savepoint.
     */
    protected function restoreCallerRole(ConnectionInterface $management, ?string $role): void
    {
        if ($role !== null) {
            $management->statement('set local role ' . ($role === 'none' ? 'none' : $this->quoteIdentifier($role)));
        }
    }

    /**
     * Require all replica configurations to establish the same runtime session.
     */
    protected function validateRuntimeEndpoints(string $name): void
    {
        $parser = new ConfigurationUrlParser;
        $base = $parser->parseConfiguration($this->config->array("database.connections.{$name}"));
        if (! isset($base['read'])) {
            return;
        }

        $expected = null;
        foreach (['write', 'read'] as $side) {
            $variants = $base[$side];
            foreach (isset($variants[0]) ? $variants : [$variants] as $variant) {
                $settings = $parser->parseConfiguration(Arr::except(array_merge($base, $variant), ['read', 'write']));
                $settings = Arr::except($settings, self::ENDPOINT_TRANSPORT_OPTIONS);
                ksort($settings);

                if ($expected !== null && $settings !== $expected) {
                    throw MisconfigurationException::because("RLS connection [{$name}] must use matching session settings on every read and write endpoint.");
                }
                $expected = $settings;
            }
        }
    }

    /**
     * Return the authenticated identity of one connection.
     *
     * @return array{role: string, database: string, system_identifier: string}
     */
    protected function connectionIdentity(
        ConnectionInterface $connection,
    ): array {
        $row = $this->row(
            $connection->selectOne(
                <<<'SQL'
                    select
                        current_user as current_role,
                        session_user as session_role,
                        current_database() as database_name,
                        (pg_control_system()).system_identifier::text as system_identifier
                    SQL,
                useReadPdo: false,
            ),
            'the PostgreSQL connection identity could not be read.',
        );
        $currentRole = (string) $row['current_role'];
        $sessionRole = (string) $row['session_role'];

        if ($currentRole !== $sessionRole) {
            throw MisconfigurationException::because(
                "PostgreSQL connection [{$connection->getName()}] starts with current_user [{$currentRole}] but session_user [{$sessionRole}]. Remove the connection-time role override so tenancy:rls can verify the authenticated identity.",
            );
        }

        return [
            'role' => $currentRole,
            'database' => (string) $row['database_name'],
            'system_identifier' => (string) $row['system_identifier'],
        ];
    }

    /**
     * Validate that both connections reach the same database lineage.
     *
     * @param array{role: string, database: string, system_identifier: string} $runtime
     * @param array{role: string, database: string, system_identifier: string} $management
     */
    protected function validateConnectionIdentities(
        array $runtime,
        array $management,
    ): void {
        if ($runtime['database'] !== $management['database']) {
            throw MisconfigurationException::because(
                "RLS runtime database [{$runtime['database']}] and management database [{$management['database']}] must match.",
            );
        }

        if (
            $runtime['system_identifier']
            !== $management['system_identifier']
        ) {
            throw MisconfigurationException::because(
                'the RLS runtime and management connections belong to different PostgreSQL cluster lineages. Point both connections at the same database cluster.',
            );
        }
    }

    /**
     * Validate every additional runtime connection that receives tenant RLS state.
     *
     * @param array{role: string, database: string, system_identifier: string} $runtime
     */
    protected function validateAdditionalRuntimeConnections(
        array $runtime,
        string $runtimeSchema,
        string $runtimePrefix,
    ): void {
        foreach ($this->config->array('tenancy.rls.additional_connections') as $name) {
            $this->validateRuntimeEndpoints((string) $name);
            $connection = $this->database->connection((string) $name);
            $identity = $this->connectionIdentity($connection);

            if ($identity['database'] !== $runtime['database']) {
                throw MisconfigurationException::because(
                    "RLS additional connection [{$name}] database [{$identity['database']}] must match runtime database [{$runtime['database']}].",
                );
            }

            if ($identity['system_identifier'] !== $runtime['system_identifier']) {
                throw MisconfigurationException::because(
                    "RLS additional connection [{$name}] belongs to a different PostgreSQL cluster lineage than the runtime connection.",
                );
            }

            if ($identity['role'] !== $runtime['role']) {
                throw MisconfigurationException::because(
                    "RLS additional connection [{$name}] role [{$identity['role']}] must match runtime role [{$runtime['role']}].",
                );
            }

            $schema = $connection->getSchemaBuilder()->getCurrentSchemaName();

            if ($schema !== $runtimeSchema) {
                $actual = $schema === null || $schema === ''
                    ? 'unresolved'
                    : $schema;

                throw MisconfigurationException::because(
                    "RLS additional connection [{$name}] schema [{$actual}] must match runtime schema [{$runtimeSchema}].",
                );
            }

            $prefix = $connection->getTablePrefix();

            if ($prefix !== $runtimePrefix) {
                throw MisconfigurationException::because(
                    "RLS additional connection [{$name}] table prefix [{$prefix}] must match runtime table prefix [{$runtimePrefix}].",
                );
            }
        }
    }

    /**
     * Validate PostgreSQL role and schema privileges.
     */
    protected function validateRolesAndSchema(
        ConnectionInterface $connection,
        string $runtimeRole,
        string $managementRole,
        string $ownerRole,
        string $schema,
    ): void {
        $runtime = $this->role($connection, $runtimeRole);
        $management = $this->role($connection, $managementRole);
        $owner = $this->role($connection, $ownerRole);

        if ($runtimeRole === $ownerRole) {
            throw MisconfigurationException::because(
                "RLS runtime role [{$runtimeRole}] must not be the table-owner role.",
            );
        }

        if (
            $runtime['can_login'] !== 1
            || $runtime['superuser'] === 1
            || $runtime['bypass_rls'] === 1
        ) {
            throw MisconfigurationException::because(
                "RLS runtime role [{$runtimeRole}] must be a login role that is neither superuser nor BYPASSRLS.",
            );
        }

        if (
            $owner['can_login'] === 1
            || $owner['superuser'] === 1
            || $owner['bypass_rls'] === 1
        ) {
            throw MisconfigurationException::because(
                "RLS owner role [{$ownerRole}] must be NOLOGIN, non-superuser, and without BYPASSRLS.",
            );
        }

        if ($management['can_login'] !== 1) {
            throw MisconfigurationException::because(
                "RLS management role [{$managementRole}] must be a login role.",
            );
        }

        $privilegedRole = $connection->scalar(
            "select rolname from pg_roles where (rolsuper or rolbypassrls) and pg_has_role(?, oid, 'SET') order by rolname limit 1",
            [$runtimeRole],
            false,
        );
        if ($privilegedRole !== null) {
            throw MisconfigurationException::because("RLS runtime role [{$runtimeRole}] must not be able to assume privileged role [{$privilegedRole}].");
        }

        if ($this->hasRole($connection, $runtimeRole, $ownerRole, 'MEMBER')) {
            throw MisconfigurationException::because(
                "RLS runtime role [{$runtimeRole}] must not be a member of owner role [{$ownerRole}], directly or indirectly.",
            );
        }

        if (! $this->hasRole(
            $connection,
            $managementRole,
            $ownerRole,
            'SET',
        )) {
            throw MisconfigurationException::because(
                "RLS management role [{$managementRole}] must be able to SET ROLE [{$ownerRole}]. Grant that membership with SET TRUE.",
            );
        }

        $schemaFacts = $this->row(
            $connection->selectOne(
                <<<'SQL'
                    select
                        owner.rolname as owner,
                        has_schema_privilege(?, namespace.oid, 'USAGE')::integer as runtime_usage,
                        exists (
                            select from pg_roles as role
                            where pg_has_role(?, role.oid, 'SET')
                                and has_schema_privilege(role.oid, namespace.oid, 'CREATE')
                        )::integer as runtime_create,
                        has_schema_privilege(?, namespace.oid, 'USAGE')::integer as owner_usage,
                        has_schema_privilege(?, namespace.oid, 'CREATE')::integer as owner_create,
                        has_schema_privilege(?, namespace.oid, 'USAGE')::integer as management_usage
                    from pg_namespace as namespace
                    join pg_roles as owner on owner.oid = namespace.nspowner
                    where namespace.nspname = ?
                    SQL,
                [
                    $runtimeRole,
                    $runtimeRole,
                    $ownerRole,
                    $ownerRole,
                    $managementRole,
                    $schema,
                ],
                false,
            ),
            "PostgreSQL schema [{$schema}] does not exist on the management connection.",
        );

        if ((string) $schemaFacts['owner'] === $ownerRole) {
            throw MisconfigurationException::because(
                "RLS owner role [{$ownerRole}] must not own schema [{$schema}]. Transfer schema ownership to a separate administrative role.",
            );
        }

        if (
            (int) $schemaFacts['runtime_usage'] !== 1
            || (int) $schemaFacts['runtime_create'] === 1
        ) {
            throw MisconfigurationException::because(
                "RLS runtime role [{$runtimeRole}] must have USAGE but not CREATE on schema [{$schema}]. Adjust its effective schema grants.",
            );
        }

        if ((int) $schemaFacts['owner_usage'] !== 1) {
            throw MisconfigurationException::because(
                "RLS owner role [{$ownerRole}] must have effective USAGE on schema [{$schema}]. Grant it directly with GRANT USAGE ON SCHEMA {$schema} TO {$ownerRole}, or through an inherited role.",
            );
        }

        if ((int) $schemaFacts['owner_create'] !== 1) {
            throw MisconfigurationException::because(
                "RLS owner role [{$ownerRole}] must have effective CREATE on schema [{$schema}] so management-owned tables can be transferred to it. Grant it directly with GRANT CREATE ON SCHEMA {$schema} TO {$ownerRole}, or through an inherited role, without transferring schema ownership.",
            );
        }

        if ((int) $schemaFacts['management_usage'] !== 1) {
            throw MisconfigurationException::because(
                "RLS management role [{$managementRole}] must have effective USAGE on schema [{$schema}] so newly migrated tenant tables can be transferred to owner role [{$ownerRole}]. Grant it directly with GRANT USAGE ON SCHEMA {$schema} TO {$managementRole}, or through an inherited role.",
            );
        }
    }

    /**
     * Return one PostgreSQL role's relevant attributes.
     *
     * @return array{can_login: int, superuser: int, bypass_rls: int}
     */
    protected function role(
        ConnectionInterface $connection,
        string $role,
    ): array {
        $row = $this->row(
            $connection->selectOne(
                <<<'SQL'
                    select
                        case when rolcanlogin then 1 else 0 end as can_login,
                        case when rolsuper then 1 else 0 end as superuser,
                        case when rolbypassrls then 1 else 0 end as bypass_rls
                    from pg_roles
                    where rolname = ?
                    SQL,
                [$role],
                false,
            ),
            "PostgreSQL role [{$role}] does not exist.",
        );

        return [
            'can_login' => (int) $row['can_login'],
            'superuser' => (int) $row['superuser'],
            'bypass_rls' => (int) $row['bypass_rls'],
        ];
    }

    /**
     * Determine whether one role has a PostgreSQL role privilege.
     */
    protected function hasRole(
        ConnectionInterface $connection,
        string $role,
        string $target,
        string $privilege,
    ): bool {
        return (int) $connection->scalar(
            'select pg_has_role(?, ?, ?)::integer',
            [$role, $target, $privilege],
            false,
        ) === 1;
    }

    /**
     * Return preflighted graph table and sequence facts.
     *
     * @param list<TenantTableNode> $nodes
     * @return list<array{
     *     node: TenantTableNode,
     *     oid: int,
     *     schema: string,
     *     table: string,
     *     owner: string,
     *     rls_enabled: bool,
     *     rls_forced: bool,
     *     sequences: list<array{oid: int, schema: string, name: string, owner: string}>,
     *     partitions: list<array{oid: int, schema: string, name: string, owner: string}>
     * }>
     */
    protected function tableFacts(
        ConnectionInterface $connection,
        array $nodes,
        string $schema,
        string $prefix,
    ): array {
        $tables = [];

        foreach ($nodes as $node) {
            $table = $prefix . $node->table;
            $row = $this->row(
                $connection->selectOne(
                    <<<'SQL'
                        select
                            relation.oid::bigint as oid,
                            relation.relkind as kind,
                            owner.rolname as owner,
                            case when relation.relrowsecurity then 1 else 0 end as rls_enabled,
                            case when relation.relforcerowsecurity then 1 else 0 end as rls_forced
                        from pg_class as relation
                        join pg_namespace as namespace on namespace.oid = relation.relnamespace
                        join pg_roles as owner on owner.oid = relation.relowner
                        where namespace.nspname = ?
                            and relation.relname = ?
                            and relation.relkind in ('r', 'p')
                        SQL,
                    [$schema, $table],
                    false,
                ),
                "graph-owned table [{$schema}.{$table}] does not exist on the RLS management connection.",
            );
            $oid = (int) $row['oid'];

            $tables[] = [
                'node' => $node,
                'oid' => $oid,
                'schema' => $schema,
                'table' => $table,
                'owner' => (string) $row['owner'],
                'rls_enabled' => (int) $row['rls_enabled'] === 1,
                'rls_forced' => (int) $row['rls_forced'] === 1,
                'sequences' => $this->sequenceFacts(
                    $connection,
                    $oid,
                ),
                'partitions' => $row['kind'] === 'p'
                    ? $this->partitionFacts($connection, $oid)
                    : [],
            ];
        }

        return $tables;
    }

    /**
     * Return column-owned sequences for one table.
     *
     * @return list<array{oid: int, schema: string, name: string, owner: string}>
     */
    protected function sequenceFacts(
        ConnectionInterface $connection,
        int $tableOid,
    ): array {
        $sequences = [];
        $rows = $connection->select(
            <<<'SQL'
                select distinct
                    sequence.oid::bigint as oid,
                    namespace.nspname as schema_name,
                    sequence.relname as sequence_name,
                    owner.rolname as owner
                from pg_depend as dependency
                join pg_class as sequence
                    on sequence.oid = dependency.objid
                    and sequence.relkind = 'S'
                join pg_namespace as namespace
                    on namespace.oid = sequence.relnamespace
                join pg_roles as owner
                    on owner.oid = sequence.relowner
                where dependency.classid = 'pg_class'::regclass
                    and dependency.refclassid = 'pg_class'::regclass
                    and dependency.refobjid = ?::oid
                    and dependency.refobjsubid > 0
                    and dependency.deptype in ('a', 'i')
                order by namespace.nspname, sequence.relname
                SQL,
            [$tableOid],
            false,
        );

        foreach ($rows as $row) {
            $facts = $this->row(
                $row,
                'a PostgreSQL sequence fact could not be read.',
            );
            $sequences[] = [
                'oid' => (int) $facts['oid'],
                'schema' => (string) $facts['schema_name'],
                'name' => (string) $facts['sequence_name'],
                'owner' => (string) $facts['owner'],
            ];
        }

        return $sequences;
    }

    /**
     * Return every partition below one partitioned table, at any depth.
     *
     * @return list<array{oid: int, schema: string, name: string, owner: string}>
     */
    protected function partitionFacts(
        ConnectionInterface $connection,
        int $tableOid,
    ): array {
        $partitions = [];
        $rows = $connection->select(
            <<<'SQL'
                with recursive descendants as (
                    select inherits.inhrelid as oid
                    from pg_inherits as inherits
                    where inherits.inhparent = ?::oid
                    union all
                    select inherits.inhrelid
                    from pg_inherits as inherits
                    join descendants on descendants.oid = inherits.inhparent
                )
                select
                    relation.oid::bigint as oid,
                    namespace.nspname as schema_name,
                    relation.relname as partition_name,
                    owner.rolname as owner
                from descendants
                join pg_class as relation on relation.oid = descendants.oid
                join pg_namespace as namespace on namespace.oid = relation.relnamespace
                join pg_roles as owner on owner.oid = relation.relowner
                order by namespace.nspname, relation.relname
                SQL,
            [$tableOid],
            false,
        );

        foreach ($rows as $row) {
            $facts = $this->row(
                $row,
                'a PostgreSQL table partition fact could not be read.',
            );
            $partitions[] = [
                'oid' => (int) $facts['oid'],
                'schema' => (string) $facts['schema_name'],
                'name' => (string) $facts['partition_name'],
                'owner' => (string) $facts['owner'],
            ];
        }

        return $partitions;
    }

    /**
     * Return the descendants of partitioned roots owned by the managed role in the runtime schema.
     *
     * Partition indexes are partitions too, so the relation kind is checked.
     *
     * @return array<int, array{oid: int, schema: string, name: string, owner: string}>
     */
    protected function schemaPartitions(ConnectionInterface $connection, string $schema, string $owner): array
    {
        $partitions = [];
        $rows = $connection->select(
            <<<'SQL'
                select
                    relation.oid::bigint as oid,
                    namespace.nspname as schema_name,
                    relation.relname as partition_name,
                    pg_get_userbyid(relation.relowner) as owner
                from pg_class as root
                join pg_namespace as root_namespace on root_namespace.oid = root.relnamespace
                cross join lateral pg_partition_tree(root.oid) as tree
                join pg_class as relation on relation.oid = tree.relid
                join pg_namespace as namespace on namespace.oid = relation.relnamespace
                where root.relkind = 'p' and not root.relispartition
                    and root_namespace.nspname = ? and root.relowner = ?::regrole
                    and tree.level > 0 and relation.relkind in ('r', 'p')
                SQL,
            [$schema, $this->quoteIdentifier($owner)],
            false,
        );

        foreach ($rows as $row) {
            $facts = $this->row(
                $row,
                'a PostgreSQL table partition fact could not be read.',
            );
            $partitions[(int) $facts['oid']] = [
                'oid' => (int) $facts['oid'],
                'schema' => (string) $facts['schema_name'],
                'name' => (string) $facts['partition_name'],
                'owner' => (string) $facts['owner'],
            ];
        }

        return $partitions;
    }

    /**
     * Validate all table and sequence owners before mutation.
     *
     * @param list<array{
     *     node: TenantTableNode,
     *     oid: int,
     *     schema: string,
     *     table: string,
     *     owner: string,
     *     rls_enabled: bool,
     *     rls_forced: bool,
     *     sequences: list<array{oid: int, schema: string, name: string, owner: string}>,
     *     partitions: list<array{oid: int, schema: string, name: string, owner: string}>
     * }> $tables
     */
    protected function validateOwnership(
        array $tables,
        string $ownerRole,
        string $managementRole,
    ): void {
        foreach ($tables as $table) {
            if (
                $table['owner'] !== $ownerRole
                && $table['owner'] !== $managementRole
            ) {
                throw MisconfigurationException::because(
                    "graph-owned table [{$table['schema']}.{$table['table']}] is owned by [{$table['owner']}]. Transfer it to RLS owner [{$ownerRole}] or management role [{$managementRole}] before running tenancy:rls.",
                );
            }

            foreach ($table['sequences'] as $sequence) {
                if ($sequence['owner'] !== $table['owner']) {
                    throw MisconfigurationException::because(
                        "column-owned sequence [{$sequence['schema']}.{$sequence['name']}] is owned by [{$sequence['owner']}] while table [{$table['schema']}.{$table['table']}] is owned by [{$table['owner']}]. Align their ownership before running tenancy:rls.",
                    );
                }
            }

            foreach ($table['partitions'] as $partition) {
                if (
                    $partition['owner'] !== $ownerRole
                    && $partition['owner'] !== $managementRole
                ) {
                    throw MisconfigurationException::because(
                        "partition [{$partition['schema']}.{$partition['name']}] of graph-owned table [{$table['schema']}.{$table['table']}] is owned by [{$partition['owner']}]. Transfer it to RLS owner [{$ownerRole}] or management role [{$managementRole}] before running tenancy:rls.",
                    );
                }
            }
        }
    }

    /**
     * Reconcile one table inside its own transaction.
     *
     * @param array{
     *     node: TenantTableNode,
     *     oid: int,
     *     schema: string,
     *     table: string,
     *     owner: string,
     *     rls_enabled: bool,
     *     rls_forced: bool,
     *     sequences: list<array{oid: int, schema: string, name: string, owner: string}>,
     *     partitions: list<array{oid: int, schema: string, name: string, owner: string}>
     * } $table
     * @return list<string>
     */
    protected function reconcileTable(
        ConnectionInterface $management,
        array $table,
        string $runtimeRole,
        string $managementRole,
        string $ownerRole,
        string $expectedExpression,
        int $serverVersion,
        ?string $callerRole,
    ): array {
        $qualifiedTable = $this->qualified(
            $table['schema'],
            $table['table'],
        );

        if ($table['owner'] === $managementRole) {
            $management->statement(
                "alter table {$qualifiedTable} owner to "
                . $this->quoteIdentifier($ownerRole),
            );
        }

        // Changing a partitioned table's owner leaves its partitions' owners as they were.
        foreach ($table['partitions'] as $partition) {
            if ($partition['owner'] === $managementRole) {
                $management->statement(
                    'alter table '
                    . $this->qualified($partition['schema'], $partition['name'])
                    . ' owner to '
                    . $this->quoteIdentifier($ownerRole),
                );
            }
        }

        $management->statement(
            'set local role ' . $this->quoteIdentifier($ownerRole),
        );
        $this->ensureOwnershipMatches(
            $management,
            $table,
            $ownerRole,
        );

        $warnings = $table['node']->rlsExempt
            ? $this->reconcileExemptTable(
                $management,
                $table,
                $qualifiedTable,
            )
            : $this->reconcileProtectedTable(
                $management,
                $table,
                $qualifiedTable,
                $expectedExpression,
            );

        $this->reconcileGrants(
            $management,
            $table,
            $runtimeRole,
        );
        $this->validateEffectivePrivileges(
            $management,
            $table,
            $runtimeRole,
            $serverVersion,
        );

        $this->restoreCallerRole($management, $callerRole);

        return $warnings;
    }

    /**
     * Ensure transferred table and sequence ownership matches.
     *
     * @param array{
     *     node: TenantTableNode,
     *     oid: int,
     *     schema: string,
     *     table: string,
     *     owner: string,
     *     rls_enabled: bool,
     *     rls_forced: bool,
     *     sequences: list<array{oid: int, schema: string, name: string, owner: string}>,
     *     partitions: list<array{oid: int, schema: string, name: string, owner: string}>
     * } $table
     */
    protected function ensureOwnershipMatches(
        ConnectionInterface $connection,
        array $table,
        string $ownerRole,
    ): void {
        $owner = (string) $connection->scalar(
            'select pg_get_userbyid(relowner) from pg_class where oid = ?::oid',
            [$table['oid']],
            false,
        );

        if ($owner !== $ownerRole) {
            throw MisconfigurationException::because(
                "table [{$table['schema']}.{$table['table']}] remains owned by [{$owner}] after ownership reconciliation; expected [{$ownerRole}].",
            );
        }

        foreach ($table['sequences'] as $sequence) {
            $owner = (string) $connection->scalar(
                'select pg_get_userbyid(relowner) from pg_class where oid = ?::oid',
                [$sequence['oid']],
                false,
            );

            if ($owner !== $ownerRole) {
                throw MisconfigurationException::because(
                    "column-owned sequence [{$sequence['schema']}.{$sequence['name']}] remains owned by [{$owner}] after table ownership reconciliation; expected [{$ownerRole}].",
                );
            }
        }

        if ($table['partitions'] === []) {
            return;
        }

        $mismatched = array_column(
            $connection->select(
                <<<'SQL'
                    select namespace.nspname || '.' || relation.relname as partition_name
                    from pg_class as relation
                    join pg_namespace as namespace on namespace.oid = relation.relnamespace
                    where relation.oid = any(?::oid[])
                        and pg_get_userbyid(relation.relowner) <> ?
                    order by partition_name
                    SQL,
                [$this->oidArray($table['partitions']), $ownerRole],
                false,
            ),
            'partition_name',
        );

        if ($mismatched !== []) {
            throw MisconfigurationException::because(
                'partitions [' . implode(', ', $mismatched)
                . "] of table [{$table['schema']}.{$table['table']}] remain owned by another role after ownership reconciliation; expected [{$ownerRole}].",
            );
        }
    }

    /**
     * Reconcile one RLS-protected table.
     *
     * @param array{
     *     node: TenantTableNode,
     *     oid: int,
     *     schema: string,
     *     table: string,
     *     owner: string,
     *     rls_enabled: bool,
     *     rls_forced: bool,
     *     sequences: list<array{oid: int, schema: string, name: string, owner: string}>,
     *     partitions: list<array{oid: int, schema: string, name: string, owner: string}>
     * } $table
     * @return list<string>
     */
    protected function reconcileProtectedTable(
        ConnectionInterface $connection,
        array $table,
        string $qualifiedTable,
        string $expectedExpression,
    ): array {
        $warnings = [];
        $expectedPresent = false;

        foreach ($this->policies($connection, $table['oid']) as $policy) {
            if ($policy['name'] === self::POLICY_NAME) {
                if ($this->policyMatches(
                    $policy,
                    $expectedExpression,
                )) {
                    $expectedPresent = true;

                    continue;
                }

                $this->dropPolicy(
                    $connection,
                    self::POLICY_NAME,
                    $qualifiedTable,
                );

                continue;
            }

            if ($policy['permissive']) {
                $this->dropPolicy(
                    $connection,
                    $policy['name'],
                    $qualifiedTable,
                );
                $warnings[] = "Removed unexpected permissive policy [{$policy['name']}] from protected table [{$table['schema']}.{$table['table']}] because permissive policies can widen tenant access.";

                continue;
            }

            $warnings[] = "Preserved unexpected restrictive policy [{$policy['name']}] on protected table [{$table['schema']}.{$table['table']}]; it can narrow access but cannot widen the tenancy policy.";
        }

        if (! $expectedPresent) {
            $connection->statement(
                'create policy '
                . $this->quoteIdentifier(self::POLICY_NAME)
                . " on {$qualifiedTable} as permissive for all to public using ({$expectedExpression})",
            );
        }

        if (! $table['rls_enabled']) {
            $connection->statement(
                "alter table {$qualifiedTable} enable row level security",
            );
        }

        if (! $table['rls_forced']) {
            $connection->statement(
                "alter table {$qualifiedTable} force row level security",
            );
        }

        return $warnings;
    }

    /**
     * Reconcile one RLS-exempt table.
     *
     * @param array{
     *     node: TenantTableNode,
     *     oid: int,
     *     schema: string,
     *     table: string,
     *     owner: string,
     *     rls_enabled: bool,
     *     rls_forced: bool,
     *     sequences: list<array{oid: int, schema: string, name: string, owner: string}>,
     *     partitions: list<array{oid: int, schema: string, name: string, owner: string}>
     * } $table
     * @return list<string>
     */
    protected function reconcileExemptTable(
        ConnectionInterface $connection,
        array $table,
        string $qualifiedTable,
    ): array {
        $warnings = [];

        foreach ($this->policies($connection, $table['oid']) as $policy) {
            if ($policy['name'] === self::POLICY_NAME) {
                $this->dropPolicy(
                    $connection,
                    self::POLICY_NAME,
                    $qualifiedTable,
                );

                continue;
            }

            $warnings[] = "Preserved policy [{$policy['name']}] on RLS-exempt table [{$table['schema']}.{$table['table']}]; RLS is disabled so the policy is inert.";
        }

        if ($table['rls_forced']) {
            $connection->statement(
                "alter table {$qualifiedTable} no force row level security",
            );
        }

        if ($table['rls_enabled']) {
            $connection->statement(
                "alter table {$qualifiedTable} disable row level security",
            );
        }

        return $warnings;
    }

    /**
     * Return live policies for one table.
     *
     * @return list<array{
     *     name: string,
     *     permissive: bool,
     *     command: string,
     *     public: bool,
     *     using: null|string,
     *     check: null|string
     * }>
     */
    protected function policies(
        ConnectionInterface $connection,
        int $tableOid,
    ): array {
        $policies = [];
        $rows = $connection->select(
            <<<'SQL'
                select
                    polname as policy_name,
                    case when polpermissive then 1 else 0 end as permissive,
                    polcmd as command,
                    case when polroles = array[0::oid]::oid[] then 1 else 0 end as public,
                    pg_get_expr(polqual, polrelid) as using_expression,
                    pg_get_expr(polwithcheck, polrelid) as check_expression
                from pg_policy
                where polrelid = ?::oid
                order by polname
                SQL,
            [$tableOid],
            false,
        );

        foreach ($rows as $row) {
            $facts = $this->row(
                $row,
                'a PostgreSQL policy definition could not be read.',
            );
            $policies[] = [
                'name' => (string) $facts['policy_name'],
                'permissive' => (int) $facts['permissive'] === 1,
                'command' => (string) $facts['command'],
                'public' => (int) $facts['public'] === 1,
                'using' => $facts['using_expression'] === null
                    ? null
                    : (string) $facts['using_expression'],
                'check' => $facts['check_expression'] === null
                    ? null
                    : (string) $facts['check_expression'],
            ];
        }

        return $policies;
    }

    /**
     * Determine whether a live policy matches the package definition.
     *
     * @param array{
     *     name: string,
     *     permissive: bool,
     *     command: string,
     *     public: bool,
     *     using: null|string,
     *     check: null|string
     * } $policy
     */
    protected function policyMatches(
        array $policy,
        string $expectedExpression,
    ): bool {
        return $policy['permissive']
            && $policy['command'] === '*'
            && $policy['public']
            && $policy['check'] === null
            && $policy['using'] !== null
            && $this->normalizeExpression($policy['using'])
                === $this->normalizeExpression($expectedExpression);
    }

    /**
     * Normalize PostgreSQL expression whitespace.
     */
    protected function normalizeExpression(string $expression): string
    {
        return preg_replace('/\s+/', ' ', trim($expression))
            ?? trim($expression);
    }

    /**
     * Drop one policy from a table.
     */
    protected function dropPolicy(
        ConnectionInterface $connection,
        string $policy,
        string $qualifiedTable,
    ): void {
        $connection->statement(
            'drop policy '
            . $this->quoteIdentifier($policy)
            . " on {$qualifiedTable}",
        );
    }

    /**
     * Reconcile direct runtime table and sequence grants.
     *
     * @param array{
     *     node: TenantTableNode,
     *     oid: int,
     *     schema: string,
     *     table: string,
     *     owner: string,
     *     rls_enabled: bool,
     *     rls_forced: bool,
     *     sequences: list<array{oid: int, schema: string, name: string, owner: string}>,
     *     partitions: list<array{oid: int, schema: string, name: string, owner: string}>
     * } $table
     */
    protected function reconcileGrants(
        ConnectionInterface $connection,
        array $table,
        string $runtimeRole,
    ): void {
        $role = $this->quoteIdentifier($runtimeRole);
        $qualifiedTable = $this->qualified(
            $table['schema'],
            $table['table'],
        );
        $connection->statement(
            "revoke all privileges on table {$qualifiedTable} from {$role}",
        );
        $connection->statement(
            "grant select, insert, update, delete on table {$qualifiedTable} to {$role}",
        );

        // Partition rows are reachable only through the parent, where its policy applies.
        if ($table['partitions'] !== []) {
            $connection->statement(
                'revoke all privileges on table '
                . implode(', ', array_map(
                    fn (array $partition): string => $this->qualified(
                        $partition['schema'],
                        $partition['name'],
                    ),
                    $table['partitions'],
                ))
                . " from {$role}",
            );
        }

        foreach ($table['sequences'] as $sequence) {
            $qualifiedSequence = $this->qualified(
                $sequence['schema'],
                $sequence['name'],
            );
            $connection->statement(
                "revoke all privileges on sequence {$qualifiedSequence} from {$role}",
            );
            $connection->statement(
                "grant usage, select on sequence {$qualifiedSequence} to {$role}",
            );
        }
    }

    /**
     * Revoke the runtime role's and PUBLIC's privileges on new partitions, then verify none remain.
     *
     * Revoking covers direct grants and default privileges. A grant the
     * runtime role inherits through another role survives it and fails here.
     *
     * @param list<array{oid: int, schema: string, name: string, owner: string}> $partitions
     */
    protected function protectPartitions(
        ConnectionInterface $connection,
        array $partitions,
        int $serverVersion,
    ): void {
        $runtimeRole = (string) $this->database
            ->connection($this->config->string('tenancy.rls.connection'))
            ->scalar('select current_user', useReadPdo: false);
        $connection->statement(
            'revoke all privileges on table '
            . implode(', ', array_map(
                fn (array $partition): string => $this->qualified(
                    $partition['schema'],
                    $partition['name'],
                ),
                $partitions,
            ))
            . ' from public, ' . $this->quoteIdentifier($runtimeRole),
        );
        $reachable = $this->reachablePartitions(
            $connection,
            $partitions,
            $runtimeRole,
            $serverVersion,
        );

        if ($reachable !== []) {
            throw MisconfigurationException::because(
                "RLS runtime role [{$runtimeRole}] still holds privileges on new partitions ["
                . implode(', ', $reachable)
                . '] after they were revoked. Revoke the grant it inherits through another role, so tenant rows are reachable only through the parent\'s policy.',
            );
        }
    }

    /**
     * Validate the runtime role's effective table and sequence privileges.
     *
     * @param array{
     *     node: TenantTableNode,
     *     oid: int,
     *     schema: string,
     *     table: string,
     *     owner: string,
     *     rls_enabled: bool,
     *     rls_forced: bool,
     *     sequences: list<array{oid: int, schema: string, name: string, owner: string}>,
     *     partitions: list<array{oid: int, schema: string, name: string, owner: string}>
     * } $table
     */
    protected function validateEffectivePrivileges(
        ConnectionInterface $connection,
        array $table,
        string $runtimeRole,
        int $serverVersion,
    ): void {
        $maintain = $serverVersion >= self::POSTGRES_MAINTAIN_VERSION
            ? "bool_or(has_table_privilege(role.oid, input.relation, 'MAINTAIN'))::integer"
            : '0';
        $privileges = $this->row(
            $connection->selectOne(
                <<<SQL
                    select
                        has_table_privilege(input.runtime_role, input.relation, 'SELECT')::integer as can_select,
                        has_table_privilege(input.runtime_role, input.relation, 'INSERT')::integer as can_insert,
                        has_table_privilege(input.runtime_role, input.relation, 'UPDATE')::integer as can_update,
                        has_table_privilege(input.runtime_role, input.relation, 'DELETE')::integer as can_delete,
                        bool_or(has_table_privilege(role.oid, input.relation, 'TRUNCATE'))::integer as can_truncate,
                        bool_or(has_table_privilege(role.oid, input.relation, 'REFERENCES'))::integer as can_reference,
                        bool_or(has_table_privilege(role.oid, input.relation, 'TRIGGER'))::integer as can_trigger,
                        {$maintain} as can_maintain,
                        bool_or(has_table_privilege(
                            role.oid,
                            input.relation,
                            'SELECT WITH GRANT OPTION, INSERT WITH GRANT OPTION, UPDATE WITH GRANT OPTION, DELETE WITH GRANT OPTION'
                        ))::integer as table_grant_option,
                        bool_or(has_any_column_privilege(role.oid, input.relation, 'REFERENCES'))::integer as column_references,
                        bool_or(has_any_column_privilege(
                            role.oid,
                            input.relation,
                            'SELECT WITH GRANT OPTION, INSERT WITH GRANT OPTION, UPDATE WITH GRANT OPTION'
                        ))::integer as column_grant_option
                    from (values (?::name, ?::oid)) as input(runtime_role, relation)
                    join pg_roles as role on pg_has_role(input.runtime_role, role.oid, 'SET')
                    group by input.runtime_role, input.relation
                    SQL,
                [$runtimeRole, $table['oid']],
                false,
            ),
            "effective privileges could not be read for table [{$table['schema']}.{$table['table']}].",
        );
        $missing = [];

        foreach ([
            'can_select' => 'SELECT',
            'can_insert' => 'INSERT',
            'can_update' => 'UPDATE',
            'can_delete' => 'DELETE',
        ] as $field => $name) {
            if ((int) $privileges[$field] !== 1) {
                $missing[] = $name;
            }
        }

        if ($missing !== []) {
            throw MisconfigurationException::because(
                "RLS runtime role [{$runtimeRole}] lacks effective "
                . implode('/', $missing)
                . " on table [{$table['schema']}.{$table['table']}]. Grant the missing table DML privileges.",
            );
        }

        $forbidden = [];

        foreach ([
            'can_truncate' => 'TRUNCATE',
            'can_reference' => 'REFERENCES',
            'can_trigger' => 'TRIGGER',
            'can_maintain' => 'MAINTAIN',
        ] as $field => $name) {
            if ((int) $privileges[$field] === 1) {
                $forbidden[] = $name;
            }
        }

        if ((int) $privileges['column_references'] === 1) {
            $forbidden[] = 'column REFERENCES';
        }

        if ($forbidden !== []) {
            throw MisconfigurationException::because(
                "RLS runtime role [{$runtimeRole}] has forbidden effective "
                . implode('/', $forbidden)
                . " authority on table [{$table['schema']}.{$table['table']}]. Revoke the direct, inherited, or PUBLIC grant that supplies it.",
            );
        }

        if (
            (int) $privileges['table_grant_option'] === 1
            || (int) $privileges['column_grant_option'] === 1
        ) {
            throw MisconfigurationException::because(
                "RLS runtime role [{$runtimeRole}] can grant allowed privileges onward from table [{$table['schema']}.{$table['table']}]. Revoke the grant option or the inherited role grant that supplies it.",
            );
        }

        foreach ($table['sequences'] as $sequence) {
            $this->validateSequencePrivileges(
                $connection,
                $sequence,
                $runtimeRole,
            );
        }

        $this->validatePartitionPrivileges(
            $connection,
            $table,
            $runtimeRole,
            $serverVersion,
        );
    }

    /**
     * Validate the runtime role's effective privileges on one sequence.
     *
     * @param array{oid: int, schema: string, name: string, owner: string} $sequence
     */
    protected function validateSequencePrivileges(
        ConnectionInterface $connection,
        array $sequence,
        string $runtimeRole,
    ): void {
        $privileges = $this->row(
            $connection->selectOne(
                <<<'SQL'
                    select
                        has_sequence_privilege(input.runtime_role, input.sequence, 'USAGE')::integer as can_use,
                        has_sequence_privilege(input.runtime_role, input.sequence, 'SELECT')::integer as can_select,
                        bool_or(has_sequence_privilege(role.oid, input.sequence, 'UPDATE'))::integer as can_update,
                        bool_or(has_sequence_privilege(
                            role.oid, input.sequence, 'USAGE WITH GRANT OPTION, SELECT WITH GRANT OPTION'
                        ))::integer as grant_option
                    from (values (?::name, ?::oid)) as input(runtime_role, sequence)
                    join pg_roles as role on pg_has_role(input.runtime_role, role.oid, 'SET')
                    group by input.runtime_role, input.sequence
                    SQL,
                [$runtimeRole, $sequence['oid']],
                false,
            ),
            "effective privileges could not be read for sequence [{$sequence['schema']}.{$sequence['name']}].",
        );

        if (
            (int) $privileges['can_use'] !== 1
            || (int) $privileges['can_select'] !== 1
        ) {
            throw MisconfigurationException::because(
                "RLS runtime role [{$runtimeRole}] must have effective USAGE and SELECT on sequence [{$sequence['schema']}.{$sequence['name']}].",
            );
        }

        if ((int) $privileges['can_update'] === 1) {
            throw MisconfigurationException::because(
                "RLS runtime role [{$runtimeRole}] must not have effective UPDATE on sequence [{$sequence['schema']}.{$sequence['name']}]. Revoke the direct, inherited, or PUBLIC grant that supplies it.",
            );
        }

        if ((int) $privileges['grant_option'] === 1) {
            throw MisconfigurationException::because(
                "RLS runtime role [{$runtimeRole}] can grant sequence privileges onward from [{$sequence['schema']}.{$sequence['name']}]. Revoke the grant option or the inherited role grant that supplies it.",
            );
        }
    }

    /**
     * Validate that the runtime role holds no privilege on a table's partitions.
     *
     * A partition is readable directly without its parent's policy.
     *
     * @param array{
     *     node: TenantTableNode,
     *     oid: int,
     *     schema: string,
     *     table: string,
     *     owner: string,
     *     rls_enabled: bool,
     *     rls_forced: bool,
     *     sequences: list<array{oid: int, schema: string, name: string, owner: string}>,
     *     partitions: list<array{oid: int, schema: string, name: string, owner: string}>
     * } $table
     */
    protected function validatePartitionPrivileges(
        ConnectionInterface $connection,
        array $table,
        string $runtimeRole,
        int $serverVersion,
    ): void {
        if ($table['partitions'] === []) {
            return;
        }

        $reachable = $this->reachablePartitions(
            $connection,
            $table['partitions'],
            $runtimeRole,
            $serverVersion,
        );

        if ($reachable !== []) {
            throw MisconfigurationException::because(
                "RLS runtime role [{$runtimeRole}] holds privileges on partitions ["
                . implode(', ', $reachable)
                . "] of table [{$table['schema']}.{$table['table']}]. Revoke the direct, inherited, or PUBLIC grant that supplies them, so tenant rows are reachable only through the parent's policy.",
            );
        }
    }

    /**
     * Return the partitions the runtime role holds any privilege on, by any route.
     *
     * @param list<array{oid: int, schema: string, name: string, owner: string}> $partitions
     * @return list<string>
     */
    protected function reachablePartitions(
        ConnectionInterface $connection,
        array $partitions,
        string $runtimeRole,
        int $serverVersion,
    ): array {
        return array_column(
            $connection->select(
                <<<'SQL'
                    select namespace.nspname || '.' || relation.relname as partition_name
                    from pg_class as relation
                    join pg_namespace as namespace on namespace.oid = relation.relnamespace
                    where relation.oid = any(?::oid[])
                        and exists (
                            select from pg_roles as role
                            where pg_has_role(?, role.oid, 'SET')
                                and (has_table_privilege(role.oid, relation.oid, ?)
                                    or has_any_column_privilege(role.oid, relation.oid, 'SELECT, INSERT, UPDATE, REFERENCES'))
                        )
                    order by partition_name
                    SQL,
                [
                    $this->oidArray($partitions),
                    $runtimeRole,
                    'SELECT, INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER'
                        . ($serverVersion >= self::POSTGRES_MAINTAIN_VERSION ? ', MAINTAIN' : ''),
                ],
                false,
            ),
            'partition_name',
        );
    }

    /**
     * Quote one PostgreSQL identifier.
     */
    protected function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    /**
     * Return one schema-qualified PostgreSQL identifier.
     */
    protected function qualified(string $schema, string $name): string
    {
        return $this->quoteIdentifier($schema)
            . '.'
            . $this->quoteIdentifier($name);
    }

    /**
     * Return a PostgreSQL oid array literal for relations.
     *
     * @param list<array{oid: int, schema: string, name: string, owner: string}> $relations
     */
    protected function oidArray(array $relations): string
    {
        return '{' . implode(',', array_column($relations, 'oid')) . '}';
    }

    /**
     * Quote one PostgreSQL string literal.
     */
    protected function quoteLiteral(
        ConnectionInterface $connection,
        string $value,
    ): string {
        return $connection->escape($value);
    }

    /**
     * Normalize one database result row.
     *
     * @return array<string, mixed>
     */
    protected function row(mixed $row, string $failure): array
    {
        if (is_object($row)) {
            return get_object_vars($row);
        }

        if (is_array($row)) {
            return $row;
        }

        throw MisconfigurationException::because($failure);
    }
}
