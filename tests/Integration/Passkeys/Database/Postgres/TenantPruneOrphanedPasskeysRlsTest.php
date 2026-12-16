<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Passkeys\Database\Postgres;

use Hypervel\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Passkeys\Contracts\PasskeyUser;
use Hypervel\Passkeys\Passkey;
use Hypervel\Passkeys\PasskeyAuthenticatable;
use Hypervel\Passkeys\PasskeysServiceProvider;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Database\Rls\RlsSessionConfigurator;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Integration\Tenancy\Fixtures\InteractsWithTenancyDatabases;
use Hypervel\Tests\Tenancy\TestCase;

use function bin2hex;
use function dirname;
use function random_bytes;

#[RequiresDatabase('pgsql')]
class TenantPruneOrphanedPasskeysRlsTest extends TestCase
{
    use InteractsWithTenancyDatabases;

    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            PasskeysServiceProvider::class,
        ];
    }

    public function testPruneOrphanedPasskeysCommandPreservesLiveOwnersAcrossTenantsUnderPostgresRls(): void
    {
        $admin = DB::connection();
        $database = $this->app->make(DatabaseManager::class);
        $suffix = bin2hex(random_bytes(5));
        $schemaName = "passkeys_rls_{$suffix}";
        $role = "passkeys_runtime_{$suffix}";
        $adminConnectionName = $database->getDefaultConnection();
        $runtimeConnectionName = "passkeys-runtime-{$suffix}";
        $base = (new ConfigurationUrlParser)->parseConfiguration(
            config()->array("database.connections.{$adminConnectionName}"),
        );
        $runtime = $base;
        $runtime['username'] = $role;
        $runtime['password'] = 'passkeys-test';
        $runtime['search_path'] = [$schemaName];
        $runtime['read'] = [];
        $runtime['write'] = [];

        $adminSchemaConfig = $base;
        $adminSchemaConfig['search_path'] = [$schemaName];
        $adminSchemaConnectionName = "passkeys-admin-{$suffix}";
        $previousDefault = config()->string('database.default');

        $admin->statement("create role {$role} login password 'passkeys-test'");

        try {
            $admin->statement("create schema {$schemaName}");
            $admin->statement("grant usage on schema {$schemaName} to {$role}");

            config([
                "database.connections.{$adminSchemaConnectionName}" => $adminSchemaConfig,
                "database.connections.{$runtimeConnectionName}" => $runtime,
                'tenancy.rls.enabled' => true,
                'tenancy.rls.additional_connections' => [],
            ]);

            $database->usingConnection($adminSchemaConnectionName, static function (): void {
                $tenantsMigration = require dirname(__DIR__, 5) . '/src/tenancy/database/migrations/0000_00_00_000000_create_tenants_table.php';
                $tenantsMigration->up();

                Schema::morphUsingUuids();
                $passkeysMigration = require dirname(__DIR__, 5) . '/src/passkeys/database/migrations/2024_01_01_000000_create_passkeys_table.php';
                $passkeysMigration->up();

                Schema::create('rls_passkey_users', static function (Blueprint $table): void {
                    $table->uuid('id')->primary();
                    $table->tenantUuid();
                    $table->string('name');
                    $table->string('email');
                });
            });

            $tenantVar = config()->string('tenancy.rls.tenant_variable');
            $bypassVar = config()->string('tenancy.rls.bypass_variable');

            $admin->statement("grant select, insert, update, delete on {$schemaName}.tenants, {$schemaName}.passkeys, {$schemaName}.rls_passkey_users to {$role}");
            $admin->statement("grant usage, select on all sequences in schema {$schemaName} to {$role}");
            $admin->statement("alter table {$schemaName}.rls_passkey_users enable row level security");
            $admin->statement("alter table {$schemaName}.rls_passkey_users force row level security");
            $admin->statement("create policy tenancy_isolation on {$schemaName}.rls_passkey_users using (
                case when current_setting('{$bypassVar}', true) = 'true' then true
                else tenant_id::text = nullif(current_setting('{$tenantVar}', true), '')
                end
            ) with check (
                case when current_setting('{$bypassVar}', true) = 'true' then true
                else tenant_id::text = nullif(current_setting('{$tenantVar}', true), '')
                end
            )");

            config(['database.default' => $runtimeConnectionName]);
            $database->purge($runtimeConnectionName);
            $tenancy = $this->app->make(TenancyManager::class);
            PdoConnection::configureSessionUsing(new RlsSessionConfigurator($tenancy, $this->app->make('config')));

            $tenantA = Tenant::factory()->create(['slug' => 'alpha']);
            $tenantB = Tenant::factory()->create(['slug' => 'beta']);

            $userA = $tenancy->forTenant($tenantA, static fn (): RlsPasskeyUser => RlsPasskeyUser::create([
                'name' => 'Tenant A User',
                'email' => 'a@example.test',
            ]));
            $userB = $tenancy->forTenant($tenantB, static fn (): RlsPasskeyUser => RlsPasskeyUser::create([
                'name' => 'Tenant B User',
                'email' => 'b@example.test',
            ]));
            $orphanUser = $tenancy->forTenant($tenantA, static fn (): RlsPasskeyUser => RlsPasskeyUser::create([
                'name' => 'Deleted User',
                'email' => 'orphan@example.test',
            ]));

            $passkeyA = $userA->passkeys()->create([
                'name' => 'Key A',
                'credential_id' => 'rls-cred-a',
                'credential' => ['id' => 'rls-cred-a'],
            ]);
            $passkeyB = $userB->passkeys()->create([
                'name' => 'Key B',
                'credential_id' => 'rls-cred-b',
                'credential' => ['id' => 'rls-cred-b'],
            ]);
            $orphanPasskey = $orphanUser->passkeys()->create([
                'name' => 'Orphan Key',
                'credential_id' => 'rls-cred-orphan',
                'credential' => ['id' => 'rls-cred-orphan'],
            ]);

            $tenancy->forTenant($tenantA, static fn () => RlsPasskeyUser::query()->whereKey($orphanUser->id)->delete());

            // Prove RLS blocks direct unscoped reads without bypass.
            $this->assertSame(0, RlsPasskeyUser::query()->withoutGlobalScopes()->count());

            // Dry-run counts only the orphan and leaves all passkeys intact.
            $this->artisan('passkeys:prune-orphans', ['--dry-run' => true])
                ->expectsOutputToContain(RlsPasskeyUser::class . ': 1')
                ->expectsOutputToContain('Found 1 orphaned passkeys.')
                ->assertExitCode(0);
            $this->assertSame(3, Passkey::query()->count());

            // Real prune removes only the orphan and preserves both live tenants' credentials.
            $this->artisan('passkeys:prune-orphans')
                ->expectsOutputToContain(RlsPasskeyUser::class . ': 1')
                ->expectsOutputToContain('Pruned 1 orphaned passkeys.')
                ->assertExitCode(0);
            $this->assertFalse($tenancy->isBypassed());

            $this->assertDatabaseHas('passkeys', ['id' => $passkeyA->getKey()]);
            $this->assertDatabaseHas('passkeys', ['id' => $passkeyB->getKey()]);
            $this->assertDatabaseMissing('passkeys', ['id' => $orphanPasskey->getKey()]);
        } finally {
            config(['database.default' => $previousDefault]);
            $database->purge($runtimeConnectionName);
            $database->purge($adminSchemaConnectionName);
            $admin->statement("drop schema if exists {$schemaName} cascade");
            $admin->statement("drop role if exists {$role}");
        }
    }
}

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $email
 */
class RlsPasskeyUser extends Model implements AuthenticatableContract, HasTenantAccess, PasskeyUser
{
    use Authenticatable;
    use PasskeyAuthenticatable;
    use HasUuids;
    use TenantScoped;

    protected ?string $table = 'rls_passkey_users';

    protected array $fillable = ['name', 'email'];

    public bool $timestamps = false;
}
