<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Passport\Database\Postgres;

use Hypervel\Database\PdoConnection;
use Hypervel\Database\QueryException;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Integrations\Tenancy\Events\PassportKeyRotationDue;
use Hypervel\Passport\Integrations\Tenancy\Models\SharedClient;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantSigningKey;
use Hypervel\Passport\SigningKeyRepository;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Tenancy\Database\Rls\RlsSessionConfigurator;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantSettings;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Integration\Passport\Fixtures\PassportDatabaseTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function array_filter;
use function bin2hex;
use function Hypervel\Coroutine\parallel;
use function random_bytes;
use function usleep;

#[RequiresDatabase('pgsql')]
class PassportRlsTest extends PassportDatabaseTestCase
{
    public function testPostgresKeyManagementRemainsAtomicAndTenantScopedUnderRls(): void
    {
        $admin = DB::connection();
        $role = 'passport_' . bin2hex(random_bytes(5));
        $prefix = $admin->getTablePrefix();
        $keysTable = '"' . $prefix . 'oauth_signing_keys"';
        $configuration = config()->array('database.connections.passport-test');
        $configuration['url'] = null;
        $configuration['username'] = $role;
        $configuration['password'] = 'passport-test';
        $configuration['read'] = [];
        $configuration['write'] = [];
        $previousDefault = config()->string('database.default');
        config([
            'database.default' => 'passport-runtime',
            'database.connections.passport-runtime' => $configuration,
            'tenancy.rls.additional_connections' => [],
        ]);
        $tenancy = $this->app->make(TenancyManager::class);
        PdoConnection::configureSessionUsing(new RlsSessionConfigurator($tenancy, $this->app->make('config')));
        $admin->statement("create role {$role} login password 'passport-test'");

        try {
            $admin->statement("grant usage on schema public to {$role}");
            foreach (['tenants', 'oauth_signing_keys'] as $table) {
                $admin->statement('grant select, insert, update, delete on "' . $prefix . $table . '" to ' . $role);
            }
            $admin->statement("alter table {$keysTable} enable row level security");
            $admin->statement("alter table {$keysTable} force row level security");
            $admin->statement("create policy tenancy_isolation on {$keysTable} using (
                case when current_setting('app.tenant_bypass', true)::boolean then true
                else tenant_id = current_setting('app.current_tenant')::uuid end
            )");

            DB::usingConnection('passport-runtime', function () use ($tenancy): void {
                $first = Tenant::create(['name' => 'First', 'slug' => 'first', 'status' => 'active']);
                $second = Tenant::create(['name' => 'Second', 'slug' => 'second', 'status' => 'active']);
                $keys = $this->app->make(SigningKeyRepository::class);
                $settings = $this->app->make(TenantSettings::class);
                foreach ([$first, $second] as $tenant) {
                    $settings->set($tenant, 'passport.key_rotation_mode', 'manual');
                }
                TenantSigningKey::creating(static function (): void {
                    usleep(5000);
                });
                $created = parallel([
                    fn () => $tenancy->forTenant($first, fn () => $keys->create(2048)),
                    fn () => $tenancy->forTenant($first, fn () => $keys->create(2048)),
                    fn () => $tenancy->forTenant($second, fn () => $keys->create(2048)),
                ]);
                $this->assertCount(2, array_filter($created));
                $this->assertNull($tenancy->tenantKey());
                foreach ([$first, $second] as $tenant) {
                    $tenancy->forTenant($tenant, function () use ($tenant): void {
                        // Raw SQL proves that the database policy, not just Eloquent, isolates keys.
                        $this->assertSame([$tenant->id], DB::table('oauth_signing_keys')->pluck('tenant_id')->all());
                    });
                }
                $this->assertSame(2, $tenancy->withoutTenantScope(fn () => DB::table('oauth_signing_keys')->count()));
                $failure = new RuntimeException('Reject this key.');
                TenantSigningKey::created(static function () use ($failure): void {
                    throw $failure;
                });
                $snapshot = $first->fresh()->settings;
                try {
                    $tenancy->forTenant($first, fn () => $keys->rotate(2048));
                    $this->fail('The failed key mutation must roll back.');
                } catch (RuntimeException $exception) {
                    $this->assertSame($failure, $exception);
                }
                $this->assertSame($snapshot, $first->fresh()->settings);
                $this->assertSame(2, $tenancy->withoutTenantScope(fn () => DB::table('oauth_signing_keys')->count()));
                $this->assertNull($tenancy->tenantKey());

                $this->travel(config()->integer('passport.key_rotation.days') + 1)->days();
                $notified = [];
                Event::listen(PassportKeyRotationDue::class, function (PassportKeyRotationDue $event) use ($tenancy, &$notified): void {
                    $this->assertSame($event->tenantKey, $tenancy->tenantKey());
                    $notified[] = $event->tenantKey;
                });
                $keys->rotateDueKeys();
                $this->assertEqualsCanonicalizing([$first->id, $second->id], $notified);
                $this->assertNull($tenancy->tenantKey());
            });
        } finally {
            config(['database.default' => $previousDefault]);
            DB::purge('passport-runtime');
            $admin->statement("drop owned by {$role}");
            $admin->statement("drop role {$role}");
        }
    }

