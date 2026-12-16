<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Passkeys\Database;

use Hypervel\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Passkeys\Contracts\PasskeyUser;
use Hypervel\Passkeys\Integrations\Tenancy\TenantPasskeyPurger;
use Hypervel\Passkeys\Passkey;
use Hypervel\Passkeys\PasskeyAuthenticatable;
use Hypervel\Passkeys\PasskeysServiceProvider;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Tenancy\TestCase;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql', 'sqlite'])]
class TenantPasskeyPurgerDatabaseTest extends TestCase
{
    use DatabaseTruncation;

    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            PasskeysServiceProvider::class,
        ];
    }

    public function testPurgerDeletesMixedIntegerAndUuidTenantScopedOwnersOnStringMorphColumn(): void
    {
        Schema::dropIfExists('passkeys');
        Schema::dropIfExists('mixed_passkey_int_users');
        Schema::dropIfExists('mixed_passkey_uuid_users');

        try {
            Schema::create('passkeys', static function (Blueprint $table): void {
                $table->id();
                $table->string('user_type');
                $table->string('user_id');
                $table->index(['user_type', 'user_id']);
                $table->string('name');
                $table->string('credential_id', 1364)->charset('binary')->unique();
                $table->jsonb('credential');
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();
            });

            Schema::create('mixed_passkey_int_users', static function (Blueprint $table): void {
                $table->id();
                $table->tenantUuid();
                $table->string('name');
                $table->string('email');
            });

            Schema::create('mixed_passkey_uuid_users', static function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->tenantUuid();
                $table->string('name');
                $table->string('email');
            });

            $tenantA = Tenant::factory()->create(['slug' => 'alpha']);
            $tenantB = Tenant::factory()->create(['slug' => 'beta']);
            $tenancy = $this->app->make(TenancyManager::class);

            $intUserA = $tenancy->forTenant($tenantA, static fn (): MixedKeyIntPasskeyUser => MixedKeyIntPasskeyUser::forceCreate([
                'id' => 9007199254740992,
                'name' => 'Int A',
                'email' => 'int-a@example.test',
            ]));
            $uuidUserA = $tenancy->forTenant($tenantA, static fn (): MixedKeyUuidPasskeyUser => MixedKeyUuidPasskeyUser::create([
                'name' => 'Uuid A',
                'email' => 'uuid-a@example.test',
            ]));
            $intUserB = $tenancy->forTenant($tenantB, static fn (): MixedKeyIntPasskeyUser => MixedKeyIntPasskeyUser::forceCreate([
                'id' => 9007199254740993,
                'name' => 'Int B',
                'email' => 'int-b@example.test',
            ]));
            $uuidUserB = $tenancy->forTenant($tenantB, static fn (): MixedKeyUuidPasskeyUser => MixedKeyUuidPasskeyUser::create([
                'name' => 'Uuid B',
                'email' => 'uuid-b@example.test',
            ]));

            $intPasskeyA = $this->createPasskey($intUserA, 'mixed-int-a');
            $uuidPasskeyA = $this->createPasskey($uuidUserA, 'mixed-uuid-a');
            $intPasskeyB = $this->createPasskey($intUserB, 'mixed-int-b');
            $uuidPasskeyB = $this->createPasskey($uuidUserB, 'mixed-uuid-b');

            config([
                'auth.providers' => [
                    'int-users' => ['driver' => 'eloquent', 'model' => MixedKeyIntPasskeyUser::class],
                    'uuid-users' => ['driver' => 'eloquent', 'model' => MixedKeyUuidPasskeyUser::class],
                ],
            ]);

            $result = $this->app->make(TenantPasskeyPurger::class)->clean($tenantA);

            $this->assertTrue($result->completed);
            $this->assertDatabaseMissing('passkeys', ['id' => $intPasskeyA->getKey()]);
            $this->assertDatabaseMissing('passkeys', ['id' => $uuidPasskeyA->getKey()]);
            $this->assertDatabaseHas('passkeys', ['id' => $intPasskeyB->getKey()]);
            $this->assertDatabaseHas('passkeys', ['id' => $uuidPasskeyB->getKey()]);
        } finally {
            Schema::dropIfExists('passkeys');
            Schema::dropIfExists('mixed_passkey_int_users');
            Schema::dropIfExists('mixed_passkey_uuid_users');
        }
    }

    private function createPasskey(Model&PasskeyUser $user, string $credentialId): Passkey
    {
        /** @var Passkey $passkey */
        return $user->passkeys()->create([
            'name' => 'Device',
            'credential_id' => $credentialId,
            'credential' => ['id' => $credentialId],
        ]);
    }
}

/**
 * @property int $id
 * @property string $tenant_id
 * @property string $name
 * @property string $email
 */
class MixedKeyIntPasskeyUser extends Model implements AuthenticatableContract, HasTenantAccess, PasskeyUser
{
    use Authenticatable;
    use PasskeyAuthenticatable;
    use TenantScoped;

    protected ?string $table = 'mixed_passkey_int_users';

    protected array $fillable = ['name', 'email'];

    public bool $timestamps = false;
}

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $email
 */
class MixedKeyUuidPasskeyUser extends Model implements AuthenticatableContract, HasTenantAccess, PasskeyUser
{
    use Authenticatable;
    use HasUuids;
    use PasskeyAuthenticatable;
    use TenantScoped;

    protected ?string $table = 'mixed_passkey_uuid_users';

    protected array $fillable = ['name', 'email'];

    public bool $timestamps = false;
}
