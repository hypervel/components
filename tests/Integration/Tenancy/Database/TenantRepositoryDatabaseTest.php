<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Database;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Tenancy\TestCase;
use PHPUnit\Framework\Attributes\Group;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql', 'sqlite'])]
class TenantRepositoryDatabaseTest extends TestCase
{
    /**
     * Define the tenancy repository test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'cache.default' => 'array',
            'tenancy.tenant_model' => TenantRepositoryDatabaseTestTenant::class,
            'tenancy.resolvers.path.allowed_binding_fields' => [
                'id',
                'slug',
                'short_key',
                'binding_code',
                'binding_number',
            ],
        ]);
    }

    /**
     * Assert physical bindings have one exact spelling on every database.
     */
    #[Group('tenancy-security-invariant-canonical-binding-spelling')]
    public function testPhysicalBindingSpellingIsExact(): void
    {
        $database = $this->app->make(DatabaseManager::class);
        $connection = $database->connection();
        $schema = $connection->getSchemaBuilder();
        $schema->dropIfExists('tenancy_repository_bindings');

        try {
            $schema->create(
                'tenancy_repository_bindings',
                static function (Blueprint $table): void {
                    $table->uuid('id')->primary();
                    $table->string('binding_code')->unique();
                    $table->integer('binding_number')->unique();
                },
            );
            $tenantKey = '01890f7e-7b5a-7000-8000-000000000001';
            $connection->table('tenancy_repository_bindings')->insert([
                'id' => $tenantKey,
                'binding_code' => 'acme',
                'binding_number' => 1,
            ]);
            $repository = $this->app->make(TenantRepository::class);

            $this->assertSame(
                $tenantKey,
                $repository->findByColumn('binding_code', 'acme')
                    ?->getTenantKey(),
            );
            $this->assertSame(
                $tenantKey,
                $repository->findByColumn('binding_number', '1')
                    ?->getTenantKey(),
            );
            $this->assertNull(
                $repository->findByColumn('binding_code', 'ACME'),
            );
            $this->assertNull(
                $repository->findByColumn('binding_number', '01'),
            );
        } finally {
            $schema->dropIfExists('tenancy_repository_bindings');
        }
    }
}

class TenantRepositoryDatabaseTestTenant extends Tenant
{
    /**
     * The table associated with the model.
     */
    protected ?string $table = 'tenancy_repository_bindings';
}
