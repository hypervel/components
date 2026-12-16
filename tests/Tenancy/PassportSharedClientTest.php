<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\Foundation\Auth\User as BaseUser;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Contracts\OAuthenticatable;
use Hypervel\Passport\HasApiTokens;
use Hypervel\Passport\Http\Middleware\EnsureClientIsResourceOwner;
use Hypervel\Passport\Passport;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Actions\ArchiveTenant;
use Hypervel\Tenancy\Concerns\HasTenantAccessGrants;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Tests\Tenancy\Fixtures\Passport\SharedClient;
use Hypervel\Tests\Tenancy\Fixtures\Passport\Token;
use Hypervel\Tests\Tenancy\Fixtures\Passport\User;

class PassportSharedClientTest extends PassportTestCase
{
    /**
     * Configure shared clients and token-derived machine tenancy.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        Passport::useClientModel(SharedClient::class);
        $app->make('config')->set([
            'passport.tenancy.clients' => 'shared',
            'tenancy.cache.store' => 'file',
            'tenancy.urls.origin_role' => null,
            'tenancy.roles.machine' => [
                'guard' => 'passport',
                'requires_tenant' => true,
                'session' => null,
                'resolver' => 'token',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
        ]);
    }

    /**
     * Configure stock integer users alongside UUID shared clients.
     */
    protected function useIntegerUsers(Application $app): void
    {
        $app->booting(static function () use ($app): void {
            SchemaBuilder::defaultMorphKeyType('int');
            $app->make('config')->set([
                'auth.guards.passport' => ['driver' => 'passport', 'provider' => 'users'],
                'auth.providers.users.model' => PassportIntegerUser::class,
            ]);
        });
    }

    public function testSharedClientTokensResolveTheirTenantFromCacheAndHonorRevokedGrants(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        /** @var SharedClient $client */
        $client = $this->app->make(ClientRepository::class)->createClientCredentialsGrantClient('Shared');
        $client->grantTenantAccess($first);
        $client->grantTenantAccess($second);
        $tenancy = $this->app->make(TenancyManager::class);
        $tokens = [];

        foreach ([$first, $second] as $tenant) {
            $tenancy->setTenant($tenant);
            $tokens[] = $this->post('/oauth/token', [
                'grant_type' => 'client_credentials',
                'client_id' => $client->id,
                'client_secret' => $client->plainSecret,
            ])->assertOk()->json('access_token');
        }

        $tenancy->forgetTenant();
        Route::get('/machine', fn (): array => ['tenant' => $tenancy->tenantKey()])->middleware([
            'tenancy.resolve:machine',
            EnsureClientIsResourceOwner::class,
            'tenancy.resolve-token',
        ]);
        $this->withToken($tokens[0])->getJson('/machine')->assertOk()->assertJsonPath('tenant', $first->id);
        $this->withToken($tokens[1])->getJson('/machine')->assertOk()->assertJsonPath('tenant', $second->id);
        $queries = 0;
        DB::listen(static function () use (&$queries): void {
            ++$queries;
        });

        $this->withToken($tokens[0])->getJson('/machine')->assertOk()->assertJsonPath('tenant', $first->id);
        $this->withToken($tokens[1])->getJson('/machine')->assertOk()->assertJsonPath('tenant', $second->id);
        $this->assertSame(0, $queries);
        $client->revokeTenantAccess($first);
        $this->withToken($tokens[0])->getJson('/machine')->assertUnauthorized();
        $this->withToken($tokens[1])->getJson('/machine')->assertOk()->assertJsonPath('tenant', $second->id);
        $this->assertSame(2, Token::count());
    }

