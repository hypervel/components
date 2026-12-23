<?php

declare(strict_types=1);

namespace Hypervel\Tests\Head\Feature\Schema;

use Hypervel\Head\Facades\Head;
use Hypervel\Head\Facades\Schema;
use Hypervel\Head\Schema\ImageObject;
use Hypervel\Tests\Head\TestCase;

class ImageObjectSchemaTest extends TestCase
{
    public function testRegistersImageObjectAsAFirstClassFactoryMethod(): void
    {
        $this->assertInstanceOf(ImageObject::class, Schema::imageObject());
    }

    public function testRendersAnImageObjectWithItsDimensions(): void
    {
        Head::schema(
            Schema::imageObject()
                ->url('https://example.com/logo.png')
                ->width(600)
                ->height(60)
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"@type":"ImageObject"', $html);
        $this->assertStringContainsString('"url":"https://example.com/logo.png"', $html);
        $this->assertStringContainsString('"width":600', $html);
        $this->assertStringContainsString('"height":60', $html);
    }

    public function testAcceptsCssDimensionsAsStrings(): void
    {
        $this->assertSame(
            ['@type' => 'ImageObject', 'width' => '600px', 'height' => '60px'],
            Schema::imageObject()->width('600px')->height('60px')->toArray(),
        );
    }

    public function testNestsAnImageObjectInsideAnotherSchemaObject(): void
    {
        $this->assertSame([
            '@type' => 'WebPage',
            'primaryImageOfPage' => [
                '@type' => 'ImageObject',
                'url' => 'https://example.com/hero.jpg',
            ],
        ], Schema::webPage()->primaryImageOfPage(Schema::imageObject()->url('https://example.com/hero.jpg'))->toArray());
    }

    public function testSetsASizedLogoOnOrganizationsAndBrands(): void
    {
        $logo = Schema::imageObject()->url('https://example.com/logo.png')->width(600)->height(60);
        $expected = ['@type' => 'ImageObject', 'url' => 'https://example.com/logo.png', 'width' => 600, 'height' => 60];

        $this->assertSame($expected, Schema::organization()->logo($logo)->toArray()['logo']);
        $this->assertSame($expected, Schema::brand()->logo($logo)->toArray()['logo']);
    }

    public function testAcceptsImageObjectsAlongsideUrlsAsImages(): void
    {
        $image = Schema::imageObject()->url('https://example.com/hero.jpg')->width(1200);
        $expected = ['@type' => 'ImageObject', 'url' => 'https://example.com/hero.jpg', 'width' => 1200];

        $this->assertSame($expected, Schema::article()->image($image)->toArray()['image']);
        $this->assertSame(
            ['https://example.com/a.jpg', $expected],
            Schema::product()->image(['https://example.com/a.jpg', $image])->toArray()['image'],
        );
    }
}
