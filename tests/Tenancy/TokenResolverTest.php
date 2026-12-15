<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Container\Container;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\Enums\ResolverResultType;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\TokenResolver;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

class TokenResolverTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert a token role requires an explicit binding or tagged source at first use.
     */
    public function testRequiresCredentialSourceBindingOrTagAtFirstUse(): void
    {
        $container = Double::for(Container::class, override: true)->strict();
        $container->expects('bound')
            ->with(TokenTenantSource::class)
            ->returns(false);
        $container->expects('tagged')
            ->with(TokenTenantSource::TAG)
            ->returns([]);
        $repository = Double::for(TenantRepository::class)->strict();
        $repository->expects('findByKey')->never();

        try {
            (new TokenResolver($container->instance(), $repository))
                ->resolve(Request::create('/'));
            $this->fail('Expected missing token tenant source to throw.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString(TokenTenantSource::class, $exception->getMessage());
            $this->assertStringContainsString(TokenTenantSource::TAG, $exception->getMessage());
        }
    }

    /**
     * Assert an explicit binding wins over tagged sources even when it returns null.
     */
    public function testExplicitBindingTakesPrecedenceOverTaggedSources(): void
    {
        $explicit = Double::for(TokenTenantSource::class)->strict();
        $explicit->expects('tenantKeyFromRequest')->returns(null);
        $container = Double::for(Container::class, override: true)->strict();
        $container->expects('bound')
            ->with(TokenTenantSource::class)
            ->returns(true);
        $container->expects('make')
            ->with(TokenTenantSource::class)
            ->returns($explicit);
        $container->expects('tagged')->never();
        $repository = Double::for(TenantRepository::class)->strict();
        $repository->expects('findByKey')->never();

        $result = (new TokenResolver($container->instance(), $repository))
            ->resolve(Request::create('/'));

        $this->assertSame(ResolverResultType::NotApplicable, $result->type);
    }

    /**
     * Assert tagged sources are checked in order until one supplies a tenant key.
     */
    public function testResolvesFromFirstMatchingTaggedSource(): void
    {
        $tenantKey = '019bf7ad-4dbc-7a5c-b971-ea427aa542d9';
        $unmatched = Double::for(TokenTenantSource::class)->strict();
        $unmatched->expects('tenantKeyFromRequest')->returns(null);
        $matched = Double::for(TokenTenantSource::class)->strict();
        $matched->expects('tenantKeyFromRequest')->returns($tenantKey);
        $trailing = Double::for(TokenTenantSource::class)->strict();
        $trailing->expects('tenantKeyFromRequest')->never();

        $container = Double::for(Container::class, override: true)->strict();
        $container->expects('bound')
            ->with(TokenTenantSource::class)
            ->returns(false);
        $container->expects('tagged')
            ->with(TokenTenantSource::TAG)
            ->returns([$unmatched, $matched, $trailing]);
        $repository = Double::for(TenantRepository::class)->strict();
        $repository->expects('findByKey')
            ->with($tenantKey)
            ->returns($this->tenant($tenantKey, TenantStatus::Active));

        $result = (new TokenResolver($container->instance(), $repository))
            ->resolve(Request::create('/'));

        $this->assertSame(ResolverResultType::Resolved, $result->type);
        $this->assertSame($tenantKey, $result->tenant?->getKey());
    }

    /**
     * Assert invalid services tagged as token tenant sources fail closed.
     */
    public function testRejectsInvalidTaggedSource(): void
    {
        $container = Double::for(Container::class, override: true)->strict();
        $container->expects('bound')
            ->with(TokenTenantSource::class)
            ->returns(false);
        $container->expects('tagged')
            ->with(TokenTenantSource::TAG)
            ->returns([new stdClass]);
        $repository = Double::for(TenantRepository::class)->strict();
        $repository->expects('findByKey')->never();

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(TokenTenantSource::class);

        (new TokenResolver($container->instance(), $repository))
            ->resolve(Request::create('/'));
    }

    /**
     * Assert a credential without a tenant is not applicable.
     */
    public function testReturnsNotApplicableWithoutCredentialTenant(): void
    {
        $source = Double::for(TokenTenantSource::class)->strict();
        $source->expects('tenantKeyFromRequest')
            ->returns(null);
        $repository = Double::for(TenantRepository::class)->strict();
        $repository->expects('findByKey')->never();

        $result = $this->resolver($source, $repository)
            ->resolve(Request::create('/'));

        $this->assertSame(
            ResolverResultType::NotApplicable,
            $result->type,
        );
    }

    /**
     * Assert malformed and landlord keys stop before repository access.
     */
    #[DataProvider('invalidKeyProvider')]
    public function testRejectsInvalidKeyBeforeRepositoryLookup(
        string $tenantKey,
    ): void {
        $source = Double::for(TokenTenantSource::class)->strict();
        $source->expects('tenantKeyFromRequest')
            ->returns($tenantKey);
        $repository = Double::for(TenantRepository::class)->strict();
        $repository->expects('findByKey')->never();

        $result = $this->resolver($source, $repository)
            ->resolve(Request::create('/'));

        $this->assertSame(ResolverResultType::Invalid, $result->type);
    }

    /**
     * Provide invalid credential tenant keys.
     *
     * @return iterable<string, array{string}>
     */
    public static function invalidKeyProvider(): iterable
    {
        yield 'malformed' => ['not-a-tenant'];
        yield 'landlord' => [Tenant::LANDLORD_KEY];
    }

    /**
     * Assert only active credential tenants resolve.
     */
    public function testResolvesOnlyActiveTenant(): void
    {
        $tenantKey = '019bf7ad-4dbc-7a5c-b971-ea427aa542d9';
        $source = Double::for(TokenTenantSource::class)->strict();
        $source->expects('tenantKeyFromRequest')
            ->times(2)
            ->returns($tenantKey);
        $repository = Double::for(TenantRepository::class)->strict();
        $repository->expects('findByKey')
            ->times(2)
            ->with($tenantKey)
            ->returns(
                $this->tenant($tenantKey, TenantStatus::Active),
                $this->tenant($tenantKey, TenantStatus::Suspended),
            );
        $resolver = $this->resolver($source, $repository);

        $resolved = $resolver->resolve(Request::create('/'));
        $invalid = $resolver->resolve(Request::create('/'));

        $this->assertSame(ResolverResultType::Resolved, $resolved->type);
        $this->assertSame($tenantKey, $resolved->tenant?->getKey());
        $this->assertSame(ResolverResultType::Invalid, $invalid->type);
    }

    /**
     * Create a token resolver with a bound source.
     */
    protected function resolver(
        TokenTenantSource $source,
        TenantRepository $repository,
    ): TokenResolver {
        $container = Double::for(Container::class, override: true)->strict();
        $container->allows('bound')
            ->with(TokenTenantSource::class)
            ->returns(true);
        $container->allows('make')
            ->with(TokenTenantSource::class)
            ->returns($source);

        return new TokenResolver($container->instance(), $repository);
    }

    /**
     * Create a tenant model in one lifecycle state.
     */
    protected function tenant(
        string $tenantKey,
        TenantStatus $status,
    ): Tenant {
        return (new Tenant)->forceFill([
            'id' => $tenantKey,
            'status' => $status,
        ]);
    }
}
