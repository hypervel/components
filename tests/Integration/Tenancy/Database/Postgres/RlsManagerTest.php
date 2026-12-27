<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Database\Postgres;

use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Filesystem\Factory as FilesystemFactory;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\QueryException;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Validator;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Cache\TenantAccessCache;
use Hypervel\Tenancy\Concerns\HasTenantAccessGrants;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Console\PruneCredentialsCommand;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\TenantArchiveParticipant;
use Hypervel\Tenancy\Database\Archive\TenantArchiveResult;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Database\Graph\FrameworkGlobalTables;
use Hypervel\Tenancy\Database\Graph\TenantTableGraph;
use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Database\Purge\TenantExternalStatePurger;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Database\Rls\RlsManager;
use Hypervel\Tenancy\Database\Rls\RlsSessionConfigurator;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantAccessGrant;
use Hypervel\Tenancy\Models\TenantPurgeRecord;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tenancy\Validation\TenantPresenceConditions;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Integration\Tenancy\Fixtures\InteractsWithTenancyDatabases;
use Hypervel\Validation\Rule;
use Hypervel\Validation\Validator as BaseValidator;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use stdClass;

use function array_column;
use function array_map;
use function bin2hex;
use function implode;
use function ksort;
use function random_bytes;
use function str_repeat;

#[RequiresDatabase('pgsql')]
class RlsManagerTest extends TestCase
{
    use InteractsWithTenancyDatabases;
    use VerifiesDoubles;

    protected string $schema;

    protected string $runtimeRole;

    protected string $managementRole;

    protected string $ownerRole;

    protected string $adminConnection;

    protected string $runtimeConnection;

    protected string $managementConnection;

    protected DatabaseManager $database;

    protected ConnectionInterface $admin;

    protected TenancyManager $tenancy;

    protected bool $rolesCreated = false;

    /**
     * @var list<string>
     */
    protected array $additionalRoles = [];

    /**
     * @var list<string>
     */
    protected array $additionalSchemas = [];

    /**
     * Configure isolated PostgreSQL identities before services resolve them.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $suffix = bin2hex(random_bytes(5));
        $this->schema = "tenancy_rls_{$suffix}";
        $this->runtimeRole = "tenancy_runtime_{$suffix}";
        $this->managementRole = "tenancy_management_{$suffix}";
        $this->ownerRole = "tenancy_owner_{$suffix}";
        $this->runtimeConnection = "tenancy-runtime-{$suffix}";
        $this->managementConnection = "tenancy-management-{$suffix}";

        $config = $app->make('config');
        $this->adminConnection = $config->string('database.default');
        $base = (new ConfigurationUrlParser)->parseConfiguration(
            $config->array("database.connections.{$this->adminConnection}"),
        );
        $runtime = $base;
        $runtime['username'] = $this->runtimeRole;
        $runtime['password'] = 'tenancy-test';
        $runtime['search_path'] = ['$user', $this->schema];
        $runtime['read'] = [];
        $runtime['write'] = [];
        $management = $base;
        $management['username'] = $this->managementRole;
        $management['password'] = 'tenancy-test';
        $management['search_path'] = ['$user', $this->schema];

        $config->set([
            "database.connections.{$this->runtimeConnection}" => $runtime,
            "database.connections.{$this->managementConnection}" => $management,
            'tenancy.rls.enabled' => true,
            'tenancy.rls.additional_connections' => [],
            'tenancy.rls.management_connection' => $this->managementConnection,
            'tenancy.rls.owner_role' => $this->ownerRole,
            'tenancy.rls.tenant_variable' => 'app.current_tenant',
            'tenancy.rls.bypass_variable' => 'app.tenant_bypass',
        ]);
    }

    /**
     * Create isolated PostgreSQL roles and schema inside the test coroutine.
     */
    protected function setUpInCoroutine(): void
    {
        $this->database = $this->app->make(DatabaseManager::class);
        $this->admin = $this->database->connection($this->adminConnection);
        $this->assertTenancyDatabaseEngine($this->admin, 'pgsql');
        $this->admin->statement(
            "create role {$this->runtimeRole} login password 'tenancy-test'",
        );
        $this->admin->statement(
            "create role {$this->managementRole} login noinherit password 'tenancy-test'",
        );
        $this->admin->statement(
            "create role {$this->ownerRole} nologin",
        );
        $this->rolesCreated = true;
        $this->admin->statement(
            "create schema {$this->schema}",
        );
        $this->admin->statement(
            "grant usage on schema {$this->schema} to {$this->runtimeRole}",
        );
        $this->admin->statement(
            "grant usage on schema {$this->schema} to {$this->managementRole}",
        );
        $this->admin->statement(
            "grant usage, create on schema {$this->schema} to {$this->ownerRole}",
        );
        $this->admin->statement(
            "grant {$this->ownerRole} to {$this->managementRole} with inherit false, set true",
        );

        $config = $this->app->make(ConfigRepository::class);
        $config->set('database.default', $this->runtimeConnection);

        $this->tenancy = new TenancyManager(
            Double::for(TenantRepository::class)->strict(),
            $config,
            $this->app,
        );
        PdoConnection::configureSessionUsing(
            new RlsSessionConfigurator(
                $this->tenancy,
                $config,
            ),
        );
    }

    /**
     * Remove every PostgreSQL object and role created by the test.
     */
    protected function tearDownInCoroutine(): void
    {
        $this->app->make(ConfigRepository::class)->set(
            'database.default',
            $this->adminConnection,
        );

        if (! $this->rolesCreated) {
            return;
        }

        $this->database->purge($this->runtimeConnection);
        $this->database->purge($this->managementConnection);

        foreach ($this->additionalSchemas as $schema) {
            $this->admin->statement(
                "drop schema if exists {$schema} cascade",
            );
        }

        $this->admin->statement(
            "drop schema if exists {$this->schema} cascade",
        );

        foreach ([
            ...$this->additionalRoles,
            $this->runtimeRole,
            $this->managementRole,
            $this->ownerRole,
        ] as $role) {
            $this->admin->statement("drop owned by {$role}");
            $this->admin->statement("drop role {$role}");
        }

        $this->rolesCreated = false;
    }

    /**
     * Assert reconciliation establishes stable policy, ownership, grants, and isolation.
     */
    public function testReconcilesProtectedAndExemptTablesIdempotently(): void
    {
        $this->createTable(
            'protected_records',
            identity: true,
        );
        $this->createTable(
            'registry_records',
            exempt: true,
        );
        $manager = $this->manager([
            $this->node('protected_records'),
            $this->node('registry_records', exempt: true),
        ]);

        $management = $this->database->connection($this->managementConnection);
        $management->transaction(function () use ($manager, $management): void {
            $this->assertSame([], $manager->reconcile());
            $this->assertSame($this->managementRole, $management->scalar('select current_user', useReadPdo: false));
        });

        $protected = $this->relation('protected_records');
        $registry = $this->relation('registry_records');
        $this->assertSame($this->ownerRole, $protected->owner);
        $this->assertSame(1, (int) $protected->rls_enabled);
        $this->assertSame(1, (int) $protected->rls_forced);
        $this->assertSame($this->ownerRole, $registry->owner);
        $this->assertSame(0, (int) $registry->rls_enabled);
        $this->assertSame(0, (int) $registry->rls_forced);

        $policy = $this->policy('protected_records');
        $this->assertSame('tenancy_isolation', $policy->policy_name);
        $this->assertSame('*', $policy->command);
        $this->assertSame(1, (int) $policy->permissive);
        $this->assertSame(1, (int) $policy->public);
        $this->assertNull($policy->check_expression);
        $this->assertStringContainsString(
            "current_setting('app.tenant_bypass'::text, true)",
            $policy->using_expression,
        );
        $this->assertStringContainsString(
            "tenant_id = (current_setting('app.current_tenant'::text))::uuid",
            $policy->using_expression,
        );

        $policyOid = (int) $policy->oid;
        $this->assertRuntimeTablePrivileges(
            (int) $protected->oid,
        );
        $this->assertRuntimeSequencePrivileges(
            (int) $protected->oid,
        );

        $tenantA = '0198f848-eac7-7ca4-88f8-a4ec57724d11';
        $tenantB = '0198f848-eac7-7ca4-88f8-a4ec57724d12';
        $this->admin->insert(
            "insert into {$this->schema}.protected_records (tenant_id, value) values (?, ?), (?, ?)",
            [$tenantA, 'A', $tenantB, 'B'],
        );
        $runtime = $this->database->connection(
            $this->runtimeConnection,
        );

        try {
            $runtime->select(
                "select value from {$this->schema}.protected_records",
            );
            $this->fail(
                'Expected protected access without tenant context to fail.',
            );
        } catch (QueryException $exception) {
            $this->assertSame('22P02', $exception->getCode(), $exception->getMessage());
        }

        $tenant = (new Tenant)
            ->newInstance([], true)
            ->setRawAttributes(['id' => $tenantA], true);
        $values = $this->tenancy->forTenant(
            $tenant,
            fn (): array => array_column(
                $runtime->select(
                    "select value from {$this->schema}.protected_records order by value",
                ),
                'value',
            ),
        );
        $this->assertSame(['A'], $values);

        $this->enableTenantPresenceValidation();
        $table = "{$this->runtimeConnection}.protected_records";
        $errors = $this->tenancy->forTenant($tenant, fn () => Validator::make(
            ['existing' => 'A', 'duplicate' => 'A', 'available' => 'B'],
            [
                'existing' => [Rule::exists($table, 'value')],
                'duplicate' => [Rule::unique($table, 'value')],
                'available' => [Rule::unique($table, 'value')],
            ],
        )->errors());
        $this->assertSame(['duplicate'], $errors->keys());

        $values = $this->tenancy->withoutTenantScope(
            fn (): array => array_column(
                $runtime->select(
                    "select value from {$this->schema}.protected_records order by value",
                ),
                'value',
            ),
        );
        $this->assertSame(['A', 'B'], $values);

        $this->assertSame([], $manager->reconcile());
        $this->assertSame(
            $policyOid,
            (int) $this->policy('protected_records')->oid,
        );
    }

