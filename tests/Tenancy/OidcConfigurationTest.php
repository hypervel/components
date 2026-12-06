<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Oidc\Database\Factories\ClientSessionFactory;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\ServiceProvider;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\SharedClient;
use Hypervel\Tests\Tenancy\Fixtures\Oidc\User;
use PHPUnit\Framework\Attributes\TestWith;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function str_contains;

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
    public function testPublishesTheSelectedIdentitySchemaAndClassifiesOwnedSessions(bool $shared): void
    {
        $paths = ServiceProvider::pathsToPublish(group: 'tenancy-oidc-migrations');
        $this->assertCount(3, $paths);
        $sessionMigration = array_values(array_filter(array_keys($paths), static fn (string $path): bool => str_contains($path, 'create_oidc_client_sessions')))[0];
        $this->assertStringContainsString($shared ? '/shared-clients/' : '/tenant-clients/', $sessionMigration);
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
                ...config()->array('tenancy.schema.global_tables'), 'users', 'oauth_signing_keys', 'oauth_pushed_authorization_requests',
                ...($shared ? ['oauth_clients'] : []),
            ],
            'tenancy.schema.global_morphs' => [
                ['table' => 'tenant_access_grants', 'morph' => 'subject', 'alias' => User::class, 'target_table' => 'users', 'target_key' => 'id', 'compatibility_columns' => ['email']],
                $shared
                    ? ['table' => 'tenant_access_grants', 'morph' => 'subject', 'alias' => SharedClient::class, 'target_table' => 'oauth_clients', 'target_key' => 'id', 'compatibility_columns' => ['name']]
                    : ['table' => 'oauth_clients', 'morph' => 'owner', 'alias' => User::class, 'target_table' => 'users', 'target_key' => 'id', 'compatibility_columns' => ['email']],
            ],
            'tenancy.schema.global_references' => $shared ? array_map(static fn (string $table): array => [
                'table' => $table, 'columns' => ['client_id'], 'foreign_table' => 'oauth_clients',
                'foreign_columns' => ['id'], 'compatibility_columns' => ['name'],
            ], ['oauth_auth_codes', 'oauth_access_tokens', 'oauth_device_codes', 'oidc_client_sessions']) : [],
            'queue.connections.tenancy-data' => ['driver' => 'redis', 'retry_after' => 3900],
            'tenancy.data_operations.connection' => 'tenancy-data',
            'tenancy.data_operations.queue' => 'tenancy-data',
        ]);
        $this->artisan('tenancy:schema:check')->assertSuccessful();
    }
}
