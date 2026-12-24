<?php

declare(strict_types=1);

namespace Hypervel\Tests\Head\Feature\Schema;

use DateTimeImmutable;
use Hypervel\Head\Facades\Head;
use Hypervel\Head\Facades\Schema;
use Hypervel\Head\Schema\ProfilePage;
use Hypervel\Tests\Head\TestCase;

class ProfilePageSchemaTest extends TestCase
{
    public function testRegistersProfilePageAsAFirstClassFactoryMethod(): void
    {
        $this->assertInstanceOf(ProfilePage::class, Schema::profilePage());
    }

    public function testRendersAProfilePageAroundThePersonItDescribes(): void
    {
        Head::schema(
            Schema::profilePage()
                ->url('https://example.com/taylor')
                ->createdAt('2011-06-09')
                ->modifiedAt(new DateTimeImmutable('2026-05-14T10:00:00+00:00'))
                ->mainEntity(
                    Schema::person()
                        ->name('Taylor Otwell')
                        ->url('https://example.com/taylor')
                )
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"@type":"ProfilePage"', $html);
        $this->assertStringContainsString('"url":"https://example.com/taylor"', $html);
        $this->assertStringContainsString('"dateCreated":"2011-06-09"', $html);
        $this->assertStringContainsString('"dateModified":"2026-05-14T10:00:00+00:00"', $html);
        $this->assertStringContainsString('"mainEntity":{"@type":"Person","name":"Taylor Otwell"', $html);
    }

    public function testAcceptsAnOrganizationAsTheProfileMainEntity(): void
    {
        $this->assertSame([
            '@type' => 'ProfilePage',
            'mainEntity' => ['@type' => 'Organization', 'name' => 'Hypervel'],
        ], Schema::profilePage()->mainEntity(Schema::organization()->name('Hypervel'))->toArray());
    }

    public function testInheritsTheWebPageNameAndDescriptionSetters(): void
    {
        $this->assertSame([
            '@type' => 'ProfilePage',
            'name' => 'Taylor Otwell',
            'description' => 'Creator of Laravel.',
        ], Schema::profilePage()->name('Taylor Otwell')->description('Creator of Laravel.')->toArray());
    }
}