    #[Group('tenancy-security-invariant-write-ownership')]
    public function testEnforcesCrossTenantWriteUpdateAndDeleteIsolationUnderRls(): void
    {
        $this->createTable('protected_records', identity: true);
        $this->assertSame([], $this->manager([$this->node('protected_records')])->reconcile());

        $tenantA = '0198f848-eac7-7ca4-88f8-a4ec57724d11';
        $tenantB = '0198f848-eac7-7ca4-88f8-a4ec57724d12';
        $this->admin->insert(
            "insert into {$this->schema}.protected_records (tenant_id, value) values (?, ?), (?, ?)",
            [$tenantA, 'A', $tenantB, 'B'],
        );

        $runtime = $this->database->connection($this->runtimeConnection);

        $this->tenancy->forTenant($this->tenant($tenantA), function () use ($runtime, $tenantA, $tenantB): void {
            // A foreign-tenant insert fails the policy, whose USING expression also checks new rows.
            try {
                $runtime->insert(
                    "insert into {$this->schema}.protected_records (tenant_id, value) values (?, ?)",
                    [$tenantB, 'forged'],
                );
                $this->fail('Expected cross-tenant INSERT to violate PostgreSQL RLS.');
            } catch (QueryException $exception) {
                $this->assertSame('42501', $exception->getCode(), $exception->getMessage());
            }

            // Updating a foreign-tenant row is filtered out by USING.
            $this->assertSame(0, $runtime->update(
                "update {$this->schema}.protected_records set value = ? where tenant_id = ?",
                ['tampered', $tenantB],
            ));

            // Reassigning an owned row to another tenant fails the policy, whose USING expression also checks new rows.
            try {
                $runtime->update(
                    "update {$this->schema}.protected_records set tenant_id = ? where tenant_id = ?",
                    [$tenantB, $tenantA],
                );
                $this->fail('Expected cross-tenant ownership reassignment UPDATE to violate PostgreSQL RLS.');
            } catch (QueryException $exception) {
                $this->assertSame('42501', $exception->getCode(), $exception->getMessage());
            }

            // Deleting a foreign-tenant row is filtered out by USING.
            $this->assertSame(0, $runtime->delete(
                "delete from {$this->schema}.protected_records where tenant_id = ?",
                [$tenantB],
            ));
        });

        $rows = array_map(
            static fn (object $row): array => ['tenant_id' => $row->tenant_id, 'value' => $row->value],
            $this->admin->select("select tenant_id, value from {$this->schema}.protected_records order by value"),
        );

        $this->assertSame([
            ['tenant_id' => $tenantA, 'value' => 'A'],
            ['tenant_id' => $tenantB, 'value' => 'B'],
        ], $rows);
    }

    /**
     * Assert table partitions are owned with their parent and reachable only through its policy.
     */
    public function testReconcilesTablePartitionsThroughTheirParent(): void
    {
        $this->admin->statement(
            "create table {$this->schema}.tenants (id uuid primary key)",
        );
        $this->admin->statement(
            "alter table {$this->schema}.tenants owner to {$this->managementRole}",
        );
        $this->createPartitionedTable('partitioned_records');
        $this->admin->statement(
            "alter table {$this->schema}.partitioned_records add foreign key (tenant_id) references {$this->schema}.tenants (id) on delete restrict",
        );
        $this->admin->statement(
            "grant select on {$this->schema}.partitioned_records_high_leaf to {$this->runtimeRole}",
        );
        $this->app->make(ConfigRepository::class)->set([
            'tenancy.tenant_model' => Tenant::class,
            'tenancy.schema.global_tables' => [],
            'tenancy.schema.global_references' => [],
            'tenancy.schema.global_morphs' => [],
        ]);
        $config = $this->app->make(ConfigRepository::class);
        $policies = new TenantTablePolicyRegistrar($config);
        $policies->register('test', new TenantTablePolicy(
            table: 'tenants',
            rlsExempt: true,
        ));
        $graph = new TenantTableGraph(
            $this->database,
            $config,
            $policies,
            $this->app,
            new FrameworkGlobalTables($config),
        );

        $this->assertSame(
            ['tenants', 'partitioned_records'],
            array_column($graph->tables(), 'table'),
        );

        $manager = new RlsManager(
            $this->database,
            $this->app->make(ConfigRepository::class),
            $graph,
            $this->app->make(ConnectionFactory::class),
        );

        $this->assertSame([], $manager->reconcile());

        $tenantA = '0198f848-eac7-7ca4-88f8-a4ec57724d11';
        $tenantB = '0198f848-eac7-7ca4-88f8-a4ec57724d12';
        $this->admin->insert(
            "insert into {$this->schema}.tenants (id) values (?), (?)",
            [$tenantA, $tenantB],
        );
        $this->admin->insert(
            "insert into {$this->schema}.partitioned_records (id, tenant_id, value) values (?, ?, ?), (?, ?, ?), (?, ?, ?)",
            [
                '10000000-0000-7000-8000-000000000000', $tenantA, 'A low',
                'f0000000-0000-7000-8000-000000000000', $tenantA, 'A high',
                'f1000000-0000-7000-8000-000000000000', $tenantB, 'B high',
            ],
        );
        $runtime = $this->database->connection($this->runtimeConnection);

        foreach ([
            'partitioned_records_low',
            'partitioned_records_high',
            'partitioned_records_high_leaf',
        ] as $partition) {
            $relation = $this->relation($partition);
            $this->assertSame($this->ownerRole, $relation->owner);
            $this->assertSame(0, (int) $this->admin->scalar(
                "select has_table_privilege(?, ?::oid, 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER')::integer",
                [$this->runtimeRole, (int) $relation->oid],
            ));

            try {
                $this->tenancy->forTenant(
                    $this->tenant($tenantA),
                    fn (): array => $runtime->select(
                        "select value from {$this->schema}.{$partition}",
                    ),
                );
                $this->fail("Expected direct runtime access to [{$partition}] to fail.");
            } catch (QueryException $exception) {
                $this->assertSame('42501', $exception->getCode(), $exception->getMessage());
            }
        }

        $this->assertSame(
            ['A high', 'A low'],
            $this->tenancy->forTenant(
                $this->tenant($tenantA),
                fn (): array => array_column(
                    $runtime->select(
                        "select value from {$this->schema}.partitioned_records order by value",
                    ),
                    'value',
                ),
            ),
        );
        $this->assertSame([], $manager->reconcile());
    }

