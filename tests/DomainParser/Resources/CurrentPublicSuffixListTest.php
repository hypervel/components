<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser\Resources;

use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\DomainParser\Resources\CurrentPublicSuffixList;
use Hypervel\DomainParser\Resources\DomainResource;
use Hypervel\DomainParser\Resources\DomainResources;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Pdp\Rules;

class CurrentPublicSuffixListTest extends TestCase
{
    use VerifiesDoubles;

    protected function tearDown(): void
    {
        DomainResources::flushState();

        parent::tearDown();
    }

    /**
     * Assert every Public Suffix List method forwards to the current rules.
     */
    public function testMethodsForwardToCurrentRules(): void
    {
        $rules = Rules::fromString($this->fixture('public_suffix_list.dat'));
        $resources = Double::for(DomainResources::class)->strict();
        $resources->expects('publicSuffixList')
            ->times(4)
            ->returns($rules);
        $current = new CurrentPublicSuffixList($resources);

        $this->assertSame(
            'www.example.com',
            $current->resolve('www.example.com')->toString(),
        );
        $this->assertSame(
            'www.example.com',
            $current->getCookieDomain('www.example.com')->toString(),
        );
        $this->assertTrue(
            $current->getICANNDomain('www.example.com')->suffix()->isICANN(),
        );
        $this->assertTrue(
            $current
                ->getPrivateDomain('www.blogspot.com')
                ->suffix()
                ->isPrivate(),
        );
    }

    /**
     * Assert one delegator observes a replaced rules file.
     */
    public function testDelegatorObservesCurrentResourceAfterReplacement(): void
    {
        $files = new Filesystem;
        $temporaryDirectory = ParallelTesting::tempDir(
            'CurrentPublicSuffixListTest',
        );
        $bundledDirectory = $temporaryDirectory . '/bundled';
        $storageDirectory = $temporaryDirectory . '/storage';

        try {
            $files->ensureDirectoryExists($bundledDirectory);
            $path = $bundledDirectory . '/'
                . DomainResource::PublicSuffixList->filename();
            $files->replace($path, $this->fixture('public_suffix_list.dat'));
            $files->replace(
                $bundledDirectory . '/'
                . DomainResource::TopLevelDomainList->filename(),
                $this->fixture('tlds-alpha-by-domain.txt'),
            );
            $resources = new DomainResources(
                files: $files,
                exceptions: Double::for(ExceptionHandler::class)->strict(),
                bundledDirectory: $bundledDirectory,
                storageDirectory: $storageDirectory,
                reloadCheckSeconds: 0,
            );
            $current = new CurrentPublicSuffixList($resources);

            $this->assertFalse(
                $current->resolve('example.net')->suffix()->isKnown(),
            );

            $files->replace(
                $path,
                str_replace(
                    [
                        '2026-07-22_12-00-00_UTC',
                        '// ===END ICANN DOMAINS===',
                    ],
                    [
                        '2026-07-23_12-00-00_UTC',
                        "net\n// ===END ICANN DOMAINS===",
                    ],
                    $this->fixture('public_suffix_list.dat'),
                ),
            );

            $this->assertTrue(
                $current->resolve('example.net')->suffix()->isKnown(),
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
