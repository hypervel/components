<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\TenantScopingUtilitiesTest;

use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\TestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

#[WithConfig('database.default', 'testing')]
class TenantScopingUtilitiesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Prepare the tenant scoping fixture tables.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::create('tenant_scoping_parents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants');
            $table->string('name');
        });

        Schema::create('tenant_scoping_related', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants');
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('tenant_scoping_pivot', function (Blueprint $table): void {
            $table->uuid('tenant_id');
            $table->uuid('parent_id');
            $table->uuid('related_id');
            $table->string('note')->nullable();
        });

        Schema::create('tenant_query_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('name');
        });
    }

    /**
     * Assert tenant-owned pivot relations require ambient context.
     */
    public function testTenantPivotRelationFailsWithoutTenantContext(): void
    {
        $tenant = $this->tenant('acme');
        $parent = $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): PivotParent => PivotParent::create(['name' => 'Parent']),
        );

        try {
            $parent->relatedRecords();

            $this->fail(
                'The pivot relation without tenant context should have thrown.',
            );
        } catch (TenantContextMissingException $exception) {
            $this->assertStringContainsString(
                'tenant-owned pivot relation on [' . $parent::class . ']',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                "bypass does not supply the pivot's ownership value",
                $exception->getMessage(),
            );
        }
    }

    #[TestWith(['attach'])]
    #[TestWith(['detach'])]
    #[TestWith(['update'])]
    #[TestWith(['sync'])]
    public function testFrozenTenantCannotMutatePivots(string $operation): void
    {
        $tenant = $this->tenant('acme');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $relation = PivotParent::create(['name' => 'Parent'])->relatedRecords();
        $id = PivotRelated::create(['name' => 'Related'])->getKey();
        $relation->attach($id);
        $tenant->status = TenantStatus::Archived;

        $this->expectException(TenantArchivedException::class);
        match ($operation) {
            'attach' => $relation->attach($id),
            'detach' => $relation->detach($id),
            'update' => $relation->updateExistingPivot($id, ['note' => 'changed']),
            'sync' => $relation->sync([]),
        };
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testHeldPivotRelationRequiresItsOriginalTenantContext(bool $switchTenant): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($this->tenant('first'));
        $relation = PivotParent::create(['name' => 'Parent'])->relatedRecords();
        if ($switchTenant) {
            $tenancy->setTenant($this->tenant('second'));
            $this->expectException(TenantMismatchException::class);
            $this->expectExceptionMessage('pivot relation was opened for tenant');
        } else {
            $tenancy->forgetTenant();
            $this->expectException(TenantContextMissingException::class);
        }
        $relation->detach();
    }

    public function testBypassKeepsTheCapturedPivotOwner(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $owner = $this->tenant('first');
        $other = $this->tenant('second');
        $tenancy->setTenant($owner);
        $relation = PivotParent::create(['name' => 'Parent'])->relatedRecords();
        $id = PivotRelated::create(['name' => 'Related'])->getKey();
        $tenancy->setTenant($other);

        $tenancy->withoutTenantScope(fn () => $relation->attach($id));
        $this->assertDatabaseHas('tenant_scoping_pivot', ['tenant_id' => $owner->id, 'related_id' => $id]);

        $this->expectException(TenantMismatchException::class);
        $this->expectExceptionMessage('tenant_scoping_pivot');
        $tenancy->withoutTenantScope(fn () => $relation->updateExistingPivot($id, ['tenant_id' => $other->id]));
    }

    #[TestWith(['attach'])]
    #[TestWith(['update'])]
    public function testPivotAttributesCannotChangeTheCapturedOwner(string $operation): void
    {
        $tenant = $this->tenant('first');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $relation = PivotParent::create(['name' => 'Parent'])->relatedRecords();
        $id = PivotRelated::create(['name' => 'Related'])->getKey();
        $relation->attach($id, ['tenant_id' => $tenant->id]);
        $other = $this->tenant('second');

        $this->expectException(TenantMismatchException::class);
        if ($operation === 'attach') {
            $relation->attach([$id => ['tenant_id' => $other->id]]);
        } else {
            $relation->updateExistingPivot($id, ['tenant_scoping_pivot.TENANT_ID' => $other->id]);
        }
    }

    public function testTenantPivotSyncReadsOnlyScopedKeys(): void
    {
        $tenant = $this->tenant('first');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $parent = PivotParent::create(['name' => 'Parent']);
        $relation = $parent->relatedRecords();
        $parent->setTouchedRelations(['relatedRecords']);
        $related = PivotRelated::create(['name' => 'Related']);
        $id = $related->getKey();
        $this->travel(1)->day();
        $relation->attach($id);
        $this->assertTrue($related->fresh()->updated_at->greaterThan($related->updated_at));

        $connection = DB::connection();
        $connection->enableQueryLog();
        $relation->sync([$id]);
        $queries = $connection->getQueryLog();
        $this->assertCount(1, $queries);
        $this->assertStringStartsWith('select "related_id" from "tenant_scoping_pivot"', $queries[0]['query']);
        $this->assertContains($tenant->id, $queries[0]['bindings']);
    }

    /**
     * Assert native pivot mutations inject and scope tenant ownership.
     */
    #[Group('tenancy-security-invariant-write-ownership')]
    public function testTenantPivotRelationScopesNativeMutations(): void
    {
        $tenant = $this->tenant('acme');
        $other = $this->tenant('other');
        $tenancy = $this->app->make(TenancyManager::class);

        [$parent, $first, $second, $third] = $tenancy->forTenant(
            $tenant,
            fn (): array => [
                PivotParent::create(['name' => 'Parent']),
                PivotRelated::create(['name' => 'First']),
                PivotRelated::create(['name' => 'Second']),
                PivotRelated::create(['name' => 'Third']),
            ],
        );

        $tenancy->forTenant($tenant, function () use (
            $parent,
            $first,
            $second,
            $third,
            $other,
        ): void {
            $parent->relatedRecords()->attach(
                $first->id,
                ['note' => 'attached'],
                false,
            );

            DB::table('tenant_scoping_pivot')->insert([
                'tenant_id' => $other->id,
                'parent_id' => $parent->id,
                'related_id' => $first->id,
                'note' => 'other',
            ]);

            $this->assertSame(
                [$first->id],
                $parent->relatedRecords()->pluck('id')->all(),
            );

            $this->assertSame(
                1,
                $parent->relatedRecords()->updateExistingPivot(
                    $first->id,
                    ['note' => 'updated'],
                    false,
                ),
            );

            $changes = $parent->relatedRecords()->syncWithoutDetaching([
                $first->id => ['note' => 'synced'],
                $second->id => ['note' => 'second'],
            ]);

            $this->assertSame([$second->id], $changes['attached']);
            $this->assertSame([$first->id], $changes['updated']);

            $changes = $parent->relatedRecords()->toggle([
                $first->id,
                $third->id,
            ], false);

            $this->assertSame([$third->id], $changes['attached']);
            $this->assertSame([$first->id], $changes['detached']);

            $changes = $parent->relatedRecords()->sync([$second->id]);

            $this->assertSame(
                [$third->id],
                array_values($changes['detached']),
            );
            $this->assertSame(
                1,
                $parent->relatedRecords()->detach($second->id, false),
            );
        });

        $this->assertSame(
            [],
            DB::table('tenant_scoping_pivot')
                ->where('tenant_id', $tenant->id)
                ->get()
                ->all(),
        );
        $this->assertSame(
            'other',
            DB::table('tenant_scoping_pivot')
                ->where('tenant_id', $other->id)
                ->value('note'),
        );
    }

    /**
     * Assert tenant raw queries fail closed and retain their tenant predicate.
     */
    public function testTenantQueryFactoryScopesRawQueries(): void
    {
        $tenant = $this->tenant('acme');
        $other = $this->tenant('other');

        DB::table('tenant_query_records')->insert([
            [
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenant->id,
                'name' => 'Current',
            ],
            [
                'id' => (string) Str::uuid7(),
                'tenant_id' => $other->id,
                'name' => 'Other',
            ],
        ]);

        $tenancy = $this->app->make(TenancyManager::class);
        $names = $tenancy->forTenant(
            $tenant,
            fn (): array => $tenancy->withoutTenantScope(
                fn (): array => tenant_query('tenant_query_records')
                    ->pluck('name')
                    ->all(),
            ),
        );

        $this->assertSame(['Current'], $names);

        $this->expectException(TenantContextMissingException::class);

        tenant_query('tenant_query_records');
    }

    /**
     * Create a customer tenant fixture.
     */
    protected function tenant(string $slug): Tenant
    {
        return Tenant::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);
    }
}

class PivotParent extends Model
{
    use HasUuids;
    use TenantScoped;

    public bool $timestamps = false;

    protected ?string $table = 'tenant_scoping_parents';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected array $fillable = ['name'];

    /**
     * Return the related tenant records.
     *
     * @return BelongsToMany<PivotRelated, $this, \Hypervel\Database\Eloquent\Relations\Pivot>
     */
    public function relatedRecords(): BelongsToMany
    {
        return $this->tenantBelongsToMany(
            PivotRelated::class,
            'tenant_scoping_pivot',
            'parent_id',
            'related_id',
        )->withPivot(['tenant_id', 'note']);
    }
}

class PivotRelated extends Model
{
    use HasUuids;
    use TenantScoped;

    protected ?string $table = 'tenant_scoping_related';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected array $fillable = ['name'];
}
