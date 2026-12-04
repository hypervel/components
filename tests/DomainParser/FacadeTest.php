<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\DomainParser\DomainParser;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\DomainParser\Facades\DomainParser as DomainParserFacade;
use Hypervel\Testbench\TestCase;

class FacadeTest extends TestCase
{
    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            DomainParserServiceProvider::class,
        ];
    }

    /**
     * Assert the facade resolves the canonical parser binding.
     */
    public function testFacadeResolvesCanonicalParser(): void
    {
        $this->assertInstanceOf(
            DomainParser::class,
            DomainParserFacade::getFacadeRoot(),
        );
        $this->assertSame(
            $this->app->make('domain-parser'),
            DomainParserFacade::getFacadeRoot(),
        );
    }

    /**
     * Assert parser methods are available through the facade.
     */
    public function testFacadeForwardsParserMethods(): void
    {
        $this->assertSame(
            'example.com',
            DomainParserFacade::registrableDomain('www.example.com'),
        );
        $this->assertSame(
            'www.xn--bcher-kva.de',
            DomainParserFacade::hostname('WWW.Bücher.DE.'),
        );
        $this->assertSame(
            'example.co.uk',
            DomainParserFacade::resolveHostname('www.example.co.uk')
                ->registrableDomain()
                ->toString(),
        );
        $this->assertFalse(
            DomainParserFacade::isHostname('*.example.com'),
        );
        $this->assertTrue(
            DomainParserFacade::hasKnownSuffix('www.example.com'),
        );
    }
}
