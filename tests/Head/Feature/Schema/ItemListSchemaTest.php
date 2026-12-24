<?php

declare(strict_types=1);

namespace Hypervel\Tests\Head\Feature\Schema;

use Hypervel\Head\Enums\ItemListOrder;
use Hypervel\Head\Facades\Head;
use Hypervel\Head\Facades\Schema;
use Hypervel\Head\Schema\ItemList;
use Hypervel\Tests\Head\TestCase;

class ItemListSchemaTest extends TestCase
{
    public function testRegistersItemListAsAFirstClassFactoryMethod(): void
    {
        $this->assertInstanceOf(ItemList::class, Schema::itemList());
    }

    public function testRendersAListOfNamedItemsWithSequentialPositions(): void
    {
        Head::schema(
            Schema::itemList()
                ->name('Most played killers')
                ->url('https://example.com/leaderboards')
                ->item('The Trapper', 'https://example.com/killers/trapper')
                ->item('The Nurse', 'https://example.com/killers/nurse')
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"@type":"ItemList"', $html);
        $this->assertStringContainsString('"name":"Most played killers"', $html);
        $this->assertStringContainsString('"position":1,"name":"The Trapper","url":"https://example.com/killers/trapper"', $html);
        $this->assertStringContainsString('"position":2,"name":"The Nurse","url":"https://example.com/killers/nurse"', $html);
    }

    public function testWrapsSchemaObjectsInListItems(): void
    {
        $this->assertSame([
            '@type' => 'ItemList',
            'itemListElement' => [
                [
                    '@type' => 'ListItem',
                    'position' => 1,
                    'item' => ['@type' => 'Person', 'name' => 'Taylor Otwell'],
                ],
            ],
        ], Schema::itemList()->item(Schema::person()->name('Taylor Otwell'))->toArray());
    }

    public function testLeavesOutTheUrlOfAnItemThatHasNone(): void
    {
        $this->assertSame(
            [['@type' => 'ListItem', 'position' => 1, 'name' => 'The Trapper']],
            Schema::itemList()->item('The Trapper')->toArray()['itemListElement'],
        );
    }

    public function testSetsItemListItemsInBulk(): void
    {
        $list = Schema::itemList()
            ->item('Home', 'https://example.com')
            ->items([
                'Shop' => 'https://example.com/shop',
                'Shoes' => 'https://example.com/shop/shoes',
            ])
            ->items([Schema::person()->name('Taylor Otwell')]);

        $this->assertSame([
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'url' => 'https://example.com'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Shop', 'url' => 'https://example.com/shop'],
            ['@type' => 'ListItem', 'position' => 3, 'name' => 'Shoes', 'url' => 'https://example.com/shop/shoes'],
            ['@type' => 'ListItem', 'position' => 4, 'item' => ['@type' => 'Person', 'name' => 'Taylor Otwell']],
        ], $list->toArray()['itemListElement']);
    }

    public function testKeepsNumericItemNamesKeyedToTheirUrls(): void
    {
        $this->assertSame([
            ['@type' => 'ListItem', 'position' => 1, 'name' => '1917', 'url' => 'https://example.com/1917'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Dune', 'url' => 'https://example.com/dune'],
        ], Schema::itemList()->items(['1917' => 'https://example.com/1917', 'Dune' => 'https://example.com/dune'])->toArray()['itemListElement']);
    }

    public function testAddsAListOfItemNamesWithoutUrls(): void
    {
        $this->assertSame([
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'The Trapper'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'The Nurse'],
        ], Schema::itemList()->items(['The Trapper', 'The Nurse'])->toArray()['itemListElement']);
    }

    public function testSetsItemListOrderFromSchemaOrgEnumValues(): void
    {
        $this->assertSame(
            ['@type' => 'ItemList', 'itemListOrder' => 'https://schema.org/ItemListOrderDescending'],
            Schema::itemList()->itemListOrder(ItemListOrder::Descending)->toArray(),
        );
    }

    public function testIncludesAllSchemaOrgItemListOrderValues(): void
    {
        $this->assertSame('https://schema.org/ItemListOrderAscending', ItemListOrder::Ascending->url());
        $this->assertSame('https://schema.org/ItemListUnordered', ItemListOrder::Unordered->url());
    }
}
