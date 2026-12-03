<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser\Actions;

use Hypervel\DomainParser\Actions\ResourceUpdateResult;
use Hypervel\DomainParser\Actions\UpdateDomainResources;
use Hypervel\DomainParser\Resources\DomainResource;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Http\Client\Factory;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use RuntimeException;

class UpdateDomainResourcesTest extends TestCase
{
    use VerifiesDoubles;

    protected Filesystem $files;

    protected Factory $http;

    protected string $targetDirectory;

    protected string $temporaryDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new Filesystem;
        $this->http = new Factory;
        $this->http->preventStrayRequests();
        $this->temporaryDirectory = ParallelTesting::tempDir(
            'UpdateDomainResourcesTest',
        );
        $this->targetDirectory = $this->temporaryDirectory . '/resources';

        $this->files->ensureDirectoryExists($this->temporaryDirectory);
    }

    protected function tearDown(): void
    {
        $this->files->deleteDirectory($this->temporaryDirectory);

        parent::tearDown();
    }

    /**
     * Assert missing resources and their target directory are created.
     */
    public function testMissingResourcesAreCreated(): void
    {
        $this->fakeResources();

        $results = $this->action()->handle($this->targetDirectory);

        $this->assertResultsChanged($results);
        $this->assertSame(
            $this->fixture('public_suffix_list.dat'),
            $this->files->get($this->path(DomainResource::PublicSuffixList)),
        );
        $this->assertSame(
            $this->fixture('tlds-alpha-by-domain.txt'),
            $this->files->get($this->path(DomainResource::TopLevelDomainList)),
        );
        $this->assertSame(
            0644,
            fileperms($this->path(DomainResource::PublicSuffixList)) & 0777,
        );
        $this->assertSame(
            0644,
            fileperms($this->path(DomainResource::TopLevelDomainList)) & 0777,
        );
    }

    /**
     * Assert a newer download replaces an older resource.
     */
    public function testNewerCandidateReplacesExistingResource(): void
    {
        $this->write(
            DomainResource::PublicSuffixList,
            $this->pslVersion('2026-07-21_12-00-00_UTC'),
        );
        $this->write(
            DomainResource::TopLevelDomainList,
            $this->fixture('tlds-alpha-by-domain.txt'),
        );
        $this->fakeResources();

        $results = $this->action()->handle($this->targetDirectory);

        $this->assertTrue($results[0]->changed);
        $this->assertFalse($results[1]->changed);
        $this->assertSame(
            $this->fixture('public_suffix_list.dat'),
            $this->files->get($this->path(DomainResource::PublicSuffixList)),
        );
    }

    /**
     * Assert byte-identical resources remain unchanged.
     */
    public function testIdenticalResourcesRemainUnchanged(): void
    {
        $this->writeCurrentResources();
        $this->fakeResources();

        $results = $this->action()->handle($this->targetDirectory);

        foreach ($results as $result) {
            $this->assertFalse($result->changed);
            $this->assertFalse($result->failed());
        }
    }

    /**
     * Assert a locally newer resource is preserved.
     */
    public function testNewerExistingResourceIsPreserved(): void
    {
        $existing = $this->pslVersion('2026-07-23_12-00-00_UTC');
        $this->write(DomainResource::PublicSuffixList, $existing);
        $this->fakeResources();

        $result = $this->action()->handle($this->targetDirectory)[0];

        $this->assertFalse($result->changed);
        $this->assertFalse($result->failed());
        $this->assertSame(
            $existing,
            $this->files->get($this->path(DomainResource::PublicSuffixList)),
        );
    }

    /**
     * Assert different bytes at one version fail the update.
     */
    public function testDifferentContentsAtSameVersionAreRejected(): void
    {
        $existing = $this->fixture('public_suffix_list.dat') . "// local\n";
        $this->write(DomainResource::PublicSuffixList, $existing);
        $this->fakeResources();

        $result = $this->action()->handle($this->targetDirectory)[0];

        $this->assertFalse($result->changed);
        $this->assertTrue($result->failed());
        $this->assertSame(
            $existing,
            $this->files->get($this->path(DomainResource::PublicSuffixList)),
        );
    }

    /**
     * Assert a valid download repairs an invalid existing resource.
     */
    public function testInvalidExistingResourceIsRepaired(): void
    {
        $this->write(DomainResource::PublicSuffixList, 'invalid');
        $this->fakeResources();

        $result = $this->action()->handle($this->targetDirectory)[0];

        $this->assertTrue($result->changed);
        $this->assertFalse($result->failed());
        $this->assertSame(
            $this->fixture('public_suffix_list.dat'),
            $this->files->get($this->path(DomainResource::PublicSuffixList)),
        );
    }

    /**
     * Assert an invalid download cannot replace a valid resource.
     */
    public function testInvalidCandidatePreservesExistingResource(): void
    {
        $existing = $this->fixture('public_suffix_list.dat');
        $this->write(DomainResource::PublicSuffixList, $existing);
        $this->fakeResources(psl: "// VERSION: 2026-07-23_12-00-00_UTC\n");

        $result = $this->action()->handle($this->targetDirectory)[0];

        $this->assertTrue($result->failed());
        $this->assertSame(
            $existing,
            $this->files->get($this->path(DomainResource::PublicSuffixList)),
        );
    }

    /**
     * Assert an HTTP error preserves existing data and does not block IANA.
     */
    public function testHttpErrorIsIndependentAndPreservesExistingResource(): void
    {
        $existing = $this->fixture('public_suffix_list.dat');
        $this->write(DomainResource::PublicSuffixList, $existing);
        $this->http->fake([
            DomainResource::PublicSuffixList->sourceUrl() => Factory::response(
                'failed',
                500,
            ),
            DomainResource::TopLevelDomainList->sourceUrl() => Factory::response(
                $this->fixture('tlds-alpha-by-domain.txt'),
            ),
        ]);

        $results = $this->action()->handle($this->targetDirectory);

        $this->assertTrue($results[0]->failed());
        $this->assertTrue($results[1]->changed);
        $this->assertSame(
            $existing,
            $this->files->get($this->path(DomainResource::PublicSuffixList)),
        );
        $this->assertSame(
            $this->fixture('tlds-alpha-by-domain.txt'),
            $this->files->get($this->path(DomainResource::TopLevelDomainList)),
        );
    }

    /**
     * Assert a connection error preserves existing data.
     */
    public function testConnectionErrorPreservesExistingResource(): void
    {
        $existing = $this->fixture('public_suffix_list.dat');
        $this->write(DomainResource::PublicSuffixList, $existing);
        $this->http->fake([
            DomainResource::PublicSuffixList->sourceUrl() => $this->http->failedConnection('unreachable'),
            DomainResource::TopLevelDomainList->sourceUrl() => Factory::response(
                $this->fixture('tlds-alpha-by-domain.txt'),
            ),
        ]);

        $result = $this->action()->handle($this->targetDirectory)[0];

        $this->assertTrue($result->failed());
        $this->assertSame(
            $existing,
            $this->files->get($this->path(DomainResource::PublicSuffixList)),
        );
    }

    /**
     * Assert directory creation failure returns one failure per resource.
     */
    public function testDirectoryCreationFailureReturnsTwoFailures(): void
    {
        $files = Double::for(Filesystem::class)->strict();
        $exception = new RuntimeException('cannot create directory');

        $files->expects('ensureDirectoryExists')
            ->with($this->targetDirectory)
            ->throws($exception);

        $results = (new UpdateDomainResources($this->http, $files))
            ->handle($this->targetDirectory);

        $this->assertCount(2, $results);

        foreach ($results as $index => $result) {
            $this->assertSame(DomainResource::cases()[$index], $result->resource);
            $this->assertSame($exception, $result->exception);
            $this->assertFalse($result->changed);
        }
    }

    /**
     * Assert a failed update result cannot also be marked as changed.
     */
    public function testFailedResultCannotBeMarkedAsChanged(): void
    {
        $this->expectException(LogicException::class);

        new ResourceUpdateResult(
            DomainResource::PublicSuffixList,
            true,
            new RuntimeException('failed'),
        );
    }

    /**
     * Create the resource update action.
     */
    protected function action(): UpdateDomainResources
    {
        return new UpdateDomainResources($this->http, $this->files);
    }

    /**
     * Fake both official resources.
     */
    protected function fakeResources(
        ?string $psl = null,
        ?string $iana = null,
    ): void {
        $this->http->fake([
            DomainResource::PublicSuffixList->sourceUrl() => Factory::response(
                $psl ?? $this->fixture('public_suffix_list.dat'),
            ),
            DomainResource::TopLevelDomainList->sourceUrl() => Factory::response(
                $iana ?? $this->fixture('tlds-alpha-by-domain.txt'),
            ),
        ]);
    }

    /**
     * Assert every resource changed successfully.
     *
     * @param list<ResourceUpdateResult> $results
     */
    protected function assertResultsChanged(array $results): void
    {
        $this->assertCount(2, $results);

        foreach ($results as $index => $result) {
            $this->assertSame(DomainResource::cases()[$index], $result->resource);
            $this->assertTrue($result->changed);
            $this->assertFalse($result->failed());
        }
    }

    /**
     * Write both current fixture resources.
     */
    protected function writeCurrentResources(): void
    {
        foreach (DomainResource::cases() as $resource) {
            $this->write($resource, $this->fixture($resource->filename()));
        }
    }

    /**
     * Write a resource target.
     */
    protected function write(DomainResource $resource, string $contents): void
    {
        $this->files->ensureDirectoryExists($this->targetDirectory);
        $this->files->replace($this->path($resource), $contents);
    }

    /**
     * Get a resource target path.
     */
    protected function path(DomainResource $resource): string
    {
        return $this->targetDirectory . '/' . $resource->filename();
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
     * Get the PSL fixture with a different version.
     */
    protected function pslVersion(string $version): string
    {
        return str_replace(
            '2026-07-22_12-00-00_UTC',
            $version,
            $this->fixture('public_suffix_list.dat'),
        );
    }
}
