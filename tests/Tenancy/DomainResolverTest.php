<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Context\RequestContext;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Enums\ResolverResultType;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainNormalizer;
use Hypervel\Tenancy\Resolution\DomainRecord;
use Hypervel\Tenancy\Resolution\DomainResolver;
use Hypervel\Tenancy\Resolution\NormalizedDomain;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

class DomainResolverTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert domain resolution uses the trusted-proxy-aware request host.
     */
    #[Group('tenancy-security-invariant-trusted-request-host')]
    public function testUsesTrustedProxyAwareRequestHost(): void
    {
        $request = Request::create(
            'https://internal.example/',
            server: [
                'REMOTE_ADDR' => '10.0.0.1',
                'HTTP_X_FORWARDED_HOST' => 'tenant.example.com',
            ],
        );
        RequestContext::set($request);
        Request::setTrustedProxies(
            ['10.0.0.1'],
            Request::HEADER_X_FORWARDED_HOST,
        );

        $normalizer = Double::for(DomainNormalizer::class)->strict();
        $normalizer->expects('normalize')
            ->with('tenant.example.com')
            ->returns(new NormalizedDomain(
                hostname: 'tenant.example.com',
                registrableDomain: 'example.com',
            ));
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('isLandlordRegistrableDomain')
            ->with('example.com')
            ->returns(false);
        $repository = Double::for(TenantRepository::class)->strict();
        $repository->expects('findByHostname')
            ->with('tenant.example.com')
            ->returns(null);
        $repository->expects('findByKey')->never();

        try {
            $result = (new DomainResolver(
                $normalizer,
                $surfaces,
                $repository,
            ))->resolve($request);

            $this->assertSame(ResolverResultType::NotApplicable, $result->type);
        } finally {
            RequestContext::forget();
        }
    }

    /**
     * Assert the landlord boundary stops before hostname lookup.
     */
    public function testRejectsLandlordRegistrableDomainBeforeLookup(): void
    {
        $request = Request::create('https://tenant.example.com/');
        $normalizer = Double::for(DomainNormalizer::class)->strict();
        $normalizer->expects('normalize')
            ->with('tenant.example.com')
            ->returns(new NormalizedDomain(
                hostname: 'tenant.example.com',
                registrableDomain: 'example.com',
            ));
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('isLandlordRegistrableDomain')
            ->with('example.com')
            ->returns(true);
        $repository = Double::for(TenantRepository::class)->strict();
        $repository->expects('findByHostname')->never();
        $repository->expects('findByKey')->never();

        $result = (new DomainResolver(
            $normalizer,
            $surfaces,
            $repository,
        ))->resolve($request);

        $this->assertSame(ResolverResultType::Invalid, $result->type);
    }

    /**
     * Assert landlord record facts stop before tenant lookup.
     */
    #[DataProvider('landlordRecordProvider')]
    public function testRejectsLandlordRecordBeforeTenantLookup(
        string $tenantKey,
        string $role,
    ): void {
        $request = Request::create('https://tenant.example.net/');
        $normalizer = Double::for(DomainNormalizer::class)->strict();
        $normalizer->expects('normalize')
            ->returns(new NormalizedDomain(
                hostname: 'tenant.example.net',
                registrableDomain: 'example.net',
            ));
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('isLandlordRegistrableDomain')
            ->returns(false);
        $repository = Double::for(TenantRepository::class)->strict();
        $repository->expects('findByHostname')
            ->with('tenant.example.net')
            ->returns(new DomainRecord(
                hostname: 'tenant.example.net',
                tenantKey: $tenantKey,
                role: $role,
                isPrimary: true,
                canonicalBehavior: DomainCanonicalBehavior::Serve,
            ));
        $repository->expects('findByKey')->never();

        $result = (new DomainResolver(
            $normalizer,
            $surfaces,
            $repository,
        ))->resolve($request);

        $this->assertSame(ResolverResultType::Invalid, $result->type);
    }

    /**
     * Provide landlord tenant-domain record variants.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function landlordRecordProvider(): iterable
    {
        yield 'landlord owner' => [
            Tenant::LANDLORD_KEY,
            'app',
        ];

        yield 'landlord role' => [
            '019c011e-37ae-7b82-9611-8fae1c8a9479',
            'landlord',
        ];
    }

    public function testReturnsNotApplicableForNonRegistrableHost(): void
    {
        $request = Request::create('/', server: ['HTTP_HOST' => 'localhost']);
        $normalizer = Double::for(DomainNormalizer::class)->strict();
        $normalizer->expects('normalize')
            ->with('localhost')
            ->throws(InvalidDomainException::forInput('localhost', 'no public suffix'));
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $repository = Double::for(TenantRepository::class)->strict();

        $result = (new DomainResolver(
            $normalizer,
            $surfaces,
            $repository,
        ))->resolve($request);

        $this->assertSame(ResolverResultType::NotApplicable, $result->type);
    }

    public function testRejectsInactiveTenantDomainAsInvalid(): void
    {
        $request = Request::create('https://suspended.example.net/');
        $normalizer = Double::for(DomainNormalizer::class)->strict();
        $normalizer->expects('normalize')
            ->with('suspended.example.net')
            ->returns(new NormalizedDomain(
                hostname: 'suspended.example.net',
                registrableDomain: 'example.net',
            ));
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->expects('isLandlordRegistrableDomain')
            ->with('example.net')
            ->returns(false);

        $tenant = new Tenant;
        $tenant->setRawAttributes([
            'id' => '019c011e-37ae-7b82-9611-8fae1c8a9479',
            'status' => 'suspended',
        ], true);

        $repository = Double::for(TenantRepository::class)->strict();
        $repository->expects('findByHostname')
            ->with('suspended.example.net')
            ->returns(new DomainRecord(
                hostname: 'suspended.example.net',
                tenantKey: '019c011e-37ae-7b82-9611-8fae1c8a9479',
                role: 'app',
                isPrimary: true,
                canonicalBehavior: DomainCanonicalBehavior::Serve,
            ));
        $repository->expects('findByKey')
            ->with('019c011e-37ae-7b82-9611-8fae1c8a9479')
            ->returns($tenant);

        $result = (new DomainResolver(
            $normalizer,
            $surfaces,
            $repository,
        ))->resolve($request);

        $this->assertSame(ResolverResultType::Invalid, $result->type);
    }
}
