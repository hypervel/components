<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Oidc\Database\Factories\ClientSessionFactory;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\User;
use PHPUnit\Framework\Attributes\TestWith;

class OidcConfigurationTest extends OidcTestCase
{
    /**
     * Exercise each client layout with the same shared identity server.
     */
    protected function defineEnvironment(Application $app): void
    {
        $this->sharedClients = $this->providedData()[0];
        parent::defineEnvironment($app);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testMigratesTheSelectedIdentitySchemaAndClassifiesOwnedSessions(bool $shared): void
    {
        $this->assertTrue(Schema::hasColumns('oidc_client_sessions', ['tenant_id', 'sid', 'client_id']));
        $this->assertTrue(Schema::hasIndex('oidc_client_sessions', $shared ? ['client_id'] : ['tenant_id', 'client_id']));
        $tenant = $this->tenant('owner');
        $session = $this->app->make(TenancyManager::class)->forTenant($tenant, static fn () => ClientSessionFactory::new()->create());
        $this->assertSame($tenant->id, $session->tenant_id);
        $this->assertTrue(Str::isUuid($session->user_id));
        $policy = $this->app->make(TenantTablePolicyRegistrar::class)->policies()['oidc_client_sessions'];
        $this->assertTrue($policy->exportExcluded);
        $this->assertTrue($policy->rlsExempt);

        config([
            'tenancy.schema.global_tables' => [
                ...config()->array('tenancy.schema.global_tables'), 'users',
            ],
            'tenancy.schema.global_morphs' => [
                ['table' => 'tenant_access_grants', 'morph' => 'subject', 'alias' => User::class, 'target_table' => 'users', 'target_key' => 'id', 'compatibility_columns' => ['email']],
                ...($shared ? [] : [[
                    'table' => 'oauth_clients', 'morph' => 'owner', 'alias' => User::class, 'target_table' => 'users', 'target_key' => 'id', 'compatibility_columns' => ['email'],
                ]]),
            ],
            'queue.connections.tenancy-data' => ['driver' => 'redis', 'retry_after' => 3900],
            'tenancy.data_operations.connection' => 'tenancy-data',
            'tenancy.data_operations.queue' => 'tenancy-data',
        ]);
        $this->artisan('tenancy:schema:check')->assertSuccessful();
    }
}
