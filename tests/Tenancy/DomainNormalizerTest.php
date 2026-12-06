<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Resolution\DomainNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;

class DomainNormalizerTest extends TestCase
{
    /**
     * Assert tenant domains use canonical ASCII hostnames and PSL boundaries.
     */
    public function testNormalizesHostnameAndRegistrableDomain(): void
    {
        $normalizer = $this->app->make(DomainNormalizer::class);

        $domain = $normalizer->normalize('TÉST.Example.CO.UK.');

        $this->assertSame(
            'xn--tst-bma.example.co.uk',
            $domain->hostname,
        );
        $this->assertSame('example.co.uk', $domain->registrableDomain);
    }

    /**
     * Assert application surfaces preserve supported local hosts.
     */
    public function testNormalizesApplicationSurfaceHostname(): void
    {
        $normalizer = $this->app->make(DomainNormalizer::class);

        $this->assertSame(
            'www.xn--bcher-kva.de',
            $normalizer->normalizeSurfaceHostname('WWW.Bücher.DE.'),
        );
        $this->assertSame(
            'localhost',
            $normalizer->normalizeSurfaceHostname('LOCALHOST'),
        );
        $this->assertSame(
            '127.0.0.1',
            $normalizer->normalizeSurfaceHostname('127.0.0.1'),
        );
        $this->assertSame(
            '[2001:db8::1]',
            $normalizer->normalizeSurfaceHostname('2001:DB8::1'),
        );
        $this->assertSame(
            '[2001:db8::1]',
            $normalizer->normalizeSurfaceHostname(
                '[2001:0DB8:0000:0000:0000:0000:0000:0001]',
            ),
        );
    }

    /**
     * Assert platform composition accepts exactly one subdomain label.
     */
    public function testComposesOnePlatformSubdomainLabel(): void
    {
        $normalizer = $this->app->make(DomainNormalizer::class);

        $domain = $normalizer->compose('Acme', 'EU.Example.COM.');

        $this->assertSame('acme.eu.example.com', $domain->hostname);
        $this->assertSame('example.com', $domain->registrableDomain);
    }

    /**
     * Assert unsafe tenant-domain inputs fail loudly.
     */
    #[DataProvider('invalidHostnameProvider')]
    public function testRejectsUnsafeHostname(string $hostname): void
    {
        $this->expectException(InvalidDomainException::class);

        $this->app->make(DomainNormalizer::class)->normalize($hostname);
    }

    /**
     * Provide unsafe tenant-domain inputs.
     *
     * @return iterable<string, array{string}>
     */
    public static function invalidHostnameProvider(): iterable
    {
        yield 'scheme' => ['https://example.com'];
        yield 'path' => ['example.com/dashboard'];
        yield 'wildcard' => ['*.example.com'];
        yield 'ipv4' => ['127.0.0.1'];
        yield 'whatwg numeric ipv4' => ['127.1'];
        yield 'public suffix' => ['co.uk'];
    }

    /**
     * Assert multi-label platform inputs are rejected.
     */
    public function testRejectsMultiLabelPlatformSubdomain(): void
    {
        $this->expectException(InvalidDomainException::class);
        $this->expectExceptionMessage(
            'a platform subdomain must be one valid DNS label',
        );

        $this->app->make(DomainNormalizer::class)
            ->compose('nested.acme', 'example.com');
    }
}
