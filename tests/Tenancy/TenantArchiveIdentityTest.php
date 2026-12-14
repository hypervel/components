<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Tenancy\Database\Archive\TenantArchiveGroup;
use Hypervel\Tenancy\Database\Archive\TenantArchiveIdentity;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tests\TestCase;

use function str_repeat;

class TenantArchiveIdentityTest extends TestCase
{
    /**
     * Assert archive identity binds every source representation fact.
     */
    public function testArchiveIdentityBindsSourceFacts(): void
    {
        $tenant = '019bf898-dadc-7d18-a295-fdddbcb1e6a6';
        $schema = str_repeat('a', 32);
        $identity = TenantArchiveIdentity::archive(
            $tenant,
            $schema,
            'pgsql',
        );

        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $identity);
        $this->assertSame(
            $identity,
            TenantArchiveIdentity::archive($tenant, $schema, 'pgsql'),
        );
        $this->assertNotSame(
            $identity,
            TenantArchiveIdentity::archive(
                '019bf898-dadc-7d18-a295-fdddbcb1e6a7',
                $schema,
                'pgsql',
            ),
        );
        $this->assertNotSame(
            $identity,
            TenantArchiveIdentity::archive(
                $tenant,
                str_repeat('b', 32),
                'pgsql',
            ),
        );
        $this->assertNotSame(
            $identity,
            TenantArchiveIdentity::archive($tenant, $schema, 'sqlite'),
        );
    }

    /**
     * Assert one transformer version changes only its own group identity.
     */
    public function testGroupIdentityBindsProjectionLocally(): void
    {
        $archive = TenantArchiveIdentity::archive(
            '019bf898-dadc-7d18-a295-fdddbcb1e6a6',
            str_repeat('a', 32),
            'pgsql',
        );
        $tenantsV1 = TenantArchiveIdentity::group(
            $archive,
            TenantArchiveGroup::table('tenants'),
            'App\TenantsTransformer',
            '1',
        );
        $domains = TenantArchiveIdentity::group(
            $archive,
            TenantArchiveGroup::table('tenant_domains'),
            'App\DomainsTransformer',
            '1',
        );

        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $tenantsV1);
        $this->assertNotSame(
            $tenantsV1,
            TenantArchiveIdentity::group(
                $archive,
                TenantArchiveGroup::table('tenants'),
                'App\TenantsTransformer',
                '2',
            ),
        );
        $this->assertSame(
            $domains,
            TenantArchiveIdentity::group(
                $archive,
                TenantArchiveGroup::table('tenant_domains'),
                'App\DomainsTransformer',
                '1',
            ),
        );
    }

    /**
     * Assert no-transformer groups have one canonical descriptor.
     */
    public function testDerivesNoTransformerGroupIdentity(): void
    {
        $archive = TenantArchiveIdentity::archive(
            '019bf898-dadc-7d18-a295-fdddbcb1e6a6',
            str_repeat('a', 32),
            'pgsql',
        );
        $group = TenantArchiveGroup::globalReference(
            'orders',
            ['currency_id'],
            'currencies',
            ['id'],
        );

        $this->assertSame(
            TenantArchiveIdentity::group(
                $archive,
                $group,
                null,
                null,
            ),
            TenantArchiveIdentity::group(
                $archive,
                $group,
                null,
                null,
            ),
        );
    }

    /**
     * Assert partial projection descriptors are rejected.
     */
    public function testRejectsPartialProjectionDescriptor(): void
    {
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('projection descriptor');

        TenantArchiveIdentity::group(
            str_repeat('a', 32),
            TenantArchiveGroup::table('tenants'),
            'App\TenantsTransformer',
            null,
        );
    }

    /**
     * Assert archive identities reject non-canonical schema checksums.
     */
    public function testRejectsSchemaChecksumWithTrailingNewline(): void
    {
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('identity facts are invalid');

        TenantArchiveIdentity::archive(
            '019bf898-dadc-7d18-a295-fdddbcb1e6a6',
            str_repeat('a', 32) . "\n",
            'pgsql',
        );
    }

    /**
     * Assert group identities reject non-canonical archive checksums.
     */
    public function testRejectsArchiveChecksumWithTrailingNewline(): void
    {
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('projection descriptor');

        TenantArchiveIdentity::group(
            str_repeat('a', 32) . "\n",
            TenantArchiveGroup::table('tenants'),
            null,
            null,
        );
    }
}
