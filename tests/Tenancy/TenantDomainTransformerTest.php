<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Config\Repository;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\DateFactory;
use Hypervel\Tenancy\Database\Archive\TenantDomainTransformer;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\Resolution\DomainNormalizer;
use Hypervel\Tenancy\Resolution\NormalizedDomain;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;

use function array_intersect;
use function array_keys;

class TenantDomainTransformerTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert the domain projection declares its archive version.
     */
    public function testDeclaresProjectionVersion(): void
    {
        $this->assertSame(
            '2',
            $this->transformer(Double::for(DomainNormalizer::class)->strict())->version(),
        );
    }

    /**
     * Assert custom domains export every portable field and import demoted.
     */
    public function testCustomProjectionPreservesApplicationColumnsAndDemotesPrimary(): void
    {
        $domains = Double::for(DomainNormalizer::class)->strict();
        $domains->expects('normalize')
            ->times(2)
            ->with('Custom.Example.COM.')
            ->returns(new NormalizedDomain(
                hostname: 'custom.example.com',
                registrableDomain: 'example.com',
            ));
        $transformer = $this->transformer($domains);
        $exported = $transformer->export($this->customRow());

        $this->assertFalse($exported['is_primary']);
        $this->assertSame('enterprise', $exported['application_tier']);
        $this->assertSame(
            [],
            array_intersect(
                array_keys($exported),
                $transformer->destinationOwnedFields($exported),
            ),
        );

        $imported = $transformer->import($exported);

        $this->assertSame('custom.example.com', $imported['domain']);
        $this->assertSame('example.com', $imported['registrable_domain']);
        $this->assertNull($imported['platform_domain_key']);
        $this->assertNull($imported['subdomain']);
        $this->assertNull($imported['base_domain']);
        $this->assertFalse($imported['is_primary']);
        $this->assertSame(
            'domain:019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
            $imported['primary_slot'],
        );
        $this->assertMatchesRegularExpression(
            '/^[a-f0-9]{64}$/',
            $imported['verification_token'],
        );
        $this->assertFalse($imported['is_verified']);
        $this->assertFalse($imported['is_validated']);
        $this->assertNull($imported['activated_at']);
        $this->assertSame('0', $imported['verification_failures']);
        $this->assertSame('enterprise', $imported['application_tier']);
        $this->assertSame(
            '2026-07-24 10:00:00',
            $imported['created_at'],
        );
        $transformer->ensureDestinationStateIsValid($exported, $imported);
    }

    /**
     * Assert platform domains rebuild destination facts and preserve portable fields.
     */
    public function testPlatformProjectionRebuildsDestinationState(): void
    {
        CarbonImmutable::setTestNow('2026-07-24 12:00:00');

        $base = new NormalizedDomain(
            hostname: 'eu.example.com',
            registrableDomain: 'example.com',
        );
        $domains = Double::for(DomainNormalizer::class)->strict();
        $domains->expects('normalize')
            ->times(2)
            ->with('EU.Example.COM.')
            ->returns($base);
        $domains->expects('compose')
            ->times(2)
            ->with('Acme', Argument::same($base))
            ->returns(new NormalizedDomain(
                hostname: 'acme.eu.example.com',
                registrableDomain: 'example.com',
            ));
        $transformer = $this->transformer($domains);
        $exported = $transformer->export($this->platformRow());

        $this->assertSame([
            'id',
            'tenant_id',
            'platform_domain_key',
            'subdomain',
            'is_primary',
            'canonical_behavior',
            'disabled_at',
            'application_tier',
        ], array_keys($exported));
        $this->assertSame('enterprise', $exported['application_tier']);

        $imported = $transformer->import($exported);

        $this->assertSame('acme.eu.example.com', $imported['domain']);
        $this->assertSame('eu.example.com', $imported['base_domain']);
        $this->assertSame('example.com', $imported['registrable_domain']);
        $this->assertSame('app', $imported['type']);
        $this->assertSame('type:app', $imported['primary_slot']);
        $this->assertTrue($imported['is_primary']);
        $this->assertTrue($imported['is_verified']);
        $this->assertTrue($imported['is_validated']);
        $this->assertSame(
            '2026-07-24 12:00:00',
            $imported['activated_at'],
        );
        $this->assertSame($imported['created_at'], $imported['updated_at']);
        $this->assertSame('enterprise', $imported['application_tier']);
        $transformer->ensureDestinationStateIsValid($exported, $imported);
    }

    /**
     * Assert disabled platform domains remain unactivated.
     */
    public function testDisabledPlatformDomainRemainsUnactivated(): void
    {
        $base = new NormalizedDomain(
            hostname: 'eu.example.com',
            registrableDomain: 'example.com',
        );
        $domains = Double::for(DomainNormalizer::class)->strict();
        $domains->expects('normalize')->times(2)->returns($base);
        $domains->expects('compose')
            ->times(2)
            ->returns(new NormalizedDomain(
                hostname: 'acme.eu.example.com',
                registrableDomain: 'example.com',
            ));
        $transformer = $this->transformer($domains);
        $row = $this->platformRow();
        $row['disabled_at'] = '2026-07-23 10:00:00';

        $imported = $transformer->import(
            $transformer->export($row),
        );

        $this->assertSame(
            '2026-07-23 10:00:00',
            $imported['disabled_at'],
        );
        $this->assertNull($imported['activated_at']);
        $this->assertTrue($imported['is_verified']);
        $this->assertTrue($imported['is_validated']);
        $transformer->ensureDestinationStateIsValid(
            $transformer->export($row),
            $imported,
        );
    }

    /**
     * Assert malformed rebuilt custom-domain state is rejected.
     */
    public function testRejectsInvalidRebuiltCustomDomainState(): void
    {
        $domains = Double::for(DomainNormalizer::class)->strict();
        $domains->expects('normalize')
            ->times(2)
            ->returns(new NormalizedDomain(
                hostname: 'custom.example.com',
                registrableDomain: 'example.com',
            ));
        $transformer = $this->transformer($domains);
        $archiveRow = $transformer->export($this->customRow());
        $destinationRow = $transformer->import($archiveRow);
        $destinationRow['verification_token'] = 'invalid';

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'has invalid rebuilt verification_token state',
        );

        $transformer->ensureDestinationStateIsValid(
            $archiveRow,
            $destinationRow,
        );
    }

    /**
     * Assert incoherent rebuilt platform timestamps are rejected.
     */
    public function testRejectsInvalidRebuiltPlatformDomainState(): void
    {
        $base = new NormalizedDomain(
            hostname: 'eu.example.com',
            registrableDomain: 'example.com',
        );
        $domains = Double::for(DomainNormalizer::class)->strict();
        $domains->expects('normalize')->times(2)->returns($base);
        $domains->expects('compose')
            ->times(2)
            ->returns(new NormalizedDomain(
                hostname: 'acme.eu.example.com',
                registrableDomain: 'example.com',
            ));
        $transformer = $this->transformer($domains);
        $archiveRow = $transformer->export($this->platformRow());
        $destinationRow = $transformer->import($archiveRow);
        $destinationRow['updated_at'] = '2026-07-24 12:00:01';

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'has incoherent rebuilt timestamp state',
        );

        $transformer->ensureDestinationStateIsValid(
            $archiveRow,
            $destinationRow,
        );
    }

    /**
     * Return platform preflight facts without running import reconstruction.
     */
    public function testReturnsPlatformSurfaceFacts(): void
    {
        $base = new NormalizedDomain(
            hostname: 'eu.example.com',
            registrableDomain: 'example.com',
        );
        $domains = Double::for(DomainNormalizer::class)->strict();
        $domains->expects('normalize')->returns($base);
        $transformer = $this->transformer($domains);

        $this->assertNull($transformer->platformSurface(
            $transformer->export($this->customRow()),
        ));
        $this->assertSame([
            'key' => 'app',
            'role' => 'app',
            'primary' => true,
        ], $transformer->platformSurface(
            $transformer->export($this->platformRow()),
        ));
    }

    /**
     * Assert imported custom primacy must already use the portable projection.
     */
    public function testRejectsCustomArchiveThatClaimsPrimacy(): void
    {
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('must carry is_primary as false');

        $row = $this->customRow();
        $row['platform_domain_key'] = null;

        $this->transformer(Double::for(DomainNormalizer::class)->strict())
            ->import($row);
    }

    /**
     * Assert custom source rows cannot export the landlord role.
     */
    public function testRejectsLandlordRoleFromCustomExport(): void
    {
        $row = $this->customRow();
        $row['type'] = 'landlord';

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'cannot use the landlord role',
        );

        $this->transformer(Double::for(DomainNormalizer::class)->strict())
            ->export($row);
    }

    public function testImportRejectsAnUnknownAliasPolicy(): void
    {
        $row = $this->platformRow();
        $row['canonical_behavior'] = 'unknown';
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('unknown domain canonical_behavior');
        $this->transformer(Double::for(DomainNormalizer::class)->strict())->import($row);
    }

    /**
     * Assert custom archive rows cannot import the landlord role.
     */
    public function testRejectsLandlordRoleFromCustomImport(): void
    {
        $row = $this->customRow();
        $row['type'] = 'landlord';

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'cannot use the landlord role',
        );

        $this->transformer(Double::for(DomainNormalizer::class)->strict())
            ->import($row);
    }

    /**
     * Assert destination platform config cannot rebuild a landlord row.
     */
    public function testRejectsLandlordRoleFromPlatformConfiguration(): void
    {
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'cannot use the landlord role',
        );

        $transformer = $this->transformer(
            Double::for(DomainNormalizer::class)->strict(),
            'landlord',
        );
        $transformer->import($transformer->export(
            $this->platformRow(),
        ));
    }

    /**
     * Assert an unknown platform surface fails with destination remediation.
     */
    public function testRejectsUnknownPlatformDomainKey(): void
    {
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'Configure the matching tenancy.domains.platform_domains entry',
        );

        $row = $this->platformRow();
        $row['platform_domain_key'] = 'missing';

        $this->transformer(Double::for(DomainNormalizer::class)->strict())
            ->import($row);
    }

    /**
     * Create the transformer with representative destination configuration.
     */
    protected function transformer(
        DomainNormalizer $domains,
        string $platformRole = 'app',
    ): TenantDomainTransformer {
        $surfaces = Double::for(SurfaceMatcher::class)->strict();
        $surfaces->allows('isLandlordRegistrableDomain')->returns(false);

        return new TenantDomainTransformer(
            config: new Repository([
                'tenancy' => [
                    'roles' => [
                        $platformRole => [],
                    ],
                    'domains' => [
                        'platform_domains' => [
                            'app' => [
                                'base_domain' => 'EU.Example.COM.',
                                'role' => $platformRole,
                                'primary' => true,
                            ],
                        ],
                    ],
                ],
            ]),
            domains: $domains,
            dates: new DateFactory,
            surfaces: $surfaces,
        );
    }

    /**
     * Return a representative custom-domain row.
     *
     * @return array<string, mixed>
     */
    protected function customRow(): array
    {
        return [
            'id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
            'tenant_id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d8',
            'domain' => 'Custom.Example.COM.',
            'platform_domain_key' => null,
            'subdomain' => null,
            'base_domain' => null,
            'registrable_domain' => 'example.com',
            'type' => 'app',
            'is_primary' => true,
            'primary_slot' => 'type:app',
            'canonical_behavior' => 'serve',
            'verification_token' => 'source-token',
            'is_verified' => true,
            'verified_at' => '2026-07-20 10:00:00',
            'is_validated' => true,
            'validated_at' => '2026-07-20 10:00:00',
            'activated_at' => '2026-07-20 10:00:00',
            'verification_checked_at' => '2026-07-23 10:00:00',
            'verification_outcome' => 'verified',
            'validation_outcome' => 'valid',
            'verification_failures' => 2,
            'disabled_at' => null,
            'created_at' => '2026-07-24 10:00:00',
            'updated_at' => '2026-07-24 10:00:00',
            'application_tier' => 'enterprise',
        ];
    }

    /**
     * Return a representative platform-domain row.
     *
     * @return array<string, mixed>
     */
    protected function platformRow(): array
    {
        $row = $this->customRow();
        $row['platform_domain_key'] = 'app';
        $row['subdomain'] = 'Acme';
        $row['base_domain'] = 'source.example.test';

        return $row;
    }
}
