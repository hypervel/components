<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Permission\Exceptions\PermissionPartitionNotResolved;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\PermissionServiceProvider;
use Hypervel\Tenancy\Database\Graph\TenantTableGraph;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Integrations\Permission\PermissionIntegration;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\Fixtures\TenancyPermission;
use Hypervel\Tests\Tenancy\Fixtures\TenancyRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function array_column;

#[WithConfig('database.default', 'testing')]
class PermissionIntegrationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            PermissionServiceProvider::class,
        ];
    }

    /**
     * Define the partitioned Permission environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'app.force_https' => true,
            'cache.default' => 'array',
            'permission.models.permission' => TenancyPermission::class,
            'permission.models.role' => TenancyRole::class,
            'permission.teams' => true,
            'permission.column_names.team_foreign_key' => 'team_id',
        ]);
    }

    /**
     * Prepare the application-owned Permission schema.
     */
    protected function setUpInCoroutine(): void
    {
        (require __DIR__ . '/Fixtures/permission_migration.php')->up();
    }

    public function testGraphUsesPermissionAssignmentPrimaryKeys(): void
    {
        $nodes = array_column($this->app->make(TenantTableGraph::class)->archiveTables(), null, 'table');

        $this->assertSame(['tenant_id', 'team_id', 'role_id', 'model_id', 'model_type'], $nodes['model_has_roles']->effectivePortableKey());
        $this->assertSame(['tenant_id', 'team_id', 'permission_id', 'model_id', 'model_type'], $nodes['model_has_permissions']->effectivePortableKey());
        $this->assertSame(['tenant_id', 'permission_id', 'role_id'], $nodes['role_has_permissions']->effectivePortableKey());
    }

    /**
     * Assert the active tenant is the native Permission partition.
     */
    public function testResolvesTheCurrentTenantAsPermissionPartition(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $partition = $this->app
            ->make(PermissionRegistrar::class)
            ->resolvePartition();

        $this->assertNotNull($partition);
        $this->assertSame('tenant_id', $partition->column);
        $this->assertSame($tenant->id, $partition->value);
        $this->assertTrue(PermissionRegistrar::partitioningEnabled());
        $this->assertSame(
            'tenant_id',
            PermissionRegistrar::partitionColumn(),
        );
    }

    /**
     * Assert Permission operations fail closed without tenant context.
     */
    #[Group('tenancy-security-invariant-permission-row-partition')]
    public function testPermissionPartitionRequiresTenantContext(): void
    {
        $this->expectException(PermissionPartitionNotResolved::class);
        $this->expectExceptionMessage('tenant_id');

        $this->app
            ->make(PermissionRegistrar::class)
            ->resolvePartition();
    }

    /**
     * Assert Permission catalogs and caches stay in their tenant partition.
     */
    #[Group('tenancy-security-invariant-permission-row-partition')]
    public function testPermissionCatalogAndCacheArePartitionedByTenant(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $registrar = $this->app->make(PermissionRegistrar::class);

        $this->app->make(TenancyManager::class)->setTenant($first);
        TenancyRole::create(['name' => 'member']);
        TenancyPermission::create(['name' => 'articles.first']);
        $firstPermissions = $registrar->getPermissions();
        $firstRoles = $registrar->getRoles();
        $firstKey = $registrar->getCacheKey();

        $this->assertSame(['articles.first'], $firstPermissions->pluck('name')->all());
        $this->assertSame([$first->id], $firstPermissions->pluck('tenant_id')->all());
        $this->assertSame(['member'], $firstRoles->pluck('name')->all());
        $this->assertSame([$first->id], $firstRoles->pluck('tenant_id')->all());

        $this->app->make(TenancyManager::class)->setTenant($second);
        TenancyRole::create(['name' => 'member']);
        TenancyPermission::create(['name' => 'articles.second']);
        $secondPermissions = $registrar->getPermissions();
        $secondRoles = $registrar->getRoles();
        $secondKey = $registrar->getCacheKey();

        $this->assertSame(['articles.second'], $secondPermissions->pluck('name')->all());
        $this->assertSame([$second->id], $secondPermissions->pluck('tenant_id')->all());
        $this->assertSame(['member'], $secondRoles->pluck('name')->all());
        $this->assertSame([$second->id], $secondRoles->pluck('tenant_id')->all());

        $this->app->make(TenancyManager::class)->setTenant($first);
        $restoredPermissions = $registrar->getPermissions();
        $restoredRoles = $registrar->getRoles();

        $this->assertSame(['articles.first'], $restoredPermissions->pluck('name')->all());
        $this->assertSame([$first->id], $restoredPermissions->pluck('tenant_id')->all());
        $this->assertSame(['member'], $restoredRoles->pluck('name')->all());
        $this->assertSame([$first->id], $restoredRoles->pluck('tenant_id')->all());

        // Read the first explicit cache key while the other tenant is ambient.
        $this->app->make(TenancyManager::class)->setTenant($second);

        $this->assertNotSame($firstKey, $secondKey);
        $this->assertStringContainsString($first->id, $firstKey);
        $this->assertStringContainsString($second->id, $secondKey);

        $firstEntry = $registrar->getCacheRepository()->get($firstKey);
        $secondEntry = $registrar->getCacheRepository()->get($secondKey);

        $this->assertIsArray($firstEntry);
        $this->assertSame('present', $firstEntry['__hypervel_model_cache']);
        $this->assertIsArray($firstEntry['value']);
        $this->assertIsArray($secondEntry);
        $this->assertSame('present', $secondEntry['__hypervel_model_cache']);
        $this->assertIsArray($secondEntry['value']);

        $firstPayload = $firstEntry['value'];
        $secondPayload = $secondEntry['value'];

        $this->assertSame(
            ['articles.first'],
            collect($firstPayload['permissions'])->pluck('attributes.name')->all(),
        );
        $this->assertSame(
            [$first->id],
            collect($firstPayload['permissions'])->pluck('attributes.tenant_id')->all(),
        );
        $this->assertSame(
            ['member'],
            collect($firstPayload['roles'])->pluck('attributes.name')->all(),
        );
        $this->assertSame(
            [$first->id],
            collect($firstPayload['roles'])->pluck('attributes.tenant_id')->all(),
        );
        $this->assertSame(
            ['articles.second'],
            collect($secondPayload['permissions'])->pluck('attributes.name')->all(),
        );
        $this->assertSame(
            [$second->id],
            collect($secondPayload['permissions'])->pluck('attributes.tenant_id')->all(),
        );
        $this->assertSame(
            ['member'],
            collect($secondPayload['roles'])->pluck('attributes.name')->all(),
        );
        $this->assertSame(
            [$second->id],
            collect($secondPayload['roles'])->pluck('attributes.tenant_id')->all(),
        );
    }

    /**
     * Assert teams remain a second dimension inside one tenant.
     */
    #[Group('tenancy-security-invariant-permission-row-partition')]
    public function testPermissionTeamsDoNotReplaceTenantPartitioning(): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        setPermissionsTeamId('team-a');
        $first = TenancyRole::create(['name' => 'member']);
        setPermissionsTeamId('team-b');
        $second = TenancyRole::create(['name' => 'member']);

        $this->assertSame($tenant->id, $first->tenant_id);
        $this->assertSame($tenant->id, $second->tenant_id);
        $this->assertSame('team-a', $first->team_id);
        $this->assertSame('team-b', $second->team_id);
        $this->assertSame(
            $tenant->id,
            $this->app
                ->make(PermissionRegistrar::class)
                ->resolvePartition()
                ?->value,
        );
    }

    /**
     * Assert incompatible Permission model configuration fails health checks.
     *
     * @param class-string $model
     */
    #[DataProvider('invalidPermissionModelProvider')]
    public function testRejectsIncompatiblePermissionModels(
        string $key,
        string $model,
        string $message,
    ): void {
        $this->app->make('config')->set(
            "permission.models.{$key}",
            $model,
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->app->make(PermissionIntegration::class)->initialize();
    }

    /**
     * Provide incompatible Permission models.
     *
     * @return iterable<string, array{string, class-string, string}>
     */
    public static function invalidPermissionModelProvider(): iterable
    {
        yield 'role' => [
            'role',
            InvalidPermissionModel::class,
            'role model',
        ];
        yield 'permission' => [
            'permission',
            InvalidPermissionModel::class,
            'Permission model',
        ];
    }

    /**
     * Assert competing or late partition registration is actionable.
     */
    public function testTranslatesAClosedPartitionRegistrationSlot(): void
    {
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('before the Permission registrar');

        $this->app->make(PermissionIntegration::class)->register();
    }

    /**
     * Create a persisted tenant.
     */
    protected function tenant(string $slug): Tenant
    {
        return Tenant::factory()->create(['slug' => $slug]);
    }
}

class InvalidPermissionModel extends Model
{
}
