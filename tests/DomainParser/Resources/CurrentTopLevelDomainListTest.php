<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser\Resources;

use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\DomainParser\Resources\CurrentTopLevelDomainList;
use Hypervel\DomainParser\Resources\DomainResource;
use Hypervel\DomainParser\Resources\DomainResources;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Pdp\TopLevelDomains;

use function dirname;
use function iterator_to_array;
use function str_replace;

class CurrentTopLevelDomainListTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert every IANA-list method forwards to the current data.
     */
    public function testMethodsForwardToCurrentList(): void
    {
        $domains = TopLevelDomains::fromString(
            $this->fixture('tlds-alpha-by-domain.txt'),
        );
        $resources = Double::for(DomainResources::class)->strict();
        $resources->expects('topLevelDomainList')
            ->times(7)
            ->returns($domains);
        $current = new CurrentTopLevelDomainList($resources);

        $this->assertSame(
            'example.com',
            $current->resolve('example.com')->toString(),
        );
        $this->assertSame($domains->version(), $current->version());
        $this->assertSame($domains->lastUpdated(), $current->lastUpdated());
        $this->assertSame($domains->count(), $current->count());
        $this->assertFalse($current->isEmpty());
        $this->assertSame(
            iterator_to_array($domains),
            iterator_to_array($current),
        );
        $this->assertTrue(
            $current->getIANADomain('example.com')->suffix()->isIANA(),
        );
    }

    /**
     * Assert one delegator observes a replaced IANA-list file.
     */
    public function testDelegatorObservesCurrentResourceAfterReplacement(): void
    {
        $files = new Filesystem;
        $temporaryDirectory = ParallelTesting::tempDir(
            'CurrentTopLevelDomainListTest',
        );
        $bundledDirectory = $temporaryDirectory . '/bundled';
        $storageDirectory = $temporaryDirectory . '/storage';

        $files->deleteDirectory($temporaryDirectory);

        try {
            $files->ensureDirectoryExists($bundledDirectory);
            $files->replace(
                $bundledDirectory . '/'
                . DomainResource::PublicSuffixList->filename(),
                $this->fixture('public_suffix_list.dat'),
            );
            $path = $bundledDirectory . '/'
                . DomainResource::TopLevelDomainList->filename();
            $files->replace(
                $path,
                $this->fixture('tlds-alpha-by-domain.txt'),
            );
            $resources = new DomainResources(
                files: $files,
                exceptions: Double::for(ExceptionHandler::class)->strict(),
                bundledDirectory: $bundledDirectory,
                storageDirectory: $storageDirectory,
                reloadCheckSeconds: 0,
            );
            $current = new CurrentTopLevelDomainList($resources);

            $this->assertFalse(
                $current->resolve('example.net')->suffix()->isIANA(),
            );

            $files->replace(
                $path,
                str_replace(
                    [
                        '2026072200',
                        "XN--P1AI\n",
                    ],
                    [
                        '2026072300',
                        "XN--P1AI\nNET\n",
                    ],
                    $this->fixture('tlds-alpha-by-domain.txt'),
                ),
            );

            $this->assertTrue(
                $current->resolve('example.net')->suffix()->isIANA(),
            );
        } finally {
            $files->deleteDirectory($temporaryDirectory);
        }
    }

    /**
     * Read a domain-resource fixture.
     */
    protected function fixture(string $filename): string
    {
        return (string) file_get_contents(
            dirname(__DIR__) . '/Fixtures/' . $filename,
        );
    }
}