    /**
     * Assert PostgreSQL RLS and purge operate end-to-end on incrementing integer primary keys.
     */
    public function testReconcilesAndPurgesIntegerPrimaryKeyTableUnderRls(): void
    {
        $this->createTenantsTable();
        $this->admin->statement(<<<SQL
            create table {$this->schema}.tenant_purge_records (
                id uuid primary key,
                target_tenant_id uuid not null,
                table_stats jsonb not null default '{}',
                cleaner_progress jsonb not null default '{}',
                completed_at timestamp null,
                created_at timestamp null,
                updated_at timestamp null
            )
            SQL);
        $this->admin->statement("grant select, insert, update, delete on {$this->schema}.tenant_purge_records to {$this->runtimeRole}");
        $this->admin->statement(<<<SQL
            create table {$this->schema}.integer_records (
                id bigserial primary key,
                tenant_id uuid not null references {$this->schema}.tenants (id) on delete restrict,
                value text not null
            )
            SQL);
        $this->admin->statement("create index integer_records_tenant_id_index on {$this->schema}.integer_records (tenant_id, id)");
        $this->admin->statement("alter table {$this->schema}.integer_records owner to {$this->managementRole}");

        $config = $this->app->make(ConfigRepository::class);
        $config->set([
            'tenancy.tenant_model' => Tenant::class,
            'tenancy.roles' => [],
            'tenancy.resolvers.path.allowed_binding_fields' => [],
            'tenancy.schema.global_tables' => ['tenant_purge_records'],
            'tenancy.schema.global_references' => [],
            'tenancy.schema.global_morphs' => [],
            'tenancy.data_operations.connection' => 'tenancy-rls-purge',
            'tenancy.data_operations.queue' => 'tenancy-data',
            'tenancy.data_operations.chunk_size' => 50,
            'tenancy.data_operations.chunks_per_delivery' => 50,
            'tenancy.data_operations.timeout' => 3600,
            'tenancy.data_operations.overlap_expire_after' => 7200,
            'tenancy.data_operations.tries' => 15,
            'tenancy.data_operations.backoff' => [60, 300],
            'queue.connections.tenancy-rls-purge' => [
                'driver' => 'redis',
                'retry_after' => 3900,
            ],
        ]);

        $policies = new TenantTablePolicyRegistrar($config);
        $policies->register('test', new TenantTablePolicy(table: 'tenants', rlsExempt: true));
        $graph = new TenantTableGraph($this->database, $config, $policies, $this->app, new FrameworkGlobalTables($config));
        $rls = new RlsManager($this->database, $config, $graph, $this->app->make(ConnectionFactory::class));

        $this->assertSame([], $rls->reconcile());
        $this->assertRuntimeSequencePrivileges((int) $this->relation('integer_records')->oid);

        // Verify pg_catalog unclassifiedTables() still sees tenant_id on owner-role tables under the non-owner runtime role.
        $this->assertSame([], $graph->unclassifiedTables());
        $this->admin->statement("create table {$this->schema}.rls_unclassified_probe (id uuid primary key)");
        $this->assertSame(['rls_unclassified_probe'], $graph->unclassifiedTables());
        $this->admin->statement("drop table {$this->schema}.rls_unclassified_probe");

        $firstId = (string) Str::uuid7();
        $secondId = (string) Str::uuid7();
        $runtime = $this->database->connection($this->runtimeConnection);
        $past = CarbonImmutable::now()->subDay()->toDateTimeString();

        $runtime->table('tenants')->insert([
            [
                'id' => $firstId,
                'name' => 'First',
                'slug' => 'first',
                'status' => 'archived',
                'settings' => '{}',
                'archived_at' => $past,
                'purge_eligible_at' => $past,
            ],
            [
                'id' => $secondId,
                'name' => 'Second',
                'slug' => 'second',
                'status' => 'active',
                'settings' => '{}',
                'archived_at' => null,
                'purge_eligible_at' => null,
            ],
        ]);

        $firstTenant = $this->tenant($firstId);
        $secondTenant = $this->tenant($secondId);

        $this->tenancy->forTenant($firstTenant, static function () use ($runtime, $firstId): void {
            $runtime->table('integer_records')->insert([
                ['tenant_id' => $firstId, 'value' => 'first-one'],
                ['tenant_id' => $firstId, 'value' => 'first-two'],
            ]);
        });
        $this->tenancy->forTenant($secondTenant, static function () use ($runtime, $secondId): void {
            $runtime->table('integer_records')->insert([
                ['tenant_id' => $secondId, 'value' => 'second-one'],
            ]);
        });

        $this->assertSame(
            ['first-one', 'first-two'],
            $this->tenancy->forTenant(
                $firstTenant,
                static fn (): array => $runtime->table('integer_records')->orderBy('id')->pluck('value')->all(),
            ),
        );
        $this->assertSame(
            ['second-one'],
            $this->tenancy->forTenant(
                $secondTenant,
                static fn (): array => $runtime->table('integer_records')->orderBy('id')->pluck('value')->all(),
            ),
        );

        $repository = Double::for(TenantRepository::class)->strict();
        $repository->allows('cacheKeysFor')->returns([]);
        $repository->allows('forgetMany');
        $this->app->instance(TenantRepository::class, $repository);
        $this->app->instance(TenancyManager::class, $this->tenancy);
        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles');
        $externalState->expects('deleteExternalState')->times(2);

        $preflight = new DataOperationPreflight(
            $config,
            $this->app,
            $this->database,
            $this->app->make(FilesystemFactory::class),
            $graph,
            Double::for(SurfaceMatcher::class)->strict(),
        );
        $purger = new TenantPurger(
            $config,
            $preflight,
            $externalState,
            $repository,
            $this->app->make(TenantAccessCache::class),
            $this->tenancy,
            $this->app->make(Dispatcher::class),
            $this->app->make(ExceptionHandler::class),
        );

        $operationUuid = (string) Str::uuid7();
        $result = $purger->purge($firstId, $operationUuid, initial: true);

        $this->assertTrue($result->completed);
        $this->assertFalse($runtime->table('tenants')->where('id', $firstId)->exists());
        $this->assertTrue($runtime->table('tenants')->where('id', $secondId)->exists());
        $this->assertSame(
            ['second-one'],
            $this->tenancy->forTenant(
                $secondTenant,
                static fn (): array => $runtime->table('integer_records')->orderBy('id')->pluck('value')->all(),
            ),
        );
        $this->assertSame(
            1,
            $this->tenancy->withoutTenantScope(
                static fn (): int => $runtime->table('integer_records')->count(),
            ),
        );

        $record = TenantPurgeRecord::findOrFail($operationUuid);
        $stats = $record->table_stats;
        ksort($stats);
        $this->assertSame(['integer_records' => 2, 'tenants' => 1], $stats);

        $thirdId = (string) Str::uuid7();
        $hash = str_repeat('a', 32);
        $runtime->table('tenants')->insert([
            'id' => $thirdId, 'slug' => 'third', 'name' => 'Third', 'status' => 'provisioning',
            'imported_manifest_hash' => $hash, 'import_finalization' => '{"participants":["audit"]}',
        ]);
        $this->tenancy->forTenant($this->tenant($thirdId), static fn () => $runtime->table('integer_records')->insert([
            'tenant_id' => $thirdId, 'value' => 'third-one',
        ]));
        $audit = Double::for(TenantArchiveParticipant::class)->strict();
        $audit->allows('key')->returns('audit');
        $audit->allows('version')->returns(1);
        $audit->expects('discard')->resolves(function () use ($runtime): TenantArchiveResult {
            $this->assertSame(0, $runtime->transactionLevel());
            $this->assertSame(['third-one'], $runtime->table('integer_records')->pluck('value')->all());

            return TenantArchiveResult::complete();
        });
        $this->app->instance('audit', $audit);
        $this->app->tag('audit', TenantArchiveParticipant::TAG);
        $this->assertTrue($purger->discardImportShell($thirdId, (string) Str::uuid7(), $hash)->completed);
        $this->assertFalse($runtime->table('tenants')->where('id', $thirdId)->exists());
    }

    public function testAccessGrantsHelperAndAccessibleTenantsWorkUnderRls(): void
    {
        $this->createTenantsTable();
        $this->admin->statement(<<<SQL
            create table {$this->schema}.rls_grant_users (
                id bigserial primary key,
                name text not null
            )
            SQL);
        $this->admin->statement("grant select, insert, update, delete on {$this->schema}.rls_grant_users to {$this->runtimeRole}");
        $this->admin->statement("grant usage, select on sequence {$this->schema}.rls_grant_users_id_seq to {$this->runtimeRole}");

        $this->admin->statement(<<<SQL
            create table {$this->schema}.tenant_access_grants (
                id uuid primary key,
                tenant_id uuid not null references {$this->schema}.tenants (id) on delete restrict,
                subject_type varchar(255) not null,
                subject_id bigint not null,
                grant_type varchar(255) null,
                is_active boolean not null default true,
                created_at timestamp null,
                updated_at timestamp null
            )
            SQL);
        $this->admin->statement("create index tenant_access_grants_tenant_id_index on {$this->schema}.tenant_access_grants (tenant_id)");
        $this->admin->statement("create unique index tenant_access_grants_unique on {$this->schema}.tenant_access_grants (tenant_id, subject_type, subject_id)");
        $this->admin->statement("alter table {$this->schema}.tenant_access_grants owner to {$this->managementRole}");

        $config = $this->app->make(ConfigRepository::class);
        $config->set([
            'tenancy.tenant_model' => Tenant::class,
            'tenancy.access_grants.model' => TenantAccessGrant::class,
            'tenancy.cache.store' => 'array',
            'tenancy.cache.ttl' => 300,
            'tenancy.cache.negative_ttl' => 60,
            'tenancy.models.hydrate_tenant_relation' => false,
            'tenancy.roles' => [],
            'tenancy.schema.global_tables' => ['rls_grant_users'],
            'tenancy.schema.global_references' => [],
            'tenancy.schema.global_morphs' => [],
        ]);
        $this->app->instance(TenancyManager::class, $this->tenancy);

        $policies = new TenantTablePolicyRegistrar($config);
        $policies->register('test', new TenantTablePolicy(table: 'tenants', rlsExempt: true));
        $graph = new TenantTableGraph($this->database, $config, $policies, $this->app, new FrameworkGlobalTables($config));
        $rls = new RlsManager($this->database, $config, $graph, $this->app->make(ConnectionFactory::class));

        $this->assertSame([], $rls->reconcile());

        $runtime = $this->database->connection($this->runtimeConnection);
        $betaId = (string) Str::uuid7();
        $alphaId = (string) Str::uuid7();
        $suspendedId = (string) Str::uuid7();

        $runtime->table('tenants')->insert([
            [
                'id' => Tenant::LANDLORD_KEY,
                'name' => 'Landlord',
                'slug' => 'landlord',
                'status' => 'active',
                'settings' => '{}',
            ],
            [
                'id' => $betaId,
                'name' => 'Beta',
                'slug' => 'beta',
                'status' => 'active',
                'settings' => '{}',
            ],
            [
                'id' => $alphaId,
                'name' => 'Alpha',
                'slug' => 'alpha',
                'status' => 'active',
                'settings' => '{}',
            ],
            [
                'id' => $suspendedId,
                'name' => 'Gamma',
                'slug' => 'gamma',
                'status' => 'suspended',
                'settings' => '{}',
            ],
        ]);

        $landlord = Tenant::findOrFail(Tenant::LANDLORD_KEY);
        $beta = Tenant::findOrFail($betaId);
        $alpha = Tenant::findOrFail($alphaId);
        $suspended = Tenant::findOrFail($suspendedId);
        $user = RlsGrantUser::create(['name' => 'Shared User']);

        $user->grantTenantAccess($beta, 'member');
        $user->grantTenantAccess($alpha, 'owner');
        $user->grantTenantAccess($suspended, 'member');
        $user->grantTenantAccess($landlord, 'operator');

        $this->assertTrue($user->belongsToTenant($alpha));
        $this->assertTrue($user->belongsToTenant($beta));

        $firstPage = $user->accessibleTenants(perPage: 1);
        $this->assertSame([$alphaId], array_map(static fn (Tenant $tenant): string => $tenant->id, $firstPage->items()));
        $this->assertNotNull($firstPage->nextCursor());

        $secondPage = $user->accessibleTenants(perPage: 1, cursor: $firstPage->nextCursor());
        $this->assertSame([$betaId], array_map(static fn (Tenant $tenant): string => $tenant->id, $secondPage->items()));
        $this->assertNull($secondPage->nextCursor());

        $user->revokeTenantAccess($alpha);

        $this->assertFalse($user->belongsToTenant($alpha));
        $this->assertTrue($user->belongsToTenant($beta));
        $this->assertSame(
            [$betaId],
            array_map(static fn (Tenant $tenant): string => $tenant->id, $user->accessibleTenants()->items()),
        );
    }

    public function testRuntimeEndpointOptionsAllowSeparatePoolCapacity(): void
    {
        $config = $this->app->make(ConfigRepository::class);
        $base = "database.connections.{$this->runtimeConnection}";
        $config->set("{$base}.read", ['pool' => ['max_connections' => 2]]);
        $manager = $this->manager([]);
        $this->assertSame([], $manager->reconcile());

        $config->set("{$base}.read", [[], ['server_options' => ['search_path' => 'another_schema']]]);
        $this->assertMisconfiguration(fn () => $manager->reconcile(), 'matching session settings');
    }

