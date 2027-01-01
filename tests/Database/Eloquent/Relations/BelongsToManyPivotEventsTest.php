<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\Relations;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelWriteCanceledException;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\ClassInvoker;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function implode;
use function serialize;
use function substr_count;
use function unserialize;

/**
 * Tests that pivot model events fire when using a custom pivot class via ->using().
 */
class BelongsToManyPivotEventsTest extends TestCase
{
    use RefreshDatabase;

    protected function migrateFreshUsing(): array
    {
        return [
            '--database' => $this->getRefreshConnection(),
            '--realpath' => true,
            '--path' => __DIR__ . '/Fixtures/migrations',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Clear event log between tests
        PivotEventsTestCollaborator::$eventsCalled = [];
    }

    // =========================================================================
    // Tests for attach()
    // =========================================================================

    public function testAttachFiresCreatingAndCreatedEventsWithCustomPivot(): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role = PivotEventsTestRole::forceCreate(['name' => 'Admin']);

        $user->rolesWithPivot()->attach($role);

        $this->assertEquals(
            ['saving', 'creating', 'created', 'saved'],
            PivotEventsTestCollaborator::$eventsCalled
        );
    }

    public function testSyncOrFailRollsBackDetachWhenTheNewPivotIsCanceled(): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $original = PivotEventsTestRole::forceCreate(['name' => 'Editor']);
        $replacement = PivotEventsTestRole::forceCreate(['name' => 'Author']);
        $roles = $user->rolesWithPivot();
        $roles->attach($original);
        PivotEventsTestCollaborator::creating(static fn () => false);

