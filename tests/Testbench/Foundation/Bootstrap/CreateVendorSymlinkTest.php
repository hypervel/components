<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Foundation\Bootstrap;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Testbench\Foundation\Actions\CreateVendorSymlink as CreateVendorSymlinkAction;
use Hypervel\Testbench\Foundation\Actions\DeleteVendorSymlink;
use Hypervel\Testbench\Foundation\Actions\RefreshPackageDiscovery;
use Hypervel\Testbench\Foundation\Application as TestbenchApplication;
use Hypervel\Testbench\Foundation\Bootstrap\CreateVendorSymlink;
use Hypervel\Testbench\PHPUnit\TestCase;
use Hypervel\Testing\ParallelTesting;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Override;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Throwable;

use function file_exists;
use function Hypervel\Testbench\default_skeleton_path;
use function Hypervel\Testbench\hypervel_vendor_exists;
use function Hypervel\Testbench\package_path;
use function is_link;
use function readlink;

class CreateVendorSymlinkTest extends TestCase
{
    use VerifiesDoubles;

    private ?ApplicationContract $application = null;

    private bool $ownsVendorDirectory = false;

    private string|false $originalVendorLink = false;

    /**
     * Preserve the worker's dependency link while testing link ownership.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $vendorPath = default_skeleton_path() . '/vendor';
        $this->originalVendorLink = is_link($vendorPath) ? readlink($vendorPath) : false;
    }

    #[Override]
    protected function tearDown(): void
    {
        if ($this->application !== null) {
            (new DeleteVendorSymlink)->handle($this->application);

            if ($this->ownsVendorDirectory) {
                (new Filesystem)->deleteDirectory($this->application->basePath('vendor'));
            }

            if ($this->originalVendorLink !== false) {
                (new Filesystem)->link($this->originalVendorLink, $this->application->basePath('vendor'));
            }

            $this->application->flush();
        }

        parent::tearDown();
    }

    #[Test]
    public function itCanCreateVendorSymlink(): void
    {
        $workingPath = package_path('vendor');
        $application = $this->createApplication();
        $config = $application->make('config');
        $terminated = false;
        $application->terminating(static function () use (&$terminated): void {
            $terminated = true;
        });

        if (hypervel_vendor_exists($application, $workingPath)) {
            (new DeleteVendorSymlink)->handle($application);
        }

        (new CreateVendorSymlink($workingPath))->bootstrap($application);

        $this->assertTrue($application->make('TESTBENCH_VENDOR_SYMLINK'));
        $this->assertSame($config, $application->make('config'));

        $application->terminate();

        $this->assertTrue($terminated);
    }

    #[Test]
    public function itCanSkipExistingVendorSymlink(): void
    {
        $workingPath = package_path('vendor');
        $application = $this->createApplication();

        if (! hypervel_vendor_exists($application, $workingPath)) {
            (new Filesystem)->link($workingPath, $application->basePath('vendor'));
        }

        (new CreateVendorSymlink($workingPath))->bootstrap($application);

        $this->assertFalse($application->make('TESTBENCH_VENDOR_SYMLINK'));
    }

    #[Test]
    public function itRemovesItsVendorLinkWhenPackageDiscoveryFails(): void
    {
        $workingPath = package_path('vendor');
        $application = $this->createApplication();
        (new DeleteVendorSymlink)->handle($application);
        $manifest = Double::for(PackageManifest::class)->strict();
        $manifest->manifestPath = $application->getCachedPackagesPath();
        $manifest->expects('build')
            ->throws(new RuntimeException('Package discovery failed.'));
        $application->instance(PackageManifest::class, $manifest);

        try {
            (new CreateVendorSymlinkAction($workingPath))->handle($application);
            $this->fail('Expected package discovery to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Package discovery failed.', $exception->getMessage());
        }

        $this->assertFalse(is_link($application->basePath('vendor')));
        $this->assertFalse(file_exists($application->basePath('vendor')));
    }

    #[Test]
    public function itDoesNotDeleteARealVendorDirectoryWhenLinkCreationFails(): void
    {
        $workingPath = package_path('vendor');
        $application = $this->createApplication();
        $filesystem = new Filesystem;
        (new DeleteVendorSymlink)->handle($application);
        $filesystem->ensureDirectoryExists($application->basePath('vendor'));
        $filesystem->put($application->basePath('vendor/owned.txt'), 'owned');
        $this->ownsVendorDirectory = true;
        $caughtException = null;

        try {
            (new CreateVendorSymlinkAction($workingPath))->handle($application);
        } catch (Throwable $exception) {
            $caughtException = $exception;
        }

        $this->assertNotNull($caughtException);
        $this->assertFalse(is_link($application->basePath('vendor')));
        $this->assertDirectoryExists($application->basePath('vendor'));
        $this->assertFileExists($application->basePath('vendor/owned.txt'));
    }

    #[Test]
    #[RequiresOperatingSystem('Linux')]
    public function itReportsADeletionFailureThroughTheNamedException(): void
    {
        $application = Double::for(ApplicationContract::class, override: true)->strict();
        $vendorPath = '/proc/self/fd/0';
        $application->expects('basePath')->with('vendor')->returns($vendorPath);
        $this->assertTrue(is_link($vendorPath));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs("Unable to remove vendor symlink [{$vendorPath}].");

        (new DeleteVendorSymlink)->handle($application->instance());
    }

    #[Test]
    public function itRebuildsDiscoveryWithoutDeletingTheManifestFirst(): void
    {
        $application = $this->createApplication();
        $filesystem = new Filesystem;
        $directory = ParallelTesting::tempDir('RefreshPackageDiscovery');
        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($directory);
        $cachedPath = $directory . '/packages.php';
        $filesystem->put($cachedPath, '<?php return [];');

        $manifestPresentDuringBuild = false;

        try {
            $manifest = Double::for(PackageManifest::class)->strict();
            $manifest->manifestPath = $cachedPath;
            $manifest->expects('build')->times(1)->resolves(static function () use ($cachedPath, &$manifestPresentDuringBuild): void {
                $manifestPresentDuringBuild = file_exists($cachedPath);
            });
            $application->instance(PackageManifest::class, $manifest);

            (new RefreshPackageDiscovery)->handle($application);

            $this->assertTrue($manifestPresentDuringBuild);
            $this->assertFileExists($cachedPath);
        } finally {
            $filesystem->deleteDirectory($directory);
        }
    }

    private function createApplication(): ApplicationContract
    {
        return $this->application = TestbenchApplication::create((string) default_skeleton_path());
    }
}
