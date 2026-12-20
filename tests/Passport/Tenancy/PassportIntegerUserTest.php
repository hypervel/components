<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\Foundation\Auth\User as BaseUser;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Contracts\OAuthenticatable;
use Hypervel\Passport\HasApiTokens;
use Hypervel\Passport\Integrations\Tenancy\Models\SharedClient;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantToken;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Concerns\HasTenantAccessGrants;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\TenancyManager;

class PassportIntegerUserTest extends PassportTestCase
{
    /**
     * Configure integer user keys before tenancy validates the grant model.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        SchemaBuilder::defaultMorphKeyType('int');

        $app->make('config')->set([
            'auth.providers.users.model' => PassportIntegerUser::class,
            'passport.tenancy.clients' => 'shared',
        ]);
    }

    /**
     * Create the application's integer-keyed users table.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });
    }

    public function testIntegerUsersAndUuidSharedClientsWorkTogether(): void
    {
        $this->assertSame('integer', Schema::getColumnType('oauth_access_tokens', 'user_id'));

        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $user = PassportIntegerUser::create([
            'name' => 'Int User',
            'email' => 'int@example.com',
            'password' => 'secret',
        ]);
        $user->grantTenantAccess($first);

        /** @var SharedClient $client */
        $client = $this->app->make(ClientRepository::class)->createPersonalAccessGrantClient('Shared Personal');
        $client->grantTenantAccess($first);
        $client->grantTenantAccess($second);

        $this->assertTrue($user->belongsToTenant($first));
        $this->assertFalse($user->belongsToTenant($second));
        $this->assertTrue($client->belongsToTenant($first));
        $this->assertTrue($client->belongsToTenant($second));

        $token = $this->app->make(TenancyManager::class)->forTenant(
            $first,
            static fn (): string => $user->createToken('Personal')->accessToken,
        );
        $this->assertNotSame('', $token);
        $this->assertSame(1, TenantToken::count());
        $this->assertSame($user->id, (int) TenantToken::firstOrFail()->user_id);
        $this->assertSame($first->id, TenantToken::firstOrFail()->tenant_id);
    }
}

class PassportIntegerUser extends BaseUser implements OAuthenticatable, HasTenantAccess
{
    use HasApiTokens;
    use HasTenantAccessGrants;

    protected ?string $table = 'users';

    protected array $guarded = [];
}