        try {
            $roles->syncOrFail([$replacement->id]);
            $this->fail('A canceled attachment completed the sync.');
        } catch (ModelWriteCanceledException) {
            $this->assertSame([$original->id], $roles->allRelatedIds()->all());
        }
    }

    #[TestWith(['update'])]
    #[TestWith(['delete'])]
    #[TestWith(['deleteById'])]
    public function testSyncReportsCanceledCustomPivotWrites(string $operation): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role = PivotEventsTestRole::forceCreate(['name' => 'Editor']);
        $roles = $operation === 'deleteById' ? $user->rolesWithKeyedPivot() : $user->rolesWithPivot();
        $roles->attach($role, ['is_active' => false]);
        $pivot = $roles->getPivotClass();
        if ($operation === 'update') {
            $pivot::updating(static fn () => false);
        } else {
            $pivot::deleting(static fn () => false);
        }

        $this->expectException(ModelWriteCanceledException::class);
        $roles->sync($operation === 'update' ? [$role->id => ['is_active' => true]] : []);
    }

    public function testAttachMultipleFiresEventsForEachRecord(): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role1 = PivotEventsTestRole::forceCreate(['name' => 'Admin']);
        $role2 = PivotEventsTestRole::forceCreate(['name' => 'Editor']);
        $role3 = PivotEventsTestRole::forceCreate(['name' => 'Viewer']);

        $user->rolesWithPivot()->attach([$role1->id, $role2->id, $role3->id]);

        // 3 creates = 3x (saving, creating, created, saved)
        $this->assertCount(12, PivotEventsTestCollaborator::$eventsCalled);
        $this->assertEquals(3, substr_count(implode(',', PivotEventsTestCollaborator::$eventsCalled), 'creating'));
        $this->assertEquals(3, substr_count(implode(',', PivotEventsTestCollaborator::$eventsCalled), 'created'));
    }

    public function testAttachWithoutCustomPivotDoesNotFireEvents(): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role = PivotEventsTestRole::forceCreate(['name' => 'Admin']);

        // Using rolesWithoutPivot which doesn't use ->using()
        $user->rolesWithoutPivot()->attach($role->id);

        $this->assertEquals([], PivotEventsTestCollaborator::$eventsCalled);

        $this->assertDatabaseHas('pivot_events_role_user', [
            'user_id' => $user->id,
            'role_id' => $role->id,
        ]);
    }

    // =========================================================================
    // Tests for detach()
    // =========================================================================

    public function testDetachFiresDeletingAndDeletedEventsWithCustomPivot(): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role = PivotEventsTestRole::forceCreate(['name' => 'Admin']);
        $user->rolesWithPivot()->attach($role->id);

        PivotEventsTestCollaborator::$eventsCalled = [];

        $deleted = $user->rolesWithPivot()->detach($role->id);

        $this->assertSame(1, $deleted);
        $this->assertEquals(['deleting', 'deleted'], PivotEventsTestCollaborator::$eventsCalled);
    }

    public function testDetachMultipleFiresEventsForEachRecord(): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role1 = PivotEventsTestRole::forceCreate(['name' => 'Admin']);
        $role2 = PivotEventsTestRole::forceCreate(['name' => 'Editor']);
        $user->rolesWithPivot()->attach([$role1->id, $role2->id]);

        PivotEventsTestCollaborator::$eventsCalled = [];

        $deleted = $user->rolesWithPivot()->detach([$role1->id, $role2->id]);

        $this->assertSame(2, $deleted);
        $this->assertEquals(['deleting', 'deleted', 'deleting', 'deleted'], PivotEventsTestCollaborator::$eventsCalled);
    }

    public function testDetachAllFiresEventsForAllRecords(): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role1 = PivotEventsTestRole::forceCreate(['name' => 'Admin']);
        $role2 = PivotEventsTestRole::forceCreate(['name' => 'Editor']);
        $user->rolesWithPivot()->attach([$role1->id, $role2->id]);

        PivotEventsTestCollaborator::$eventsCalled = [];

        $deleted = $user->rolesWithPivot()->detach();

        $this->assertSame(2, $deleted);
        $this->assertEquals(['deleting', 'deleted', 'deleting', 'deleted'], PivotEventsTestCollaborator::$eventsCalled);
    }

    public function testDetachWithoutCustomPivotDoesNotFireEvents(): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role = PivotEventsTestRole::forceCreate(['name' => 'Admin']);
        $user->rolesWithoutPivot()->attach($role->id);

        PivotEventsTestCollaborator::$eventsCalled = [];

        $user->rolesWithoutPivot()->detach($role->id);

        $this->assertEquals([], PivotEventsTestCollaborator::$eventsCalled);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDetachPreservesPivotPredicateOrderAndParentIdentity(bool $customPivot): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $otherUser = PivotEventsTestUser::forceCreate(['name' => 'Other User']);
        $role = PivotEventsTestRole::forceCreate(['name' => 'Admin']);

        $user->rolesWithoutPivot()->attach($role->id, ['scope_id' => 1, 'is_active' => false]);
        $user->rolesWithoutPivot()->attach($role->id, ['scope_id' => 2, 'priority' => 5, 'is_active' => false]);
        $user->rolesWithoutPivot()->attach($role->id, ['scope_id' => 3, 'priority' => 5, 'is_active' => true]);
        $otherUser->rolesWithoutPivot()->attach($role->id, ['priority' => 5, 'is_active' => true]);

        $relation = $user->rolesWithoutPivot()
            ->wherePivot('scope_id', 1)
            ->orWherePivotIn('priority', [5])
            ->wherePivot('is_active', true);

        if ($customPivot) {
            $relation->using(PivotEventsTestCollaborator::class);
        }

        $this->assertSame(2, $relation->detach($role->id));
        $this->assertSame([2], DB::table('pivot_events_role_user')->where('user_id', $user->id)->pluck('scope_id')->all());
        $this->assertSame(
            $customPivot ? ['deleting', 'deleted', 'deleting', 'deleted'] : [],
            PivotEventsTestCollaborator::$eventsCalled,
        );
        $this->assertDatabaseHas('pivot_events_role_user', [
            'user_id' => $otherUser->id,
            'role_id' => $role->id,
        ]);
    }

    #[DataProvider('pivotRangeConstraintProvider')]
    public function testPivotRangeConstraintsApplyToDestructiveQueries(
        string $method,
        int $deletedPriority,
        int $retainedPriority,
    ): void {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $deletedRole = PivotEventsTestRole::forceCreate(['name' => 'Deleted']);
        $retainedRole = PivotEventsTestRole::forceCreate(['name' => 'Retained']);

        $user->rolesWithoutPivot()->attach($deletedRole->id, ['priority' => $deletedPriority]);
        $user->rolesWithoutPivot()->attach($retainedRole->id, ['priority' => $retainedPriority]);

        $relation = $user->rolesWithoutPivot();
        $relation->{$method}('priority', [1, 10]);

        $this->assertSame(1, $relation->detach());
        $this->assertDatabaseMissing('pivot_events_role_user', [
            'user_id' => $user->id,
            'role_id' => $deletedRole->id,
        ]);
        $this->assertDatabaseHas('pivot_events_role_user', [
            'user_id' => $user->id,
            'role_id' => $retainedRole->id,
        ]);
    }

    public static function pivotRangeConstraintProvider(): array
    {
        return [
            'where between' => ['wherePivotBetween', 5, 20],
            'or where between' => ['orWherePivotBetween', 5, 20],
            'where not between' => ['wherePivotNotBetween', 20, 5],
            'or where not between' => ['orWherePivotNotBetween', 20, 5],
        ];
    }

    // =========================================================================
    // Tests for updateExistingPivot()
    // =========================================================================

    public function testUpdateExistingPivotFiresSavingAndSavedEventsWithCustomPivot(): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role = PivotEventsTestRole::forceCreate(['name' => 'Admin']);
        $user->rolesWithPivot()->attach($role->id, ['is_active' => false]);

        PivotEventsTestCollaborator::$eventsCalled = [];

        $updated = $user->rolesWithPivot()->updateExistingPivot($role->id, ['is_active' => true]);

        $this->assertSame(1, $updated);
        $this->assertEquals(['saving', 'updating', 'updated', 'saved'], PivotEventsTestCollaborator::$eventsCalled);
    }

    public function testUpdateExistingPivotDoesNotFireEventsWhenNotDirty(): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role = PivotEventsTestRole::forceCreate(['name' => 'Admin']);
        $user->rolesWithPivot()->attach($role->id, ['is_active' => true]);

        PivotEventsTestCollaborator::$eventsCalled = [];

        // Update with same value - should not be dirty
        $updated = $user->rolesWithPivot()->updateExistingPivot($role->id, ['is_active' => true]);

        $this->assertSame(0, $updated);
        $this->assertEquals([], PivotEventsTestCollaborator::$eventsCalled);
    }

    public function testUpdateExistingPivotWithoutCustomPivotDoesNotFireEvents(): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role = PivotEventsTestRole::forceCreate(['name' => 'Admin']);
        $user->rolesWithoutPivot()->attach($role->id, ['is_active' => false]);

        PivotEventsTestCollaborator::$eventsCalled = [];

        $user->rolesWithoutPivot()->updateExistingPivot($role->id, ['is_active' => true]);

        $this->assertEquals([], PivotEventsTestCollaborator::$eventsCalled);
    }

    public function testCustomPivotWritesBypassMassAssignmentFilteringInStrictMode(): void
    {
        Model::shouldBeStrict();

        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role = PivotEventsTestRole::forceCreate(['name' => 'Admin']);

        $user->rolesWithPivot()->attach($role->id, ['is_active' => false]);

        $this->assertDatabaseHas('pivot_events_role_user', [
            'user_id' => $user->id,
            'role_id' => $role->id,
            'is_active' => false,
        ]);

        PivotEventsTestCollaborator::$eventsCalled = [];

        $this->assertSame(1, $user->rolesWithPivot()->updateExistingPivot(
            $role->id,
            ['is_active' => true],
        ));
        $this->assertSame(
            ['saving', 'updating', 'updated', 'saved'],
            PivotEventsTestCollaborator::$eventsCalled,
        );
        $this->assertDatabaseHas('pivot_events_role_user', [
            'user_id' => $user->id,
            'role_id' => $role->id,
            'is_active' => true,
        ]);
    }

    #[DataProvider('pivotScopeProvider')]
    public function testHydratedStockPivotSaveAndDeleteRetainRelationConstraints(string $scope): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role = PivotEventsTestRole::forceCreate(['name' => 'Admin']);

        $user->rolesInScopeOne($scope)->attach($role->id, ['is_active' => true]);
        DB::table('pivot_events_role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'scope_id' => 2,
            'is_active' => true,
        ]);

        $pivot = unserialize(serialize($user->rolesInScopeOne($scope)->firstOrFail()))->pivot;
        $pivot->is_active = false;

        $this->assertTrue($pivot->save());
        $this->assertDatabaseHas('pivot_events_role_user', [
            'user_id' => $user->id,
            'role_id' => $role->id,
            'scope_id' => 1,
            'is_active' => false,
        ]);
        $this->assertDatabaseHas('pivot_events_role_user', [
            'user_id' => $user->id,
            'role_id' => $role->id,
            'scope_id' => 2,
            'is_active' => true,
        ]);

        $this->assertSame(1, $pivot->delete());
        $this->assertDatabaseMissing('pivot_events_role_user', [
            'user_id' => $user->id,
            'role_id' => $role->id,
            'scope_id' => 1,
        ]);
        $this->assertDatabaseHas('pivot_events_role_user', [
            'user_id' => $user->id,
            'role_id' => $role->id,
            'scope_id' => 2,
        ]);
    }

    #[DataProvider('pivotScopeProvider')]
    public function testCustomPivotUpdateAndDetachRetainRelationConstraints(string $scope): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role = PivotEventsTestRole::forceCreate(['name' => 'Admin']);

        $user->rolesWithScopedPivot($scope)->attach($role->id, ['is_active' => false]);
        DB::table('pivot_events_role_user')->insert([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'scope_id' => 2,
            'is_active' => false,
        ]);

        PivotEventsTestCollaborator::$eventsCalled = [];

        $this->assertSame(1, $user->rolesWithScopedPivot($scope)->updateExistingPivot(
            $role->id,
            ['is_active' => true],
        ));
        $this->assertSame(
            ['saving', 'updating', 'updated', 'saved'],
            PivotEventsTestCollaborator::$eventsCalled,
        );
        $this->assertDatabaseHas('pivot_events_role_user', [
            'user_id' => $user->id,
            'role_id' => $role->id,
            'scope_id' => 1,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('pivot_events_role_user', [
            'user_id' => $user->id,
            'role_id' => $role->id,
            'scope_id' => 2,
            'is_active' => false,
        ]);

        PivotEventsTestCollaborator::$eventsCalled = [];

        $this->assertSame(1, $user->rolesWithScopedPivot($scope)->detach($role->id));
        $this->assertSame(['deleting', 'deleted'], PivotEventsTestCollaborator::$eventsCalled);
        $this->assertDatabaseMissing('pivot_events_role_user', [
            'user_id' => $user->id,
            'role_id' => $role->id,
            'scope_id' => 1,
        ]);
        $this->assertDatabaseHas('pivot_events_role_user', [
            'user_id' => $user->id,
            'role_id' => $role->id,
            'scope_id' => 2,
        ]);
    }

    /**
     * Provide scalar, closure and subquery pivot filters.
     */
    public static function pivotScopeProvider(): array
    {
        return [['scalar'], ['closure'], ['subquery']];
    }

    public function testPrimaryKeyPivotKeepsNativeIdentityWhenAConstraintColumnChanges(): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role = PivotEventsTestRole::forceCreate(['name' => 'Admin']);

        $user->rolesWithKeyedPivot()->attach($role->id, ['is_active' => true]);

        $pivot = $user->rolesWithKeyedPivot()->firstOrFail()->pivot;
        $query = $pivot->newQueryWithoutRelationships();
        (new ClassInvoker($pivot))->setKeysForSaveQuery($query);

        $this->assertSame('select * from "pivot_events_role_user_ids" where "id" = ?', $query->toSql());

        $pivot->scope_id = 2;

        $this->assertTrue($pivot->save());
        $this->assertDatabaseHas('pivot_events_role_user_ids', [
            'id' => $pivot->id,
            'scope_id' => 2,
        ]);
    }

    // =========================================================================
    // Tests for sync()
    // =========================================================================

    public function testSyncFiresEventsForAttachAndDetach(): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role1 = PivotEventsTestRole::forceCreate(['name' => 'Admin']);
        $role2 = PivotEventsTestRole::forceCreate(['name' => 'Editor']);
        $role3 = PivotEventsTestRole::forceCreate(['name' => 'Viewer']);

        // Attach role1 and role2
        $user->rolesWithPivot()->attach([$role1->id, $role2->id]);

        PivotEventsTestCollaborator::$eventsCalled = [];

        // Sync to role2 and role3 (detaches role1, attaches role3, keeps role2)
        $changes = $user->rolesWithPivot()->sync([$role2->id, $role3->id]);

        $this->assertSame([$role1->id], $changes['detached']);
        $this->assertSame([$role3->id], $changes['attached']);

        $this->assertEquals(
            ['deleting', 'deleted', 'saving', 'creating', 'created', 'saved'],
            PivotEventsTestCollaborator::$eventsCalled
        );
    }

    public function testSyncWithPivotValuesFiresEventsForUpdates(): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role = PivotEventsTestRole::forceCreate(['name' => 'Admin']);
        $user->rolesWithPivot()->attach($role->id, ['is_active' => false]);

        PivotEventsTestCollaborator::$eventsCalled = [];

        // Sync with updated pivot value
        $changes = $user->rolesWithPivot()->sync([
            $role->id => ['is_active' => true],
        ]);

        $this->assertSame([$role->id], $changes['updated']);
        $this->assertEquals(['saving', 'updating', 'updated', 'saved'], PivotEventsTestCollaborator::$eventsCalled);
    }

    // =========================================================================
    // Tests for toggle()
    // =========================================================================

    public function testToggleFiresEventsForAttachAndDetach(): void
    {
        $user = PivotEventsTestUser::forceCreate(['name' => 'Test User']);
        $role1 = PivotEventsTestRole::forceCreate(['name' => 'Admin']);
        $role2 = PivotEventsTestRole::forceCreate(['name' => 'Editor']);

        // Attach role1
        $user->rolesWithPivot()->attach($role1->id);

        PivotEventsTestCollaborator::$eventsCalled = [];

        // Toggle role1 (detach) and role2 (attach)
        $changes = $user->rolesWithPivot()->toggle([$role1->id, $role2->id]);

        $this->assertSame([$role1->id], $changes['detached']);
        $this->assertContains($role2->id, $changes['attached']);

        $this->assertEquals(
            ['deleting', 'deleted', 'saving', 'creating', 'created', 'saved'],
            PivotEventsTestCollaborator::$eventsCalled
        );
    }
}

