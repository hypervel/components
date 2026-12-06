<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Tenancy\Database\Archive\TenantArchiveGroup;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObject;
use Hypervel\Tests\TestCase;

class TenantArchiveGroupTest extends TestCase
{
    /**
     * Derive readable groups from complete archive declaration facts.
     */
    public function testItDerivesCanonicalArchiveGroups(): void
    {
        $this->assertSame(
            'tables/t-orders',
            TenantArchiveGroup::table('orders'),
        );
        $this->assertSame(
            'global-references/from-orders/columns-currency_id+region_id/to-currencies/columns-id+region_id',
            TenantArchiveGroup::globalReference(
                'orders',
                ['currency_id', 'region_id'],
                'currencies',
                ['id', 'region_id'],
            ),
        );
        $this->assertSame(
            'global-morphs/t-tenant_access_grants/m-subject/a-user',
            TenantArchiveGroup::globalMorph(
                'tenant_access_grants',
                'subject',
                'user',
            ),
        );
    }

    /**
     * Encode legal path-like identifiers without changing group structure.
     */
    public function testItEncodesPathLikeIdentifiers(): void
    {
        $table = TenantArchiveGroup::table('../orders/items');
        $reference = TenantArchiveGroup::globalReference(
            'orders/items',
            ['currency+region', '..'],
            'catalog\currencies',
            ['id', '%2B'],
        );
        $morph = TenantArchiveGroup::globalMorph(
            'audit/events',
            '..',
            'App\Models\User',
        );

        $this->assertSame(
            'tables/t-..%2Forders%2Fitems',
            $table,
        );
        $this->assertSame(
            'global-references/from-orders%2Fitems/columns-currency%2Bregion+../to-catalog%5Ccurrencies/columns-id+%252B',
            $reference,
        );
        $this->assertSame(
            'global-morphs/t-audit%2Fevents/m-../a-App%5CModels%5CUser',
            $morph,
        );

        TenantArchiveObject::ensureGroupIsValid($table);
        TenantArchiveObject::ensureGroupIsValid($reference);
        TenantArchiveObject::ensureGroupIsValid($morph);
    }

    /**
     * Keep every supported declaration identity distinct.
     */
    public function testItDoesNotCollapseDistinctDeclarationFacts(): void
    {
        $reference = TenantArchiveGroup::globalReference(
            'orders',
            ['currency_id'],
            'currencies',
            ['id'],
        );

        $this->assertNotSame(
            $reference,
            TenantArchiveGroup::globalReference(
                'orders',
                ['currency_id'],
                'archived_currencies',
                ['id'],
            ),
        );
        $this->assertNotSame(
            TenantArchiveGroup::globalReference(
                'orders',
                ['currency+region'],
                'currencies',
                ['id'],
            ),
            TenantArchiveGroup::globalReference(
                'orders',
                ['currency', 'region'],
                'currencies',
                ['id'],
            ),
        );
    }
}
