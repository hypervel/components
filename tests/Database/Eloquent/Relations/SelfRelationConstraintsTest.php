<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\Relations\SelfRelationConstraintsTest;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use Hypervel\Tests\TestCase;

class SelfRelationConstraintsTest extends TestCase
{
    use InteractsWithInMemoryConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->useInMemoryConnection();
        $connection->setTablePrefix('app_');
        $connection->statement('create table app_sections (code text, parent_code text, active integer)');
        $connection->statement('create table app_products (id integer primary key, section_code text)');
        $connection->statement("insert into app_sections values ('root', null, 0), ('child.1', 'root', 1), ('leaf', 'child.1', 0)");
        $connection->statement("insert into app_products values (1, 'child.1'), (2, 'child.1')");
    }

    public function testCountConditionsReferToTheChildWithoutRequiringAPrimaryKey(): void
    {
        $this->assertSame(['root'], Section::has('stockedChildren')->pluck('code')->all());
    }

    public function testEachUnionMemberResolvesItsOwnTableNamesAndBindings(): void
    {
        $this->assertSame(['root'], Section::has('selectedChildren')->pluck('code')->all());
    }

    public function testAnInnerAliasCanHideTheOuterTableName(): void
    {
        $this->assertSame(['child.1', 'root'], Section::has('childrenWithProducts')->orderBy('code')->pluck('code')->all());
        $this->assertSame(['child.1', 'root'], Section::has('childrenWithCatalogSection')->orderBy('code')->pluck('code')->all());
        $this->assertSame(['child.1', 'root'], Section::has('childrenWithActiveCatalog')->orderBy('code')->pluck('code')->all());
    }

    public function testRawPredicatesKeepTheTablePrefixAndTheRestOfTheExpression(): void
    {
        $this->assertSame(['root'], Section::has('activeChildren')->pluck('code')->all());
    }
}

class Section extends Model
{
    protected ?string $primaryKey = null;

    /**
     * Get this section's children.
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_code', 'code');
    }

    /**
     * Get the products in this section.
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'section_code', 'code');
    }

    /**
     * Get children with at least two products.
     */
    public function stockedChildren(): HasMany
    {
        return $this->children()->where(fn ($query) => $query->has('products', '>=', 2));
    }

    /**
     * Get children selected by code or product.
     */
    public function selectedChildren(): HasMany
    {
        $codes = self::select('code')->where('sections.code', 'root')
            ->union(Product::select('section_code')->whereColumn('products.section_code', 'sections.code'));

        $children = $this->children()->whereIn('sections.code', $codes);
        $codes->limit(0);

        return $children;
    }

    /**
     * Get children when the catalog has products.
     */
    public function childrenWithProducts(): HasMany
    {
        return $this->children()->whereExists(fn ($query) => $query->from('products as sections')->where('sections.id', 1));
    }

    /**
     * Get children when the catalog has products in the first child section.
     */
    public function childrenWithCatalogSection(): HasMany
    {
        return $this->children()->whereExists(fn ($query) => $query->from('products')
            ->join('sections', 'sections.code', '=', 'products.section_code')
            ->where('sections.code', 'child.1'));
    }

    /**
     * Get children when the catalog has products in an active section.
     */
    public function childrenWithActiveCatalog(): HasMany
    {
        return $this->children()->whereExists(fn ($query) => $query->from('sections as parents')
            ->join('products', fn ($join) => $join
                ->joinSub(self::where('active', 1), 'sections', 'sections.code', '=', 'products.section_code')
                ->on('parents.code', '=', 'sections.parent_code'))
            ->where('sections.code', 'child.1'));
    }

    /**
     * Get active children.
     */
    public function activeChildren(): HasMany
    {
        return $this->children()->whereRaw("app_sections.code like 'child.%' and active = 1");
    }
}

class Product extends Model
{
}