    public function testRejectsAssumablePrivilegedRolesDuringReconciliation(): void
    {
        $role = $this->createAdditionalRole('protected_admin');
        $this->admin->statement("alter role {$role} bypassrls");
        $this->admin->statement("grant {$role} to {$this->runtimeRole} with inherit false, set false");
        $manager = $this->manager([]);
        $this->assertSame([], $manager->reconcile());

        $this->admin->statement("grant {$role} to {$this->runtimeRole} with set true");
        $this->assertMisconfiguration(fn () => $manager->reconcile(), "must not be able to assume privileged role [{$role}]");
    }

    public function testChecksPrivilegesOfNewPartitionsAcrossSchemas(): void
    {
        $other = $this->schema . '_partitions';
        $this->additionalSchemas[] = $other;
        $this->admin->statement("create schema {$other} authorization {$this->ownerRole}");
        $this->admin->statement("create table {$this->schema}.events (id integer) partition by range (id)");
        $this->admin->statement("alter table {$this->schema}.events owner to {$this->ownerRole}");

        $management = $this->database->connection($this->managementConnection);
        $this->manager([])->runPartitionDdl(function () use ($other, $management): void {
            $management->statement("create table {$other}.events_1 partition of {$this->schema}.events for values from (1) to (2)");
            $management->statement("grant select on {$other}.events_1 to {$this->runtimeRole}");
        });

        $this->assertSame(0, (int) $this->admin->scalar(
            "select has_table_privilege(?, ?, 'SELECT')::integer",
            [$this->runtimeRole, "{$other}.events_1"],
        ));
    }

    /**
     * Assert additional runtime pools may reach the protected schema with the primary role.
     */
    public function testAcceptsAdditionalRuntimeConnection(): void
    {
        $connection = $this->runtimeConnection . '-reporting';
        $config = $this->app->make(ConfigRepository::class);
        $config->set(
            "database.connections.{$connection}",
            $config->array("database.connections.{$this->runtimeConnection}"),
        );
        $config->set('tenancy.rls.additional_connections', [$connection]);

        try {
            $this->assertSame([], $this->manager([])->reconcile());
        } finally {
            $this->database->purge($connection);
        }
    }

    /**
     * Assert an additional runtime pool cannot drift to another schema.
     */
    public function testRejectsAdditionalRuntimeConnectionSchemaDrift(): void
    {
        $connection = $this->runtimeConnection . '-reporting';
        $schema = $this->schema . '_reporting';
        $this->additionalSchemas[] = $schema;
        $this->admin->statement("create schema {$schema}");
        $this->admin->statement(
            "grant usage on schema {$schema} to {$this->runtimeRole}",
        );
        $config = $this->app->make(ConfigRepository::class);
        $connectionConfig = $config->array(
            "database.connections.{$this->runtimeConnection}",
        );
        $connectionConfig['search_path'] = ['$user', $schema];
        $config->set("database.connections.{$connection}", $connectionConfig);
        $config->set('tenancy.rls.additional_connections', [$connection]);

        try {
            $this->expectException(MisconfigurationException::class);
            $this->expectExceptionMessage(
                "RLS additional connection [{$connection}] schema [{$schema}] must match runtime schema [{$this->schema}].",
            );

            $this->manager([])->reconcile();
        } finally {
            $this->database->purge($connection);
        }
    }

    /**
     * Assert an additional runtime pool cannot use another role.
     */
    public function testRejectsAdditionalRuntimeConnectionRoleDrift(): void
    {
        $connection = $this->runtimeConnection . '-reporting';
        $config = $this->app->make(ConfigRepository::class);
        $connectionConfig = $config->array(
            "database.connections.{$this->runtimeConnection}",
        );
        $connectionConfig['username'] = $this->managementRole;
        $config->set("database.connections.{$connection}", $connectionConfig);
        $config->set('tenancy.rls.additional_connections', [$connection]);

        try {
            $this->expectException(MisconfigurationException::class);
            $this->expectExceptionMessage(
                "RLS additional connection [{$connection}] role [{$this->managementRole}] must match runtime role [{$this->runtimeRole}].",
            );

            $this->manager([])->reconcile();
        } finally {
            $this->database->purge($connection);
        }
    }

    /**
     * Assert an additional runtime pool cannot address another table prefix.
     */
    public function testRejectsAdditionalRuntimeConnectionPrefixDrift(): void
    {
        $connection = $this->runtimeConnection . '-reporting';
        $config = $this->app->make(ConfigRepository::class);
        $connectionConfig = $config->array(
            "database.connections.{$this->runtimeConnection}",
        );
        $connectionConfig['prefix'] = 'reporting_';
        $config->set("database.connections.{$connection}", $connectionConfig);
        $config->set('tenancy.rls.additional_connections', [$connection]);

        try {
            $this->expectException(MisconfigurationException::class);
            $this->expectExceptionMessage(
                "RLS additional connection [{$connection}] table prefix [reporting_] must match runtime table prefix [].",
            );

            $this->manager([])->reconcile();
        } finally {
            $this->database->purge($connection);
        }
    }

    /**
     * Assert unsafe policies are removed while restrictive and inert policies are preserved.
     */
    public function testReconcilesUnexpectedPoliciesAndExemptTransitions(): void
    {
        $this->createTable('policy_records');
        $this->admin->statement(
            "create policy tenancy_isolation on {$this->schema}.policy_records using (false)",
        );
        $this->admin->statement(
            "create policy unsafe_access on {$this->schema}.policy_records as permissive using (true)",
        );
        $this->admin->statement(
            "create policy application_guard on {$this->schema}.policy_records as restrictive using (false)",
        );
        $manager = $this->manager([
            $this->node('policy_records'),
        ]);

        $warnings = $manager->reconcile();
        $warningText = implode("\n", $warnings);

        $this->assertCount(2, $warnings);
        $this->assertStringContainsString(
            'Removed unexpected permissive policy [unsafe_access]',
            $warningText,
        );
        $this->assertStringContainsString(
            'Preserved unexpected restrictive policy [application_guard]',
            $warningText,
        );
        $this->assertSame(
            ['application_guard', 'tenancy_isolation'],
            $this->policyNames('policy_records'),
        );

        $warnings = $this->manager([
            $this->node('policy_records', exempt: true),
        ])->reconcile();
        $relation = $this->relation('policy_records');

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString(
            'Preserved policy [application_guard] on RLS-exempt table',
            $warnings[0],
        );
        $this->assertSame(
            ['application_guard'],
            $this->policyNames('policy_records'),
        );
        $this->assertSame(0, (int) $relation->rls_enabled);
        $this->assertSame(0, (int) $relation->rls_forced);
    }

    /**
     * Assert each table reconciles atomically and a later failure remains resumable.
     */
    public function testRollsBackOnlyTheFailingTableAndResumes(): void
    {
        $this->createTable('first_records');
        $this->createTable('second_records');
        $privilegedRole = $this->createAdditionalRole(
            'trigger_access',
        );
        $this->admin->statement(
            "grant trigger on {$this->schema}.second_records to {$privilegedRole}",
        );
        $this->admin->statement(
            "grant {$privilegedRole} to {$this->runtimeRole}",
        );
        $manager = $this->manager([
            $this->node('first_records'),
            $this->node('second_records'),
        ]);

        $this->assertMisconfiguration(
            static fn (): array => $manager->reconcile(),
            'forbidden effective TRIGGER authority',
        );

        $this->assertSame(
            $this->ownerRole,
            $this->relation('first_records')->owner,
        );
        $this->assertSame(
            ['tenancy_isolation'],
            $this->policyNames('first_records'),
        );
        $this->assertSame(
            $this->managementRole,
            $this->relation('second_records')->owner,
        );
        $this->assertSame(
            [],
            $this->policyNames('second_records'),
        );

        $this->admin->statement(
            "revoke {$privilegedRole} from {$this->runtimeRole}",
        );

        $this->assertSame([], $manager->reconcile());
        $this->assertSame(
            $this->ownerRole,
            $this->relation('second_records')->owner,
        );
        $this->assertSame(
            ['tenancy_isolation'],
            $this->policyNames('second_records'),
        );
    }

    /**
     * Assert each role's effective schema privilege contract fails independently.
     */
    public function testValidatesTheCompleteSchemaPrivilegeMatrix(): void
    {
        $manager = $this->manager([]);

        $this->admin->statement(
            "grant create on schema {$this->schema} to {$this->runtimeRole}",
        );
        $this->assertMisconfiguration(
            static fn (): array => $manager->reconcile(),
            "runtime role [{$this->runtimeRole}] must have USAGE but not CREATE",
        );
        $this->admin->statement(
            "revoke create on schema {$this->schema} from {$this->runtimeRole}",
        );

        $this->admin->statement(
            "revoke usage on schema {$this->schema} from {$this->ownerRole}",
        );
        $this->assertMisconfiguration(
            static fn (): array => $manager->reconcile(),
            "owner role [{$this->ownerRole}] must have effective USAGE",
        );
        $this->admin->statement(
            "grant usage on schema {$this->schema} to {$this->ownerRole}",
        );

        $this->admin->statement(
            "revoke create on schema {$this->schema} from {$this->ownerRole}",
        );
        $this->assertMisconfiguration(
            static fn (): array => $manager->reconcile(),
            "owner role [{$this->ownerRole}] must have effective CREATE",
        );
        $this->admin->statement(
            "grant create on schema {$this->schema} to {$this->ownerRole}",
        );

        $this->admin->statement(
            "revoke usage on schema {$this->schema} from {$this->managementRole}",
        );
        $this->assertMisconfiguration(
            static fn (): array => $manager->reconcile(),
            "management role [{$this->managementRole}] must have effective USAGE",
        );
    }

    /**
     * Assert management may satisfy schema USAGE through an inheriting owner membership.
     */
    public function testAcceptsInheritedManagementSchemaUsage(): void
    {
        $this->admin->statement(
            "revoke {$this->ownerRole} from {$this->managementRole}",
        );
        $this->admin->statement(
            "revoke usage on schema {$this->schema} from {$this->managementRole}",
        );
        $this->admin->statement(
            "grant {$this->ownerRole} to {$this->managementRole} with inherit true, set true",
        );
        $this->createTable('inherited_records');

        $this->assertSame(
            [],
            $this->manager([
                $this->node('inherited_records'),
            ])->reconcile(),
        );
        $this->assertSame(
            $this->ownerRole,
            $this->relation('inherited_records')->owner,
        );
    }

