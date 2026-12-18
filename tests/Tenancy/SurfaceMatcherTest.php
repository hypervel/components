<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use PHPUnit\Framework\Attributes\DataProvider;

class SurfaceMatcherTest extends TestCase
{
    /**
     * Assert configured surfaces use canonical hostname spelling.
     */
    public function testMatchesCanonicalConfiguredSurfaceHostname(): void
    {
        $this->app->make(Repository::class)->set('tenancy.surfaces', [
            'central' => ['MÜNCHEN.test'],
            'landlord' => ['Admin.Example.ORG.'],
        ]);

        $matcher = $this->app->make(SurfaceMatcher::class);

        $central = $matcher->match('xn--mnchen-3ya.test');
        $landlord = $matcher->match('admin.example.org.');

        $this->assertSame('central', $central?->role->name);
        $this->assertSame('xn--mnchen-3ya.test', $central?->hostname);
        $this->assertTrue($landlord?->isLandlord());
        $this->assertSame('admin.example.org', $landlord?->hostname);
        $this->assertSame('admin.example.org', $matcher->landlordHostname());
        $this->assertSame(
            'example.org',
            $matcher->landlordRegistrableDomain(),
        );
        $this->assertTrue(
            $matcher->isLandlordRegistrableDomain('example.org'),
        );
        $this->assertFalse(
            $matcher->isLandlordRegistrableDomain('example.com'),
        );
    }

    #[DataProvider('landlordBoundaryHostnames')]
    public function testLandlordBoundaryCoversTheLandlordRegistrableDomain(string $hostname, bool $expected): void
    {
        $this->app->make(Repository::class)->set('tenancy.surfaces', [
            'landlord' => ['admin.example.org'],
        ]);

        $this->assertSame(
            $expected,
            $this->app->make(SurfaceMatcher::class)->isWithinLandlordBoundary($hostname),
        );
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function landlordBoundaryHostnames(): array
    {
        return [
            'the registrable domain' => ['example.org', true],
            'a subdomain' => ['tenant.example.org', true],
            'another spelling' => ['Tenant.Example.ORG.', true],
            'a name that only ends with it' => ['myexample.org', false],
            'another domain' => ['tenant.example.com', false],
            'an invalid label under it' => ['bad_label.example.org', false],
        ];
    }

    public function testLandlordBoundaryFollowsThePublicSuffixList(): void
    {
        $this->app->make(Repository::class)->set('tenancy.surfaces', [
            'landlord' => ['admin.amazonaws.com'],
        ]);

        $matcher = $this->app->make(SurfaceMatcher::class);

        $this->assertTrue($matcher->isWithinLandlordBoundary('tenant.amazonaws.com'));
        $this->assertFalse($matcher->isWithinLandlordBoundary('bucket.s3.amazonaws.com'));
    }

    public function testNothingIsWithinTheBoundaryWithoutALandlordSurface(): void
    {
        $this->app->make(Repository::class)->set('tenancy.surfaces', [
            'central' => ['central.test'],
            'landlord' => [],
        ]);

        $this->assertFalse(
            $this->app->make(SurfaceMatcher::class)->isWithinLandlordBoundary('central.test'),
        );
    }

    /**
     * Assert IPv6 surfaces match the framework's request-host spelling.
     */
    public function testMatchesCanonicalIpv6RequestHost(): void
    {
        $this->app->make(Repository::class)->set('tenancy.surfaces', [
            'central' => ['2001:0DB8:0000:0000:0000:0000:0000:0001'],
            'landlord' => [],
        ]);

        $request = Request::create('https://[2001:db8::1]:8443');
        $match = $this->app
            ->make(SurfaceMatcher::class)
            ->match($request->getHost());

        $this->assertSame('central', $match?->role->name);
        $this->assertSame('[2001:db8::1]', $match?->hostname);
    }

    /**
     * Assert expanded request hosts match compressed IPv6 surfaces.
     */
    public function testMatchesExpandedIpv6RequestHost(): void
    {
        $this->app->make(Repository::class)->set('tenancy.surfaces', [
            'central' => ['2001:db8::1'],
            'landlord' => [],
        ]);

        $request = Request::create(
            'https://[2001:0db8:0000:0000:0000:0000:0000:0001]:8443',
        );
        $matcher = $this->app->make(SurfaceMatcher::class);

        $this->assertSame(
            'central',
            $matcher->match($request->getHost())?->role->name,
        );
        $this->assertNull($matcher->match('[not-an-ip-address]'));
    }
}
