<?php

declare(strict_types=1);

namespace Hypervel\Tests\NestedSet;

use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Support\Facades\DB;
use Hypervel\Tests\NestedSet\Fixtures\Models\MenuItem;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;

class ScopedNodeTest extends ScopedNodeTestBase
{
    protected string $menuItem = MenuItem::class;

    /**
     * Seed the fixture trees inside the test coroutine and transaction.
     */
    protected function afterRefreshingDatabase(): void
    {
        parent::afterRefreshingDatabase();

        // Reset the Postgres sequence after inserting explicit keys.
        if (DB::connection()->getDriverName() === 'pgsql') {
            $table = DB::connection()->getTablePrefix() . 'menu_items';

            DB::statement("SELECT setval(pg_get_serial_sequence('{$table}', 'id'), (SELECT MAX(id) FROM {$table}))");
        }
    }

    /**
     * Get the fixture migration path.
     */
    protected function getMigrationPath(): string
    {
        return __DIR__ . '/Fixtures/migrations';
    }

    /**
     * Get the key of a seeded fixture menu item.
     */
    protected function key(int $number): int
    {
        return $number;
    }

    #[TestWith(['saving'])]
    #[TestWith(['updating'])]
    public function testObserverCannotChangeTheTreeScope(string $event): void
    {
        MenuItem::{$event}(static function (MenuItem $item): void {
            $item->menu_id = 2;
        });
        $node = MenuItem::findOrFail(5);
        $node->title = 'changed';

        $this->assertThrows(fn () => $node->save(), LogicException::class, 'scope attribute [menu_id]');
        $this->assertSame(1, $node->fresh()->menu_id);
    }

    public function testCounterCannotChangeTheParent(): void
    {
        $node = MenuItem::findOrFail(5);

        $this->assertThrows(fn () => $node->increment('views', 1, ['parent_id' => 1]), LogicException::class, 'save()');
        $this->assertTreeNotBroken(1);
    }

    public function testPartialCounterChecksTheScopeOnlyWhenSupplied(): void
    {
        $node = MenuItem::query()->select(['id', 'views'])->findOrFail(5);
        DB::flushQueryLog();

        $node->increment('views');
        $this->assertCount(1, DB::getQueryLog());

        $node->increment('views', 1, ['menu_id' => 1]);
        $this->assertSame(2, $node->fresh()->views);
    }

    public function testCounterRejectsAScopeChangeEvenWhenAnObserverResetsIt(): void
    {
        MenuItem::updating(static function (MenuItem $item): void {
            $item->menu_id = 1;
        });
        $node = MenuItem::findOrFail(5);

        $this->assertThrows(fn () => $node->incrementEach(['views' => 1], ['menu_id' => 2]), LogicException::class, 'scope attribute [menu_id]');
        $this->assertSame(1, $node->fresh()->menu_id);
    }

    public function testPresentNullScopeCanBePersisted(): void
    {
        $node = new NullableMenuItem(['menu_id' => null, 'title' => 'null scope']);

        $node->save();
        $this->assertNull($node->menu_id);
        $this->assertSame(0, $node->getDepth());
    }

    public function testRebuildAssignsAGuardedScopeOverNewNodeDefaults(): void
    {
        GuardedScopeMenuItem::scoped(['menu_id' => 1])->rebuildTree([
            ['id' => 2, 'children' => [[]]],
        ]);

        $child = GuardedScopeMenuItem::where('title', 'untitled')->sole();

        $this->assertSame(1, $child->menu_id);
        $this->assertSame(2, $child->parent_id);
        $this->assertTreeNotBroken(1);
    }

    public function testRestoringPartiallySelectedScopedNodeHydratesItsTreeIdentity(): void
    {
        SoftDeletingMenuItem::findOrFail(2)->delete();

        // The other menu's child lies within the deleted node's bounds but stays active.
        $this->assertNull(SoftDeletingMenuItem::find(5));
        $this->assertNotNull(SoftDeletingMenuItem::find(6));

        $node = SoftDeletingMenuItem::withTrashed()
            ->select(['id', 'deleted_at'])
            ->findOrFail(2);

        $node->restore();

        $this->assertNotNull(SoftDeletingMenuItem::find(2));
        $this->assertNotNull(SoftDeletingMenuItem::find(5));
        $this->assertNotNull(SoftDeletingMenuItem::find(4));
        $this->assertNotNull(SoftDeletingMenuItem::find(6));
        $this->assertTreeNotBroken(1);
        $this->assertTreeNotBroken(2);
    }
}

class NullableMenuItem extends MenuItem
{
    protected ?string $table = 'nullable_menu_items';
}

class GuardedScopeMenuItem extends MenuItem
{
    protected ?string $table = 'menu_items';

    protected array $attributes = ['menu_id' => 2, 'title' => 'untitled'];

    protected array $fillable = ['parent_id', 'title'];
}

class SoftDeletingMenuItem extends MenuItem
{
    use SoftDeletes;

    protected ?string $table = 'menu_items';
}