    #[TestWith([true])]
    public function testSharedClientAssociationRestrictsHardClientDeleteEvenWhenRlsHidesRows(bool $shared): void
    {
        $admin = DB::connection();
        $role = 'passport_shared_' . bin2hex(random_bytes(5));
        $prefix = $admin->getTablePrefix();
        $pivotTable = '"' . $prefix . 'oauth_client_tenant"';
        $configuration = config()->array('database.connections.passport-test');
        $configuration['url'] = null;
        $configuration['username'] = $role;
        $configuration['password'] = 'passport-test';
        $configuration['read'] = [];
        $configuration['write'] = [];
        $previousDefault = config()->string('database.default');
        config([
            'database.default' => 'passport-runtime',
            'database.connections.passport-runtime' => $configuration,
            'tenancy.rls.additional_connections' => [],
        ]);
        $tenancy = $this->app->make(TenancyManager::class);
        PdoConnection::configureSessionUsing(new RlsSessionConfigurator($tenancy, $this->app->make('config')));
        $admin->statement("create role {$role} login password 'passport-test'");

        try {
            $admin->statement("grant usage on schema public to {$role}");
            foreach (['tenants', 'oauth_clients', 'oauth_client_tenant'] as $table) {
                $admin->statement('grant select, insert, update, delete on "' . $prefix . $table . '" to ' . $role);
            }
            $admin->statement("alter table {$pivotTable} enable row level security");
            $admin->statement("alter table {$pivotTable} force row level security");
            $admin->statement("create policy tenancy_isolation on {$pivotTable} for all using (
                case when current_setting('app.tenant_bypass', true)::boolean then true
                else tenant_id = current_setting('app.current_tenant')::uuid end
            ) with check (
                case when current_setting('app.tenant_bypass', true)::boolean then true
                else tenant_id = current_setting('app.current_tenant')::uuid end
            )");

            DB::usingConnection('passport-runtime', function () use ($tenancy): void {
                $first = Tenant::create(['name' => 'First', 'slug' => 'first', 'status' => 'active']);
                $second = Tenant::create(['name' => 'Second', 'slug' => 'second', 'status' => 'active']);
                /** @var SharedClient $client */
                $client = $this->app->make(ClientRepository::class)->createClientCredentialsGrantClient('Shared');

                $client->grantTenantAccess($first);
                $this->assertTrue($client->belongsToTenant($first));
                $this->assertFalse($client->belongsToTenant($second));

                // Under tenant B's RLS session, tenant A's pivot row is invisible, yet restrictOnDelete still blocks hard delete.
                $tenancy->forTenant($second, function () use ($client): void {
                    $this->assertSame(0, DB::table('oauth_client_tenant')->count());

                    try {
                        DB::table('oauth_clients')->where('id', $client->id)->delete();
                        $this->fail('An outstanding oauth_client_tenant row must block hard client deletion under RLS.');
                    } catch (QueryException) {
                    }
                });

                $this->assertTrue(DB::table('oauth_clients')->where('id', $client->id)->exists());
                $this->assertTrue($client->belongsToTenant($first));

                // Revoking the association allows hard deletion cleanly.
                $client->revokeTenantAccess($first);
                $this->assertFalse($client->belongsToTenant($first));
                $this->assertSame(1, DB::table('oauth_clients')->where('id', $client->id)->delete());
            });
        } finally {
            config(['database.default' => $previousDefault]);
            DB::purge('passport-runtime');
            $admin->statement("drop owned by {$role}");
            $admin->statement("drop role {$role}");
        }
    }
}