// =============================================================================
// Test Models
// =============================================================================

class PivotEventsTestUser extends Model
{
    protected ?string $table = 'pivot_events_users';

    protected array $guarded = [];

    /**
     * Relationship WITH custom pivot class - should fire events.
     *
     * @return BelongsToMany<PivotEventsTestRole, $this, PivotEventsTestCollaborator>
     */
    public function rolesWithPivot(): BelongsToMany
    {
        return $this->belongsToMany(
            PivotEventsTestRole::class,
            'pivot_events_role_user',
            'user_id',
            'role_id'
        )->using(PivotEventsTestCollaborator::class)->withPivot('is_active')->withTimestamps();
    }

    /**
     * Relationship WITHOUT custom pivot class - should NOT fire events (uses raw queries).
     *
     * @return BelongsToMany<PivotEventsTestRole, $this>
     */
    public function rolesWithoutPivot(): BelongsToMany
    {
        return $this->belongsToMany(
            PivotEventsTestRole::class,
            'pivot_events_role_user',
            'user_id',
            'role_id'
        )->withPivot('is_active')->withTimestamps();
    }

    /**
     * Get roles limited to the first scope.
     *
     * @return BelongsToMany<PivotEventsTestRole, $this>
     */
    public function rolesInScopeOne(string $scope = 'scalar'): BelongsToMany
    {
        $relation = $this->rolesWithoutPivot()->withPivot('scope_id');

        return match ($scope) {
            'scalar' => $relation->withPivotValue('scope_id', 1),
            'closure' => $relation->wherePivot(fn (Builder $query): Builder => $query->where('scope_id', 1)),
            'subquery' => $relation->wherePivotIn('scope_id', fn (QueryBuilder $query): QueryBuilder => $query->selectRaw('?', [1])),
        };
    }

