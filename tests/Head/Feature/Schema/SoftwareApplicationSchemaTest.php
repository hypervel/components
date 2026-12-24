<?php

declare(strict_types=1);

namespace Hypervel\Tests\Head\Feature\Schema;

use Hypervel\Head\Enums\OfferAvailability;
use Hypervel\Head\Facades\Head;
use Hypervel\Head\Facades\Schema;
use Hypervel\Head\Schema\AggregateRating;
use Hypervel\Head\Schema\SoftwareApplication;
use Hypervel\Head\Schema\WebApplication;
use Hypervel\Tests\Head\TestCase;

class SoftwareApplicationSchemaTest extends TestCase
{
    public function testRegistersSoftwareApplicationAndWebApplicationAsFirstClassFactoryMethods(): void
    {
        $this->assertInstanceOf(SoftwareApplication::class, Schema::softwareApplication());
        $this->assertInstanceOf(WebApplication::class, Schema::webApplication());
    }

    public function testRendersASoftwareApplicationWithThePropertiesRequiredForRichResults(): void
    {
        Head::schema(
            Schema::softwareApplication()
                ->name('Hypervel Nightwatch')
                ->description('Monitoring for Hypervel applications.')
                ->url('https://example.com/nightwatch')
                ->applicationCategory('DeveloperApplication')
                ->operatingSystem('Any')
                ->offers(
                    Schema::offer()
                        ->price(0)
                        ->currency('USD')
                        ->availability(OfferAvailability::InStock)
                )
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('"@type":"SoftwareApplication"', $html);
        $this->assertStringContainsString('"name":"Hypervel Nightwatch"', $html);
        $this->assertStringContainsString('"applicationCategory":"DeveloperApplication"', $html);
        $this->assertStringContainsString('"operatingSystem":"Any"', $html);
        $this->assertStringContainsString('"offers":{"@type":"Offer","price":0,"priceCurrency":"USD","availability":"https://schema.org/InStock"}', $html);
    }

    public function testRendersAWebApplicationAsItsOwnSchemaType(): void
    {
        $this->assertSame([
            '@type' => 'WebApplication',
            'name' => 'Dead by Stats',
            'operatingSystem' => 'Any',
        ], Schema::webApplication()->name('Dead by Stats')->operatingSystem('Any')->toArray());
    }

    public function testAcceptsSeveralOffersAndImagesOnAnApplication(): void
    {
        $application = Schema::softwareApplication()
            ->image(['https://example.com/icon.png', 'https://example.com/screenshot.png'])
            ->offers([Schema::offer()->price(0)->currency('USD'), Schema::offer()->price(9)->currency('USD')])
            ->toArray();

        $this->assertSame(['https://example.com/icon.png', 'https://example.com/screenshot.png'], $application['image']);
        $this->assertSame([
            ['@type' => 'Offer', 'price' => 0, 'priceCurrency' => 'USD'],
            ['@type' => 'Offer', 'price' => 9, 'priceCurrency' => 'USD'],
        ], $application['offers']);
    }

    public function testRegistersAggregateRatingAsAFirstClassFactoryMethod(): void
    {
        $this->assertInstanceOf(AggregateRating::class, Schema::aggregateRating());
    }

    public function testRendersTheAggregateRatingGoogleNeedsForAnAppRichResult(): void
    {
        $application = Schema::softwareApplication()
            ->name('Hypervel Nightwatch')
            ->aggregateRating(
                Schema::aggregateRating()
                    ->ratingValue(4.6)
                    ->ratingCount(8864)
                    ->reviewCount(120)
                    ->bestRating(5)
                    ->worstRating(1)
            );

        $this->assertSame([
            '@type' => 'AggregateRating',
            'ratingValue' => 4.6,
            'ratingCount' => 8864,
            'reviewCount' => 120,
            'bestRating' => 5,
            'worstRating' => 1,
        ], $application->toArray()['aggregateRating']);
    }
}
