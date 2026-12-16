<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Tenancy;

use Hypervel\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Auth\Access\Authorizable;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Http\Middleware\EnsureClientIsResourceOwner;
use Hypervel\Passport\Integrations\Tenancy\Models\SharedClient;
use Hypervel\Passport\Passport;
use Hypervel\Permission\Middleware\PermissionMiddleware;
use Hypervel\Permission\PermissionServiceProvider;
use Hypervel\Permission\Traits\HasRoles;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Route;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Tenancy\Fixtures\TenancyPermission;
use Hypervel\Tests\Tenancy\Fixtures\TenancyRole;

use function dirname;

class PassportPermissionTest extends PassportTestCase
{
    /**
     * Register Permission alongside the real OAuth integration.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [...parent::getPackageProviders($app), PermissionServiceProvider::class];
    }

    /**
     * Configure shared machine clients with cached tenant permissions.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        Passport::useClientModel(PassportPermissionClient::class);
        $app->make('config')->set([
            'passport.tenancy.clients' => 'shared',
            'permission.use_passport_client_credentials' => true,
            'permission.models.role' => TenancyRole::class,
            'permission.models.permission' => TenancyPermission::class,
            'permission.cache.store' => 'file',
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
     * Create UUID subject assignments with the tenant partition.
     */
    protected function setUpInCoroutine(): void
    {
        parent::setUpInCoroutine();
        (require dirname(__DIR__, 2) . '/Tenancy/Fixtures/permission_migration.php')->up();
    }

    public function testSharedClientAssignmentsStayInTheirTenantAfterTokenResolution(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        /** @var PassportPermissionClient $client */
        $client = $this->app->make(ClientRepository::class)->createClientCredentialsGrantClient('Shared');
        $tokens = [];

        foreach ([$first, $second] as $tenant) {
            $client->grantTenantAccess($tenant);
            $tenancy->setTenant($tenant);
            $permission = TenancyPermission::create(['name' => 'read-reports', 'guard_name' => 'passport']);
            $role = TenancyRole::create(['name' => 'report-reader', 'guard_name' => 'passport']);
            $role->givePermissionTo($permission);

            if ($tenant->is($first)) {
                $client->assignRole($role);
            }

            $tokens[] = $this->post('/oauth/token', [
                'grant_type' => 'client_credentials',
                'client_id' => $client->id,
                'client_secret' => $client->plainSecret,
            ])->assertOk()->json('access_token');
        }

        $tenancy->forgetTenant();
        Route::get('/reports', fn (): array => ['tenant' => $tenancy->tenantKey()])->middleware([
            'tenancy.resolve:machine',
            EnsureClientIsResourceOwner::class,
            'tenancy.resolve-token',
            PermissionMiddleware::using('read-reports', 'passport'),
        ]);

        $this->withToken($tokens[0])->getJson('/reports')->assertOk()->assertJsonPath('tenant', $first->id);
        $this->withToken($tokens[1])->getJson('/reports')->assertForbidden();
        $queries = 0;
        DB::listen(static function () use (&$queries): void {
            ++$queries;
        });
        $this->withToken($tokens[0])->getJson('/reports')->assertOk();
        $this->withToken($tokens[1])->getJson('/reports')->assertForbidden();
        $this->assertSame(0, $queries);

        $tenancy->forTenant($first, fn () => $client->removeRole('report-reader'));
        $this->withToken($tokens[0])->getJson('/reports')->assertForbidden();
        $tenancy->forTenant($second, fn () => $client->assignRole('report-reader'));
        $this->withToken($tokens[1])->getJson('/reports')->assertOk()->assertJsonPath('tenant', $second->id);
        $this->withToken($tokens[0])->getJson('/reports')->assertForbidden();
    }
}

class PassportPermissionClient extends SharedClient implements AuthorizableContract
{
    use Authorizable;
    use HasRoles;

    protected string $guard_name = 'passport';
}
