<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Tenancy\Database\Archive\TenantArchiveGroup;
use Hypervel\Tenancy\Database\Archive\TenantArchiveTailFinder;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

use function count;
use function preg_match;
use function str_contains;

class TenantArchiveTailFinderTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert tail discovery uses logarithmic direct existence probes.
     */
    public function testFindsTailWithLogarithmicDirectProbes(): void
    {
        $probes = [];
        $disk = Double::for(Filesystem::class)->strict();
        $disk->allows('exists')
            ->resolves(
                static function (string $path) use (&$probes): bool {
                    preg_match('/([0-9]{19})\.ndjson$/', $path, $matches);
                    $sequence = (int) $matches[1];
                    $probes[] = $sequence;

                    return $sequence <= 37;
                },
            );

        $tail = (new TenantArchiveTailFinder)->find(
            $disk,
            'archive',
            TenantArchiveGroup::table('tenants'),
        );

        $this->assertSame(37, $tail);
        $this->assertLessThanOrEqual(13, count($probes));
        $this->assertContains(1, $probes);
        $this->assertContains(32, $probes);
        $this->assertContains(64, $probes);
    }

    /**
     * Assert an empty group needs one direct probe.
     */
    public function testFindsEmptyGroup(): void
    {
        $disk = Double::for(Filesystem::class)->strict();
        $disk->expects('exists')
            ->with(
                'archive/tables/t-tenants/0000000000000000001.ndjson',
            )
            ->returns(false);

        $this->assertSame(
            0,
            (new TenantArchiveTailFinder)->find(
                $disk,
                'archive',
                TenantArchiveGroup::table('tenants'),
            ),
        );
    }

    /**
     * Assert tail probing never enumerates a prefix.
     */
    public function testUsesOnlyFilesystemExistenceChecks(): void
    {
        $disk = Double::for(Filesystem::class)->strict();
        $disk->allows('exists')
            ->resolves(
                static fn (string $path): bool => str_contains(
                    $path,
                    '0000000000000000001.ndjson',
                ),
            );

        $this->assertSame(
            1,
            (new TenantArchiveTailFinder)->find(
                $disk,
                'archive',
                TenantArchiveGroup::table('tenants'),
            ),
        );
    }
}
