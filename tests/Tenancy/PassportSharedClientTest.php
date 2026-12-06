<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Http\Middleware\EnsureClientIsResourceOwner;
use Hypervel\Passport\Passport;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Route;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantAccessGrantManager;
use Hypervel\Tests\Tenancy\Fixtures\Passport\SharedClient;
use Hypervel\Tests\Tenancy\Fixtures\Passport\Token;
use Hypervel\Tests\Tenancy\Fixtures\Passport\User;

use function array_map;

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

    public function testSharedClientTokensResolveTheirTenantFromCacheAndHonorRevokedGrants(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $client = $this->app->make(ClientRepository::class)->createClientCredentialsGrantClient('Shared');
        $grants = $this->app->make(TenantAccessGrantManager::class);
        $grants->grant($client, $first);
        $grants->grant($client, $second);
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
        $grants->revoke($client, $first);
        $this->withToken($tokens[0])->getJson('/machine')->assertUnauthorized();
        $this->withToken($tokens[1])->getJson('/machine')->assertOk()->assertJsonPath('tenant', $second->id);
        $this->assertSame(2, Token::count());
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

    public function testSharedClientAndGlobalKeySchemaPassesPreflight(): void
    {
        config([
            'tenancy.schema.global_tables' => [
                ...config()->array('tenancy.schema.global_tables'), 'users', 'oauth_clients', 'oauth_signing_keys', 'oauth_pushed_authorization_requests',
            ],
            'tenancy.schema.global_morphs' => [
                ['table' => 'tenant_access_grants', 'morph' => 'subject', 'alias' => User::class, 'target_table' => 'users', 'target_key' => 'id', 'compatibility_columns' => ['email']],
                ['table' => 'tenant_access_grants', 'morph' => 'subject', 'alias' => SharedClient::class, 'target_table' => 'oauth_clients', 'target_key' => 'id', 'compatibility_columns' => ['name']],
            ],
            'tenancy.schema.global_references' => array_map(static fn (string $table): array => [
                'table' => $table,
                'columns' => ['client_id'],
                'foreign_table' => 'oauth_clients',
                'foreign_columns' => ['id'],
                'compatibility_columns' => ['name'],
            ], ['oauth_auth_codes', 'oauth_access_tokens', 'oauth_device_codes']),
            'queue.connections.tenancy-data' => ['driver' => 'redis', 'retry_after' => 3900],
            'tenancy.data_operations.connection' => 'tenancy-data',
            'tenancy.data_operations.queue' => 'tenancy-data',
        ]);

        $this->artisan('tenancy:schema:check')->assertSuccessful();
    }
}
