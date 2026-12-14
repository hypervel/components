<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser\Resources;

use Hypervel\DomainParser\Resources\DomainResource;
use Hypervel\Tests\TestCase;
use Pdp\Rules;
use Pdp\TopLevelDomains;

use function dirname;

class BundledResourcesTest extends TestCase
{
    /**
     * Assert the bundled Public Suffix List is complete and current-format.
     */
    public function testBundledPublicSuffixList(): void
    {
        $contents = $this->resource(DomainResource::PublicSuffixList);
        $rules = DomainResource::PublicSuffixList->parse($contents);

        $this->assertStringStartsWith(
            '// This Source Code Form is subject to the terms of the Mozilla Public',
            $contents,
        );
        $this->assertNotSame(
            '',
            DomainResource::PublicSuffixList->version($contents),
        );
        $this->assertInstanceOf(Rules::class, $rules);
        $this->assertTrue(
            $rules->getICANNDomain('www.example.co.uk')->suffix()->isICANN(),
        );
        $this->assertTrue(
            $rules->getPrivateDomain('shop.blogspot.com')->suffix()->isPrivate(),
        );
    }

    /**
     * Assert the bundled IANA top-level-domain list is complete.
     */
    public function testBundledTopLevelDomainList(): void
    {
        $contents = $this->resource(DomainResource::TopLevelDomainList);
        $domains = DomainResource::TopLevelDomainList->parse($contents);

        $this->assertNotSame(
            '',
            DomainResource::TopLevelDomainList->version($contents),
        );
        $this->assertInstanceOf(TopLevelDomains::class, $domains);
        $this->assertFalse($domains->isEmpty());
        $this->assertTrue(
            $domains->getIANADomain('example.com')->suffix()->isIANA(),
        );
        $this->assertTrue(
            $domains->getIANADomain('example.xn--p1ai')->suffix()->isIANA(),
        );
    }

    /**
     * Read one bundled resource.
     */
    protected function resource(DomainResource $resource): string
    {
        return (string) file_get_contents(
            dirname(__DIR__, 3)
            . '/src/domain-parser/resources/'
            . $resource->filename(),
        );
    }
}
