<?php

declare(strict_types=1);

namespace Hypervel\Tests\NestedSet\Tenancy\NestedSetIntegrationTest;

use Closure;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Attributes\UseEloquentBuilder;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Query\Builder as BaseQueryBuilder;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\NestedSet\Eloquent\Collection;
use Hypervel\NestedSet\Eloquent\QueryBuilder;
use Hypervel\NestedSet\Integrations\Tenancy\Concerns\TenantScopedNode;
use Hypervel\NestedSet\Integrations\Tenancy\TenantNestedSetBuilder;
use Hypervel\NestedSet\NestedSetServiceProvider;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function Hypervel\Coroutine\parallel;
use function preg_match;
use function str_repeat;
use function ucfirst;
use function usleep;

#[WithConfig('database.default', 'testing')]
class NestedSetIntegrationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The seeded category tree, keyed by name.
     */
    private const array CATEGORIES = [
        'Catalog' => [1, 8, 0],
        'Phones' => [2, 5, 1],
        'Android' => [3, 4, 2],
        'Laptops' => [6, 7, 1],
    ];

    /**
     * The seeded menu tree, keyed by name.
     */
    private const array MENU = [
        'Home' => [1, 8, 0],
        'Products' => [2, 5, 1],
        'Phones' => [3, 4, 2],
        'Contact' => [6, 7, 1],
    ];

    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            NestedSetServiceProvider::class,
        ];
    }

    /**
     * Prepare the nested set fixture tables.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::create('tenant_categories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid(indexed: false);
            $table->string('name');
            $table->uuidNestedSet(['tenant_id']);
            $table->softDeletes();
        });

        Schema::create('tenant_menu_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid(indexed: false);
            $table->unsignedInteger('menu_id');
            $table->string('name');
            $table->uuidNestedSet(['tenant_id', 'menu_id']);
        });
    }

    #[Group('tenancy-security-invariant-nested-set-tree-partition')]
    public function testTenantTreesStayIndependentThroughStructuralChanges(): void
    {
        $acme = $this->tenant('acme');
        $globex = $this->tenant('globex');
        $nodes = $this->seedCategories($acme, SoftDeletingCategory::class);
        $this->seedCategories($globex, SoftDeletingCategory::class);

        // Ownership is assigned before the first root reads its tenant's upper bound.
        $this->assertSame(self::CATEGORIES, $this->bounds('tenant_categories', $acme));
        $this->assertSame(self::CATEGORIES, $this->bounds('tenant_categories', $globex));
        $this->assertSame([$acme->id], $this->tenantKeys(array_column($nodes, 'id')));

        $globexRows = $this->rows('tenant_categories', $globex);

        $this->tenancy()->forTenant($acme, function () use ($nodes): void {
            $this->assertTrue($nodes['Laptops']->appendNode(
                new SoftDeletingCategory(['name' => 'Ultrabooks']),
            ));
            $this->assertTrue($nodes['Android']->appendToNode($nodes['Laptops'])->save());

            $nodes['Laptops']->name = 'Computers';
            $this->assertTrue($nodes['Laptops']->save());

            $this->assertTrue($nodes['Laptops']->delete());
        });

        // A restore that also cascaded across tenants would hide an unscoped delete.
        $this->assertSame(
            ['Android', 'Computers', 'Ultrabooks'],
            DB::table('tenant_categories')
                ->where('tenant_id', $acme->id)
                ->whereNotNull('deleted_at')
                ->orderBy('name')
                ->pluck('name')
                ->all(),
        );
        $this->assertEquals($globexRows, $this->rows('tenant_categories', $globex));

        $this->tenancy()->forTenant($acme, function () use ($nodes): void {
            $this->assertTrue($nodes['Laptops']->restore());
            $this->assertTrue($nodes['Phones']->forceDelete());
            $this->assertFalse(SoftDeletingCategory::scoped([])->isBroken());
        });

        $this->assertSame([
            'Catalog' => [1, 8, 0],
            'Computers' => [2, 7, 1],
            'Ultrabooks' => [3, 4, 2],
            'Android' => [5, 6, 2],
        ], $this->bounds('tenant_categories', $acme));
        $this->assertEquals($globexRows, $this->rows('tenant_categories', $globex));
    }

    #[Group('tenancy-security-invariant-nested-set-tree-partition')]
    public function testBypassEagerRelationsMatchWithinEachTenant(): void
    {
        $this->seedCategories($this->tenant('acme'));
        $this->seedCategories($this->tenant('globex'));

        $nodes = $this->tenancy()->withoutTenantScope(
            static fn (): Collection => Category::query()
                ->with(['ancestors', 'descendants'])
                ->get(),
        );

        $expected = [
            'Catalog' => [[], ['Android', 'Laptops', 'Phones']],
            'Phones' => [['Catalog'], ['Android']],
            'Android' => [['Catalog', 'Phones'], []],
            'Laptops' => [['Catalog'], []],
        ];

        $this->assertCount(8, $nodes);

        foreach ($nodes as $node) {
            $this->assertSame($expected[$node->name], [
                $node->ancestors->pluck('name')->sort()->values()->all(),
                $node->descendants->pluck('name')->sort()->values()->all(),
            ]);
            $this->assertSame(
                [$node->tenant_id],
                $node->ancestors
                    ->concat($node->descendants)
                    ->pluck('tenant_id')
                    ->push($node->tenant_id)
                    ->unique()
                    ->values()
                    ->all(),
            );
        }
    }

    public function testForeignParentIsRejectedBeforeTheTreeChanges(): void
    {
        $acme = $this->tenant('acme');
        $this->seedCategories($acme);
        $foreign = $this->seedCategories($this->tenant('globex'));

        $this->tenancy()->forTenant($acme, function () use ($foreign): void {
            // The parent lookup only searches the current tenant's tree.
            $this->assertRejectedWithoutWrites(
                ModelNotFoundException::class,
                static fn (): Category => Category::create([
                    'name' => 'Tablets',
                    'parent_id' => $foreign['Catalog']->id,
                ]),
            );

            $this->assertRejectedWithoutWrites(
                LogicException::class,
                static fn (): bool => (new Category(['name' => 'Tablets']))
                    ->appendToNode($foreign['Catalog'])
                    ->save(),
            );
        });
    }

    /**
     * @param Closure(array<string, MenuItem>): void $break
     * @param Closure(array<string, MenuItem>): int $write
     * @param array<string, array{int, int, int}> $expected
     */
    #[DataProvider('structuralWriteProvider')]
    #[Group('tenancy-security-invariant-nested-set-tree-partition')]
    public function testStructuralWritesChangeOnlyTheCurrentTenantTree(
        Closure $break,
        Closure $write,
        int $changes,
        array $expected,
    ): void {
        $acme = $this->tenant('acme');
        $globex = $this->tenant('globex');
        $items = $this->seedMenu($acme, 1);
        $this->seedMenu($acme, 2);
        $this->seedMenu($globex, 1);
        $otherMenu = $this->rows('tenant_menu_items', $acme, 2);
        $otherTenant = $this->rows('tenant_menu_items', $globex);

        $break($items);

        $this->tenancy()->forTenant($acme, function () use ($write, $items, $changes): void {
            // scoped() supplies the current tenant beside the menu.
            $this->assertSame($changes, $write($items));
            $this->assertFalse(MenuItem::scoped(['menu_id' => 1])->isBroken());
        });

        $this->assertSame($expected, $this->bounds('tenant_menu_items', $acme, 1));
        $this->assertEquals($otherMenu, $this->rows('tenant_menu_items', $acme, 2));
        $this->assertEquals($otherTenant, $this->rows('tenant_menu_items', $globex));
    }

    /**
     * Get builder moves, repairs and rebuilds of one menu tree.
     */
    public static function structuralWriteProvider(): iterable
    {
        yield 'move node without a target depth' => [
            static function (): void {
            },
            static fn (array $items): int => MenuItem::scoped(['menu_id' => 1])
                ->moveNode($items['Contact']->id, 2),
            4,
            [
                'Home' => [1, 8, 0],
                'Contact' => [2, 3, 1],
                'Products' => [4, 7, 1],
                'Phones' => [5, 6, 2],
            ],
        ];

        yield 'fix tree' => [
            static function (array $items): void {
                DB::table('tenant_menu_items')
                    ->whereIn('id', array_column($items, 'id'))
                    ->update([
                        '_lft' => DB::raw('_lft * 10'),
                        '_rgt' => DB::raw('_rgt * 10'),
                    ]);
            },
            static fn (): int => MenuItem::scoped(['menu_id' => 1])->fixTree(),
            4,
            self::MENU,
        ];

        yield 'fix subtree' => [
            static function (array $items): void {
                DB::table('tenant_menu_items')
                    ->where('id', $items['Phones']->id)
                    ->update(['depth' => 5]);
            },
            static fn (array $items): int => MenuItem::scoped(['menu_id' => 1])
                ->fixSubtree($items['Products']),
            1,
            self::MENU,
        ];

        yield 'rebuild tree' => [
            static function (): void {
            },
            static fn (array $items): int => MenuItem::scoped(['menu_id' => 1])
                ->rebuildTree([
                    ['name' => 'Start', 'children' => [['name' => 'About']]],
                    ['id' => $items['Contact']->id],
                ], delete: true),
            3,
            [
                'Start' => [1, 4, 0],
                'About' => [2, 3, 1],
                'Contact' => [5, 6, 0],
            ],
        ];

        yield 'rebuild subtree' => [
            static function (): void {
            },
            static fn (array $items): int => MenuItem::scoped(['menu_id' => 1])
                ->rebuildSubtree($items['Products'], [
                    ['name' => 'Tablets'],
                    ['id' => $items['Phones']->id],
                ]),
            5,
            [
                'Home' => [1, 10, 0],
                'Products' => [2, 7, 1],
                'Tablets' => [3, 4, 2],
                'Phones' => [5, 6, 2],
                'Contact' => [8, 9, 1],
            ],
        ];
    }

    /**
     * @param Closure(array<string, SoftDeletingCategory>): mixed $operation
     * @param class-string<Throwable> $exception
     */
    #[DataProvider('frozenTreeWriteProvider')]
    public function testFrozenTenantsRejectTreeWrites(
        string $state,
        Closure $operation,
        string $exception,
    ): void {
        $tenant = $this->tenant(
            'acme',
            $state === 'import shell' ? TenantStatus::Provisioning : TenantStatus::Active,
        );
        $nodes = $this->seedCategories($tenant, SoftDeletingCategory::class);
        $this->tenancy()->forTenant($tenant, static function () use ($nodes): void {
            $nodes['Laptops']->delete();
        });

        $tenant->withLifecycleMutation(static function () use ($state, $tenant): void {
            if ($state === 'archived') {
                $tenant->status = TenantStatus::Archived;
            } else {
                $tenant->imported_manifest_hash = str_repeat('a', 32);
            }

            $tenant->save();
        });

        $this->tenancy()->forTenant($tenant, function () use ($exception, $operation, $nodes): void {
            $this->assertRejectedWithoutWrites(
                $exception,
                static fn (): mixed => $operation($nodes),
            );
        });
    }

    /**
     * Get tree writes for each write-frozen tenant state.
     */
    public static function frozenTreeWriteProvider(): iterable
    {
        $operations = [
            'create' => static fn (): mixed => SoftDeletingCategory::create(['name' => 'Tablets']),
            'append' => static fn (array $nodes): mixed => $nodes['Phones']->appendNode(
                new SoftDeletingCategory(['name' => 'Tablets']),
            ),
            'move' => static fn (array $nodes): mixed => $nodes['Android']
                ->appendToNode($nodes['Catalog'])
                ->save(),
            'delete' => static fn (array $nodes): mixed => $nodes['Phones']->delete(),
            'restore' => static fn (array $nodes): mixed => $nodes['Laptops']->restore(),
            'make gap' => static fn (array $nodes): mixed => $nodes['Catalog']
                ->newNestedSetQuery()
                ->makeGap(2, 2),
            'move node' => static fn (array $nodes): mixed => SoftDeletingCategory::scoped([])
                ->moveNode($nodes['Android']->id, 7),
            'fix tree' => static fn (): mixed => SoftDeletingCategory::scoped([])->fixTree(),
            'rebuild tree' => static fn (): mixed => SoftDeletingCategory::scoped([])->rebuildTree([]),
        ];

        foreach ([
            'archived' => TenantArchivedException::class,
            'import shell' => TenantLifecycleException::class,
        ] as $state => $exception) {
            foreach ($operations as $name => $operation) {
                yield "{$state} {$name}" => [$state, $operation, $exception];
            }
        }
    }

    /**
     * @param Closure(array<string, Category>): mixed $operation
     */
    #[DataProvider('crossTenantTreeWriteProvider')]
    #[Group('tenancy-security-invariant-nested-set-tree-partition')]
    public function testCrossTenantTreeWritesAreRejected(Closure $operation): void
    {
        $acme = $this->tenant('acme');
        $this->seedCategories($acme);
        $foreign = $this->seedCategories($this->tenant('globex'));

        // The builder rejects the tree before any read, even one that would change no rows.
        $this->tenancy()->forTenant($acme, function () use ($operation, $foreign): void {
            $this->assertRejectedWithoutWrites(
                TenantMismatchException::class,
                static fn (): mixed => $operation($foreign),
                'tree of tenant',
            );
        });
    }

    /**
     * Get structural writes that address another tenant's tree.
     */
    public static function crossTenantTreeWriteProvider(): iterable
    {
        $scoped = static fn (array $foreign): TenantNestedSetBuilder => Category::scoped([
            'tenant_id' => $foreign['Catalog']->tenant_id,
        ]);

        yield 'scoped make gap' => [
            static fn (array $foreign): int => $scoped($foreign)->makeGap(2, 2),
        ];
        yield 'scoped move node' => [
            static fn (array $foreign): int => $scoped($foreign)->moveNode($foreign['Android']->id, 7),
        ];
        yield 'scoped fix tree' => [
            static fn (array $foreign): int => $scoped($foreign)->fixTree(),
        ];
        yield 'scoped rebuild tree' => [
            static fn (array $foreign): int => $scoped($foreign)->rebuildTree([]),
        ];
        yield 'foreign node move' => [
            static fn (array $foreign): bool => $foreign['Android']
                ->appendToNode($foreign['Catalog'])
                ->save(),
        ];
        yield 'foreign fix subtree root' => [
            static fn (array $foreign): int => Category::query()->fixSubtree($foreign['Phones']),
        ];
        yield 'foreign rebuild subtree root' => [
            static fn (array $foreign): int => Category::query()->rebuildSubtree($foreign['Phones'], []),
        ];
    }

    /**
     * @param Closure(array<string, Category>): mixed $operation
     */
    #[DataProvider('contextFreeTreeWriteProvider')]
    public function testTreeWritesRequireTenantContext(Closure $operation): void
    {
        $nodes = $this->seedCategories($this->tenant('acme'));

        $this->assertRejectedWithoutWrites(
            TenantContextMissingException::class,
            static fn (): mixed => $operation($nodes),
        );
    }

    /**
     * Get tree writes attempted without tenant context.
     */
    public static function contextFreeTreeWriteProvider(): iterable
    {
        yield 'create' => [
            static fn (): Category => Category::create(['name' => 'Tablets']),
        ];
        yield 'move' => [
            static fn (array $nodes): bool => $nodes['Android']
                ->appendToNode($nodes['Catalog'])
                ->save(),
        ];
        yield 'make gap' => [
            static fn (array $nodes): int => $nodes['Catalog']
                ->newNestedSetQuery()
                ->makeGap(2, 2),
        ];
        yield 'fix tree' => [
            static fn (): int => Category::scoped([])->fixTree(),
        ];
    }

    public function testBypassRepairsAndRebuildsANamedTenantTree(): void
    {
        $acme = $this->tenant('acme');
        $globex = $this->tenant('globex');
        $this->seedCategories($acme);
        $globexNodes = $this->seedCategories($globex);
        $acmeRows = $this->rows('tenant_categories', $acme);

        DB::table('tenant_categories')
            ->where('tenant_id', $globex->id)
            ->update([
                '_lft' => DB::raw('_lft * 10'),
                '_rgt' => DB::raw('_rgt * 10'),
            ]);

        $this->assertSame(4, $this->tenancy()->withoutTenantScope(
            static fn (): int => Category::scoped(['tenant_id' => $globex->id])->fixTree(),
        ));
        $this->assertSame(self::CATEGORIES, $this->bounds('tenant_categories', $globex));

        // The guarded tenant key reaches new nodes from the selected tree.
        $this->assertSame(3, $this->tenancy()->withoutTenantScope(
            static fn (): int => Category::scoped(['tenant_id' => $globex->id])
                ->rebuildSubtree($globexNodes['Laptops'], [['name' => 'Ultrabooks']]),
        ));
        $this->assertSame([
            'Catalog' => [1, 10, 0],
            'Phones' => [2, 5, 1],
            'Android' => [3, 4, 2],
            'Laptops' => [6, 9, 1],
            'Ultrabooks' => [7, 8, 2],
        ], $this->bounds('tenant_categories', $globex));
        $this->assertEquals($acmeRows, $this->rows('tenant_categories', $acme));

        // A bypass does not supply the current tenant, so repair still needs one named tree.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('requires a concrete scoped([...]) selection');

        $this->tenancy()->forTenant(
            $acme,
            fn (): int => $this->tenancy()->withoutTenantScope(
                static fn (): int => Category::scoped([])->fixTree(),
            ),
        );
    }

    public function testTreeWithoutTenantPartitionIsRejectedOnEveryBuilderCreation(): void
    {
        foreach ([1, 2] as $attempt) {
            try {
                UnpartitionedCategory::query();

                $this->fail("Builder creation attempt {$attempt} should have thrown.");
            } catch (MisconfigurationException $exception) {
                $this->assertStringContainsString(
                    'must include [tenant_id] in getScopeAttributes()',
                    $exception->getMessage(),
                );
            }
        }
    }

    public function testCustomBuildersMustKeepTenantTreeGuards(): void
    {
        $this->assertInstanceOf(CategoryBuilder::class, PropertyBuilderCategory::query());
        $this->assertInstanceOf(AttributeCategoryBuilder::class, AttributeBuilderCategory::query());

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('does not retain tenant tree guards');

        IncompatibleBuilderCategory::query();
    }

    public function testConcurrentTenantCoroutinesKeepTheirOwnTrees(): void
    {
        $tenants = [$this->tenant('acme'), $this->tenant('globex')];
        $tenancy = $this->tenancy();

        parallel(array_map(
            static fn (Tenant $tenant): Closure => static function () use ($tenancy, $tenant): void {
                $tenancy->forTenant($tenant, static function () use ($tenant): void {
                    $root = Category::create(['name' => "{$tenant->slug} root"]);
                    usleep(5000);
                    Category::create(['name' => "{$tenant->slug} child"], $root);
                    usleep(5000);
                    Category::create(['name' => "{$tenant->slug} second root"]);
                });
            },
            $tenants,
        ));

        foreach ($tenants as $tenant) {
            $this->assertSame([
                "{$tenant->slug} root" => [1, 4, 0],
                "{$tenant->slug} child" => [2, 3, 1],
                "{$tenant->slug} second root" => [5, 6, 0],
            ], $this->bounds('tenant_categories', $tenant));
        }
    }

    /**
     * Assert an operation fails before it writes any tree row.
     *
     * @param class-string<Throwable> $exception
     */
    protected function assertRejectedWithoutWrites(
        string $exception,
        Closure $operation,
        ?string $message = null,
    ): void {
        $before = DB::table('tenant_categories')->orderBy('id')->get()->all();
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $operation();

            $this->fail("The operation should have thrown [{$exception}].");
        } catch (Throwable $thrown) {
            if (! $thrown instanceof $exception) {
                throw $thrown;
            }

            if ($message !== null) {
                $this->assertStringContainsString($message, $thrown->getMessage());
            }
        } finally {
            $connection->disableQueryLog();
        }

        $writes = array_filter(
            array_column($connection->getQueryLog(), 'query'),
            static fn (string $query): bool => preg_match('/^\s*(insert|update|delete)\b/i', $query) === 1,
        );

        $this->assertSame([], array_values($writes));
        $this->assertEquals($before, DB::table('tenant_categories')->orderBy('id')->get()->all());
    }

    /**
     * Get the tenancy manager.
     */
    protected function tenancy(): TenancyManager
    {
        return $this->app->make(TenancyManager::class);
    }

    /**
     * Create a tenant fixture.
     */
    protected function tenant(string $slug, TenantStatus $status = TenantStatus::Active): Tenant
    {
        return Tenant::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => $status,
            'settings' => [],
        ]);
    }

    /**
     * Seed a tenant's category tree.
     *
     * @template TCategory of Category
     *
     * @param class-string<TCategory> $model
     * @return array<string, TCategory>
     */
    protected function seedCategories(Tenant $tenant, string $model = Category::class): array
    {
        return $this->tenancy()->forTenant($tenant, static function () use ($model): array {
            $catalog = $model::create(['name' => 'Catalog']);
            $phones = $model::create(['name' => 'Phones'], $catalog);
            $android = $model::create(['name' => 'Android'], $phones);
            $laptops = $model::create(['name' => 'Laptops'], $catalog);

            return [
                'Catalog' => $catalog,
                'Phones' => $phones,
                'Android' => $android,
                'Laptops' => $laptops,
            ];
        });
    }

    /**
     * Seed one of a tenant's menu trees.
     *
     * @return array<string, MenuItem>
     */
    protected function seedMenu(Tenant $tenant, int $menuId): array
    {
        return $this->tenancy()->forTenant($tenant, static function () use ($menuId): array {
            $home = MenuItem::create(['menu_id' => $menuId, 'name' => 'Home']);
            $products = MenuItem::create(['menu_id' => $menuId, 'name' => 'Products'], $home);
            $phones = MenuItem::create(['menu_id' => $menuId, 'name' => 'Phones'], $products);
            $contact = MenuItem::create(['menu_id' => $menuId, 'name' => 'Contact'], $home);

            return [
                'Home' => $home,
                'Products' => $products,
                'Phones' => $phones,
                'Contact' => $contact,
            ];
        });
    }

    /**
     * Get one tree's active bounds and depths keyed by name.
     *
     * @return array<string, array{int, int, int}>
     */
    protected function bounds(string $table, Tenant $tenant, ?int $menuId = null): array
    {
        return DB::table($table)
            ->where('tenant_id', $tenant->id)
            ->when($menuId !== null, static fn (BaseQueryBuilder $query): BaseQueryBuilder => $query->where('menu_id', $menuId))
            ->when($table === 'tenant_categories', static fn (BaseQueryBuilder $query): BaseQueryBuilder => $query->whereNull('deleted_at'))
            ->orderBy('_lft')
            ->get(['name', '_lft', '_rgt', 'depth'])
            ->mapWithKeys(static fn (object $row): array => [
                $row->name => [(int) $row->_lft, (int) $row->_rgt, (int) $row->depth],
            ])
            ->all();
    }

    /**
     * Get the stored rows of a tenant's trees.
     *
     * @return list<object>
     */
    protected function rows(string $table, Tenant $tenant, ?int $menuId = null): array
    {
        return DB::table($table)
            ->where('tenant_id', $tenant->id)
            ->when($menuId !== null, static fn (BaseQueryBuilder $query): BaseQueryBuilder => $query->where('menu_id', $menuId))
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * Get the distinct owners of the given category rows.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    protected function tenantKeys(array $keys): array
    {
        return DB::table('tenant_categories')
            ->whereIn('id', $keys)
            ->distinct()
            ->pluck('tenant_id')
            ->all();
    }
}