    public function testSharedClientMembershipUsesOneQueryColdZeroWarmAndEvictsOnlyRevokedTenant(): void
    {
        config(['passport.cache.enabled' => false]);
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        /** @var SharedClient $client */
        $client = $this->app->make(ClientRepository::class)->createClientCredentialsGrantClient('Shared');

        $queries = 0;
        DB::listen(static function () use (&$queries): void {
            ++$queries;
        });

        // Cold negative check executes one query; repeated warm check executes zero.
        $this->assertFalse($client->belongsToTenant($first));
        $this->assertSame(1, $queries);
        $this->assertFalse($client->belongsToTenant($first));
        $this->assertSame(1, $queries);

        $client->grantTenantAccess($first);
        $client->grantTenantAccess($second);

        $queries = 0;
        $this->assertTrue($client->belongsToTenant($first));
        $this->assertSame(1, $queries);
        $this->assertTrue($client->belongsToTenant($first));
        $this->assertSame(1, $queries);
        $this->assertTrue($client->belongsToTenant($second));
        $this->assertSame(2, $queries);
        $this->assertTrue($client->belongsToTenant($second));
        $this->assertSame(2, $queries);

        // Revoking one tenant evicts its warm decision while leaving the sibling intact.
        $client->revokeTenantAccess($first);

        $queries = 0;
        $this->assertFalse($client->belongsToTenant($first));
        $this->assertSame(1, $queries);
        $this->assertTrue($client->belongsToTenant($second));
        $this->assertSame(1, $queries);
    }

    #[DefineEnvironment('useIntegerUsers')]
    public function testIntegerUsersAndUuidSharedClientsWorkTogether(): void
    {
        Schema::drop('users');
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });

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
        $this->assertSame(1, Token::count());
        $this->assertSame($user->id, (int) Token::firstOrFail()->user_id);
        $this->assertSame($first->id, Token::firstOrFail()->tenant_id);
    }

    public function testGrantAndRevokeRejectArchivedTenants(): void
    {
        $tenant = $this->tenant('frozen');
        /** @var SharedClient $client */
        $client = $this->app->make(ClientRepository::class)->createClientCredentialsGrantClient('Shared');

        $client->grantTenantAccess($tenant);

        config(['tenancy.data_operations.lock_store' => 'array']);
        $archived = $this->app->make(ArchiveTenant::class)->handle($tenant);

        try {
            $client->grantTenantAccess($archived);
            $this->fail('Expected archived tenant grant to fail.');
        } catch (TenantArchivedException) {
        }

        try {
            $client->revokeTenantAccess($archived);
            $this->fail('Expected archived tenant revoke to fail.');
        } catch (TenantArchivedException) {
        }

        $this->assertSame(
            1,
            DB::table('oauth_client_tenant')->where('tenant_id', $tenant->id)->where('client_id', $client->id)->count(),
        );
    }

    public function testSharedClientCannotIssueATenantlessMachineToken(): void
    {
        $client = $this->app->make(ClientRepository::class)->createClientCredentialsGrantClient('Shared');
        $this->post('/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $client->id,
            'client_secret' => $client->plainSecret,
        ])->assertBadRequest()->assertJsonPath('error', 'invalid_grant');

        $this->assertSame(0, Token::count());
    }

    public function testSharedClientAndGlobalKeySchemaPassesPreflightWithoutManualPassportConfig(): void
    {
        config([
            'tenancy.schema.global_tables' => [
                ...config()->array('tenancy.schema.global_tables'),
                'users',
            ],
            'tenancy.schema.global_morphs' => [
                ['table' => 'tenant_access_grants', 'morph' => 'subject', 'alias' => User::class, 'target_table' => 'users', 'target_key' => 'id', 'compatibility_columns' => ['email']],
            ],
            'queue.connections.tenancy-data' => ['driver' => 'redis', 'retry_after' => 3900],
            'tenancy.data_operations.connection' => 'tenancy-data',
            'tenancy.data_operations.queue' => 'tenancy-data',
        ]);

        $this->artisan('tenancy:schema:check')->assertSuccessful();
    }
}

class PassportIntegerUser extends BaseUser implements OAuthenticatable, HasTenantAccess
{
    use HasApiTokens;
    use HasTenantAccessGrants;

    protected ?string $table = 'users';

    protected array $guarded = [];
}