    /**
     * Get scoped roles using a custom pivot.
     *
     * @return BelongsToMany<PivotEventsTestRole, $this, PivotEventsTestCollaborator>
     */
    public function rolesWithScopedPivot(string $scope = 'scalar'): BelongsToMany
    {
        return $this->rolesInScopeOne($scope)->using(PivotEventsTestCollaborator::class);
    }

    /**
     * @return BelongsToMany<PivotEventsTestRole, $this, PivotEventsKeyedTestCollaborator>
     */
    public function rolesWithKeyedPivot(): BelongsToMany
    {
        return $this->belongsToMany(
            PivotEventsTestRole::class,
            'pivot_events_role_user_ids',
            'user_id',
            'role_id',
        )->using(PivotEventsKeyedTestCollaborator::class)
            ->withPivot(['id', 'scope_id', 'is_active'])
            ->withPivotValue('scope_id', 1)
            ->withTimestamps();
    }
}

class PivotEventsTestRole extends Model
{
    protected ?string $table = 'pivot_events_roles';

    protected array $guarded = [];
}

class PivotEventsTestCollaborator extends Pivot
{
    protected ?string $table = 'pivot_events_role_user';

    public bool $incrementing = false;

    public bool $timestamps = true;

    protected array $casts = [
        'is_active' => 'boolean',
    ];

    protected array $guarded = ['is_active'];

    public static array $eventsCalled = [];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($model) {
            static::$eventsCalled[] = 'creating';
        });

        static::created(function ($model) {
            static::$eventsCalled[] = 'created';
        });

        static::updating(function ($model) {
            static::$eventsCalled[] = 'updating';
        });

        static::updated(function ($model) {
            static::$eventsCalled[] = 'updated';
        });

        static::saving(function ($model) {
            static::$eventsCalled[] = 'saving';
        });

        static::saved(function ($model) {
            static::$eventsCalled[] = 'saved';
        });

        static::deleting(function ($model) {
            static::$eventsCalled[] = 'deleting';
        });

        static::deleted(function ($model) {
            static::$eventsCalled[] = 'deleted';
        });
    }
}

class PivotEventsKeyedTestCollaborator extends Pivot
{
    protected ?string $table = 'pivot_events_role_user_ids';

    public bool $incrementing = true;

    public bool $timestamps = true;
}