class Category extends Model
{
    use HasUuids;
    use TenantScopedNode;

    public bool $timestamps = false;

    protected ?string $table = 'tenant_categories';

    protected array $fillable = ['name', 'parent_id'];
}

class SoftDeletingCategory extends Category
{
    use SoftDeletes;
}

class MenuItem extends Model
{
    use HasUuids;
    use TenantScopedNode;

    public bool $timestamps = false;

    protected ?string $table = 'tenant_menu_items';

    protected array $fillable = ['menu_id', 'name', 'parent_id'];

    /**
     * Get the attributes that partition nested set trees.
     */
    protected function getScopeAttributes(): array
    {
        return ['tenant_id', 'menu_id'];
    }
}

class UnpartitionedCategory extends Category
{
    /**
     * Get the attributes that partition nested set trees.
     */
    protected function getScopeAttributes(): array
    {
        return [];
    }
}

class CategoryBuilder extends TenantNestedSetBuilder
{
}

class AttributeCategoryBuilder extends TenantNestedSetBuilder
{
}

class PropertyBuilderCategory extends Category
{
    protected static string $builder = CategoryBuilder::class;
}

#[UseEloquentBuilder(AttributeCategoryBuilder::class)]
class AttributeBuilderCategory extends Category
{
    protected static string $builder = CategoryBuilder::class;
}

class IncompatibleBuilderCategory extends Category
{
    protected static string $builder = QueryBuilder::class;
}