    /**
     * Assert actual runtime search-path schema selection excludes duplicate tables.
     */
    public function testReconcilesOnlyTheActualRuntimeSchema(): void
    {
        $runtimeSchema = $this->runtimeRole;
        $this->additionalSchemas[] = $runtimeSchema;
        $this->admin->statement(
            "create schema {$runtimeSchema}",
        );

        foreach ([
            $this->runtimeRole => 'usage',
            $this->managementRole => 'usage',
            $this->ownerRole => 'usage, create',
        ] as $role => $privileges) {
            $this->admin->statement(
                "grant {$privileges} on schema {$runtimeSchema} to {$role}",
            );
        }

        $this->createTable(
            'duplicate_records',
            schema: $runtimeSchema,
        );
        $this->createTable('duplicate_records');

        $this->assertSame(
            [],
            $this->manager([
                $this->node('duplicate_records'),
            ])->reconcile(),
        );

        $this->assertSame(
            $this->ownerRole,
            $this->relation(
                'duplicate_records',
                $runtimeSchema,
            )->owner,
        );
        $this->assertSame(
            ['tenancy_isolation'],
            $this->policyNames(
                'duplicate_records',
                $runtimeSchema,
            ),
        );
        $this->assertSame(
            $this->managementRole,
            $this->relation('duplicate_records')->owner,
        );
        $this->assertSame(
            [],
            $this->policyNames('duplicate_records'),
        );
    }

    /**
     * Assert every PostgreSQL role identity invariant fails independently.
     */
    public function testValidatesRoleIdentitiesAndMemberships(): void
    {
        $manager = $this->manager([]);
        $this->database
            ->connection($this->runtimeConnection)
            ->getPdo();

        $this->admin->statement(
            "alter role {$this->runtimeRole} nologin",
        );
        $this->assertMisconfiguration(
            static fn (): array => $manager->reconcile(),
            "runtime role [{$this->runtimeRole}] must be a login role",
        );
        $this->admin->statement(
            "alter role {$this->runtimeRole} login",
        );

        $this->admin->statement(
            "alter role {$this->runtimeRole} bypassrls",
        );
        $this->assertMisconfiguration(
            static fn (): array => $manager->reconcile(),
            "runtime role [{$this->runtimeRole}] must be a login role",
        );
        $this->admin->statement(
            "alter role {$this->runtimeRole} nobypassrls",
        );

        $this->admin->statement(
            "alter role {$this->ownerRole} login",
        );
        $this->assertMisconfiguration(
            static fn (): array => $manager->reconcile(),
            "owner role [{$this->ownerRole}] must be NOLOGIN",
        );
        $this->admin->statement(
            "alter role {$this->ownerRole} nologin",
        );

        $this->admin->statement(
            "alter role {$this->ownerRole} bypassrls",
        );
        $this->assertMisconfiguration(
            static fn (): array => $manager->reconcile(),
            "owner role [{$this->ownerRole}] must be NOLOGIN",
        );
        $this->admin->statement(
            "alter role {$this->ownerRole} nobypassrls",
        );

        $this->admin->statement(
            "alter role {$this->managementRole} nologin",
        );
        $this->assertMisconfiguration(
            static fn (): array => $manager->reconcile(),
            "management role [{$this->managementRole}] must be a login role",
        );
        $this->admin->statement(
            "alter role {$this->managementRole} login",
        );

        $this->admin->statement(
            "grant {$this->ownerRole} to {$this->runtimeRole} with inherit false, set false",
        );
        $this->assertMisconfiguration(
            static fn (): array => $manager->reconcile(),
            "runtime role [{$this->runtimeRole}] must not be a member of owner role [{$this->ownerRole}]",
        );
        $this->admin->statement(
            "revoke {$this->ownerRole} from {$this->runtimeRole}",
        );

        $this->admin->statement(
            "revoke {$this->ownerRole} from {$this->managementRole}",
        );
        $this->assertMisconfiguration(
            static fn (): array => $manager->reconcile(),
            "management role [{$this->managementRole}] must be able to SET ROLE [{$this->ownerRole}]",
        );
        $this->admin->statement(
            "grant {$this->ownerRole} to {$this->managementRole} with inherit false, set true",
        );

        $adminRole = (string) $this->admin->scalar(
            'select current_user',
        );
        $this->admin->statement(
            "alter schema {$this->schema} owner to {$this->ownerRole}",
        );
        $this->assertMisconfiguration(
            static fn (): array => $manager->reconcile(),
            "owner role [{$this->ownerRole}] must not own schema [{$this->schema}]",
        );
        $this->admin->statement(
            "alter schema {$this->schema} owner to {$adminRole}",
        );
    }

    /**
     * Assert connections cannot start under an assumed database role.
     */
    public function testRejectsConnectionTimeRoleOverrides(): void
    {
        $management = $this->database->connection(
            $this->managementConnection,
        );
        $management->statement(
            "set role {$this->ownerRole}",
        );

        try {
            $this->assertMisconfiguration(
                fn (): array => $this->manager([])->reconcile(),
                "connection [{$this->managementConnection}] starts with current_user [{$this->ownerRole}] but session_user [{$this->managementRole}]",
            );
        } finally {
            $management->statement('reset role');
        }
    }

    /**
     * Assert unsupported table ownership fails before any table mutates.
     */
    public function testRejectsUnexpectedTableOwnershipBeforeMutation(): void
    {
        $this->createTable('first_owner_records');
        $this->createTable('second_owner_records');
        $unexpectedRole = $this->createAdditionalRole(
            'unexpected_owner',
        );
        $this->admin->statement(
            "alter table {$this->schema}.second_owner_records owner to {$unexpectedRole}",
        );

        $this->assertMisconfiguration(
            fn (): array => $this->manager([
                $this->node('first_owner_records'),
                $this->node('second_owner_records'),
            ])->reconcile(),
            "table [{$this->schema}.second_owner_records] is owned by [{$unexpectedRole}]",
        );
        $this->assertSame(
            $this->managementRole,
            $this->relation('first_owner_records')->owner,
        );
        $this->assertSame(
            [],
            $this->policyNames('first_owner_records'),
        );
    }

    /**
     * Assert unsupported partition ownership fails before any table mutates.
     */
    public function testRejectsUnexpectedPartitionOwnershipBeforeMutation(): void
    {
        $this->createPartitionedTable('foreign_partition_records');
        $unexpectedRole = $this->createAdditionalRole(
            'unexpected_partition_owner',
        );
        $this->admin->statement(
            "alter table {$this->schema}.foreign_partition_records_high owner to {$unexpectedRole}",
        );

        $this->assertMisconfiguration(
            fn (): array => $this->manager([
                $this->node('foreign_partition_records'),
            ])->reconcile(),
            "partition [{$this->schema}.foreign_partition_records_high] of graph-owned table [{$this->schema}.foreign_partition_records] is owned by [{$unexpectedRole}]",
        );
        $this->assertSame(
            $this->managementRole,
            $this->relation('foreign_partition_records')->owner,
        );
    }

    /**
     * Assert inherited forbidden table authority remains visible after direct grant repair.
     */
    public function testRejectsInheritedForbiddenTablePrivileges(): void
    {
        $this->createTable('forbidden_privilege_records');
        $privilegedRole = $this->createAdditionalRole(
            'forbidden_privileges',
        );
        $privileges = [
            'truncate',
            'references',
            'trigger',
        ];
        $expected = 'TRUNCATE/REFERENCES/TRIGGER';

        if (
            (int) $this->admin->scalar(
                "select current_setting('server_version_num')::integer",
            ) >= 170000
        ) {
            $privileges[] = 'maintain';
            $expected .= '/MAINTAIN';
        }

        $this->admin->statement(
            'grant '
            . implode(', ', $privileges)
            . " on {$this->schema}.forbidden_privilege_records to {$privilegedRole}",
        );
        $this->admin->statement(
            "grant {$privilegedRole} to {$this->runtimeRole}",
        );

        $this->assertMisconfiguration(
            fn (): array => $this->manager([
                $this->node('forbidden_privilege_records'),
            ])->reconcile(),
            "forbidden effective {$expected}/column REFERENCES authority",
        );
    }

    /**
     * Assert inherited table grant options are refused.
     */
    public function testRejectsInheritedTableGrantOptions(): void
    {
        $this->createTable('table_grant_option_records');
        $privilegedRole = $this->createAdditionalRole(
            'table_grant_option',
        );
        $this->admin->statement(
            "grant select, insert, update, delete on {$this->schema}.table_grant_option_records to {$privilegedRole} with grant option",
        );
        $this->admin->statement(
            "grant {$privilegedRole} to {$this->runtimeRole}",
        );

        $this->assertMisconfiguration(
            fn (): array => $this->manager([
                $this->node('table_grant_option_records'),
            ])->reconcile(),
            'can grant allowed privileges onward from table',
        );
    }

    /**
     * Assert inherited column grant options are refused.
     */
    public function testRejectsInheritedColumnGrantOptions(): void
    {
        $this->createTable('column_grant_option_records');
        $privilegedRole = $this->createAdditionalRole(
            'column_grant_option',
        );
        $this->admin->statement(
            "grant select (value), insert (value), update (value) on {$this->schema}.column_grant_option_records to {$privilegedRole} with grant option",
        );
        $this->admin->statement(
            "grant {$privilegedRole} to {$this->runtimeRole}",
        );

        $this->assertMisconfiguration(
            fn (): array => $this->manager([
                $this->node('column_grant_option_records'),
            ])->reconcile(),
            'can grant allowed privileges onward from table',
        );
    }

