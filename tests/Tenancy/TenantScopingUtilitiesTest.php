<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\TenantScopingUtilitiesTest;

use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\MorphPivot;
use Hypervel\Database\Eloquent\Relations\MorphToMany;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Concerns\HasTenantPivotRelations;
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

use function array_values;
use function ucfirst;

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

        Schema::create('tenant_scoping_second_parents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants');
            $table->string('name');
        });

        Schema::create('tenant_scoping_tags', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants');
            $table->string('name');
        });

        Schema::create('tenant_scoping_taggables', function (Blueprint $table): void {
            $table->uuid('tenant_id');
            $table->uuid('tag_id');
            $table->uuidMorphs('taggable');
            $table->string('note')->nullable();
        });

        Schema::create('tenant_scoping_global_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });

        Schema::create('tenant_scoping_global_user_related', function (Blueprint $table): void {
            $table->uuid('tenant_id');
            $table->unsignedBigInteger('user_id');
            $table->uuid('related_id');
            $table->string('role')->nullable();
        });

        Schema::create('tenant_scoping_global_taggables', function (Blueprint $table): void {
            $table->uuid('tenant_id');
            $table->uuid('tag_id');
            $table->unsignedBigInteger('subject_id');
            $table->string('subject_type');
            $table->string('note')->nullable();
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

    public function testTenantMorphToManyAndInverseIsolateMorphTypesAndTenants(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        [$parentA, $secondParentA, $tagA1, $tagA2] = $tenancy->forTenant($tenantA, static fn (): array => [
            PivotParent::create(['name' => 'Parent A']),
            PivotSecondParent::create(['name' => 'Second A']),
            PivotTag::create(['name' => 'Urgent']),
            PivotTag::create(['name' => 'Pinned']),
        ]);

        [$parentB, $tagB] = $tenancy->forTenant($tenantB, static fn (): array => [
            PivotParent::create(['name' => 'Parent B']),
            PivotTag::create(['name' => 'Beta Tag']),
        ]);

        // Opening a morph pivot relation without tenant context fails.
        try {
            $parentA->tags();
            $this->fail('Expected tenantMorphToMany() without tenant context to throw.');
        } catch (TenantContextMissingException $exception) {
            $this->assertStringContainsString($parentA::class, $exception->getMessage());
        }

        $tenancy->forTenant($tenantA, function () use ($parentA, $secondParentA, $tagA1, $tagA2, $tenantA, $tenantB): void {
            $parentA->tags()->attach($tagA1->id, ['note' => 'from-parent']);
            $secondParentA->tags()->attach($tagA1->id, ['note' => 'from-second']);

            // Insert a foreign-tenant row with the same parent ID and morph type to verify read/write isolation.
            DB::table('tenant_scoping_taggables')->insert([
                'tenant_id' => $tenantB->id,
                'tag_id' => $tagA1->id,
                'taggable_id' => $parentA->id,
                'taggable_type' => $parentA->getMorphClass(),
                'note' => 'foreign',
            ]);

            $this->assertSame([$tagA1->id], $parentA->tags()->pluck('tenant_scoping_tags.id')->all());
            $this->assertSame('from-parent', $parentA->tags()->first()?->pivot?->note);
            $this->assertSame([$parentA->id], $tagA1->parents()->pluck('tenant_scoping_parents.id')->all());
            $this->assertSame([$secondParentA->id], $tagA1->secondParents()->pluck('tenant_scoping_second_parents.id')->all());

            // Eager load and whereHas respect both morph discriminator and tenant scope.
            $loaded = PivotParent::query()->with('tags')->whereHas('tags')->sole();
            $this->assertSame([$tagA1->id], $loaded->tags->pluck('id')->all());
            $loadedTag = PivotTag::query()->with(['parents', 'secondParents'])->whereKey($tagA1->id)->sole();
            $this->assertSame([$parentA->id], $loadedTag->parents->pluck('id')->all());
            $this->assertSame([$secondParentA->id], $loadedTag->secondParents->pluck('id')->all());

            // Sync reads pivot keys directly with tenant and morph discriminator filters.
            $connection = DB::connection();
            $connection->enableQueryLog();
            $connection->flushQueryLog();
            $changes = $parentA->tags()->sync([$tagA1->id => ['note' => 'synced'], $tagA2->id => ['note' => 'added']]);
            $queries = $connection->getQueryLog();
            $connection->disableQueryLog();

            $this->assertSame([$tagA2->id], $changes['attached']);
            $this->assertSame([$tagA1->id], $changes['updated']);
            $this->assertStringStartsWith('select "tag_id" from "tenant_scoping_taggables"', $queries[0]['query']);
            $this->assertContains($tenantA->id, $queries[0]['bindings']);
            $this->assertContains($parentA->getMorphClass(), $queries[0]['bindings']);

            // Ownership override on update is rejected.
            try {
                $parentA->tags()->updateExistingPivot($tagA1->id, ['tenant_id' => $tenantB->id]);
                $this->fail('Expected ownership override to throw.');
            } catch (TenantMismatchException) {
            }

            // Inverse detach removes only tenant A's PivotParent link, leaving SecondParent and tenant B untouched.
            $this->assertSame(1, $tagA1->parents()->detach($parentA->id));
            $this->assertSame([$secondParentA->id], $tagA1->secondParents()->pluck('tenant_scoping_second_parents.id')->all());
        });

        // Archived tenant blocks both forward and inverse morph pivot mutations.
        $tenantA->status = TenantStatus::Archived;
        $tenancy->forTenant($tenantA, function () use ($parentA, $tagA1, $tagA2): void {
            try {
                $parentA->tags()->attach($tagA1->id);
                $this->fail('Expected archived tenant forward morph attach to throw.');
            } catch (TenantArchivedException) {
            }

            try {
                $tagA2->parents()->detach($parentA->id);
                $this->fail('Expected archived tenant inverse morph detach to throw.');
            } catch (TenantArchivedException) {
            }
        });

        // Tenant B's morph pivot row and tenant B's own operations remain unaffected.
        $this->assertSame(
            'foreign',
            DB::table('tenant_scoping_taggables')
                ->where('tenant_id', $tenantB->id)
                ->value('note'),
        );
        $tenancy->forTenant($tenantB, function () use ($parentB, $tagB): void {
            $parentB->tags()->attach($tagB->id);
            $this->assertSame([$tagB->id], $parentB->tags()->pluck('tenant_scoping_tags.id')->all());
        });
    }

    public function testGlobalParentCanUseHasTenantPivotRelationsAcrossTenants(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        $user = GlobalPivotUser::create(['name' => 'Shared User']);
        [$relatedA, $tagA] = $tenancy->forTenant($tenantA, static fn (): array => [
            PivotRelated::create(['name' => 'Related A']),
            PivotTag::create(['name' => 'Tag A']),
        ]);
        [$relatedB, $tagB] = $tenancy->forTenant($tenantB, static fn (): array => [
            PivotRelated::create(['name' => 'Related B']),
            PivotTag::create(['name' => 'Tag B']),
        ]);

        try {
            $user->relatedRecords();
            $this->fail('Expected global parent tenantBelongsToMany() without context to throw.');
        } catch (TenantContextMissingException $exception) {
            $this->assertStringContainsString(GlobalPivotUser::class, $exception->getMessage());
        }

        $tenancy->forTenant($tenantA, function () use ($user, $relatedA, $tagA): void {
            $user->relatedRecords()->attach($relatedA->id, ['role' => 'editor']);
            $user->tags()->attach($tagA->id, ['note' => 'tenant-a']);

            $this->assertSame([$relatedA->id], $user->relatedRecords()->pluck('tenant_scoping_related.id')->all());
            $this->assertSame([$tagA->id], $user->tags()->pluck('tenant_scoping_tags.id')->all());
            $this->assertSame([$user->id], $tagA->globalUsers()->pluck('tenant_scoping_global_users.id')->all());
        });

        $tenancy->forTenant($tenantB, function () use ($user, $relatedB, $tagB): void {
            $this->assertSame([], $user->relatedRecords()->pluck('tenant_scoping_related.id')->all());
            $this->assertSame([], $user->tags()->pluck('tenant_scoping_tags.id')->all());

            $user->relatedRecords()->sync([$relatedB->id => ['role' => 'viewer']]);
            $user->tags()->sync([$tagB->id => ['note' => 'tenant-b']]);

            $this->assertSame([$relatedB->id], $user->relatedRecords()->pluck('tenant_scoping_related.id')->all());
            $this->assertSame([$tagB->id], $user->tags()->pluck('tenant_scoping_tags.id')->all());
            $this->assertSame([$user->id], $tagB->globalUsers()->pluck('tenant_scoping_global_users.id')->all());
        });

        // Tenant A's rows survive tenant B's sync untouched, and archived tenant A blocks mutations.
        $tenancy->forTenant($tenantA, function () use ($user, $relatedA, $tagA): void {
            $this->assertSame([$relatedA->id], $user->relatedRecords()->pluck('tenant_scoping_related.id')->all());
            $this->assertSame([$tagA->id], $user->tags()->pluck('tenant_scoping_tags.id')->all());
        });

        $tenantA->status = TenantStatus::Archived;
        $tenancy->forTenant($tenantA, function () use ($user, $relatedA): void {
            $this->expectException(TenantArchivedException::class);
            $user->relatedRecords()->detach($relatedA->id);
        });
    }

    public function testOrdinaryBelongsToManyStillWorksAcrossTenantsInsideWithoutTenantScope(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        [$parentA, $relatedA] = $tenancy->forTenant($tenantA, static function (): array {
            $parent = PivotParent::create(['name' => 'Parent A']);
            $related = PivotRelated::create(['name' => 'Related A']);
            $parent->relatedRecords()->attach($related->id, ['note' => 'a']);

            return [$parent, $related];
        });

        [$parentB, $relatedB] = $tenancy->forTenant($tenantB, static function (): array {
            $parent = PivotParent::create(['name' => 'Parent B']);
            $related = PivotRelated::create(['name' => 'Related B']);
            $parent->relatedRecords()->attach($related->id, ['note' => 'b']);

            return [$parent, $related];
        });

        $parents = $tenancy->withoutTenantScope(
            static fn (): Collection => PivotParent::query()->with('allRelatedRecords')->get()->keyBy('id'),
        );

        $this->assertSame([$relatedA->id], $parents[$parentA->id]->allRelatedRecords->pluck('id')->all());
        $this->assertSame([$relatedB->id], $parents[$parentB->id]->allRelatedRecords->pluck('id')->all());
    }

    public function testTenantPivotOrWherePivotCannotCrossTenantsOnSharedParents(): void
    {
        $tenantA = $this->tenant('acme');
        $tenantB = $this->tenant('beta');
        $tenancy = $this->app->make(TenancyManager::class);

        $user = GlobalPivotUser::create(['name' => 'Shared User']);
        [$relatedA, $tagA] = $tenancy->forTenant($tenantA, static fn (): array => [
            PivotRelated::create(['name' => 'Related A']),
            PivotTag::create(['name' => 'Tag A']),
        ]);
        [$relatedB, $tagB] = $tenancy->forTenant($tenantB, static fn (): array => [
            PivotRelated::create(['name' => 'Related B']),
            PivotTag::create(['name' => 'Tag B']),
        ]);

        $tenancy->forTenant($tenantA, static function () use ($user, $relatedA, $tagA): void {
            $user->relatedRecords()->attach($relatedA->id, ['role' => 'special']);
            $user->tags()->attach($tagA->id, ['note' => 'special']);
        });
        $tenancy->forTenant($tenantB, static function () use ($user, $relatedB, $tagB): void {
            $user->relatedRecords()->attach($relatedB->id, ['role' => 'special']);
            $user->tags()->attach($tagB->id, ['note' => 'special']);
        });
        // Add foreign-tenant rows sharing the exact same parent and related IDs to exercise compound-key custom pivot deletes.
        DB::table('tenant_scoping_global_user_related')->insert([
            'tenant_id' => $tenantB->id,
            'user_id' => $user->id,
            'related_id' => $relatedA->id,
            'role' => 'special',
        ]);
        DB::table('tenant_scoping_global_taggables')->insert([
            'tenant_id' => $tenantB->id,
            'tag_id' => $tagA->id,
            'subject_id' => $user->id,
            'subject_type' => $user->getMorphClass(),
            'note' => 'special',
        ]);

        $tenancy->forTenant($tenantA, function () use ($user, $relatedA, $tagA): void {
            $this->assertSame(
                [$relatedA->id],
                $user->relatedRecords()->wherePivot('role', 'missing')->orWherePivot('role', 'special')->pluck('tenant_scoping_related.id')->all(),
            );
            $this->assertSame(
                [$tagA->id],
                $user->tags()->wherePivot('note', 'missing')->orWherePivot('note', 'special')->pluck('tenant_scoping_tags.id')->all(),
            );

            $this->assertSame(
                1,
                $user->relatedRecords()->wherePivot('role', 'missing')->orWherePivot('role', 'special')
                    ->updateExistingPivot($relatedA->id, ['role' => 'updated']),
            );
            $this->assertSame(
                1,
                $user->tags()->wherePivot('note', 'missing')->orWherePivot('note', 'special')
                    ->updateExistingPivot($tagA->id, ['note' => 'updated']),
            );

            $this->assertSame(
                1,
                $user->relatedRecords()->wherePivot('role', 'updated')->orWherePivot('role', 'special')->detach(),
            );
            $this->assertSame(
                1,
                $user->tags()->using(CustomGlobalMorphPivot::class)
                    ->wherePivot('note', 'updated')
                    ->orWherePivot('note', 'special')
                    ->detach($tagA->id),
            );
        });

        $this->assertSame(0, DB::table('tenant_scoping_global_user_related')->where('tenant_id', $tenantA->id)->count());
        $this->assertSame(
            'special',
            DB::table('tenant_scoping_global_user_related')
                ->where('tenant_id', $tenantB->id)
                ->where('related_id', $relatedA->id)
                ->value('role'),
        );
        $this->assertSame(2, DB::table('tenant_scoping_global_user_related')->where('tenant_id', $tenantB->id)->count());

        $this->assertSame(0, DB::table('tenant_scoping_global_taggables')->where('tenant_id', $tenantA->id)->count());
        $this->assertSame(
            'special',
            DB::table('tenant_scoping_global_taggables')
                ->where('tenant_id', $tenantB->id)
                ->where('tag_id', $tagA->id)
                ->value('note'),
        );
        $this->assertSame(2, DB::table('tenant_scoping_global_taggables')->where('tenant_id', $tenantB->id)->count());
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

    /**
     * Return related records via ordinary Laravel belongsToMany().
     *
     * @return BelongsToMany<PivotRelated, $this, \Hypervel\Database\Eloquent\Relations\Pivot>
     */
    public function allRelatedRecords(): BelongsToMany
    {
        return $this->belongsToMany(
            PivotRelated::class,
            'tenant_scoping_pivot',
            'parent_id',
            'related_id',
        )->withPivot(['tenant_id', 'note']);
    }

    /**
     * Return tenant-scoped tags for this parent.
     *
     * @return MorphToMany<PivotTag, $this>
     */
    public function tags(): MorphToMany
    {
        return $this->tenantMorphToMany(
            PivotTag::class,
            'taggable',
            'tenant_scoping_taggables',
            relatedPivotKey: 'tag_id',
        )->withPivot(['tenant_id', 'note']);
    }
}

class PivotSecondParent extends Model
{
    use HasUuids;
    use TenantScoped;

    public bool $timestamps = false;

    protected ?string $table = 'tenant_scoping_second_parents';

    /** @var list<string> */
    protected array $fillable = ['name'];

    /**
     * Return tenant-scoped tags for this second parent type.
     *
     * @return MorphToMany<PivotTag, $this>
     */
    public function tags(): MorphToMany
    {
        return $this->tenantMorphToMany(
            PivotTag::class,
            'taggable',
            'tenant_scoping_taggables',
            relatedPivotKey: 'tag_id',
        )->withPivot(['tenant_id', 'note']);
    }
}

class PivotTag extends Model
{
    use HasUuids;
    use TenantScoped;

    public bool $timestamps = false;

    protected ?string $table = 'tenant_scoping_tags';

    /** @var list<string> */
    protected array $fillable = ['name'];

    /**
     * Return tenant-scoped primary parents linked to this tag.
     *
     * @return MorphToMany<PivotParent, $this>
     */
    public function parents(): MorphToMany
    {
        return $this->tenantMorphedByMany(
            PivotParent::class,
            'taggable',
            'tenant_scoping_taggables',
            foreignPivotKey: 'tag_id',
        )->withPivot(['tenant_id', 'note']);
    }

    /**
     * Return tenant-scoped secondary parents linked to this tag.
     *
     * @return MorphToMany<PivotSecondParent, $this>
     */
    public function secondParents(): MorphToMany
    {
        return $this->tenantMorphedByMany(
            PivotSecondParent::class,
            'taggable',
            'tenant_scoping_taggables',
            foreignPivotKey: 'tag_id',
        )->withPivot(['tenant_id', 'note']);
    }

    /**
     * Return global users linked to this tag in the current tenant.
     *
     * @return MorphToMany<GlobalPivotUser, $this>
     */
    public function globalUsers(): MorphToMany
    {
        return $this->tenantMorphedByMany(
            GlobalPivotUser::class,
            'subject',
            'tenant_scoping_global_taggables',
            foreignPivotKey: 'tag_id',
        )->withPivot(['tenant_id', 'note']);
    }
}

class GlobalPivotUser extends Model
{
    use HasTenantPivotRelations;

    public bool $timestamps = false;

    protected ?string $table = 'tenant_scoping_global_users';

    /** @var list<string> */
    protected array $fillable = ['name'];

    /**
     * Return tenant-scoped related records for this global user.
     *
     * @return BelongsToMany<PivotRelated, $this>
     */
    public function relatedRecords(): BelongsToMany
    {
        return $this->tenantBelongsToMany(
            PivotRelated::class,
            'tenant_scoping_global_user_related',
            'user_id',
            'related_id',
        )->withPivot(['tenant_id', 'role']);
    }

    /**
     * Return tenant-scoped tags for this global user.
     *
     * @return MorphToMany<PivotTag, $this>
     */
    public function tags(): MorphToMany
    {
        return $this->tenantMorphToMany(
            PivotTag::class,
            'subject',
            'tenant_scoping_global_taggables',
            relatedPivotKey: 'tag_id',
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

class CustomGlobalMorphPivot extends MorphPivot
{
}
