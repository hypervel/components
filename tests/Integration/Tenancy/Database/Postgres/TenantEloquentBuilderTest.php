<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Database\Postgres;

use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Integration\Tenancy\Fixtures\InteractsWithTenancyDatabases;
use Hypervel\Tests\Tenancy\TestCase;

use function bin2hex;
use function random_bytes;

#[RequiresDatabase('pgsql')]
class TenantEloquentBuilderTest extends TestCase
{
    use InteractsWithTenancyDatabases;

    public function testUpdateFromPreservesOwnershipAndUpdatesTimestamps(): void
    {
        $connection = $this->app->make(DatabaseManager::class)->connection();
        $this->assertTenancyDatabaseEngine($connection, 'pgsql');
        $schema = $connection->getSchemaBuilder();
        $suffix = bin2hex(random_bytes(5));
        $records = "tenancy_update_records_{$suffix}";
        $values = "tenancy_update_values_{$suffix}";
        $tenantKey = '0198f848-eac7-7ca4-88f8-a4ec57724d11';
        $otherTenantKey = '0198f848-eac7-7ca4-88f8-a4ec57724d12';
        $oldTimestamp = '2020-01-01 00:00:00';
        CarbonImmutable::setTestNow($now = '2026-01-01 00:00:00');

        try {
            $schema->create($records, static function (Blueprint $table): void {
                $table->integer('id')->primary();
                $table->uuid('tenant_id');
                $table->string('name');
                $table->timestamps();
            });
            $schema->create($values, static function (Blueprint $table): void {
                $table->integer('record_id')->primary();
                $table->string('name');
            });
            $connection->table($records)->insert([
                ['id' => 1, 'tenant_id' => $tenantKey, 'name' => 'Current', 'updated_at' => $oldTimestamp],
                ['id' => 2, 'tenant_id' => $otherTenantKey, 'name' => 'Other', 'updated_at' => $oldTimestamp],
            ]);
            $connection->table($values)->insert([
                ['record_id' => 1, 'name' => 'Updated'],
                ['record_id' => 2, 'name' => 'Must stay unchanged'],
            ]);

            $tenant = (new Tenant)->newInstance([], true)->setRawAttributes([
                'id' => $tenantKey,
                'status' => TenantStatus::Active->value,
                'imported_manifest_hash' => null,
            ], true);
            $this->app->make(TenancyManager::class)->setTenant($tenant);
            $model = (new UpdateFromRecord)->setConnection($connection->getName())->setTable($records);

            $affected = $model->newQuery()
                ->join("{$values} as source", 'source.record_id', '=', "{$records}.id")
                ->updateFrom(['name' => $connection->raw('source.name')]);

            $this->assertSame(1, $affected);
            $rows = $connection->table($records)->orderBy('id')->get();
            $this->assertSame('Updated', $rows[0]->name);
            $this->assertSame($now, $rows[0]->updated_at);
            $this->assertSame('Other', $rows[1]->name);
            $this->assertSame($oldTimestamp, $rows[1]->updated_at);
        } finally {
            $schema->dropIfExists($values);
            $schema->dropIfExists($records);
        }
    }
}

class UpdateFromRecord extends Model
{
    use TenantScoped;
}
