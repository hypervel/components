<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sanctum\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Sanctum\Integrations\Tenancy\Concerns\TenantBoundToken;
use Hypervel\Sanctum\PersonalAccessToken;
use Hypervel\Sanctum\Sanctum;
use Hypervel\Sanctum\SanctumServiceProvider;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Database\Purge\TenantExternalStatePurger;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

use function hash;

#[WithConfig('database.default', 'testing')]
class SanctumTablePolicyTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            SanctumServiceProvider::class,
        ];
    }

    /**
     * Configure the application-owned Sanctum token model.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'sanctum.cache' => ['enabled' => true, 'store' => 'file'],
            'cache.stores.file' => [
                'driver' => 'file',
                'path' => $app->storagePath('framework/cache/data/sanctum-table-policy'),
            ],
            'queue.connections.tenancy-test' => ['driver' => 'redis', 'retry_after' => 3900],
            'tenancy.data_operations.connection' => 'tenancy-test',
            'tenancy.data_operations.queue' => 'tenancy-data',
        ]);
        Sanctum::usePersonalAccessTokenModel(
            TenantBoundPersonalAccessToken::class,
        );
    }

    /**
     * Clear credential cache entries created by the test.
     */
    protected function tearDownInCoroutine(): void
    {
        $this->app->make('files')->deleteDirectory($this->app->storagePath('framework/cache/data/sanctum-table-policy'));
    }

    /**
     * Assert the loaded Sanctum provider contributes its token table policy.
     */
    public function testRegistersTheConfiguredSanctumTokenTable(): void
    {
        $policies = $this->app
            ->make(TenantTablePolicyRegistrar::class)
            ->policies();

        $this->assertArrayHasKey(
            'tenant_bound_personal_access_tokens',
            $policies,
        );
        $this->assertTrue(
            $policies['tenant_bound_personal_access_tokens']->rlsExempt,
        );
        $this->assertTrue(
            $policies['tenant_bound_personal_access_tokens']->exportExcluded,
        );
        $this->assertSame(PurgeStrategy::ViaModel, $policies['tenant_bound_personal_access_tokens']->purge);
        $this->assertSame(TenantBoundPersonalAccessToken::class, $policies['tenant_bound_personal_access_tokens']->purgeModel);
    }

    public function testPurgeInvalidatesOnlyTheDeletedTenantsCachedTokens(): void
    {
        Schema::morphUsingUuids();
        $migration = require __DIR__ . '/../../../src/sanctum/database/migrations/2023_08_03_000000_create_personal_access_tokens_table.php';
        $migration->up();
        Schema::rename('personal_access_tokens', 'tenant_bound_personal_access_tokens');
        Schema::create('purge_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });
        config()->set('tenancy.schema.global_tables', [
            ...config()->array('tenancy.schema.global_tables'),
            'purge_users',
        ]);
        config()->set('tenancy.schema.global_morphs', [[
            'table' => 'tenant_bound_personal_access_tokens',
            'morph' => 'tokenable',
            'alias' => 'user',
            'target_table' => 'purge_users',
            'target_key' => 'id',
            'compatibility_columns' => [],
        ]]);
        $tenancy = $this->app->make(TenancyManager::class);
        $credentials = [];
        $tenants = [];

        foreach (['first', 'second'] as $slug) {
            $tenant = Tenant::create([
                'name' => $slug,
                'slug' => $slug,
                'status' => TenantStatus::Provisioning,
                'settings' => [],
            ]);
            $token = $tenancy->forTenant($tenant, function () use ($slug): TenantBoundPersonalAccessToken {
                $token = new TenantBoundPersonalAccessToken;
                $token->forceFill([
                    'tokenable_type' => 'user',
                    'tokenable_id' => (string) Str::uuid7(),
                    'name' => 'API',
                    'token' => hash('sha256', $slug),
                    'abilities' => ['*'],
                ])->save();

                return $token;
            });
            $tenants[] = $tenant;
            $credentials[] = $token->id . '|' . $slug;
            $this->assertNotNull(TenantBoundPersonalAccessToken::findToken($token->id . '|' . $slug));
        }

        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles');
        $externalState->expects('deleteExternalState');
        $this->app->instance(TenantExternalStatePurger::class, $externalState);
        $result = $this->app->make(TenantPurger::class)->purge(
            $tenants[0]->id,
            (string) Str::uuid7(),
            initial: true,
        );

        $this->assertTrue($result->completed);
        $this->assertNull(TenantBoundPersonalAccessToken::findToken($credentials[0]));
        $this->assertNotNull(TenantBoundPersonalAccessToken::findToken($credentials[1]));
    }

    public function testPublishesSanctumMigrationsWithPublishesMigrationsAndRunsConditionally(): void
    {
        $paths = $this->app->make(ProviderRegistrations::class)->pathsToPublish(SanctumServiceProvider::class, 'sanctum-migrations');
        $this->assertNotSame([], $paths);

        $migration = require __DIR__ . '/../../../src/sanctum/database/migrations/2023_08_03_000000_create_personal_access_tokens_table.php';
        $migration->up();

        try {
            $this->assertTrue(Schema::hasColumn('personal_access_tokens', 'tenant_id'));
            $this->assertTrue(Schema::hasForeignKey('personal_access_tokens', ['tenant_id']));
            $this->assertTrue(Schema::hasIndex('personal_access_tokens', ['tenant_id']));
        } finally {
            $migration->down();
        }
    }
}

class TenantBoundPersonalAccessToken extends PersonalAccessToken implements HasTenantAccess
{
    use TenantBoundToken;

    protected ?string $table = 'tenant_bound_personal_access_tokens';
}
