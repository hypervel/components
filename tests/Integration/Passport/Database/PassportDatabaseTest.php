<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Passport\Database;

use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Database\QueryException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Console\VendorPublishCommand;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Integrations\Tenancy\Models\SharedClient;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Integration\Passport\Fixtures\PassportDatabaseTestCase;
use PHPUnit\Framework\Attributes\TestWith;

use function array_any;
use function array_diff;
use function array_find;
use function array_map;
use function array_reverse;
use function array_values;
use function basename;
use function dirname;
use function glob;
use function sort;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strtolower;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql', 'sqlite'])]
class PassportDatabaseTest extends PassportDatabaseTestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testReplacementSchemaPreservesOwnershipAndReplayEvidence(bool $shared): void
    {
        $first = (string) Str::uuid7();
        $second = (string) Str::uuid7();
        foreach ([$first, $second] as $index => $id) {
            DB::table('tenants')->insert([
                'id' => $id, 'name' => 'Tenant', 'slug' => 'tenant-' . $index,
                'status' => 'active', 'settings' => '{}',
            ]);
        }
        $client = (string) Str::uuid7();
        DB::table('oauth_clients')->insert([
            'id' => $client, 'name' => 'App', 'secret' => null, 'revoked' => false,
            'grant_types' => '["authorization_code"]', 'redirect_uris' => '[]',
            ...($shared ? [] : ['tenant_id' => $first]),
        ]);
        $token = Str::random(80);
        DB::table('oauth_access_tokens')->insert([
            'id' => $token, 'tenant_id' => $first, 'client_id' => $client, 'revoked' => false,
            'user_id' => 1, 'provider' => 'users', 'expires_at' => '2040-01-01 00:00:00',
        ]);
        $family = (string) Str::uuid7();
        DB::table('oauth_refresh_token_families')->insert(['id' => $family, 'tenant_id' => $first]);
        DB::table('oauth_refresh_tokens')->insert([
            'id' => Str::random(80), 'tenant_id' => $first, 'family_id' => $family,
            'access_token_id' => $token, 'revoked' => true,
        ]);
        DB::table('oauth_access_tokens')->where('id', $token)->delete();
        $this->assertSame(1, DB::table('oauth_refresh_tokens')->count());

        try {
            DB::table('oauth_refresh_tokens')->insert([
                'id' => Str::random(80), 'tenant_id' => $second, 'family_id' => $family,
                'access_token_id' => $token, 'revoked' => false,
            ]);
            $this->fail('A refresh token cannot reference another tenant\'s family.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('oauth_refresh_tokens')->count());
        }

        $attributes = ['id' => Str::random(80), 'tenant_id' => $second, 'client_id' => $client, 'revoked' => false];
        if ($shared) {
            $this->assertTrue(DB::table('oauth_access_tokens')->insert($attributes));
        } else {
            $this->expectException(QueryException::class);
            DB::table('oauth_access_tokens')->insert($attributes);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRollbackSucceedsAfterChangingClientsMode(bool $shared): void
    {
        $this->assertSame($shared, Schema::hasTable('oauth_client_tenant'));

        config(['passport.tenancy.clients' => $shared ? 'tenant' : 'shared']);

        foreach (array_reverse($this->migrations) as $migration) {
            $migration->down();
        }
        $this->migrations = [];

        foreach ([
            'oauth_auth_codes',
            'oauth_access_tokens',
            'oauth_refresh_tokens',
            'oauth_clients',
            'oauth_refresh_token_families',
            'oauth_signing_keys',
            'oauth_device_codes',
            'oauth_consents',
            'oauth_pushed_authorization_requests',
            'oauth_client_tenant',
            'tenants',
        ] as $table) {
            $this->assertFalse(Schema::hasTable($table), "Table [{$table}] was not rolled back.");
        }
    }

    #[TestWith([true])]
    public function testSharedClientGrantUpsertIsIdempotentAndRaisesForeignKeyViolation(bool $shared): void
    {
        $first = Tenant::create(['name' => 'First', 'slug' => 'first', 'status' => 'active', 'settings' => []]);
        $second = Tenant::create(['name' => 'Second', 'slug' => 'second', 'status' => 'active', 'settings' => []]);
        /** @var SharedClient $client */
        $client = $this->app->make(ClientRepository::class)->createClientCredentialsGrantClient('Shared');

        $client->grantTenantAccess($first);
        $client->grantTenantAccess($first);
        $this->assertSame(
            1,
            DB::table('oauth_client_tenant')->where('tenant_id', $first->id)->where('client_id', $client->id)->count(),
        );

        // Removing the shared client behind a stale instance must fail on the client FK rather than silently succeed.
        $phantom = $this->app->make(ClientRepository::class)->createClientCredentialsGrantClient('Phantom');
        DB::table('oauth_clients')->where('id', $phantom->id)->delete();

        $this->expectException(QueryException::class);
        $phantom->grantTenantAccess($second);
    }

    #[TestWith([false, true])]
    #[TestWith([true, true])]
    #[TestWith([true, false])]
    public function testPublishedMigrationsPreserveDependencyOrderWithDateRewritingOnAndOff(bool $shared, bool $rewriteDates): void
    {
        // Roll back the pre-migrated fixture tables so we exercise the published files from scratch.
        foreach (array_reverse($this->migrations) as $migration) {
            $migration->down();
        }
        $this->migrations = [];

        $files = new Filesystem;
        $directory = database_path('migrations');
        $files->ensureDirectoryExists($directory);
        $before = glob($directory . '/*.php') ?: [];

        if (! $rewriteDates) {
            VendorPublishCommand::dontUpdateMigrationDates();
        }

        try {
            $this->artisan('vendor:publish', ['--tag' => 'passport-migrations'])->assertSuccessful();

            $after = glob($directory . '/*.php') ?: [];
            $published = array_values(array_diff($after, $before));
            sort($published);
            $this->assertCount(11, $published);

            if (! $rewriteDates) {
                $this->assertContains('2016_06_01_000001_create_oauth_auth_codes_table.php', array_map(basename(...), $published));
                $this->assertContains('2026_10_17_000004_add_oauth_tenant_foreign_keys.php', array_map(basename(...), $published));
            } else {
                $this->assertNotContains('2016_06_01_000001_create_oauth_auth_codes_table.php', array_map(basename(...), $published));
            }

            $root = require dirname(__DIR__, 4) . '/src/tenancy/database/migrations/0000_00_00_000000_create_tenants_table.php';
            $root->up();
            $this->migrations[] = $root;

            foreach ($published as $path) {
                /** @var Migration $migration */
                $migration = require $path;

                if (! $migration->shouldRun()) {
                    continue;
                }

                $migration->up();
                $this->migrations[] = $migration;
            }

            $this->assertSame($shared, Schema::hasTable('oauth_client_tenant'));
            $this->assertSame(! $shared, Schema::hasColumn('oauth_clients', 'tenant_id'));
            $this->assertNotEmpty(Schema::getForeignKeys('oauth_auth_codes'));
            $this->assertNotEmpty(Schema::getForeignKeys('oauth_access_tokens'));
            $this->assertNotEmpty(Schema::getForeignKeys('oauth_refresh_tokens'));
        } finally {
            foreach (array_diff(glob($directory . '/*.php') ?: [], $before) as $created) {
                $files->delete($created);
            }
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPretendForeignKeyMigrationPreviewsRollbackAndFreshInstall(bool $shared): void
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $passportMigrationsDir = dirname(__DIR__, 4) . '/src/passport/database/migrations';
        /** @var Migration $foreignKeyMigration */
        $foreignKeyMigration = require $passportMigrationsDir . '/2026_10_17_000004_add_oauth_tenant_foreign_keys.php';

        $targets = [
            'oauth_refresh_tokens' => 'oauth_refresh_token_families',
            'oauth_access_tokens' => 'oauth_clients',
            'oauth_auth_codes' => 'oauth_clients',
        ];
        $liveForeignKeys = [];

        foreach ($targets as $table => $expectedTarget) {
            $match = array_find(
                Schema::getForeignKeys($table),
                static fn (array $foreignKey): bool => str_ends_with($foreignKey['foreign_table'], $expectedTarget),
            );
            $this->assertNotNull($match, "Expected live foreign key on [{$table}] referencing [{$expectedTarget}].");
            $liveForeignKeys[$table] = $match;
        }

        $downSql = array_map(
            static fn (array $query): string => strtolower($query['query']),
            $connection->pretend(static fn () => $foreignKeyMigration->down()),
        );

        foreach ($targets as $table => $expectedTarget) {
            if ($driver === 'sqlite') {
                $rebuild = array_find(
                    $downSql,
                    static fn (string $sql): bool => str_contains($sql, 'create table "__temp__')
                        && str_contains($sql, $table),
                );
                $this->assertNotNull($rebuild, "Expected SQLite rebuild preview for [{$table}].");
                $this->assertStringNotContainsString($expectedTarget, $rebuild);
                $this->assertStringContainsString('tenants', $rebuild);
            } else {
                $constraintName = strtolower((string) $liveForeignKeys[$table]['name']);
                $this->assertNotSame('', $constraintName);
                $this->assertTrue(
                    array_any(
                        $downSql,
                        static fn (string $sql): bool => str_starts_with($sql, 'alter table')
                            && str_contains($sql, $table)
                            && (str_contains($sql, 'drop foreign key') || str_contains($sql, 'drop constraint'))
                            && str_contains($sql, $constraintName),
                    ),
                    "Expected foreign key drop preview for [{$table}] naming [{$constraintName}].",
                );
            }

            $this->assertTrue(
                array_any(
                    Schema::getForeignKeys($table),
                    static fn (array $foreignKey): bool => str_ends_with($foreignKey['foreign_table'], $expectedTarget),
                ),
                "Pretend rollback mutated [{$table}] foreign keys.",
            );
        }

        foreach (array_reverse($this->migrations) as $migration) {
            $migration->down();
        }
        $this->migrations = [];

        /** @var Migrator $migrator */
        $migrator = $this->app->make('migrator');
        $createdRepository = false;

        if (! $migrator->repositoryExists()) {
            $migrator->getRepository()->createRepository();
            $createdRepository = true;
        }

        $upSql = [];
        $connection->listen(static function (QueryExecuted $event) use (&$upSql): void {
            $upSql[] = $event->sql;
        });

        try {
            $migrator->run([
                dirname(__DIR__, 4) . '/src/tenancy/database/migrations/0000_00_00_000000_create_tenants_table.php',
                $passportMigrationsDir,
            ], ['pretend' => true]);

            $this->assertSame(
                $shared,
                array_any(
                    $upSql,
                    static fn (string $sql): bool => str_starts_with(strtolower($sql), 'create table')
                        && str_contains(strtolower($sql), 'oauth_client_tenant'),
                ),
            );

            foreach ($targets as $table => $expectedTarget) {
                if ($driver === 'sqlite') {
                    $this->assertContains(
                        "-- SQLite cannot preview table rebuild for [{$table}] because the table does not exist yet.",
                        $upSql,
                    );
                } else {
                    $this->assertTrue(
                        array_any(
                            $upSql,
                            static fn (string $sql): bool => str_starts_with(strtolower($sql), 'alter table')
                                && str_contains(strtolower($sql), $table)
                                && str_contains(strtolower($sql), 'foreign key')
                                && str_contains(strtolower($sql), $expectedTarget),
                        ),
                        "Expected foreign key creation preview for [{$table}] referencing [{$expectedTarget}].",
                    );
                }
            }

            $this->assertFalse(Schema::hasTable('oauth_clients'));
            $this->assertFalse(Schema::hasTable('oauth_client_tenant'));
        } finally {
            if ($createdRepository) {
                $migrator->deleteRepository();
            }
        }
    }
}