    /**
     * Assert inherited sequence grant options are refused.
     */
    public function testRejectsInheritedSequenceGrantOptions(): void
    {
        $this->createTable(
            'sequence_grant_option_records',
            identity: true,
        );
        $privilegedRole = $this->createAdditionalRole(
            'sequence_grant_option',
        );
        $this->admin->statement(
            "grant usage, select on sequence {$this->schema}.sequence_grant_option_records_id_seq to {$privilegedRole} with grant option",
        );
        $this->admin->statement(
            "grant {$privilegedRole} to {$this->runtimeRole}",
        );

        $this->assertMisconfiguration(
            fn (): array => $this->manager([
                $this->node('sequence_grant_option_records'),
            ])->reconcile(),
            'can grant sequence privileges onward',
        );
    }

    /**
     * Assert a reachable runtime privilege on a partition is refused.
     */
    #[DataProvider('partitionGrants')]
    public function testRejectsReachablePartitionPrivileges(string $privilege, string $membership): void
    {
        $this->createPartitionedTable('reachable_partition_records');
        $privilegedRole = $this->createAdditionalRole(
            'partition_reader',
        );
        $this->admin->statement(
            "grant {$privilege} on {$this->schema}.reachable_partition_records_low to {$privilegedRole}",
        );
        $this->admin->statement(
            "grant {$privilegedRole} to {$this->runtimeRole} {$membership}",
        );

        $this->assertMisconfiguration(
            fn (): array => $this->manager([
                $this->node('reachable_partition_records'),
            ])->reconcile(),
            "holds privileges on partitions [{$this->schema}.reachable_partition_records_low] of table [{$this->schema}.reachable_partition_records]",
        );
    }

    /**
     * Provide table-level and column-level partition grants.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function partitionGrants(): iterable
    {
        yield 'table' => ['delete', 'with inherit true'];
        yield 'column' => ['select (value)', 'with inherit true'];
        yield 'assumable role' => ['select (value)', 'with inherit false, set true'];
    }

    /**
     * Assert the tenant policy can use a native tenant-id index.
     */
    public function testPolicySupportsAnIndexedTenantFilter(): void
    {
        $this->createTable('indexed_records');
        $this->admin->statement(
            "create index indexed_records_tenant_id_index on {$this->schema}.indexed_records (tenant_id)",
        );
        $manager = $this->manager([
            $this->node('indexed_records'),
        ]);
        $manager->reconcile();
        $runtime = $this->database->connection(
            $this->runtimeConnection,
        );
        $model = (new RlsIndexedRecord)
            ->setConnection($this->runtimeConnection)
            ->setTable("{$this->schema}.indexed_records");
        $tenant = (new Tenant)
            ->newInstance([], true)
            ->setRawAttributes([
                'id' => '0198f848-eac7-7ca4-88f8-a4ec57724d21',
            ], true);

        $plan = $this->tenancy->forTenant(
            $tenant,
            function () use ($model, $runtime): string {
                $query = $model
                    ->newQuery()
                    ->select('value')
                    ->toBase();
                $runtime->statement('set enable_seqscan = off');

                try {
                    return implode(
                        "\n",
                        array_column(
                            $runtime->select(
                                'explain (costs off) '
                                    . $query->toSql(),
                                $query->getBindings(),
                            ),
                            'QUERY PLAN',
                        ),
                    );
                } finally {
                    $runtime->statement('reset enable_seqscan');
                }
            },
        );

        $this->assertStringContainsString('Index Cond:', $plan);
        $this->assertStringContainsString('tenant_id =', $plan);
        $this->assertStringContainsString(
            'indexed_records_tenant_id_index',
            $plan,
        );
        $this->assertStringContainsString(
            'Filter: CASE',
            $plan,
        );
    }

    public function testCentralCredentialPruningPreservesLiveTokensAndRejectsTenantContext(): void
    {
        $tables = ['session_handoff_tokens', 'impersonation_tokens'];
        $tenantIds = ['00000000-0000-4000-8000-000000000001', '00000000-0000-4000-8000-000000000002'];

        foreach ($tables as $table) {
            $this->createTable($table);
            $this->admin->statement("alter table {$this->schema}.{$table} add expires_at timestamp, add consumed_at timestamp");
            foreach ($tenantIds as $tenantId) {
                $this->admin->insert(
                    "insert into {$this->schema}.{$table} (id, tenant_id, expires_at) values
                    (gen_random_uuid(), ?, now() - interval '1 day'), (gen_random_uuid(), ?, now() + interval '1 day')",
                    [$tenantId, $tenantId],
                );
            }
        }

        $this->assertSame([], $this->manager(array_map($this->node(...), $tables))->reconcile());
        config(['tenancy.impersonation.retention_days' => 7]);
        $this->app->instance(TenancyManager::class, $this->tenancy);
        $this->app->make(Kernel::class)->registerCommand($this->app->make(PruneCredentialsCommand::class));

        $this->database->usingConnection($this->runtimeConnection, function () use ($tables, $tenantIds): void {
            $this->tenancy->forTenant($this->tenant($tenantIds[0]), function (): void {
                $this->artisan('tenancy:prune-credentials')->assertFailed();
            });
            $this->artisan('tenancy:prune-credentials --pretend')->assertSuccessful();
            foreach ($tables as $table) {
                $this->assertSame(4, $this->admin->table("{$this->schema}.{$table}")->count());
            }

            $this->artisan('tenancy:prune-credentials')->assertSuccessful();
            foreach ($tables as $table) {
                $this->assertSame($tenantIds, $this->admin->table("{$this->schema}.{$table}")
                    ->where('expires_at', '>', now())->orderBy('tenant_id')->pluck('tenant_id')->all());
                $this->assertSame(2, $this->admin->table("{$this->schema}.{$table}")->count());
            }
            $this->assertFalse($this->tenancy->isBypassed());
        });
    }

    /**
     * Assert physical read and write sessions track every tenancy state transition.
     */
    public function testSynchronizesHeldReadAndWriteSessionsAcrossContextChanges(): void
    {
        $this->createTable('session_records');
        $this->manager([
            $this->node('session_records'),
        ])->reconcile();
        $tenantA = '0198f848-eac7-7ca4-88f8-a4ec57724d31';
        $tenantB = '0198f848-eac7-7ca4-88f8-a4ec57724d32';
        $this->admin->insert(
            "insert into {$this->schema}.session_records (id, tenant_id, value) values (?, ?, ?), (?, ?, ?)",
            [
                '0198f848-eac7-7ca4-88f8-a4ec57724d41',
                $tenantA,
                'A',
                '0198f848-eac7-7ca4-88f8-a4ec57724d42',
                $tenantB,
                'B',
            ],
        );
        $runtime = $this->database->connection(
            $this->runtimeConnection,
        );
        $writePdo = $runtime->getPdo();
        $readPdo = $runtime->getReadPdo();
        $this->assertNotSame($writePdo, $readPdo);

        $first = $this->tenant($tenantA);
        $second = $this->tenant($tenantB);
        $this->tenancy->forTenant(
            $first,
            function () use ($readPdo, $runtime, $writePdo): void {
                $this->assertSame(
                    ['A'],
                    $this->runtimeValues($runtime, read: true),
                );
                $this->assertSame(
                    ['A'],
                    $this->runtimeValues($runtime, read: false),
                );
                $this->assertSame($writePdo, $runtime->getRawPdo());
                $this->assertSame(
                    $readPdo,
                    $runtime->getRawReadPdo(),
                );
            },
        );
        $this->tenancy->forTenant(
            $second,
            function () use ($runtime): void {
                $this->assertSame(
                    ['B'],
                    $this->runtimeValues($runtime, read: true),
                );
                $this->assertSame(
                    ['B'],
                    $this->runtimeValues($runtime, read: false),
                );
            },
        );
        $this->tenancy->forTenant(
            $first,
            function () use ($readPdo, $runtime, $writePdo): void {
                $this->assertSame(
                    ['A'],
                    $this->runtimeValues($runtime, read: true),
                );
                $this->assertSame(
                    ['A'],
                    $this->runtimeValues($runtime, read: false),
                );
                $this->assertSame($writePdo, $runtime->getRawPdo());
                $this->assertSame(
                    $readPdo,
                    $runtime->getRawReadPdo(),
                );
            },
        );
        $this->tenancy->withoutTenantScope(
            function () use ($runtime): void {
                $this->assertSame(
                    ['A', 'B'],
                    $this->runtimeValues($runtime, read: true),
                );
                $this->assertSame(
                    ['A', 'B'],
                    $this->runtimeValues($runtime, read: false),
                );
            },
        );

        try {
            $this->tenancy->forTenant(
                $first,
                fn (): mixed => $runtime->transaction(
                    function () use ($runtime, $second): never {
                        $this->tenancy->forTenant(
                            $second,
                            function () use ($runtime): void {
                                $this->assertSame(
                                    ['B'],
                                    $this->runtimeValues(
                                        $runtime,
                                        read: false,
                                    ),
                                );
                            },
                        );

                        throw new RuntimeException(
                            'roll back the session-state probe',
                        );
                    },
                ),
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'roll back the session-state probe',
                $exception->getMessage(),
            );
        }

        $this->tenancy->forTenant(
            $first,
            function () use ($runtime): void {
                $this->assertSame(
                    ['A'],
                    $this->runtimeValues($runtime, read: false),
                );
            },
        );

        $runtime->reconnect();
        $this->tenancy->forTenant(
            $second,
            function () use ($readPdo, $runtime, $writePdo): void {
                $this->assertSame(
                    ['B'],
                    $this->runtimeValues($runtime, read: true),
                );
                $this->assertSame(
                    ['B'],
                    $this->runtimeValues($runtime, read: false),
                );
                $this->assertNotSame(
                    $writePdo,
                    $runtime->getRawPdo(),
                );
                $this->assertNotSame(
                    $readPdo,
                    $runtime->getRawReadPdo(),
                );
            },
        );

        foreach ([true, false] as $read) {
            try {
                $this->runtimeValues($runtime, $read);
                $this->fail(
                    'Expected missing context to fail closed.',
                );
            } catch (QueryException $exception) {
                $this->assertSame('22P02', $exception->getCode(), $exception->getMessage());
            }
        }
    }

