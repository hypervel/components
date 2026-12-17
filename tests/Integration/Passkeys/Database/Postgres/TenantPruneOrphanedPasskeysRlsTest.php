<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Passkeys\Database\Postgres;

use Hypervel\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Passkeys\Contracts\PasskeyUser;
use Hypervel\Passkeys\Passkey;
use Hypervel\Passkeys\PasskeyAuthenticatable;
use Hypervel\Passkeys\PasskeysServiceProvider;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Integration\Tenancy\Fixtures\InteractsWithPostgresRls;
use Hypervel\Tests\Tenancy\TestCase;

use function dirname;

#[RequiresDatabase('pgsql')]
class TenantPruneOrphanedPasskeysRlsTest extends TestCase
{
    use InteractsWithPostgresRls;

    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            PasskeysServiceProvider::class,
        ];
    }

    public function testPruneOrphanedPasskeysCommandPreservesLiveOwnersAcrossTenantsUnderPostgresRls(): void
    {
        $this->withIsolatedPostgresRls(
            'passkeys',
            ['rls_passkey_users'],
            static function (): void {
                Schema::morphUsingUuids();

                try {
                    $passkeysMigration = require dirname(__DIR__, 5) . '/src/passkeys/database/migrations/2024_01_01_000000_create_passkeys_table.php';
                    $passkeysMigration->up();
                } finally {
                    Schema::defaultMorphKeyType('int');
                }

                Schema::create('rls_passkey_users', static function (Blueprint $table): void {
                    $table->uuid('id')->primary();
                    $table->tenantUuid();
                    $table->string('name');
                    $table->string('email');
                });
            },
            function (TenancyManager $tenancy): void {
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
            },
            globalTables: ['passkeys'],
        );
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
