<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Fixtures;

use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\QueryException;
use Hypervel\Support\Facades\DB;
use Hypervel\Tenancy\Database\Rls\RlsSessionConfigurator;
use Hypervel\Tenancy\TenancyManager;

use function bin2hex;
use function dirname;
use function random_bytes;

trait InteractsWithPostgresRls
{
    /**
     * Run a test against an isolated PostgreSQL schema and restricted runtime role with RLS enabled.
     *
     * @param list<string> $protectedTables
     * @param callable(): void $migrate
     * @param callable(TenancyManager, string, string): void $callback
     * @param list<string> $globalTables
     */
    protected function withIsolatedPostgresRls(
        string $name,
        array $protectedTables,
        callable $migrate,
        callable $callback,
        array $globalTables = [],
    ): void {
        $admin = DB::connection();
        $database = $this->app->make(DatabaseManager::class);
        $suffix = bin2hex(random_bytes(5));
        $schemaName = "{$name}_rls_{$suffix}";
        $role = "{$name}_runtime_{$suffix}";
        $password = "{$name}-test";
        $adminConnectionName = $database->getDefaultConnection();
        $runtimeConnectionName = "{$name}-runtime-{$suffix}";
        $adminSchemaConnectionName = "{$name}-admin-{$suffix}";
        $base = (new ConfigurationUrlParser)->parseConfiguration(
            config()->array("database.connections.{$adminConnectionName}"),
        );

        $runtime = $base;
        $runtime['username'] = $role;
        $runtime['password'] = $password;
        $runtime['prefix'] = '';
        $runtime['search_path'] = [$schemaName];
        $runtime['read'] = [];
        $runtime['write'] = [];

        $adminSchemaConfig = $base;
        $adminSchemaConfig['prefix'] = '';
        $adminSchemaConfig['search_path'] = [$schemaName];

        $previousDefault = config()->string('database.default');
        $admin->statement("create role {$role} login password '{$password}'");

        try {
            $admin->statement("create schema {$schemaName}");
            $admin->statement("grant usage on schema {$schemaName} to {$role}");

            config([
                "database.connections.{$adminSchemaConnectionName}" => $adminSchemaConfig,
                "database.connections.{$runtimeConnectionName}" => $runtime,
                'tenancy.rls.enabled' => true,
                'tenancy.rls.additional_connections' => [],
            ]);

            $database->usingConnection($adminSchemaConnectionName, static function () use ($migrate): void {
                $tenantsMigration = require dirname(__DIR__, 4) . '/src/tenancy/database/migrations/0000_00_00_000000_create_tenants_table.php';
                $tenantsMigration->up();

                $migrate();
            });

            $tenantVariable = config()->string('tenancy.rls.tenant_variable');
            $bypassVariable = config()->string('tenancy.rls.bypass_variable');

            foreach (['tenants', ...$globalTables] as $table) {
                $admin->statement("grant select, insert, update, delete on {$schemaName}.{$table} to {$role}");
            }

            $policyExpression = "CASE WHEN (current_setting('{$bypassVariable}'::text, true))::boolean THEN true ELSE (tenant_id = (current_setting('{$tenantVariable}'::text))::uuid) END";

            foreach ($protectedTables as $table) {
                $admin->statement("grant select, insert, update, delete on {$schemaName}.{$table} to {$role}");
                $admin->statement("alter table {$schemaName}.{$table} enable row level security");
                $admin->statement("alter table {$schemaName}.{$table} force row level security");
                $admin->statement("create policy tenancy_isolation on {$schemaName}.{$table} as permissive for all to public using ({$policyExpression})");
            }

            $admin->statement("grant usage, select on all sequences in schema {$schemaName} to {$role}");

            config(['database.default' => $runtimeConnectionName]);
            $database->purge($runtimeConnectionName);
            $tenancy = $this->app->make(TenancyManager::class);
            PdoConnection::configureSessionUsing(new RlsSessionConfigurator($tenancy, $this->app->make('config')));

            $callback($tenancy, $tenantVariable, $bypassVariable);
        } finally {
            config(['database.default' => $previousDefault]);
            $database->purge($runtimeConnectionName);
            $database->purge($adminSchemaConnectionName);
            $admin->statement("drop schema if exists {$schemaName} cascade");
            $admin->statement("drop role if exists {$role}");
        }
    }

    /**
     * Assert that PostgreSQL RLS rejects an unscoped query without a tenant (SQLSTATE 22P02).
     *
     * @param callable(): mixed $query
     */
    protected function assertRlsRejectsUnscopedQuery(callable $query): void
    {
        try {
            $query();
            $this->fail('Expected protected access without tenant context to fail under PostgreSQL RLS.');
        } catch (QueryException $exception) {
            $this->assertSame('22P02', $exception->getCode(), $exception->getMessage());
        }
    }
}