    #[Group('tenancy-security-invariant-validation-tenant-scoping')]
    public function testPresenceValidationHonorsPostgresRlsBypassAliasesAndCrossSchemaTables(): void
    {
        $this->enableTenantPresenceValidation();
        $this->createTable('protected_records', identity: true);
        $this->admin->statement(
            "create table {$this->schema}.tenant_domains (id uuid primary key, tenant_id uuid not null, domain text not null unique)",
        );
        $this->admin->statement(
            "alter table {$this->schema}.tenant_domains owner to {$this->managementRole}",
        );
        $manager = $this->manager([
            $this->node('protected_records'),
            $this->node('tenant_domains', exempt: true),
        ]);
        $this->assertSame([], $manager->reconcile());

        $tenantAId = '0198f848-eac7-7ca4-88f8-a4ec57724d21';
        $tenantBId = '0198f848-eac7-7ca4-88f8-a4ec57724d22';
        $this->admin->insert(
            "insert into {$this->schema}.protected_records (tenant_id, value) values (?, ?), (?, ?), (?, ?)",
            [$tenantAId, 'alpha', $tenantAId, 'gamma', $tenantBId, 'beta'],
        );
        $this->admin->insert(
            "insert into {$this->schema}.tenant_domains (id, tenant_id, domain) values (?, ?, ?), (?, ?, ?)",
            [
                (string) Str::uuid7(),
                $tenantAId,
                'a.example.com',
                (string) Str::uuid7(),
                $tenantBId,
                'b.example.com',
            ],
        );

        $tenantA = (new Tenant)->newInstance([], true)->setRawAttributes(['id' => $tenantAId], true);
        $runtime = $this->database->connection($this->runtimeConnection);

        // Configure a second connection alias pointing at the same PostgreSQL database and schema.
        $config = $this->app->make(ConfigRepository::class);
        $aliasConnection = "{$this->runtimeConnection}-alias";
        $config->set(
            "database.connections.{$aliasConnection}",
            $config->array("database.connections.{$this->runtimeConnection}"),
        );
        $config->set('tenancy.rls.additional_connections', [$aliasConnection]);
        PdoConnection::configureSessionUsing(new RlsSessionConfigurator($this->tenancy, $config));

        try {
            // Active tenant A: ordinary exists/unique and batched wildcard checks scope to tenant A.
            $this->tenancy->forTenant($tenantA, function () use ($runtime, $aliasConnection, $tenantAId): void {
                $this->assertTrue(Validator::make(['value' => 'alpha'], ['value' => 'exists:protected_records,value'])->passes());
                $this->assertTrue(Validator::make(['value' => 'beta'], ['value' => 'exists:protected_records,value'])->fails());
                $this->assertTrue(Validator::make(['value' => 'beta'], ['value' => 'unique:protected_records,value'])->passes());

                // Second validation with a batch makes zero metadata or connection-identity queries.
                $runtime->flushQueryLog();
                $runtime->enableQueryLog();
                $this->assertTrue(
                    Validator::make(
                        ['items' => [['value' => 'alpha'], ['value' => 'gamma']]],
                        ['items.*.value' => 'exists:protected_records,value'],
                    )->passes(),
                );
                $this->assertCount(1, $runtime->getQueryLog());
                $this->assertStringContainsString('tenant_id', $runtime->getQueryLog()[0]['query']);

                // Warm connection alias once, then prove the second validation makes 0 metadata or identity queries.
                $this->assertTrue(Validator::make(['value' => 'alpha'], ['value' => "exists:{$aliasConnection}.protected_records,value"])->passes());
                $this->assertTrue(Validator::make(['value' => 'beta'], ['value' => "exists:{$aliasConnection}.protected_records,value"])->fails());
                $alias = $this->database->connection($aliasConnection);
                $alias->flushQueryLog();
                $alias->enableQueryLog();
                $this->assertTrue(
                    Validator::make(
                        ['items' => [['value' => 'alpha'], ['value' => 'gamma']]],
                        ['items.*.value' => "exists:{$aliasConnection}.protected_records,value"],
                    )->passes(),
                );
                $this->assertCount(1, $alias->getQueryLog());
                $this->assertStringContainsString('tenant_id', $alias->getQueryLog()[0]['query']);
                $this->assertContains($tenantAId, $alias->getQueryLog()[0]['bindings']);

                // RLS-exempt tenant_domains is still scoped under tenant A.
                $this->assertTrue(Validator::make(['domain' => 'b.example.com'], ['domain' => 'unique:tenant_domains,domain'])->passes());
            });

            // Missing tenant context throws TenantContextMissingException before hitting RLS.
            $this->assertThrows(
                static fn (): bool => Validator::make(
                    ['value' => 'alpha'],
                    ['value' => 'unique:protected_records,value'],
                )->passes(),
                TenantContextMissingException::class,
            );

            // withoutTenantScope() aligns app predicate bypass with PostgreSQL RLS bypass.
            $this->tenancy->withoutTenantScope(function (): void {
                $this->assertTrue(Validator::make(['value' => 'beta'], ['value' => 'exists:protected_records,value'])->passes());
                $this->assertTrue(Validator::make(['value' => 'beta'], ['value' => 'unique:protected_records,value'])->fails());
                $this->assertTrue(Validator::make(['domain' => 'b.example.com'], ['domain' => 'unique:tenant_domains,domain'])->fails());
            });

            // Bypassing the app predicate alone cannot grant wider DB access under PostgreSQL RLS.
            $rawForTenantA = new BaseValidator(
                $this->app->make('translator'),
                ['value' => 'beta'],
                ['value' => 'exists:protected_records,value'],
            );
            $rawForTenantA->setPresenceVerifier($this->app->make('validation.presence'));
            $this->assertFalse(
                $this->tenancy->forTenant($tenantA, static fn (): bool => $rawForTenantA->passes()),
            );

            $rawWithoutTenant = new BaseValidator(
                $this->app->make('translator'),
                ['value' => 'alpha'],
                ['value' => 'exists:protected_records,value'],
            );
            $rawWithoutTenant->setPresenceVerifier($this->app->make('validation.presence'));
            $this->assertThrows(
                static fn (): bool => $rawWithoutTenant->passes(),
                function (QueryException $exception): bool {
                    $this->assertSame('22P02', $exception->getCode(), $exception->getMessage());

                    return true;
                },
            );

            // Same-schema qualified table scopes normally; separate PostgreSQL schema stays unscoped.
            $otherSchema = "{$this->schema}_other";
            $this->additionalSchemas[] = $otherSchema;
            $this->admin->statement("create schema {$otherSchema}");
            $this->admin->statement("grant usage on schema {$otherSchema} to {$this->runtimeRole}");
            $this->admin->statement(
                "create table {$otherSchema}.protected_records (id serial primary key, tenant_id uuid not null, value text not null)",
            );
            $this->admin->statement("grant select on {$otherSchema}.protected_records to {$this->runtimeRole}");
            $this->admin->insert(
                "insert into {$otherSchema}.protected_records (tenant_id, value) values (?, ?)",
                [$tenantBId, 'beta'],
            );
            try {
                $this->tenancy->forTenant($tenantA, function () use ($runtime, $otherSchema, $tenantAId): void {
                    RlsOtherSchemaRecord::$dynamicTable = "{$this->schema}.protected_records";
                    $this->assertTrue(
                        Validator::make(['value' => 'alpha'], ['value' => [Rule::exists(RlsOtherSchemaRecord::class, 'value')]])->passes(),
                    );
                    $runtime->flushQueryLog();
                    $runtime->enableQueryLog();
                    $this->assertTrue(
                        Validator::make(['value' => 'beta'], ['value' => [Rule::exists(RlsOtherSchemaRecord::class, 'value')]])->fails(),
                    );
                    $this->assertCount(1, $runtime->getQueryLog());
                    $this->assertStringContainsString('tenant_id', $runtime->getQueryLog()[0]['query']);
                    $this->assertContains($tenantAId, $runtime->getQueryLog()[0]['bindings']);

                    RlsOtherSchemaRecord::$dynamicTable = "{$otherSchema}.protected_records";
                    $this->assertTrue(
                        Validator::make(['value' => 'beta'], ['value' => [Rule::exists(RlsOtherSchemaRecord::class, 'value')]])->passes(),
                    );
                });
            } finally {
                RlsOtherSchemaRecord::$dynamicTable = '';
            }
        } finally {
            $this->database->purge($aliasConnection);
        }
    }

    /**
     * Create the tenant root table under the management role.
     */
    protected function createTenantsTable(): void
    {
        $this->admin->statement(<<<SQL
            create table {$this->schema}.tenants (
                id uuid primary key,
                name text not null,
                slug text not null unique,
                status text not null,
                settings jsonb not null default '{}',
                activated_at timestamp null,
                archived_at timestamp null,
                purge_eligible_at timestamp null,
                purge_started_at timestamp null,
                imported_manifest_hash text null,
                import_finalization jsonb null,
                created_at timestamp null,
                updated_at timestamp null
            )
            SQL);
        $this->admin->statement("alter table {$this->schema}.tenants owner to {$this->managementRole}");
    }

    /**
     * Create one graph-owned table under the management role.
     */
    protected function createTable(
        string $table,
        bool $identity = false,
        bool $exempt = false,
        ?string $schema = null,
    ): void {
        $schema ??= $this->schema;
        $id = $identity
            ? 'bigint generated by default as identity primary key'
            : 'uuid primary key';
        $this->admin->statement(
            "create table {$schema}.{$table} (id {$id}, tenant_id uuid not null, value text)",
        );
        $this->admin->statement(
            "alter table {$schema}.{$table} owner to {$this->managementRole}",
        );

        if ($exempt) {
            $this->admin->statement(
                "alter table {$schema}.{$table} enable row level security",
            );
            $this->admin->statement(
                "alter table {$schema}.{$table} force row level security",
            );
            $this->admin->statement(
                "create policy tenancy_isolation on {$schema}.{$table} using (false)",
            );
        }
    }

