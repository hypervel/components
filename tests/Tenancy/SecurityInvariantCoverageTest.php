<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use FilesystemIterator;
use Hypervel\Tests\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use function array_filter;
use function array_values;
use function implode;
use function str_contains;

class SecurityInvariantCoverageTest extends TestCase
{
    private const array EXPECTED_INVARIANTS = [
        'scope-context-required',
        'bypass-not-inherited',
        'write-ownership',
        'domain-serving-eligibility',
        'session-tenant-binding',
        'trusted-request-host',
        'configuration-preflight',
        'domain-row-uniqueness',
        'landlord-surface-isolation',
        'channel-authorization',
        'table-ownership-classification',
        'queue-tenant-restore',
        'header-trust-required',
        'url-origin-policy',
        'limit-and-lease-partitioning',
        'access-grant-source',
        'access-check-fail-closed',
        'cors-origin-policy',
        'canonical-binding-spelling',
        'search-tenant-filter',
        'token-tenant-binding',
        'permission-row-partition',
        'grpc-metadata-tenancy',
        'handoff-token-discipline',
        'nested-set-tree-partition',
        'validation-tenant-scoping',
    ];

    /**
     * Assert every landed security invariant retains authoritative coverage.
     */
    public function testEveryExpectedInvariantHasAuthoritativeCoverage(): void
    {
        $sources = [];

        foreach ([
            __DIR__,
            __DIR__ . '/../Grpc',
            __DIR__ . '/../Head',
            __DIR__ . '/../Horizon',
            __DIR__ . '/../Integration/Grpc',
            __DIR__ . '/../Integration/Passport',
            __DIR__ . '/../Integration/Scout',
            __DIR__ . '/../Integration/Tenancy',
            __DIR__ . '/../Jwt',
            __DIR__ . '/../NestedSet',
            __DIR__ . '/../Oidc',
            __DIR__ . '/../OpenTelemetry',
            __DIR__ . '/../Passport',
            __DIR__ . '/../Pennant',
            __DIR__ . '/../Permission',
            __DIR__ . '/../Saloon',
            __DIR__ . '/../Sanctum',
            __DIR__ . '/../Scout',
            __DIR__ . '/../Sentry',
            __DIR__ . '/../Telescope',
        ] as $directory) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $directory,
                    FilesystemIterator::SKIP_DOTS,
                ),
            );

            foreach ($files as $file) {
                if (
                    ! $file->isFile()
                    || $file->getExtension() !== 'php'
                    || $file->getPathname() === __FILE__
                ) {
                    continue;
                }

                $sources[] = file_get_contents($file->getPathname());
            }
        }

        $source = implode("\n", $sources);
        $missing = array_values(array_filter(
            self::EXPECTED_INVARIANTS,
            static fn (string $slug): bool => ! str_contains(
                $source,
                "#[Group('tenancy-security-invariant-{$slug}')]",
            ),
        ));

        $this->assertSame(
            [],
            $missing,
            'Missing authoritative security invariant coverage: '
            . implode(', ', $missing),
        );
    }
}
