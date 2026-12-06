<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser\Resources;

use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\DomainParser\Resources\DomainResource;
use Hypervel\DomainParser\Resources\DomainResources;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use Pdp\Rules;
use Pdp\TopLevelDomains;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use UnexpectedValueException;

use function dirname;
use function str_contains;
use function str_replace;

class DomainResourcesTest extends TestCase
{
    use VerifiesDoubles;

    protected string $bundledDirectory;

    protected ExceptionHandler $exceptions;

    protected Filesystem $files;

    protected string $storageDirectory;

    protected string $temporaryDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new Filesystem;
        $this->exceptions = Double::for(ExceptionHandler::class)->strict();
        $this->temporaryDirectory = ParallelTesting::tempDir(
            'DomainResourcesTest',
        );
        $this->bundledDirectory = $this->temporaryDirectory . '/bundled';
        $this->storageDirectory = $this->temporaryDirectory . '/storage';

        $this->files->deleteDirectory($this->temporaryDirectory);
        $this->files->ensureDirectoryExists($this->bundledDirectory);
        $this->writeBundled(
            DomainResource::PublicSuffixList,
            $this->fixture('public_suffix_list.dat'),
        );
        $this->writeBundled(
            DomainResource::TopLevelDomainList,
            $this->fixture('tlds-alpha-by-domain.txt'),
        );
    }

    protected function tearDown(): void
    {
        $this->files->deleteDirectory($this->temporaryDirectory);

        parent::tearDown();
    }

    /**
     * Assert both bundled resources load without downloaded files.
     */
    public function testBundledResourcesLoadFirst(): void
    {
        $resources = $this->resources();

        $this->assertInstanceOf(Rules::class, $resources->publicSuffixList());
        $this->assertInstanceOf(
            TopLevelDomains::class,
            $resources->topLevelDomainList(),
        );
        $this->assertSame(
            '2026072200',
            $resources->topLevelDomainList()->version(),
        );
    }

    /**
     * Assert newer downloaded data takes priority.
     */
    public function testNewerDownloadedResourceTakesPriority(): void
    {
        $this->writeStorage(
            DomainResource::PublicSuffixList,
            $this->psl('2026-07-23_12-00-00_UTC', "net\n"),
        );

        $rules = $this->resources()->publicSuffixList();

        $this->assertTrue($rules->resolve('example.net')->suffix()->isKnown());
    }

    public function testCanceledReadLeavesTheDownloadedFileEligibleForTheNextLoad(): void
    {
        $resource = DomainResource::PublicSuffixList;
        $contents = $this->psl('2026-07-23_12-00-00_UTC', "net\n");
        $this->writeStorage($resource, $contents);
        $failure = new RuntimeException('Read interrupted.', previous: new CanceledException);
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('get')->with($this->bundledPath($resource))->returns($this->fixture($resource->filename()));
        $attempts = 0;
        $files->expects('get')->with($this->storagePath($resource))->times(2)
            ->resolves(static function () use (&$attempts, $failure, $contents): string {
                if (++$attempts === 1) {
                    throw $failure;
                }

                return $contents;
            });

        $resources = new DomainResources($files, $this->exceptions, $this->bundledDirectory, $this->storageDirectory, 0);

        try {
            $resources->publicSuffixList();
            $this->fail('Expected the canceled read to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception, $exception->getMessage());
        }

        $this->assertTrue($resources->publicSuffixList()->resolve('example.net')->suffix()->isKnown());
    }

    /**
     * Assert equal downloaded data does not override the bundle.
     */
    public function testEqualDownloadedVersionUsesBundle(): void
    {
        $this->writeStorage(
            DomainResource::PublicSuffixList,
            $this->psl('2026-07-22_12-00-00_UTC', "net\n"),
        );

        $rules = $this->resources()->publicSuffixList();

        $this->assertFalse($rules->resolve('example.net')->suffix()->isKnown());
    }

    /**
     * Assert older downloaded data does not override the bundle.
     */
    public function testOlderDownloadedVersionUsesBundle(): void
    {
        $this->writeStorage(
            DomainResource::PublicSuffixList,
            $this->psl('2026-07-21_12-00-00_UTC', "net\n"),
        );

        $rules = $this->resources()->publicSuffixList();

        $this->assertFalse($rules->resolve('example.net')->suffix()->isKnown());
    }

    /**
     * Assert a newer bundle takes over after a deployment.
     */
    public function testBundleBecomingNewerReplacesDownloadedData(): void
    {
        $this->writeStorage(
            DomainResource::PublicSuffixList,
            $this->psl('2026-07-23_12-00-00_UTC'),
        );
        $resources = $this->resources();
        $downloaded = $resources->publicSuffixList();

        $this->writeBundled(
            DomainResource::PublicSuffixList,
            $this->psl('2026-07-24_12-00-00_UTC', "net\n"),
        );
        $bundled = $resources->publicSuffixList();

        $this->assertNotSame($downloaded, $bundled);
        $this->assertTrue($bundled->resolve('example.net')->suffix()->isKnown());
    }

    /**
     * Assert deleting downloaded data returns the loader to the bundle.
     */
    public function testDownloadedFileDeletionReturnsToBundle(): void
    {
        $this->writeStorage(
            DomainResource::PublicSuffixList,
            $this->psl('2026-07-23_12-00-00_UTC', "net\n"),
        );
        $resources = $this->resources();
        $downloaded = $resources->publicSuffixList();

        $this->files->delete(
            $this->storagePath(DomainResource::PublicSuffixList),
        );
        $bundled = $resources->publicSuffixList();

        $this->assertNotSame($downloaded, $bundled);
        $this->assertFalse($bundled->resolve('example.net')->suffix()->isKnown());
    }

    /**
     * Assert an invalid downloaded header is reported and falls back.
     */
    public function testInvalidDownloadedHeaderFallsBackToBundle(): void
    {
        $this->expectDownloadFailure();

        $this->writeStorage(
            DomainResource::PublicSuffixList,
            "// no version\n",
        );

        $rules = $this->resources()->publicSuffixList();

        $this->assertTrue($rules->resolve('example.com')->suffix()->isKnown());
    }

    /**
     * Assert an invalid downloaded body is reported and falls back.
     */
    public function testInvalidDownloadedBodyFallsBackToBundle(): void
    {
        $this->expectDownloadFailure();

        $this->writeStorage(
            DomainResource::PublicSuffixList,
            str_replace(
                "\ncom\n",
                "\n\xFF\n",
                $this->psl('2026-07-23_12-00-00_UTC'),
            ),
        );

        $rules = $this->resources()->publicSuffixList();

        $this->assertTrue($rules->resolve('example.com')->suffix()->isKnown());
    }

    /**
     * Assert invalid replacement data retains a newer last-known-good object.
     */
    public function testInvalidReplacementRetainsLastKnownGoodDownload(): void
    {
        $this->expectDownloadFailure();

        $this->writeStorage(
            DomainResource::PublicSuffixList,
            $this->psl('2026-07-23_12-00-00_UTC', "net\n"),
        );
        $resources = $this->resources();
        $knownGood = $resources->publicSuffixList();

        $this->writeStorage(
            DomainResource::PublicSuffixList,
            "// VERSION: 2026-07-24_12-00-00_UTC\n",
        );
        $retained = $resources->publicSuffixList();

        $this->assertSame($knownGood, $retained);
        $this->assertTrue($retained->resolve('example.net')->suffix()->isKnown());
    }

    /**
     * Assert a later valid identity replaces rejected downloaded data.
     */
    public function testLaterValidDownloadReplacesRejectedIdentity(): void
    {
        $this->expectDownloadFailure();

        $this->writeStorage(
            DomainResource::PublicSuffixList,
            "// VERSION: 2026-07-23_12-00-00_UTC\n",
        );
        $resources = $this->resources();
        $bundled = $resources->publicSuffixList();

        $this->writeStorage(
            DomainResource::PublicSuffixList,
            $this->psl('2026-07-24_12-00-00_UTC', "net\n"),
        );
        $downloaded = $resources->publicSuffixList();

        $this->assertNotSame($bundled, $downloaded);
        $this->assertTrue(
            $downloaded->resolve('example.net')->suffix()->isKnown(),
        );
    }

    /**
     * Assert one rejected identity is parsed and reported only once.
     */
    public function testRejectedIdentityIsReportedOnlyOnce(): void
    {
        $this->expectDownloadFailure();

        $this->writeStorage(
            DomainResource::PublicSuffixList,
            "// VERSION: 2026-07-23_12-00-00_UTC\n",
        );
        $resources = $this->resources();

        $resources->publicSuffixList();
        $resources->publicSuffixList();
    }

    /**
     * Assert a changed rejected identity is reported again.
     */
    public function testChangedRejectedIdentityIsReportedAgain(): void
    {
        $this->expectDownloadFailure(2);

        $this->writeStorage(
            DomainResource::PublicSuffixList,
            "// VERSION: 2026-07-23_12-00-00_UTC\n",
        );
        $resources = $this->resources();
        $resources->publicSuffixList();

        $this->writeStorage(
            DomainResource::PublicSuffixList,
            "// VERSION: 2026-07-24_12-00-00_UTC\n",
        );
        $resources->publicSuffixList();
    }

    /**
     * Assert an invalid selected bundle fails loudly.
     */
    public function testInvalidSelectedBundleFailsLoudly(): void
    {
        $this->writeBundled(
            DomainResource::PublicSuffixList,
            "// VERSION: 2026-07-22_12-00-00_UTC\n",
        );

        $this->expectException(UnexpectedValueException::class);

        $this->resources()->publicSuffixList();
    }

    /**
     * Assert a missing bundle fails loudly.
     */
    public function testMissingBundleFailsLoudly(): void
    {
        $this->files->delete(
            $this->bundledPath(DomainResource::PublicSuffixList),
        );

        $this->expectException(FileNotFoundException::class);

        $this->resources()->publicSuffixList();
    }

    /**
     * Assert a readable bundle with unavailable metadata fails clearly.
     */
    public function testUnreadableBundleMetadataFailsLoudly(): void
    {
        $resources = new DomainResourcesWithUnavailableMetadata(
            files: $this->files,
            exceptions: $this->exceptions,
            bundledDirectory: $this->bundledDirectory,
            storageDirectory: $this->storageDirectory,
            reloadCheckSeconds: 0,
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Unable to stat the bundled Public Suffix List',
        );

        $resources->publicSuffixList();
    }

    /**
     * Assert a zero interval observes replacement without sleeping.
     */
    public function testZeroIntervalObservesChangedFileImmediately(): void
    {
        $resources = $this->resources();
        $first = $resources->publicSuffixList();

        $this->writeBundled(
            DomainResource::PublicSuffixList,
            $this->psl('2026-07-23_12-00-00_UTC', "net\n"),
        );
        $second = $resources->publicSuffixList();

        $this->assertNotSame($first, $second);
        $this->assertTrue($second->resolve('example.net')->suffix()->isKnown());
    }

    /**
     * Assert a positive interval returns its active object until due.
     */
    public function testPositiveIntervalReturnsActiveObjectWithoutReloading(): void
    {
        $resources = $this->resources(reloadCheckSeconds: 300);
        $first = $resources->publicSuffixList();

        $this->writeBundled(
            DomainResource::PublicSuffixList,
            $this->psl('2026-07-23_12-00-00_UTC', "net\n"),
        );
        $second = $resources->publicSuffixList();

        $this->assertSame($first, $second);
        $this->assertFalse($second->resolve('example.net')->suffix()->isKnown());
    }

    /**
     * Assert loaders with identical paths reuse one parsed object.
     */
    public function testIdenticalLoadersReuseProcessStaticObject(): void
    {
        $first = $this->resources()->publicSuffixList();
        $second = $this->resources()->publicSuffixList();

        $this->assertSame($first, $second);
    }

    /**
     * Assert an identity change replaces the parsed object.
     */
    public function testIdentityChangeReplacesProcessStaticObject(): void
    {
        $resources = $this->resources();
        $first = $resources->publicSuffixList();

        $this->writeBundled(
            DomainResource::PublicSuffixList,
            $this->psl('2026-07-23_12-00-00_UTC'),
        );
        $second = $resources->publicSuffixList();
        $third = $this->resources()->publicSuffixList();

        $this->assertNotSame($first, $second);
        $this->assertSame($second, $third);
    }

    /**
     * Assert PSL replacement does not replace the active IANA object.
     */
    public function testResourceSlotsRemainIndependent(): void
    {
        $resources = $this->resources();
        $rules = $resources->publicSuffixList();
        $domains = $resources->topLevelDomainList();

        $this->writeBundled(
            DomainResource::PublicSuffixList,
            $this->psl('2026-07-23_12-00-00_UTC', "net\n"),
        );

        $this->assertNotSame($rules, $resources->publicSuffixList());
        $this->assertSame($domains, $resources->topLevelDomainList());
    }

    /**
     * Assert flushing reuse slots makes a fresh owner parse new objects.
     */
    public function testFlushStateForcesFreshOwnerToParseNewObjects(): void
    {
        $rules = $this->resources()->publicSuffixList();

        DomainResources::flushState();

        $this->assertNotSame($rules, $this->resources()->publicSuffixList());
    }

    /**
     * Assert differently configured loaders keep independent active objects.
     */
    public function testDifferentlyConfiguredLoadersRemainIndependent(): void
    {
        $alternate = $this->temporaryDirectory . '/alternate';
        $this->files->ensureDirectoryExists($alternate);
        $this->files->replace(
            $alternate . '/' . DomainResource::PublicSuffixList->filename(),
            $this->psl('2026-07-23_12-00-00_UTC', "net\n"),
        );
        $this->files->replace(
            $alternate . '/' . DomainResource::TopLevelDomainList->filename(),
            $this->fixture('tlds-alpha-by-domain.txt'),
        );
        $firstLoader = $this->resources(reloadCheckSeconds: 300);
        $secondLoader = $this->resources(
            bundledDirectory: $alternate,
            reloadCheckSeconds: 300,
        );
        $first = $firstLoader->publicSuffixList();
        $second = $secondLoader->publicSuffixList();

        $this->assertNotSame($first, $second);
        $this->assertFalse($first->resolve('example.net')->suffix()->isKnown());
        $this->assertTrue($second->resolve('example.net')->suffix()->isKnown());
        $this->assertSame($first, $firstLoader->publicSuffixList());
        $this->assertSame($second, $secondLoader->publicSuffixList());
    }

    /**
     * Assert a negative reload interval is rejected.
     */
    public function testNegativeReloadIntervalIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->resources(reloadCheckSeconds: -1);
    }

    /**
     * Create a resource loader.
     */
    protected function resources(
        ?string $bundledDirectory = null,
        int $reloadCheckSeconds = 0,
    ): DomainResources {
        return new DomainResources(
            files: $this->files,
            exceptions: $this->exceptions,
            bundledDirectory: $bundledDirectory ?? $this->bundledDirectory,
            storageDirectory: $this->storageDirectory,
            reloadCheckSeconds: $reloadCheckSeconds,
        );
    }

    /**
     * Expect the downloaded-resource failure to be reported with its cause.
     */
    protected function expectDownloadFailure(int $times = 1): void
    {
        $this->exceptions->expects('report')->times($times)->with(Argument::satisfies(
            static fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), 'Unable to load the downloaded Public Suffix List')
                && $exception->getPrevious() !== null,
        ));
    }

    /**
     * Write one bundled resource.
     */
    protected function writeBundled(
        DomainResource $resource,
        string $contents,
    ): void {
        $this->files->replace($this->bundledPath($resource), $contents);
    }

    /**
     * Write one downloaded resource.
     */
    protected function writeStorage(
        DomainResource $resource,
        string $contents,
    ): void {
        $this->files->ensureDirectoryExists($this->storageDirectory);
        $this->files->replace($this->storagePath($resource), $contents);
    }

    /**
     * Get one bundled resource path.
     */
    protected function bundledPath(DomainResource $resource): string
    {
        return $this->bundledDirectory . '/' . $resource->filename();
    }

    /**
     * Get one downloaded resource path.
     */
    protected function storagePath(DomainResource $resource): string
    {
        return $this->storageDirectory . '/' . $resource->filename();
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

    /**
     * Build a PSL fixture.
     */
    protected function psl(string $version, string $extraIcann = ''): string
    {
        $contents = str_replace(
            '2026-07-22_12-00-00_UTC',
            $version,
            $this->fixture('public_suffix_list.dat'),
        );

        return str_replace(
            '// ===END ICANN DOMAINS===',
            $extraIcann . '// ===END ICANN DOMAINS===',
            $contents,
        );
    }
}

class DomainResourcesWithUnavailableMetadata extends DomainResources
{
    /**
     * Simulate a filesystem that can read a file but cannot stat it.
     */
    protected function fileIdentity(string $path): ?string
    {
        return null;
    }
}