    /**
     * Create one range-partitioned graph-owned table under the management role.
     *
     * Its high partition is partitioned again, with one leaf of its own.
     */
    protected function createPartitionedTable(string $table): void
    {
        $this->admin->statement(
            "create table {$this->schema}.{$table} (id uuid primary key, tenant_id uuid not null, value text) partition by range (id)",
        );
        $this->admin->statement(
            "create index {$table}_tenant_index on {$this->schema}.{$table} (tenant_id, id)",
        );
        $this->admin->statement(
            "create table {$this->schema}.{$table}_low partition of {$this->schema}.{$table} for values from (minvalue) to ('80000000-0000-0000-0000-000000000000')",
        );
        $this->admin->statement(
            "create table {$this->schema}.{$table}_high partition of {$this->schema}.{$table} for values from ('80000000-0000-0000-0000-000000000000') to (maxvalue) partition by range (id)",
        );
        $this->admin->statement(
            "create table {$this->schema}.{$table}_high_leaf partition of {$this->schema}.{$table}_high for values from ('80000000-0000-0000-0000-000000000000') to (maxvalue)",
        );

        foreach ([$table, "{$table}_low", "{$table}_high", "{$table}_high_leaf"] as $relation) {
            $this->admin->statement(
                "alter table {$this->schema}.{$relation} owner to {$this->managementRole}",
            );
        }
    }

    /**
     * Create one additional isolated PostgreSQL role.
     */
    protected function createAdditionalRole(string $name): string
    {
        $role = "{$name}_" . bin2hex(random_bytes(5));
        $this->admin->statement("create role {$role} nologin");
        $this->additionalRoles[] = $role;

        return $role;
    }

    /**
     * Create one hydrated tenant identity.
     */
    protected function tenant(string $key): Tenant
    {
        return (new Tenant)
            ->newInstance([], true)
            ->setRawAttributes(['id' => $key], true);
    }

    /**
     * Return visible runtime values from one physical connection side.
     *
     * @return list<string>
     */
    protected function runtimeValues(
        ConnectionInterface $connection,
        bool $read,
    ): array {
        return array_column(
            $connection->select(
                "select value from {$this->schema}.session_records order by value",
                useReadPdo: $read,
            ),
            'value',
        );
    }

    /**
     * Create one graph node for an integration table.
     */
    protected function node(
        string $table,
        bool $exempt = false,
    ): TenantTableNode {
        return new TenantTableNode(
            driver: 'pgsql',
            table: $table,
            columns: [],
            rlsExempt: $exempt,
            exportExcluded: false,
            portableKey: null,
            transformer: null,
            transformerVersion: null,
            purge: PurgeStrategy::Raw,
            purgeModel: null,
            foreignKeys: [],
            deferredReferences: [],
            globalReferences: [],
            globalMorphs: [],
        );
    }

    /**
     * Create a manager for fixed graph nodes.
     *
     * @param list<TenantTableNode> $nodes
     */
    protected function manager(array $nodes): RlsManager
    {
        $graph = Double::for(TenantTableGraph::class)->strict();
        $graph->allows('tables')
            ->returns($nodes);

        return new RlsManager(
            $this->database,
            $this->app->make(ConfigRepository::class),
            $graph,
            $this->app->make(ConnectionFactory::class),
        );
    }

    /**
     * Return PostgreSQL relation facts.
     */
    protected function relation(
        string $table,
        ?string $schema = null,
    ): stdClass {
        $schema ??= $this->schema;

        /** @var stdClass */
        return $this->admin->selectOne(
            <<<'SQL'
                select
                    relation.oid::bigint as oid,
                    owner.rolname as owner,
                    case when relation.relrowsecurity then 1 else 0 end as rls_enabled,
                    case when relation.relforcerowsecurity then 1 else 0 end as rls_forced
                from pg_class as relation
                join pg_namespace as namespace on namespace.oid = relation.relnamespace
                join pg_roles as owner on owner.oid = relation.relowner
                where namespace.nspname = ?
                    and relation.relname = ?
                SQL,
            [$schema, $table],
        );
    }

    /**
     * Return the package policy for one table.
     */
    protected function policy(string $table): stdClass
    {
        /** @var stdClass */
        return $this->admin->selectOne(
            <<<'SQL'
                select
                    policy.oid::bigint as oid,
                    policy.polname as policy_name,
                    policy.polcmd as command,
                    case when policy.polpermissive then 1 else 0 end as permissive,
                    case when policy.polroles = array[0::oid]::oid[] then 1 else 0 end as public,
                    pg_get_expr(policy.polqual, policy.polrelid) as using_expression,
                    pg_get_expr(policy.polwithcheck, policy.polrelid) as check_expression
                from pg_policy as policy
                join pg_class as relation on relation.oid = policy.polrelid
                join pg_namespace as namespace on namespace.oid = relation.relnamespace
                where namespace.nspname = ?
                    and relation.relname = ?
                    and policy.polname = 'tenancy_isolation'
                SQL,
            [$this->schema, $table],
        );
    }

    /**
     * Return all policy names for one table.
     *
     * @return list<string>
     */
    protected function policyNames(
        string $table,
        ?string $schema = null,
    ): array {
        $schema ??= $this->schema;

        return array_column(
            $this->admin->select(
                <<<'SQL'
                    select policy.polname as policy_name
                    from pg_policy as policy
                    join pg_class as relation on relation.oid = policy.polrelid
                    join pg_namespace as namespace on namespace.oid = relation.relnamespace
                    where namespace.nspname = ?
                        and relation.relname = ?
                    order by policy.polname
                    SQL,
                [$schema, $table],
            ),
            'policy_name',
        );
    }

    /**
     * Assert one manager call fails with an actionable configuration error.
     */
    protected function assertMisconfiguration(
        callable $callback,
        string $message,
    ): void {
        try {
            $callback();
            $this->fail(
                'Expected a tenancy RLS configuration failure.',
            );
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString(
                $message,
                $exception->getMessage(),
            );
        }
    }

    /**
     * Assert the runtime role has only the allowed table privileges.
     */
    protected function assertRuntimeTablePrivileges(int $tableOid): void
    {
        /** @var stdClass $privileges */
        $privileges = $this->admin->selectOne(
            <<<'SQL'
                select
                    has_table_privilege(?, ?::oid, 'SELECT')::integer as can_select,
                    has_table_privilege(?, ?::oid, 'INSERT')::integer as can_insert,
                    has_table_privilege(?, ?::oid, 'UPDATE')::integer as can_update,
                    has_table_privilege(?, ?::oid, 'DELETE')::integer as can_delete,
                    has_table_privilege(?, ?::oid, 'TRUNCATE')::integer as can_truncate,
                    has_table_privilege(?, ?::oid, 'REFERENCES')::integer as can_reference,
                    has_table_privilege(?, ?::oid, 'TRIGGER')::integer as can_trigger
                SQL,
            [
                $this->runtimeRole,
                $tableOid,
                $this->runtimeRole,
                $tableOid,
                $this->runtimeRole,
                $tableOid,
                $this->runtimeRole,
                $tableOid,
                $this->runtimeRole,
                $tableOid,
                $this->runtimeRole,
                $tableOid,
                $this->runtimeRole,
                $tableOid,
            ],
        );

        $this->assertSame(1, (int) $privileges->can_select);
        $this->assertSame(1, (int) $privileges->can_insert);
        $this->assertSame(1, (int) $privileges->can_update);
        $this->assertSame(1, (int) $privileges->can_delete);
        $this->assertSame(0, (int) $privileges->can_truncate);
        $this->assertSame(0, (int) $privileges->can_reference);
        $this->assertSame(0, (int) $privileges->can_trigger);
    }

    /**
     * Assert column-owned sequences use the exact runtime privilege set.
     */
    protected function assertRuntimeSequencePrivileges(
        int $tableOid,
    ): void {
        /** @var stdClass $sequence */
        $sequence = $this->admin->selectOne(
            <<<'SQL'
                select
                    sequence.oid::bigint as oid,
                    owner.rolname as owner
                from pg_depend as dependency
                join pg_class as sequence
                    on sequence.oid = dependency.objid
                    and sequence.relkind = 'S'
                join pg_roles as owner on owner.oid = sequence.relowner
                where dependency.classid = 'pg_class'::regclass
                    and dependency.refclassid = 'pg_class'::regclass
                    and dependency.refobjid = ?::oid
                    and dependency.refobjsubid > 0
                    and dependency.deptype in ('a', 'i')
                SQL,
            [$tableOid],
        );
        $this->assertSame($this->ownerRole, $sequence->owner);

        /** @var stdClass $privileges */
        $privileges = $this->admin->selectOne(
            <<<'SQL'
                select
                    has_sequence_privilege(?, ?::oid, 'USAGE')::integer as can_use,
                    has_sequence_privilege(?, ?::oid, 'SELECT')::integer as can_select,
                    has_sequence_privilege(?, ?::oid, 'UPDATE')::integer as can_update
                SQL,
            [
                $this->runtimeRole,
                $sequence->oid,
                $this->runtimeRole,
                $sequence->oid,
                $this->runtimeRole,
                $sequence->oid,
            ],
        );
        $this->assertSame(1, (int) $privileges->can_use);
        $this->assertSame(1, (int) $privileges->can_select);
        $this->assertSame(0, (int) $privileges->can_update);
    }

    /**
     * Wire Tenancy's validation presence resolver onto the test validator factory.
     */
    protected function enableTenantPresenceValidation(): void
    {
        $this->app->make(ConfigRepository::class)->set('tenancy.tenant_model', Tenant::class);
        $this->app->instance(TenancyManager::class, $this->tenancy);
        Validator::resolvePresenceConditionsUsing(
            $this->app->make(TenantPresenceConditions::class)->resolve(...),
        );
    }
}

class RlsOtherSchemaRecord extends Model
{
    public static string $dynamicTable = '';

    public function getTable(): string
    {
        return self::$dynamicTable;
    }
}

class RlsIndexedRecord extends Model
{
    use TenantScoped;

    public bool $timestamps = false;
}

class RlsGrantUser extends Model implements HasTenantAccess
{
    use HasTenantAccessGrants;

    public bool $timestamps = false;

    protected ?string $table = 'rls_grant_users';

    /** @var list<string> */
    protected array $fillable = ['name'];
}
